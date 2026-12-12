<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Filament\Resources\MarketValuationResource;
use App\Filament\Resources\MarketValuationResource\Pages\CreateMarketValuation;
use App\Filament\Resources\MarketValuationResource\Pages\EditMarketValuation;
use App\Filament\Resources\ValuationRequestResource;
use App\Models\AiSetting;
use App\Models\User;
use App\Valuations\InHouseEstimator;
use App\Valuations\MarketValuation;
use App\Valuations\MarketValuationAgent;
use App\Valuations\MarketValuationReport;
use App\Valuations\Retention;
use App\Valuations\ValuationAccess;
use App\Valuations\ValuationEngine;
use App\Valuations\ValuationRequest;
use App\Valuations\ValuationRun;
use Filament\Facades\Filament;
use Illuminate\Console\Command;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Liberu\Foundation\Organizations\Models\Team;
use Livewire\Livewire;
use Throwable;

/**
 * «Valoraciones manuales» (valoración ajustada a mercado): menu, «Pasar a valoración manual» (the automatic request
 * untouched, nothing sent), new from scratch, survey, the AI agent (simulated: valid, repaired, garbage, no key), the
 * auditor's changes against the AI, the PDF («no es una tasación», no personal data), permissions and retention.
 * Fictitious data, simulated AI and Catastro answers, database rolled back.
 */
final class TestMarketValuations extends Command
{
    protected $signature = 'clarto:valoraciones-manuales-prueba';

    protected $description = 'Prueba de las valoraciones manuales (peritaje, IA simulada, auditor, PDF); base de datos revertida';

    private const RC = '9342915YJ3994S0014UD';

    private int $pass = 0;

    private int $fail = 0;

    /** @var list<string> AI answers, one per call (the last one repeats) */
    private array $aiAnswers = [];

    public function handle(): int
    {
        config(['cache.default' => 'array', 'queue.default' => 'sync', 'valoraciones.ia_modelo' => null, 'valoraciones.notariado.autorizado' => false,
            'valoraciones.proveedores.idealista.driver' => 'off', 'valoraciones.proveedores.tinsa.driver' => 'off']);
        Queue::fake();
        Mail::fake();
        Storage::fake(ValuationEngine::DISK);
        Http::preventStrayRequests();
        Http::fake(fn (HttpRequest $request) => match (true) {
            str_contains($request->url(), 'openrouter.ai') => Http::response(['model' => 'prueba/modelo', 'choices' => [['message' => ['content' => count($this->aiAnswers) > 1 ? array_shift($this->aiAnswers) : ($this->aiAnswers[0] ?? '')]]]]),
            default => Http::response(['message' => 'no simulado: '.$request->url()], 599),
        });

        DB::beginTransaction();
        try {
            AiSetting::current()->forceFill(['provider' => 'openrouter', 'openrouter_api_key' => 'sk-prueba', 'opencode_api_key' => null, 'opencode_model' => null,
                'writing_model' => 'prueba/modelo', 'paid_fallback_authorized' => false])->save();
            $this->scenarios();
        } catch (Throwable $e) {
            $this->check('sin excepciones: '.$e->getMessage().' @ '.basename($e->getFile()).':'.$e->getLine(), false);
        } finally {
            DB::rollBack();
        }

        $this->line(sprintf('RESULT: %d passed, %d failed (IA y Catastro simulados; datos ficticios; base de datos revertida)', $this->pass, $this->fail));

        return $this->fail === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function scenarios(): void
    {
        $team = $this->team('Equipo ficticio valoraciones manuales');
        $owner = User::query()->findOrFail($team->user_id);
        $manager = $this->user('Auditora Ficticia', $team, 'prueba-gestiona', ValuationAccess::MANAGE);
        $viewer = $this->user('Consulta Ficticia', $team, 'prueba-consulta', ValuationAccess::VIEW);
        $nobody = $this->user('Sin Permiso Ficticio', $team, 'prueba-sin-permiso', null);
        $other = $this->team('Otro equipo ficticio');
        $otherAdmin = User::query()->findOrFail($other->user_id);

        // ── Menu ──────────────────────────────────────────────────────────────────────────────────────────
        $groups = collect(Filament::getPanel('admin')->getNavigationGroups())->map(fn ($g) => is_string($g) ? $g : $g->getLabel())->values();
        $this->check('menú: grupo «Valoraciones» con «Automáticas» (orden 10) y «Manuales» (orden 20)',
            ValuationRequestResource::getNavigationGroup() === 'Valoraciones' && MarketValuationResource::getNavigationGroup() === 'Valoraciones'
            && ValuationRequestResource::getNavigationLabel() === 'Automáticas' && MarketValuationResource::getNavigationLabel() === 'Manuales'
            && ValuationRequestResource::getNavigationSort() < MarketValuationResource::getNavigationSort());
        $this->check('menú: el grupo «Valoraciones» va justo después de «Contactos» ('.$groups->implode(', ').')',
            $groups->search('Valoraciones') !== false && $groups->search('Valoraciones') === $groups->search(__('filament.nav_groups.people_relationships')) + 1);
        $this->check('menú: «Manuales» no está oculta (…/valoraciones-manuales) y la automática sigue en …/valoraciones',
            ! \App\Filament\ClartoNavigation::hiddenFromMenu('https://panel.test/admin/1/valoraciones-manuales') && ! \App\Filament\ClartoNavigation::hiddenFromMenu('https://panel.test/admin/1/valoraciones'));

        // ── From an automatic request ────────────────────────────────────────────────────────────────────
        $auto = $this->automatic($team);
        $snapshot = json_encode($auto->fresh()->getAttributes());
        $runs = $auto->runs()->count();
        $manual = MarketValuation::fromAutomatic($auto, $manager->id);
        $this->check('pasar a manual: referencia VM-…, estado peritaje, enlazada a '.$auto->reference.', mismo equipo',
            preg_match('/^VM-\d{6}$/', (string) $manual->reference) === 1 && $manual->status === 'peritaje' && $manual->source_request_id === $auto->id && $manual->team_id === $team->id);
        $this->check('pasar a manual: copia dirección, municipio INE, Catastro, contacto y el resultado automático como partida',
            $manual->address() === $auto->address() && $manual->property['municipio_ine'] === '46220' && $manual->catastro['rc'] === self::RC
            && ($manual->owners['titular_1_nombre'] ?? null) === 'Cliente Ficticio PRUEBA' && ($manual->baseline['precio_central'] ?? null) === $auto->currentRun->result['precio_central']
            && ($manual->survey['ascensor'] ?? null) === 'no' && ($manual->survey['conservacion'] ?? null) === 'reformado');
        $this->check('pasar a manual: la automática no cambia (mismas columnas, mismos cálculos), sin correos, colas ni llamadas',
            json_encode($auto->fresh()->getAttributes()) === $snapshot && $auto->runs()->count() === $runs
            && Mail::sent(\Illuminate\Mail\Mailable::class)->isEmpty() && Mail::queued(\Illuminate\Mail\Mailable::class)->isEmpty() && Queue::pushedJobs() === [] && $this->calls('') === 0);
        $this->check('pasar a manual dos veces: abre la misma (no duplica)', MarketValuation::fromAutomatic($auto, $manager->id)->is($manual)
            && MarketValuation::query()->where('source_request_id', $auto->id)->count() === 1);

        // ── New from scratch (screen) ─────────────────────────────────────────────────────────────────────
        $this->asUser($manager, $team);
        $created = null;
        try {
            Livewire::test(CreateMarketValuation::class)
                ->set('data.operation', 'venta')
                ->set('data.property.tipo', 'piso')
                ->set('data.property.direccion_confirmada', 'Calle Ficticia de Prueba 7')
                ->set('data.property.codigo_postal', '46520')
                ->set('data.property.municipio_ine', '46220')
                ->set('data.property.planta', '2')
                ->set('data.survey.superficie_construida_m2', 88)
                ->call('create');
            $created = MarketValuation::query()->latest('id')->first();
        } catch (Throwable $e) {
            $this->line('      '.$e->getMessage().' @ '.basename($e->getFile()).':'.$e->getLine());
        }
        $this->check('nueva desde cero (pantalla): se crea con los primeros datos y el municipio INE «'.($created?->municipality() ?? '—').'»',
            $created !== null && ! $created->is($manual) && $created->team_id === $team->id && $created->source_request_id === null
            && $created->property['municipio_ine'] === '46220' && (float) $created->survey['superficie_construida_m2'] === 88.0 && $created->created_by === $manager->id);
        $this->check('nueva desde cero: parte del estimador de CLARTO (sin proveedores externos) → '.($created?->baseline['precio_central'] ?? $created?->baseline['estado'] ?? '—'),
            ($created?->baseline['estado'] ?? null) === 'estimada' && $this->calls('') === 0);

        // ── Survey (screen) ───────────────────────────────────────────────────────────────────────────────
        try {
            Livewire::test(EditMarketValuation::class, ['record' => $manual->getKey()])
                ->set('data.survey.dorm_dobles_ext', 2)->set('data.survey.dorm_ind_int', 1)->set('data.survey.banos_ext', 1)
                ->set('data.survey.suelo', ['gres', 'parquet'])->set('data.survey.cee', 'E')->set('data.survey.vpo', 'no')
                ->set('data.survey.expectativa_precio_eur', 230000)->set('data.survey.hipoteca', 'si')->set('data.survey.deuda_hipoteca_eur', 61234)
                ->set('data.survey.descripcion', 'Piso luminoso; llamar al 600 123 456 o a dueno@example.com')
                ->set('data.owners.titular_1_dni', '12345678Z')->set('data.finances.ahorros_eur', 45678)
                ->set('data.survey.testigos', [['precio_eur' => 162000, 'superficie_m2' => 90, 'tipo_precio' => 'oferta', 'nota' => 'Misma calle, 3.º con ascensor']])
                ->call('save');
        } catch (Throwable $e) {
            $this->line('      '.$e->getMessage().' @ '.basename($e->getFile()).':'.$e->getLine());
        }
        $manual->refresh();
        $this->check('peritaje (pantalla): se guardan distribución, calidades, CEE, testigos, propietarios y estudio financiero',
            (int) ($manual->survey['dorm_dobles_ext'] ?? 0) === 2 && ($manual->survey['suelo'] ?? null) === ['gres', 'parquet'] && ($manual->survey['cee'] ?? null) === 'E'
            && count((array) ($manual->survey['testigos'] ?? [])) === 1 && ($manual->owners['titular_1_dni'] ?? null) === '12345678Z' && (int) ($manual->finances['ahorros_eur'] ?? 0) === 45678);

        // ── AI agent ──────────────────────────────────────────────────────────────────────────────────────
        $input = MarketValuationAgent::input($manual);
        $sent = json_encode($input, JSON_UNESCAPED_UNICODE);
        $this->check('IA: recibe peritaje, Catastro, la automática y los testigos T1 (zona) y A1 (auditor)',
            isset($input['inmueble']['distribucion'], $input['catastro']['superficie_construida_m2'], $input['valoracion_automatica']['base_eur_m2'])
            && collect($input['testigos'])->pluck('referencia')->all() === ['T1', 'A1'] && (int) collect($input['testigos'])->firstWhere('referencia', 'A1')['eur_m2'] === 1800);
        $this->check('IA: no recibe propietarios, DNI, estudio financiero, hipoteca, expectativa, calle, referencia catastral ni teléfonos/correos',
            ! Str::contains($sent, ['Cliente Ficticio', '12345678Z', '45678', '61234', '230000', 'Ficticia de Prueba', 'CASTELLON', self::RC, '600 123 456', 'dueno@example.com']));

        $start = 1650;
        $m2 = (float) $input['inmueble']['superficie_base_sugerida_m2'];
        $this->aiAnswers = ["<think>razono</think>\n```json\n".json_encode([
            'valor_recomendado' => 999999, 'horquilla' => ['min' => 150000, 'max' => 175000], 'eur_m2_partida' => $start, 'eur_m2' => 1700, 'superficie_base_m2' => $m2,
            'ajustes' => [['caracteristica' => 'planta_ascensor', 'porcentaje' => -10, 'importe' => 1, 'justificacion' => '4.ª sin ascensor'],
                ['caracteristica' => 'estado_reforma', 'porcentaje' => 7, 'importe' => 1, 'justificacion' => 'Reformado']],
            'comparables_usados' => [['referencia' => 'T1', 'eur_m2' => 1, 'motivo' => 'Zona'], ['referencia' => 'A1', 'eur_m2' => 1800, 'motivo' => 'Misma calle'], ['referencia' => 'T9', 'eur_m2' => 3000, 'motivo' => 'Inventado']],
            'confianza' => ['nivel' => 'media', 'motivo' => 'Un solo testigo'], 'advertencias' => ['Falta el certificado energético'],
            'resumen' => 'Valoración ajustada a mercado de la vivienda, con una partida de 1.650 €/m² y ajustes por planta sin ascensor y reforma reciente. No es una tasación.',
        ], JSON_UNESCAPED_UNICODE)."\n```"];
        $calls = $this->calls('openrouter.ai');
        MarketValuationResource::askAi($manual);
        $manual->refresh();
        $p = (array) $manual->ai_proposal;
        $expected = (int) round($start * $m2 * (1 - 0.03), -3);
        $this->check("IA válida (con <think> y ```json): se guarda; PHP recalcula el valor ({$expected} €, no 999.999) y los importes",
            ($p['valor_recomendado'] ?? null) === $expected && ($p['ajustes'][0]['importe'] ?? null) === (int) round($start * $m2 * -0.10)
            && $manual->status === 'propuesta' && $manual->ai_model === 'prueba/modelo' && $manual->ai_at !== null && $this->calls('openrouter.ai') === $calls + 1);
        $this->check('IA: comparables solo los enviados (T9 descartado, €/m² de T1 corregido) y advertencias de la IA y de PHP',
            collect($p['comparables_usados'] ?? [])->pluck('referencia')->all() === ['T1', 'A1'] && (int) $p['comparables_usados'][0]['eur_m2'] === (int) $input['testigos'][0]['eur_m2']
            && Str::contains(implode(' ', $p['advertencias'] ?? []), ['T9', 'Falta el certificado', 'Valor recalculado']));
        $this->check('IA: la expectativa del propietario (230.000 €) se avisa por alejarse más de un 15 %', Str::contains(implode(' ', $p['advertencias'] ?? []), 'expectativa'));
        $this->check('IA: las cifras del auditor parten de la propuesta (precio, horquilla, ajustes)',
            ($manual->final['precio'] ?? null) === $expected && count($manual->final['ajustes'] ?? []) === 2 && ($manual->final['minimo'] ?? 0) <= $expected);

        $bad = MarketValuationAgent::validate([
            'valor_recomendado' => 1, 'horquilla' => ['min' => 300000, 'max' => 100000], 'eur_m2_partida' => $start, 'superficie_base_m2' => 300,
            'ajustes' => [['caracteristica' => 'garaje', 'porcentaje' => 40], ['caracteristica' => 'vistas al mar', 'porcentaje' => 20], ['caracteristica' => 'calidades', 'porcentaje' => 10]],
            'confianza' => 'alta', 'resumen' => 'Esta tasación da 777.777 € de valor de tasación seguro.',
        ], $input, $manual);
        $sum = array_sum(array_column($bad['ajustes'], 'porcentaje'));
        $this->check('IA incoherente: garaje +40 % → 15 %, suma reducida a ±30 % (da '.$sum.'), «vistas al mar» → «Otros», superficie de referencia, horquilla rehecha, confianza baja, resumen de plantilla',
            collect($bad['ajustes'])->firstWhere('clave', 'garaje')['porcentaje'] <= 15 && abs($sum) <= 30.01 && collect($bad['ajustes'])->contains('clave', 'otros')
            && $bad['superficie_base_m2'] === round($m2, 1) && $bad['horquilla']['min'] <= $bad['valor_recomendado'] && $bad['valor_recomendado'] <= $bad['horquilla']['max']
            && $bad['confianza'] === 'baja' && ! str_contains($bad['resumen'], '777') && ! preg_match('/(?<!no es una )tasaci/iu', $bad['resumen']));

        // Garbage then valid: one retry.
        $fresh = $created ?? MarketValuation::query()->create(['team_id' => $team->id, 'property' => $manual->property, 'catastro' => $manual->catastro]);
        $this->aiAnswers = ['Lo siento, no puedo.', $this->aiAnswers[0] ?? ''];
        $calls = $this->calls('openrouter.ai');
        MarketValuationResource::askAi($fresh);
        $this->check('IA basura y luego válida: reintenta una vez y guarda (2 llamadas)', $fresh->refresh()->ai_proposal !== null && $this->calls('openrouter.ai') === $calls + 2);

        // Garbage twice: nothing saved, clear error.
        $third = MarketValuation::query()->create(['team_id' => $team->id, 'property' => $manual->property, 'catastro' => $manual->catastro, 'survey' => ['superficie_util_m2' => 70]]);
        $this->aiAnswers = ['{"esto": "no es una propuesta"}'];
        $calls = $this->calls('openrouter.ai');
        MarketValuationResource::askAi($third);
        $this->check('IA basura dos veces: no se guarda nada (2 llamadas, sigue en peritaje)', $third->refresh()->ai_proposal === null && $third->status === 'peritaje' && $this->calls('openrouter.ai') === $calls + 2);
        $error = null;
        try {
            (new MarketValuationAgent)->propose($third);
        } catch (\App\Ai\AiUnavailable $e) {
            $error = $e->getMessage();
        }
        $this->check('IA basura: mensaje claro («'.$error.'»)', $error !== null && str_contains($error, 'no devolvió una propuesta válida'));

        // No key: no call.
        AiSetting::current()->forceFill(['openrouter_api_key' => null])->save();
        $calls = $this->calls('openrouter.ai');
        MarketValuationResource::askAi($third);
        $this->check('sin clave de IA: aviso, ninguna llamada, nada guardado', $this->calls('openrouter.ai') === $calls && $third->refresh()->ai_proposal === null);
        AiSetting::current()->forceFill(['openrouter_api_key' => 'sk-prueba'])->save();

        // ── Auditor (screen): changes logged against the AI ────────────────────────────────────────────────
        $final = (array) $manual->final;
        try {
            $page = Livewire::test(EditMarketValuation::class, ['record' => $manual->getKey()]);
            $adjustments = (array) $page->get('data.final.ajustes');
            $firstKey = array_key_first($adjustments);
            $page->set("data.final.ajustes.{$firstKey}.porcentaje", -5)
                ->set('data.final.precio', 158000)->set('data.final.minimo', 149000)->set('data.final.maximo', 166000)
                ->call('save');
        } catch (Throwable $e) {
            $this->line('      '.$e->getMessage().' @ '.basename($e->getFile()).':'.$e->getLine());
        }
        $manual->refresh();
        $log = collect((array) $manual->historial);
        $price = $log->firstWhere('campo', 'precio');
        $this->check('auditor (pantalla): se guarda su precio y queda quién, cuándo, la IA, el antes y el después',
            (int) ($manual->final['precio'] ?? 0) === 158000 && $price !== null && $price['usuario'] === 'Auditora Ficticia' && (int) $price['ia'] === $expected
            && (int) $price['antes'] === $expected && (int) $price['despues'] === 158000 && $log->where('campo', 'ajustes')->count() === 1 && $log->contains('campo', 'minimo')
            && (int) $manual->final['ajustes'][0]['importe'] === (int) round(1650 * (float) $manual->final['superficie_m2'] * -0.05));
        $this->check('auditor: lo que no cambia no se registra (resumen, confianza) y €/m² final = precio / superficie',
            ! $log->contains('campo', 'resumen') && ! $log->contains('campo', 'confianza') && (int) $manual->final['eur_m2'] === (int) round(158000 / (float) $manual->final['superficie_m2']));
        $count = $log->count();
        try {
            Livewire::test(EditMarketValuation::class, ['record' => $manual->getKey()])->call('save');
        } catch (Throwable) {
        }
        $this->check('auditor: guardar sin cambios no añade entradas', count((array) $manual->refresh()->historial) === $count);
        $this->check('cerrar: un precio fuera de la horquilla no deja cerrar',
            MarketValuationResource::closeError(new MarketValuation(['final' => ['precio' => 200000, 'minimo' => 150000, 'maximo' => 166000]])) !== null
            && MarketValuationResource::closeError($manual) === null);

        // ── PDF ───────────────────────────────────────────────────────────────────────────────────────────
        $manual->forceFill(['status' => 'cerrada', 'closed_at' => now(), 'auditor_id' => $manager->id])->save();
        $pdf = MarketValuationReport::render($manual->refresh());
        $text = $this->pdfText($pdf);
        $this->check('PDF: «Valoración ajustada a mercado», referencia, precio final 158.000 € y horquilla',
            str_starts_with($pdf, '%PDF-') && str_contains($text, 'Valoración ajustada a mercado') && str_contains($text, (string) $manual->reference)
            && str_contains($text, '158.000 €') && str_contains($text, '149.000 € – 166.000 €'));
        $this->check('PDF: dice que no es una tasación (ni oficial ni hipotecaria) en el cuerpo y en el pie',
            str_contains($text, 'no es una tasación oficial (Orden ECO/805/2003)') && str_contains($text, 'fines hipotecarios') && str_contains($text, 'no es una tasación · página 1'));
        $this->check('PDF: sin datos personales ni la posición del propietario (DNI, nombre, deuda, expectativa, ahorros)',
            ! Str::contains($text, ['12345678Z', 'Cliente Ficticio', '61.234', '230.000', '45.678', 'Expectativa', 'Hipoteca']));
        $this->check('PDF: ajustes del auditor y el auditor que la firma', str_contains($text, '-5,0 %') && str_contains($text, 'Auditora Ficticia'));

        // ── Permissions ───────────────────────────────────────────────────────────────────────────────────
        $this->asUser($viewer, $team);
        $viewerOk = MarketValuationResource::canView($manual) && ! MarketValuationResource::canEdit($manual) && ! MarketValuationResource::canCreate();
        $this->asUser($manager, $team);
        $managerOk = MarketValuationResource::canEdit($manual) && MarketValuationResource::canCreate();
        $this->asUser($owner, $team);
        $ownerOk = MarketValuationResource::canEdit($manual);
        $this->check('permisos: «valoraciones.ver» ve pero no edita ni crea; «valoraciones.gestionar» y el administrador del equipo trabajan', $viewerOk && $managerOk && $ownerOk);
        $this->asUser($nobody, $team);
        $this->check('permisos: sin permiso no ve ninguna ni puede abrirla', MarketValuation::query()->visibleTo($nobody)->doesntExist() && ! MarketValuationResource::canView($manual));
        $this->asUser($otherAdmin, $other);
        $this->check('permisos: el administrador de otro equipo no las ve', MarketValuation::query()->visibleTo($otherAdmin)->whereKey($manual->id)->doesntExist() && ! MarketValuationResource::canEdit($manual));

        // ── Retention ─────────────────────────────────────────────────────────────────────────────────────
        MarketValuation::query()->whereKey($manual->id)->update(['updated_at' => now()->subMonths(Retention::DATA_MONTHS + 1)]);
        $dry = Retention::run(dryRun: true);
        $this->check('conservación: propietarios y estudio financiero de una manual sin cambios en 24 meses se borrarían ('.($dry['manuales_anonimizadas'] ?? '—').')',
            ($dry['manuales_anonimizadas'] ?? 0) >= 1 && $manual->refresh()->owners !== null);

        $this->check('sin llamadas fuera de la simulación (solo la IA simulada)', $this->calls('') === $this->calls('openrouter.ai'));
        Auth::forgetGuards();
    }

    /** An automatic request as the website leaves it, with a real estimate of CLARTO's estimator (Puerto de Sagunto). */
    private function automatic(Team $team): ValuationRequest
    {
        $request = ValuationRequest::query()->forceCreate([
            'request_id' => (string) Str::uuid(), 'team_id' => $team->id, 'status' => 'estimada', 'operation' => 'venta', 'ghl_status' => 'sin_configurar',
            'property' => ['rc' => self::RC, 'direccion_confirmada' => 'CL CASTELLON 2, Esc 1, Pl 04, Pt 14', 'municipio' => 'Sagunto/Sagunt', 'municipio_ine' => '46220',
                'codigo_postal' => '46520', 'tipo' => 'piso', 'planta' => '4', 'ascensor' => false, 'conservacion' => 'reformado'],
            'contact' => ['nombre' => 'Cliente Ficticio PRUEBA', 'email' => 'prueba-manual@example.com', 'telefono' => '+34600000000'],
            'consent' => ['seguimiento' => true], 'attribution' => [],
            'catastro' => ['rc' => self::RC, 'direccion' => 'CL CASTELLON 2 Es:1 Pl:04 Pt:14', 'municipio' => 'Sagunto/Sagunt', 'municipio_ine' => '46220', 'provincia' => 'VALENCIA',
                'codigo_postal' => '46520', 'uso' => 'Residencial', 'planta' => '04', 'puerta' => '14', 'superficie_total_catastro_m2' => 97.4, 'superficie_construida_m2' => 97.4,
                'superficie_vivienda_m2' => 85.4, 'superficie_elementos_comunes_m2' => 12.0, 'anexos' => [], 'desglose' => true, 'ano_construccion' => 1978, 'tipologia' => 'Plurifamiliar'],
        ]);
        $request->forceFill(['reference' => 'VAL-'.str_pad((string) $request->id, 6, '0', STR_PAD_LEFT)])->save();
        $result = (new InHouseEstimator)->estimate(app(ValuationEngine::class)->subject($request));
        $run = ValuationRun::query()->forceCreate(['valuation_request_id' => $request->id, 'number' => 1, 'version' => (string) ($result['version_calculo'] ?? 'x'),
            'trigger' => 'prueba', 'status' => $result['estado'], 'provider' => 'clarto', 'simulated' => false, 'result' => $result, 'summary' => 'Resumen ficticio', 'summary_source' => 'plantilla']);
        $request->forceFill(['current_run_id' => $run->id])->save();

        return $request->fresh(['currentRun']);
    }

    private function calls(string $host): int
    {
        return collect(Http::recorded())->filter(fn (array $pair): bool => $host === '' || str_contains($pair[0]->url(), $host))->count();
    }

    private function asUser(User $user, Team $team): void
    {
        Auth::forgetGuards();
        Auth::login($user);
        Filament::setCurrentPanel('admin');
        Filament::setTenant($team, isQuiet: true);
    }

    private function team(string $name): Team
    {
        $owner = $this->newUser("Titular {$name}");
        $team = Team::withoutEvents(fn () => Team::query()->forceCreate(['user_id' => $owner->id, 'name' => $name, 'personal_team' => false]));
        $owner->forceFill(['current_team_id' => $team->id])->saveQuietly();
        DB::table('team_user')->insert(['team_id' => $team->id, 'user_id' => $owner->id, 'role' => 'admin', 'created_at' => now(), 'updated_at' => now()]);

        return $team;
    }

    private function user(string $name, Team $team, string $role, ?string $permission): User
    {
        $user = $this->newUser($name);
        $user->forceFill(['current_team_id' => $team->id])->saveQuietly();
        DB::table('team_user')->insert(['team_id' => $team->id, 'user_id' => $user->id, 'role' => 'editor', 'created_at' => now(), 'updated_at' => now()]);
        $roleId = DB::table('roles')->insertGetId(['team_id' => $team->id, 'name' => $role, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('model_has_roles')->insert(['role_id' => $roleId, 'model_type' => $user->getMorphClass(), 'model_id' => $user->id, 'team_id' => $team->id]);
        if ($permission !== null) {
            $permissionId = DB::table('permissions')->where(['name' => $permission, 'guard_name' => 'web'])->value('id')
                ?? DB::table('permissions')->insertGetId(['name' => $permission, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('role_has_permissions')->insert(['permission_id' => $permissionId, 'role_id' => $roleId]);
        }

        return $user;
    }

    private function newUser(string $name): User
    {
        return User::withoutEvents(fn () => User::query()->forceCreate([
            'name' => $name, 'email' => 'prueba-manuales-'.bin2hex(random_bytes(5)).'@example.com', 'password' => bcrypt(bin2hex(random_bytes(16))),
            'locale' => 'es', 'email_verified_at' => now(),
        ]));
    }

    /** Text of our own PDFs (FlateDecode streams, WinAnsi strings), as clarto:valoraciones-prueba reads them. */
    private function pdfText(string $pdf): string
    {
        preg_match_all('/stream\n(.*?)\nendstream/s', $pdf, $m);
        $text = '';
        foreach ($m[1] as $stream) {
            $plain = @gzuncompress($stream);
            if ($plain !== false && preg_match_all('/\((.*?)(?<!\\\\)\) Tj/s', $plain, $t)) {
                $text .= ' '.implode(' ', array_map(fn (string $s): string => (string) mb_convert_encoding(stripslashes($s), 'UTF-8', 'Windows-1252'), $t[1]));
            }
        }

        return $text;
    }

    private function check(string $label, bool $ok): void
    {
        $ok ? $this->pass++ : $this->fail++;
        $this->line(($ok ? 'PASS  ' : 'FAIL  ').'[simulado] '.$label);
    }
}
