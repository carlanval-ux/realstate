<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Acquisition\GhlHandoff;
use App\Models\AiSetting;
use App\Models\User;
use App\Modules\ClartoModules;
use App\Valuations\BrandPdf;
use App\Valuations\Catastro;
use App\Valuations\GhlValuationSync;
use App\Valuations\InHouseEstimator;
use App\Valuations\ProcessValuation;
use App\Valuations\Provinces;
use App\Valuations\ValuationDelivery;
use App\Valuations\ValuationEngine;
use App\Valuations\ValuationReport;
use App\Valuations\ValuationReportMail;
use App\Valuations\ValuationRequest;
use App\Valuations\ValuationRun;
use App\Valuations\Xls;
use Illuminate\Console\Command;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\RealEstate\Properties\Models\Property;
use Throwable;

/**
 * Valoraciones automáticas end to end, in a rolled-back transaction with Http::fake:
 *  - Catastro: REAL answers recorded on 2026-11-21 (resources/valoraciones/pruebas/catastro: Valencia, Sagunto, Gandia,
 *    Bellreguard, Madrid, Sigüenza, Las Palmas de Gran Canaria), replayed; Bilbao and Pamplona (foral) never reach it;
 *    the municipality lists of 7 provinces and Crevillent's polígono/parcela recorded on 2026-12-10;
 *  - prices: the REAL public data of resources/valoraciones/precios.json;
 *  - GoHighLevel, OpenRouter and the AVM providers (idealista/data, Tinsa): SIMULATED.
 * Each check says which ones it used. --ejemplos=<dir> also writes the three example reports there.
 *
 *   php artisan clarto:valoraciones-prueba [--ejemplos=/tmp/valoraciones-ejemplos]
 */
final class TestValuations extends Command
{
    protected $signature = 'clarto:valoraciones-prueba {--ejemplos= : Directory where the example PDFs (one per area) are written}';

    protected $description = 'Test automatic valuations (recorded real Catastro, real price data, simulated GHL/AI/AVM; nothing is kept)';

    private const KEY = 'clave-prueba-valoraciones';

    private const REAL = '[Catastro real grabado + precios públicos]';

    private const PRICES = '[precios públicos]';

    private const SIM = '[simulado]';

    /** Notariado prices as the CGN's authorised file would carry them: SIMULATED figures (never downloaded from penotariado.com). */
    private const NOTARIAL_CSV = "\u{FEFF}provincia;municipio;codigo_postal;tipo_vivienda;eur_m2;compraventas;periodo;periodo_fin\r\n"
        ."Valencia;Canet d'En Berenguer;46529;Todas;1.850;64;12 meses (sep 2025 - ago 2026);2026-08\r\n"
        ."Valencia;Canet d'En Berenguer;;Todas;1.790,5;85;12 meses (sep 2025 - ago 2026);2026-08\r\n"
        ."Valencia;Sagunto/Sagunt;46520;Todas;1.530;884;12 meses (sep 2025 - ago 2026);08/2026\r\n"
        ."Valencia;Sagunto/Sagunt;;Todas;1.450;1.315;12 meses (sep 2025 - ago 2026);31/08/2026\r\n"
        ."Valencia;Municipio con error;46999;Todas;abc;10;12 meses;2026-08\r\n";

    private int $pass = 0;

    private int $fail = 0;

    /** @var array<string, array<string, mixed>> GHL opportunities (simulated) */
    private array $opportunities = [];

    private int $opportunityCreates = 0;

    /** @var list<array{0: string, 1: string, 2: array<string, mixed>}> GHL contact calls (method, path, body), simulated */
    private array $ghlContactCalls = [];

    private bool $ghlDown = false;

    private bool $catastroDown = false;

    private bool $wahaLinked = false;

    /** @var list<array<string, mixed>> WhatsApp messages sent through the simulated WAHA */
    private array $wahaSends = [];

    /** chatId => what the simulated WAHA answers with HTTP 500: «not on WhatsApp» or a generic failure. */
    private const WAHA_500 = ['34600000099@c.us' => 'sin_whatsapp', '34600000098@c.us' => 'generico'];

    /** @var array<string, int> sendText attempts that got a 500, by chatId */
    private array $wahaFailures = [];

    private string $aiAnswer = '';

    /** @var array<string, string> example PDFs by area */
    private array $examples = [];

    public function handle(): int
    {
        config([
            'cache.default' => 'array',
            'valoraciones.api_key' => self::KEY,
            'queue.default' => 'sync',   // ProcessValuation runs right away (in production: the worker)
            'whatsapp.url' => 'http://waha-prueba.test',
            'valoraciones.resumen_ia' => true,
            'valoraciones.proveedores.idealista.driver' => 'off',
            'valoraciones.proveedores.tinsa.driver' => 'off',
            'ghl.token' => 'pit-prueba', 'ghl.location_id' => 'LOC-CLARTO', 'ghl.pipeline_id' => 'PIPE-CAPTACION', 'ghl.api_url' => 'https://services.leadconnectorhq.com',
            'ghl.fields' => ['solicitud_id' => 'f-sol', 'municipio' => 'f-mun', 'superficie_m2' => 'f-m2'],
            'valoraciones.ghl.stage_id' => 'STAGE-NUEVO',
            'valoraciones.ghl.fields' => ['precio_estimado' => 'f-precio', 'version_calculo' => 'f-version', 'informe_url' => 'f-informe', 'referencia_valoracion' => 'f-ref',
                'entrega_email_estado' => 'f-email-estado', 'entrega_whatsapp_estado' => 'f-wa-estado'],
            'valoraciones.citas' => ['cita_valencia' => 'https://citas.prueba.test/valencia', 'cita_sagunto' => 'https://citas.prueba.test/sagunto', 'cita_bellreguard' => 'https://citas.prueba.test/bellreguard'],
            // Independent of the server's real GHL settings: no «Valoración entregada» stage and no go-live date here.
            'ghl.stage_entregada' => null, 'ghl.alta_desde' => null,
        ]);
        Queue::fake([\App\Tarmio\SyncTarmioTask::class]);
        Mail::fake();
        Storage::fake(ValuationEngine::DISK);
        Http::preventStrayRequests();
        Http::fake(fn (HttpRequest $request) => match (true) {
            str_contains($request->url(), (string) parse_url((string) config('valoraciones.catastro.url'), PHP_URL_HOST)) => $this->catastro($request),   // CATASTRO_URL (Catastro or its proxy)
            str_contains($request->url(), 'waha-prueba.test') => $this->waha($request),
            str_contains($request->url(), 'leadconnectorhq') => $this->ghl($request),
            str_contains($request->url(), 'openrouter.ai') => Http::response(['model' => 'prueba/modelo', 'choices' => [['message' => ['content' => $this->aiAnswer]]]]),
            str_contains($request->url(), 'avm-prueba.tinsa.test') => Http::response(['error' => 'Service Unavailable'], 503),
            str_contains($request->url(), 'notariado-prueba.test') => Http::response(self::NOTARIAL_CSV, 200, ['Content-Type' => 'text/csv']),
            str_contains($request->url(), 'notariado-caido.test') => Http::response('Service Unavailable', 503),
            default => Http::response(['message' => 'no simulado: '.$request->url()], 599),
        });

        // SIMULATED DNS for the e-mail domain rule: every domain takes mail except these two.
        \App\Http\Controllers\ValoracionesController::$dnsLookup = fn (string $host, int $type): array|false => match (rtrim($host, '.')) {
            'dominio-sin-correo.test' => [],
            'dns-caido.test' => false,
            default => $type === DNS_MX ? [['host' => $host, 'type' => 'MX', 'pri' => 10, 'target' => 'mx.'.$host]] : [],
        };
        DB::beginTransaction();
        try {
            AiSetting::current()->forceFill(['provider' => 'openrouter', 'openrouter_api_key' => 'sk-prueba', 'opencode_api_key' => null, 'opencode_model' => null, 'writing_model' => 'prueba/modelo'])->save();
            $this->scenarios();
        } catch (Throwable $e) {
            $this->check(self::SIM, 'sin excepciones: '.$e->getMessage().' @ '.basename($e->getFile()).':'.$e->getLine(), false);
        } finally {
            DB::rollBack();
            \App\Http\Controllers\ValoracionesController::$dnsLookup = null;
        }

        if (($dir = $this->option('ejemplos')) !== null) {
            @mkdir((string) $dir, 0775, true);
            foreach ($this->examples as $name => $pdf) {
                file_put_contents(rtrim((string) $dir, '/')."/{$name}.pdf", $pdf);
                $this->line("Ejemplo: {$dir}/{$name}.pdf (".BrandPdf::countPages($pdf).' págs.)');
            }
        }

        $this->line(sprintf('RESULT: %d passed, %d failed (Catastro: respuestas reales grabadas; precios: datos públicos reales; GHL, IA y AVM simulados; base de datos revertida)', $this->pass, $this->fail));

        return $this->fail === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function scenarios(): void
    {
        $team = Team::query()->oldest()->firstOrFail();
        // Start from a WhatsApp line that is not linked, whatever the copied database says (rolled back at the end).
        \App\Models\WhatsAppLine::forTeam($team->id)->forceFill(['status' => 'SIN_CREAR'])->save();

        // 0. API access.
        $this->check(self::SIM, 'API sin clave: 401', $this->api('GET', '/api/v1/valoraciones/catastro?rc=5714102YJ2751F0005XX', key: '')->getStatusCode() === 401);
        $this->check(self::SIM, 'solicitud incompleta: 422', $this->api('POST', '/api/v1/valoraciones/solicitudes', ['request_id' => 'x'])->getStatusCode() === 422);

        // 1. Valencia: address search narrowed by floor/door → one dwelling with surfaces split.
        $search = $this->json($this->api('GET', '/api/v1/valoraciones/catastro?'.http_build_query(['direccion' => 'Calle de Cuba 22, 2º 3', 'municipio' => 'València', 'provincia' => 'Valencia'])));
        $flat = $search['candidatos'][0] ?? [];
        $this->check(self::REAL, 'Valencia · «Calle de Cuba 22, 2º 3»: Catastro ok con una vivienda (planta 02, puerta 03)', ($search['estado'] ?? '') === 'ok' && count($search['candidatos']) === 1 && $flat['rc'] === '5714102YJ2751F0005XX');
        $this->check(self::REAL, 'Valencia · superficies separadas: vivienda 54 + comunes 4 = 58 m², año 1934, coordenadas, CP 46006',
            $flat['superficie_vivienda_m2'] == 54 && $flat['superficie_elementos_comunes_m2'] == 4 && $flat['superficie_construida_m2'] == 58 && $flat['ano_construccion'] === 1934 && isset($flat['coordenadas']['lat']) && $flat['codigo_postal'] === '46006');
        $valencia = $this->request(['rc' => '5714102YJ2751F0005XX', 'direccion_confirmada' => $flat['direccion'], 'municipio' => 'València', 'codigo_postal' => '46006', 'tipo' => 'piso',
            'superficie_util_m2' => 48, 'dormitorios' => 2, 'banos' => 1, 'planta' => '2', 'ascensor' => false, 'exterior' => true, 'conservacion' => 'buen_estado']);
        $answer = $this->outcome($valencia);
        $this->check(self::REAL, 'Valencia · POST: 201, estimada, precio dentro del intervalo, cierre, versión de cálculo y fuentes con fecha',
            $valencia['response']->getStatusCode() === 201 && $answer['estado'] === 'estimada' && $answer['resultado']['intervalo']['min'] <= $answer['resultado']['precio_central']
            && $answer['resultado']['precio_central'] <= $answer['resultado']['intervalo']['max'] && $answer['resultado']['tipo_precio'] === 'cierre' && filled($answer['resultado']['version_calculo'])
            && collect($answer['resultado']['fuentes'])->every(fn (array $f): bool => filled($f['fecha_datos']) && filled($f['licencia'])) && str_starts_with((string) $answer['referencia'], 'VAL-'));
        $this->check(self::REAL, 'Valencia · superficie de cálculo de Catastro (58 m²; la útil 48 × 1,25 = 60 coincide) y ajuste «planta 2 sin ascensor»',
            ($answer['resultado']['calculo']['superficie_m2'] ?? null) == 58 && ($answer['resultado']['calculo']['superficie_origen'] ?? '') === 'catastro'
            && collect($answer['resultado']['calculo']['ajustes'])->contains(fn (array $a): bool => str_contains($a['concepto'], 'sin ascensor')));
        $this->check(self::SIM, 'Valencia · datos_simulados = false (ningún proveedor simulado activo)', $answer['datos_simulados'] === false);
        $this->pdfChecks('Valencia', $valencia['model'], 'valencia-cuba-22');

        // Report access.
        $url = (string) $answer['informe_url'];
        $relative = Str::after($url, parse_url($url, PHP_URL_HOST) ?? '');
        $signed = $this->api('GET', $relative, key: null, ip: '198.51.100.20');   // a person on the internet (10.x would be our own network)
        $this->check(self::SIM, 'informe por enlace firmado: 200 application/pdf sin sesión', $signed->getStatusCode() === 200 && $signed->headers->get('Content-Type') === 'application/pdf');
        $opens = (int) $valencia['model']->refresh()->report_opens;
        $this->api('GET', $relative, key: null, agent: 'WhatsApp/2.23.20.0 A', ip: '198.51.100.21');
        $this->check(self::SIM, 'L-15 · aperturas del informe: la persona cuenta (1), la vista previa de WhatsApp no', $opens === 1 && (int) $valencia['model']->refresh()->report_opens === 1);
        $this->check(self::SIM, 'informe sin firma: 403', $this->api('GET', strtok($relative, '?'), key: null)->getStatusCode() === 403);
        $this->check(self::SIM, 'informe con firma alterada (otra solicitud): 403', $this->api('GET', str_replace($valencia['model']->request_id, (string) Str::uuid(), $relative), key: null)->getStatusCode() === 403);
        $panel = '/filament/clarto/valoraciones/'.$valencia['model']->getKey().'/informe';
        $other = $this->team('Otra inmobiliaria');
        $this->check(self::SIM, 'panel: la administración del equipo descarga el informe', $this->panel($panel, $this->user('Admin CLARTO', $team, 'admin'))->getStatusCode() === 200);
        $this->check(self::SIM, 'panel: una cuenta de otro equipo (aunque sea admin allí) recibe 403', $this->panel($panel, $this->user('Admin otra', $other, 'admin'))->getStatusCode() === 403);
        $this->check(self::SIM, 'panel: personal del equipo sin permiso «valoraciones.ver» recibe 403', $this->panel($panel, $this->user('Comercial sin permiso', $team, 'agente-prueba'))->getStatusCode() === 403);
        $this->check(self::SIM, 'panel: sin sesión no se sirve', $this->panel($panel, null)->getStatusCode() !== 200);
        $this->check(self::SIM, 'listado: otro equipo no ve la solicitud', ValuationRequest::query()->visibleTo(User::query()->where('name', 'Admin otra')->first())->whereKey($valencia['model']->getKey())->doesntExist());

        // GHL: one opportunity, custom fields with the result and the private link; AI summary (simulated) accepted.
        $opportunity = $this->opportunities[$valencia['model']->refresh()->ghl_opportunity_id] ?? null;
        $fields = collect($opportunity['customFields'] ?? [])->pluck('field_value', 'id');
        $this->check(self::SIM, 'GHL: contacto + 1 oportunidad en la etapa, con solicitud_id, precio, versión y enlace privado al informe',
            $valencia['model']->ghl_status === 'sincronizada' && $opportunity !== null && $opportunity['pipelineStageId'] === 'STAGE-NUEVO'
            && $fields['f-sol'] === $valencia['model']->request_id && $fields['f-precio'] === (string) $answer['resultado']['precio_central'] && filled($fields['f-version'])
            && preg_match('#^https://[^/]+/r/'.\App\Valuations\ReportLinks::PATTERN.'$#', (string) $fields['f-informe']) === 1);
        $this->check(self::SIM, 'IA sin respuesta (simulada): el informe lleva el resumen de plantilla con las cifras del cálculo', $valencia['model']->currentRun->summary_source === 'plantilla');
        $this->aiAnswer = 'Es una estimación automática orientativa basada en precios de cierre de la zona y en los datos de Catastro de la vivienda, con el intervalo que se indica en el informe. Conviene que el equipo de CLARTO revise el inmueble para ajustar el resultado a su estado real.';
        $run = $this->request($valencia['body']['inmueble'])['model']->currentRun;
        $this->check(self::SIM, 'IA (simulada): resumen aceptado solo con cifras del cálculo; PDF regenerado (portada + 2)', $run->summary_source === 'ia' && $run->pdf_pages === 3);

        // 1b. Delivery: the web gets «recibida», the client an e-mail (PDF + link) and a WhatsApp (link) once the line is linked.
        $http = $this->json($valencia['response']);
        $this->check(self::SIM, 'POST: respuesta sin resultado para el navegador: {estado: recibida, referencia, envio: {email: enviado, whatsapp: linea_no_vinculada}}',
            $http['estado'] === 'recibida' && ! isset($http['resultado']) && ! isset($http['informe_url']) && $http['referencia'] === $valencia['model']->reference
            && $http['envio'] === ['email' => 'enviado', 'whatsapp' => 'linea_no_vinculada'] && str_contains((string) $http['mensaje'], 'WhatsApp'));
        $mails = Mail::sent(ValuationReportMail::class, fn (ValuationReportMail $m): bool => $m->valuation->is($valencia['model']));
        $mail = $mails->first();
        $html = $mail?->render() ?? '';
        $this->check(self::SIM, 'correo 1 (B.1, L-9): 1 envío SIN PDF adjunto (propietario, 10/12/2026), intervalo en el cuerpo, botón «Ver mi valoración» con el enlace corto /r/ (sin «adjunto») y UN botón a la visita de la oficina de Valencia',
            $mails->count() === 1 && $mail->hasTo('lucia.prueba@example.com') && $mail->attachments === [] && $mail->rawAttachments === []
            && str_contains($html, '>Ver mi valoración</a>') && preg_match('#href="'.preg_quote((string) $mail->link, '#').'"#', $html) === 1 && str_contains($mail->plainText(), 'Ver mi valoración: '.$mail->link)
            && ! str_contains(Str::lower($html.$mail->plainText()), 'adjunt')
            && str_contains($html, '/r/') && ! str_contains($html, 'signature=') && str_contains($html, number_format((float) $answer['resultado']['intervalo']['min'], 0, ',', '.'))
            && str_contains($html, 'Solicitar valoración personalizada') && str_contains($html, 'https://citas.prueba.test/valencia?utm_content=correo1')
            && str_starts_with($mail->subjectLine(), 'Tu valoración de ') && str_contains($mail->plainText(), 'Responsable: Carlos Miguel Landaeta Valdivia') && str_contains($mail->plainText(), 'Equipo CLARTO · 960 30 31 31 · info@clarto.es') && $mail->envelope()->from?->name === 'CLARTO');
        $this->check(self::SIM, 'API (L-13): la respuesta trae oficina_nombre y enlace_cita con utm_content=gracias',
            ($http['oficina_nombre'] ?? null) === 'Valencia centro' && ($http['enlace_cita'] ?? null) === 'https://citas.prueba.test/valencia?utm_content=gracias');
        $pdf = (string) Storage::disk(ValuationEngine::DISK)->get((string) $valencia['model']->refresh()->currentRun->pdf_path);
        $this->check(self::SIM, 'PDF (L-17): enlaces activos a la visita (utm_content=pdf), tel: y wa.me con la referencia',
            str_contains($pdf, '/URI (https://citas.prueba.test/valencia?utm_content=pdf)') && str_contains($pdf, '/URI (tel:+34960303131)') && str_contains($pdf, 'wa.me/34623229779?text='));
        $m = $valencia['model']->refresh();
        $wa = fn (?string $plazo): string => ValuationDelivery::whatsAppText((clone $m)->forceFill(['contact' => [...(array) $m->contact, 'plazo_venta' => $plazo]]), $m->currentRun);
        $this->check(self::SIM, 'WhatsApp 1 = texto del propietario (03/12/2026) para cualquier plazo y franja: avisa del correo, enlace corto, invita a contestar, «Equipo CLARTO»; sin pregunta de franja ni oficina',
            str_starts_with($wa('menos_3m'), 'Hola, Lucía. Te acabamos de enviar por correo electrónico tu valoración gratuita de tu inmueble en Val') && $wa('menos_3m') === $wa('6_12m') && $wa(null) === $wa('solo_informacion')
            && str_contains($wa(null), 'solo tienes que contestar a este mensaje') && str_ends_with($wa(null), "\n\nEquipo CLARTO") && ! str_contains($wa(null), 'Te llamaremos') && ! str_contains($wa(null), 'oficina') && str_contains($wa(null), '/r/'));
        $calendars = config('valoraciones.citas');
        config(['valoraciones.citas' => ['cita_valencia' => null, 'cita_sagunto' => null, 'cita_bellreguard' => null]]);
        $noCalendar = new ValuationReportMail($m, $m->currentRun, true, 'https://enlace.prueba');
        $this->check(self::SIM, 'Sin calendarios (decisión del propietario): el botón del correo y el PDF llevan a WhatsApp con la referencia; el WhatsApp 1 invita a contestar; la API no da enlace_cita',
            str_starts_with((string) $noCalendar->vars()['booking'], 'https://wa.me/34623229779?text=') && str_contains(rawurldecode((string) $noCalendar->vars()['booking']), (string) $m->reference)
            && str_starts_with($m->visitUrl('pdf'), 'https://wa.me/') && ! str_contains($wa('menos_3m'), 'utm_content=') && $m->apiResponse()['enlace_cita'] === null);
        config(['valoraciones.citas' => $calendars]);
        $this->check(self::SIM, 'API (L-12): plazo de venta, relación, ocupación o en venta con valores desconocidos → 422',
            $this->api('POST', '/api/v1/valoraciones/solicitudes', $this->body(['rc' => null, 'direccion_confirmada' => 'x', 'municipio' => 'Gandia', 'tipo' => 'piso'], ['plazo_venta' => 'pronto']))->getStatusCode() === 422
            && $this->api('POST', '/api/v1/valoraciones/solicitudes', $this->body(['rc' => null, 'direccion_confirmada' => 'x', 'municipio' => 'Gandia', 'tipo' => 'piso', 'ocupacion' => 'okupada']))->getStatusCode() === 422);
        $log = \App\Models\Communication::query()->where('related_id', (string) $valencia['model']->getKey())->where('source', 'valoraciones')->get();
        $this->check(self::SIM, 'envíos registrados en comunicaciones (correo enviado; WhatsApp «no enviado» por línea sin vincular) y en la solicitud',
            $log->where('channel', 'email')->where('status', 'enviado')->count() === 1 && $log->where('channel', 'whatsapp')->where('status', 'error')->count() === 1
            && ValuationDelivery::state($valencia['model']->refresh())['whatsapp']['estado'] === 'linea_no_vinculada');
        $this->check(self::SIM, 'teléfono obligatorio y válido: sin teléfono 422, «12345» 422, +44 válido',
            $this->api('POST', '/api/v1/valoraciones/solicitudes', $this->body(['rc' => null, 'direccion_confirmada' => 'x', 'municipio' => 'Gandia', 'tipo' => 'piso'], ['telefono' => null]))->getStatusCode() === 422
            && $this->api('POST', '/api/v1/valoraciones/solicitudes', $this->body(['rc' => null, 'direccion_confirmada' => 'x', 'municipio' => 'Gandia', 'tipo' => 'piso'], ['telefono' => '12345']))->getStatusCode() === 422
            && \App\WhatsApp\Phone::e164('+44 7700 900123') === '+447700900123');

        // 2. Puerto de Sagunto: ambiguous address (26 flats) → the visitor picks one.
        $search = $this->json($this->api('GET', '/api/v1/valoraciones/catastro?'.http_build_query(['direccion' => 'C/ Castellón 2', 'municipio' => 'Puerto de Sagunto'])));
        $this->check(self::REAL, 'Puerto de Sagunto · dirección ambigua «C/ Castellón 2»: estado «varias» con 26 viviendas para elegir',
            ($search['estado'] ?? '') === 'varias' && count($search['candidatos']) === 26 && collect($search['candidatos'])->every(fn (array $c): bool => $c['uso'] === 'Residencial' && filled($c['planta'])));
        $this->aiAnswer = 'Estimación orientativa de 999.999 € para la vivienda.';   // number not in the calculation → rejected
        $sagunto = $this->request(['rc' => '9342915YJ3994S0014UD', 'direccion_confirmada' => 'CL CASTELLON 2, Esc 1, Pl 04, Pt 14', 'municipio' => 'Sagunto', 'codigo_postal' => '46520', 'tipo' => 'piso',
            'superficie_construida_m2' => 105, 'incluye_elementos_comunes' => false, 'dormitorios' => 3, 'banos' => 2, 'planta' => '4', 'ascensor' => true, 'exterior' => true, 'terraza_m2' => 6, 'conservacion' => 'reformado']);
        $answer = $this->outcome($sagunto);
        $this->check(self::REAL, 'Puerto de Sagunto · vivienda elegida (Pl 04 Pt 14): estimada con 109 m² de Catastro (105 declarados, diferencia < 10 %)',
            $answer['estado'] === 'estimada' && ($answer['resultado']['calculo']['superficie_m2'] ?? null) == 109);
        $this->check(self::SIM, 'IA (simulada) con una cifra inventada: descartada, se mantiene la plantilla', $sagunto['model']->currentRun->summary_source === 'plantilla');
        $this->pdfChecks('Puerto de Sagunto', $sagunto['model'], 'puerto-sagunto-castellon-2');

        // 2b. The worked example of the methodology (valoraciones-investigacion.md §4.1), reproduced with real data.
        $this->aiAnswer = '';
        $example = $this->outcome($this->request(['rc' => '9342915YJ3994S0002ZR', 'direccion_confirmada' => 'CL CASTELLON 2, Esc 1, Pl 01, Pt 02', 'municipio' => 'Sagunto', 'tipo' => 'piso',
            'planta' => '1', 'ascensor' => true, 'exterior' => true, 'conservacion' => 'buen_estado']));
        $calc = $example['resultado']['calculo'] ?? [];
        $this->check(self::REAL, 'Ejemplo de la metodología (Sagunto 0002ZR, 109 m², 1979): base MIVAU >5 años 1.612,3 €/m² × 109 × 0,97 = 170.000 €, 75 puntos (alta), ±10 % → 153.000–187.000 €',
            $example['estado'] === 'estimada' && $calc['base_columna'] === 'mas_5_anos' && $calc['base_eur_m2_publicado'] == 1612.3 && $example['resultado']['precio_central'] === 170000
            && $calc['suficiencia_puntos'] === 75 && $example['resultado']['suficiencia'] === 'alta' && $example['resultado']['intervalo'] === ['min' => 153000, 'max' => 187000]);

        // 3. Gandía city (CP 46702): address search and discrepant surfaces.
        $search = $this->json($this->api('GET', '/api/v1/valoraciones/catastro?'.http_build_query(['direccion' => 'Av. República Argentina 30, 4º 17', 'municipio' => 'Gandía'])));
        $this->check(self::REAL, 'Gandía · «Av. República Argentina 30, 4º 17»: Catastro ok (99 m², 1965, CP 46702)',
            ($search['estado'] ?? '') === 'ok' && ($search['candidatos'][0]['rc'] ?? '') === '3970903YJ4137S0018FH' && $search['candidatos'][0]['superficie_construida_m2'] == 99);
        $city = ['rc' => '3970903YJ4137S0018FH', 'direccion_confirmada' => 'AV REPUBLICA ARGENTINA DE LA 30, Esc 1, Pl 04, Pt 17', 'municipio' => 'Gandia', 'tipo' => 'piso',
            'dormitorios' => 3, 'banos' => 1, 'planta' => '4', 'ascensor' => true, 'exterior' => true, 'conservacion' => 'buen_estado'];
        $gandia = $this->request([...$city, 'superficie_util_m2' => 80]);
        $answer = $this->outcome($gandia);
        $this->check(self::REAL, 'Gandía ciudad · estimada con 99 m² de Catastro (útil 80 × 1,25 = 100, coherente) y la media municipal (sin precio de CP autorizado)',
            $answer['estado'] === 'estimada' && $answer['resultado']['calculo']['superficie_m2'] == 99 && $answer['resultado']['calculo']['base_nivel'] === 'municipio');
        $this->pdfChecks('Gandía', $gandia['model'], 'gandia-republica-argentina-30');
        $m = $this->outcome($this->request([...$city, 'superficie_construida_m2' => 120, 'incluye_elementos_comunes' => true]));
        $this->check(self::REAL, 'Gandía ciudad · 120 m² declarados frente a 99 m² de Catastro (21 %): se usa Catastro, baja la suficiencia y el intervalo pasa a ±19 %',
            $m['estado'] === 'estimada' && $m['resultado']['calculo']['superficie_m2'] == 99 && $m['resultado']['suficiencia'] === 'media' && $m['resultado']['calculo']['margen'] == 0.19);
        $excess = $this->outcome($this->request([...$city, 'superficie_util_m2' => 150]));
        $this->check(self::REAL, 'Gandía ciudad · útil 150 m² (188 construidos) frente a 99 m²: revisión del equipo con explicación', $excess['estado'] === 'revision' && str_contains((string) $excess['mensaje'], 'Catastro') && $excess['resultado'] === null);

        // 3b. Gandía beach (CP 46730): annexes are not added twice, and the municipal mean does not represent the zone.
        $beach = ['rc' => '5910612YJ4251S0012RD', 'direccion_confirmada' => 'PS MARITIM NEPTU 40, Esc 1, Pl 05, Pt B', 'municipio' => 'Gandia', 'tipo' => 'piso',
            'superficie_construida_m2' => 118, 'incluye_elementos_comunes' => true, 'planta' => '5', 'ascensor' => true, 'terraza_m2' => 12, 'garaje' => 'incluido', 'trastero' => true, 'conservacion' => 'buen_estado'];
        $playa = $this->request($beach);
        $answer = $this->outcome($playa);
        $subject = (array) ($playa['model']->currentRun?->result['subject'] ?? []);
        $this->check(self::REAL, 'Gandía playa · 118 m² declarados = total de Catastro con garaje y trasteros → 80 m² (68 + 12 comunes), anexos aparte; y «revision»: la media municipal no representa el CP 46730',
            $answer['estado'] === 'revision' && str_contains((string) $answer['mensaje'], '46730') && ($subject['superficie_m2'] ?? null) == 80 && ($subject['discrepancia'] ?? '') === 'anexos');
        config(['valoraciones.fuentes_pendientes_licencia' => true]);
        $licensed = $this->outcome($this->request($beach));
        $this->check(self::REAL, 'Gandía playa · con datos de CP con licencia (PRUEBA INTERNA, Notariado 46730: 2.125 €/m²) sí se estima, con el garaje y el trastero como ajuste',
            $licensed['estado'] === 'estimada' && $licensed['resultado']['calculo']['base_nivel'] === 'codigo_postal' && collect($licensed['resultado']['calculo']['ajustes'])->contains(fn (array $a): bool => str_starts_with($a['concepto'], 'Plaza de garaje')));
        config(['valoraciones.fuentes_pendientes_licencia' => false]);

        // 4. Bellreguard: < 25.000 inhabitants, no MIVAU appraisal value; only the Notariado (licence pending) has data.
        $house = ['rc' => '6147725YJ4164N0001IQ', 'direccion_confirmada' => 'CL MAJOR 10', 'municipio' => 'Bellreguard', 'codigo_postal' => '46713', 'tipo' => 'casa',
            'superficie_construida_m2' => 110, 'incluye_elementos_comunes' => true, 'dormitorios' => 3, 'banos' => 2, 'conservacion' => 'a_reformar', 'garaje' => 'incluido'];
        $bell = $this->outcome($this->request([...$house, 'rc' => null, 'confirmado_por_usuario' => false]));   // surfaces as declared
        $this->check(self::PRICES, 'Bellreguard · solo hay datos de uso pendiente de licencia (Notariado, portal): «revision» explicando qué falta, sin precio',
            $bell['estado'] === 'revision' && str_contains((string) $bell['mensaje'], 'licencia') && $bell['resultado'] === null);
        config(['valoraciones.fuentes_pendientes_licencia' => true]);
        $answer = $this->outcome($this->request($house));
        $this->check(self::REAL, 'Bellreguard · aun con datos del Notariado (PRUEBA INTERNA): Catastro solo da 36 m² de VIVIENDA de 113 (garaje y almacenes) → «revision», el equipo comprueba qué es vivienda',
            $answer['estado'] === 'revision' && str_contains((string) $answer['mensaje'], '36') && $answer['resultado'] === null);
        config(['valoraciones.fuentes_pendientes_licencia' => false]);

        $this->spain();
        $this->notarial();
        $this->municipalities();

        // 5. No comparables → revision, request kept and still sent to GHL as a lead; the person in charge is told (with the client's data).
        $responsible = $this->user('Responsable valoraciones', $team, 'admin');
        \App\Valuations\ValuationSetting::current()->forceFill(['responsible_user_id' => $responsible->getKey()])->save();
        $none = $this->request(['rc' => null, 'direccion_confirmada' => 'Calle Mayor 3', 'municipio' => 'Castielfabib', 'tipo' => 'casa', 'superficie_construida_m2' => 120, 'confirmado_por_usuario' => false]);
        $answer = $this->outcome($none);
        $this->check(self::PRICES, 'sin datos de precios (Castielfabib): «revision», mensaje claro, sin precio ni informe; solicitud guardada',
            $answer['estado'] === 'revision' && $answer['resultado'] === null && $answer['informe_url'] === null && str_contains((string) $answer['mensaje'], 'Castielfabib') && $none['model']->exists);
        $this->check(self::SIM, 'revisión también crea su oportunidad en GHL (el equipo la atiende)', $none['model']->refresh()->ghl_status === 'sincronizada' && isset($this->opportunities[$none['model']->ghl_opportunity_id]));

        // 6. Provider failure → fallback, visible. Then a simulated provider → datos_simulados.
        config(['valoraciones.proveedores.tinsa.driver' => 'http', 'valoraciones.proveedores.tinsa.url' => 'https://avm-prueba.tinsa.test/v1/valoracion', 'valoraciones.proveedores.tinsa.secret' => 'clave-prueba']);
        $fallback = $this->request(['rc' => '5714102YJ2751F0005XX', 'direccion_confirmada' => 'CL CUBA 22, Esc 1, Pl 02, Pt 03', 'municipio' => 'València', 'tipo' => 'piso']);
        $answer = $this->outcome($fallback);
        $run = $fallback['model']->currentRun;
        $this->check(self::SIM, 'Tinsa AVM (HTTP 503 simulado): se usa el Estimador CLARTO, el fallo queda en el cálculo y en las limitaciones',
            $answer['estado'] === 'estimada' && $run->provider === 'clarto' && ($run->provider_errors[0]['proveedor'] ?? '') === 'tinsa'
            && collect($answer['resultado']['limitaciones'])->contains(fn (string $l): bool => str_contains($l, 'Tinsa')));
        config(['valoraciones.proveedores.tinsa.driver' => 'off', 'valoraciones.proveedores.idealista.driver' => 'simulado']);
        $simulated = $this->outcome($this->request(['rc' => '5714102YJ2751F0005XX', 'direccion_confirmada' => 'CL CUBA 22, Esc 1, Pl 02, Pt 03', 'municipio' => 'València', 'tipo' => 'piso']));
        $this->check(self::SIM, 'idealista/data en modo simulado: datos_simulados = true y fuente marcada «SIMULADO»',
            $simulated['datos_simulados'] === true && str_contains((string) $simulated['resultado']['fuentes'][0]['nombre'], 'SIMULADO'));
        config(['valoraciones.proveedores.idealista.driver' => 'off']);

        // 7. Retries never duplicate the opportunity.
        $before = $this->opportunityCreates;
        $again = $this->api('POST', '/api/v1/valoraciones/solicitudes', $valencia['body']);
        $this->check(self::SIM, 'reintento con el mismo request_id: 200, misma referencia, ninguna oportunidad nueva',
            $again->getStatusCode() === 200 && $this->json($again)['referencia'] === $valencia['model']->reference && $this->opportunityCreates === $before && ValuationRequest::query()->where('request_id', $valencia['model']->request_id)->count() === 1);
        $this->ghlDown = true;
        $down = $this->request(['rc' => '9342915YJ3994S0014UD', 'direccion_confirmada' => 'CL CASTELLON 2, Pl 04, Pt 14', 'municipio' => 'Sagunto', 'tipo' => 'piso']);
        $this->check(self::SIM, 'GHL caído: la estimación se entrega igual y la sincronización queda en «error»', $this->outcome($down)['estado'] === 'estimada' && $down['model']->refresh()->ghl_status === 'error');
        $this->ghlDown = false;
        $this->api('GET', '/api/v1/valoraciones/solicitudes/'.$down['model']->request_id);
        $this->check(self::SIM, 'consulta posterior: se reintenta GHL y queda sincronizada con UNA oportunidad', $down['model']->refresh()->ghl_status === 'sincronizada' && $this->countOpportunities($down['model']) === 1);
        $down['model']->forceFill(['ghl_opportunity_id' => null, 'ghl_status' => 'error'])->save();   // id lost after GHL created it
        (new GhlValuationSync)->sync($down['model']);
        $this->check(self::SIM, 'id de oportunidad perdido: se encuentra por la etiqueta de la solicitud y no se crea otra', $down['model']->refresh()->ghl_status === 'sincronizada' && $this->countOpportunities($down['model']) === 1);

        // 7b. The WhatsApp line gets linked: the scheduled retry sends what was pending, once.
        $this->wahaLinked = true;
        Artisan::call('clarto:valoraciones-reenviar');
        // The ready message carries no reference (owner's text): it is matched through its short link.
        $sendsFor = fn (ValuationRequest $r): array => array_values(array_filter($this->wahaSends, fn (array $b): bool => str_contains((string) ($b['text'] ?? ''), (string) $r->reference)
            || (preg_match('#/r/('.\App\Valuations\ReportLinks::PATTERN.')#', (string) ($b['text'] ?? ''), $m) && \App\Valuations\ReportLinks::resolve($m[1])['link']?->valuation_request_id === $r->getKey())));
        $sent = $sendsFor($valencia['model']);
        $this->check(self::SIM, 'línea vinculada (WAHA simulado): «clarto:valoraciones-reenviar» envía el WhatsApp pendiente con el enlace corto, al número E.164',
            ValuationDelivery::state($valencia['model']->refresh())['whatsapp']['estado'] === 'enviado' && count($sent) === 1
            && str_contains((string) $sent[0]['text'], '/r/') && $sent[0]['chatId'] === '34600000000@c.us');
        $noneSends = $sendsFor($none['model']);
        $noneMail = Mail::sent(ValuationReportMail::class, fn (ValuationReportMail $m): bool => $m->valuation->is($none['model']))->first();
        $noneText = (string) ($noneSends[0]['text'] ?? '');
        $this->check(self::SIM, 'sin datos oficiales (Castielfabib): correo y WhatsApp dicen que no hay datos oficiales para su zona y que el equipo puede preparar la valoración y le contactará; sin plazo, precio, PDF ni enlace; «Equipo CLARTO»',
            $noneMail !== null && $noneMail->attachments === [] && $noneMail->rawAttachments === [] && str_contains($noneMail->subjectLine(), 'Hemos recibido') && count($noneSends) === 1
            && str_contains($noneText, ValuationDelivery::NO_DATA_NOTICE) && str_contains($noneMail->plainText(), ValuationDelivery::NO_DATA_NOTICE) && str_contains($noneMail->render(), 'no hay datos oficiales de precios para tu zona')
            && ! str_contains($noneText.$noneMail->plainText(), 'en breve') && ! str_contains($noneText.$noneMail->plainText(), '/r/') && ! str_contains($noneText, '€') && str_ends_with($noneText, "\n\nEquipo CLARTO"));
        $this->teamNoticeAndManual($none['model']->refresh(), $valencia['model']->refresh(), $responsible);
        $this->undeliverable($valencia['body']['inmueble'], $team, $responsible);
        $legacy = ValuationRequest::query()->create(['request_id' => (string) Str::uuid(), 'team_id' => $team->id, 'property' => $valencia['body']['inmueble'],
            'contact' => ['nombre' => 'Solicitud anterior', 'email' => 'anterior@example.com']]);
        app(ValuationEngine::class)->run($legacy);
        $this->api('POST', '/api/v1/valoraciones/solicitudes', $valencia['body']);
        Artisan::call('clarto:valoraciones-reenviar');
        $this->check(self::SIM, 'solicitudes anteriores al envío automático (sin estado de envío) no reciben nada al desplegar',
            Mail::sent(ValuationReportMail::class, fn (ValuationReportMail $m): bool => $m->valuation->is($legacy))->isEmpty() && $legacy->refresh()->delivery === null);
        $this->check(self::SIM, 'reintentos (mismo request_id + reenvío programado): ni correos, ni WhatsApp, ni oportunidades duplicados',
            count($sendsFor($valencia['model'])) === 1 && Mail::sent(ValuationReportMail::class, fn (ValuationReportMail $m): bool => $m->valuation->is($valencia['model']))->count() === 1
            && \App\Models\Communication::query()->where('idempotency_key', 'valoracion:'.$valencia['model']->request_id.':1:whatsapp')->count() === 1 && $this->countOpportunities($valencia['model']) === 1);

        // 8. Recalculation keeps the history.
        $model = $valencia['model']->refresh();
        $firstRun = $model->currentRun;
        $firstUrl = $model->reportUrl();
        $second = app(ValuationEngine::class)->run($model, 'recalculo', null);
        $model->refresh();
        (new GhlValuationSync)->sync($model);
        $this->check(self::REAL, 'Recalcular: cálculo n.º 2, el n.º 1 y su PDF se conservan, nuevo enlace, la oportunidad se actualiza (no se crea otra)',
            $second->number === 2 && $model->runs()->count() === 2 && ValuationRun::query()->whereKey($firstRun->getKey())->exists() && Storage::disk(ValuationEngine::DISK)->exists((string) $firstRun->pdf_path)
            && $model->current_run_id === $second->getKey() && $model->reportUrl() !== $firstUrl && $this->countOpportunities($model) === 1
            && \App\Valuations\ReportLinks::resolve(\Illuminate\Support\Str::afterLast((string) collect($this->opportunities[$model->ghl_opportunity_id]['customFields'])->firstWhere('id', 'f-informe')['field_value'], '/r/'))['link']?->run?->number === 2);
        Artisan::call('clarto:valoraciones-reenviar');
        $quiet = Mail::sent(ValuationReportMail::class, fn (ValuationReportMail $m): bool => $m->valuation->is($model))->count() === 1;
        ProcessValuation::dispatch($model->getKey(), resend: true);   // panel «Enviar este cálculo al cliente»
        $this->check(self::SIM, 'un recálculo no se envía solo; «Enviar este cálculo al cliente» manda el n.º 2 por correo y WhatsApp (una vez)',
            $quiet && Mail::sent(ValuationReportMail::class, fn (ValuationReportMail $m): bool => $m->valuation->is($model))->count() === 2 && count($sendsFor($model)) === 2
            && ValuationDelivery::state($model->refresh())['run'] === 2 && ValuationDelivery::state($model)['email']['estado'] === 'enviado');

        // 9. Catastro down (the cache of the answers above is emptied first).
        $this->catastroDown = true;
        \Illuminate\Support\Facades\Cache::flush();
        $cached = new Catastro;
        $this->check(self::SIM, 'Catastro no disponible (timeout simulado): «catastro_no_disponible», no se guarda en caché',
            $cached->search('Calle Desconocida 7', 'Gandia', 'Valencia')['estado'] === 'catastro_no_disponible');
        $unavailable = $this->request(['rc' => '5910612YJ4251S0012RD', 'direccion_confirmada' => 'PS MARITIM NEPTU 40', 'municipio' => 'Gandia', 'tipo' => 'piso', 'superficie_construida_m2' => 80, 'incluye_elementos_comunes' => true]);
        $answer = $this->outcome($unavailable);
        $this->check(self::PRICES, 'POST con Catastro caído: estima con los datos aportados, suficiencia rebajada y limitación explícita',
            $answer['estado'] === 'estimada' && $answer['resultado']['suficiencia'] !== 'alta' && ($unavailable['model']->catastro['error'] ?? '') === 'catastro_no_disponible');
        $this->catastroDown = false;

        // 10. Won in GHL → owner, draft property, TARMIO; the draft property carries the valuation.
        $opportunityId = (string) $gandia['model']->refresh()->ghl_opportunity_id;
        $this->opportunities[$opportunityId]['status'] = 'won';
        $handoff = GhlHandoff::process($opportunityId)['handoff'];
        $property = Property::query()->find($handoff->property_id);
        $this->check(self::SIM, 'oportunidad ganada: GhlHandoff abre propietario e inmueble en borrador con la referencia de la valoración',
            in_array($handoff->status, ['procesado', 'pendiente'], true) && $property !== null && str_contains((string) $property->internal_notes, (string) $gandia['model']->reference)
            && $gandia['model']->refresh()->property_id === $property->getKey());

        $this->sellers();

        // 11. Module switched off: no new requests, existing ones still answer.
        ClartoModules::disable('valoraciones');
        $this->check(self::SIM, 'módulo desactivado: POST nuevo 403, consulta de una existente 200',
            $this->api('POST', '/api/v1/valoraciones/solicitudes', $this->body(['rc' => null, 'direccion_confirmada' => 'x', 'municipio' => 'Gandia', 'tipo' => 'piso', 'superficie_construida_m2' => 80]))->getStatusCode() === 403
            && $this->api('GET', '/api/v1/valoraciones/solicitudes/'.$valencia['model']->request_id)->getStatusCode() === 200);
        ClartoModules::enable('valoraciones');

        $this->commercialConsents();
    }

    /**
     * Web form of 10/12/2026: box (a) «solicitud» (the free valuation's conditions, follow-up by e-mail and WhatsApp) is
     * mandatory when sent and travels as email = whatsapp = true; box (b) «general» is optional. Older bodies still work.
     */
    private function commercialConsents(): void
    {
        $property = ['rc' => null, 'confirmado_por_usuario' => false, 'direccion_confirmada' => 'Calle Prueba 5', 'municipio' => 'Crevillente', 'municipio_ine' => '03059',
            'provincia' => 'Alicante', 'tipo' => 'piso', 'superficie_construida_m2' => 90];
        $followUp = 'Acepto las condiciones de la valoración gratuita, que incluye el seguimiento de mi solicitud por un asesor de CLARTO por correo y WhatsApp. Puedo darme de baja en cualquier momento.';
        $general = 'Acepto recibir cualquier otra información comercial de CLARTO.';
        $post = function (?array $commercial) use ($property): array {
            $body = $this->body($property, ['email' => 'consentimientos.prueba@example.com', 'telefono' => '600 00 00 09']);
            if ($commercial !== null) {
                $body['consentimiento']['comercial'] = [...$commercial, 'version' => '2026-12-10', 'fecha' => now()->toIso8601String()];
            }
            $response = $this->api('POST', '/api/v1/valoraciones/solicitudes', $body);

            return [$response, ValuationRequest::query()->where('request_id', $body['request_id'])->first()];
        };
        $box = ['email' => true, 'whatsapp' => true, 'solicitud' => true, 'texto_email' => $followUp, 'texto_whatsapp' => $followUp, 'texto_solicitud' => $followUp, 'texto_general' => $general];

        [$response, $both] = $post([...$box, 'general' => true]);
        $c = (array) ($both?->consent['comercial'] ?? []);
        $this->check(self::SIM, 'consentimientos 10/12/2026: (a) y (b) marcadas → 201; se guardan solicitud, general, correo y WhatsApp a true con los textos de cada casilla',
            $response->getStatusCode() === 201 && ($c['solicitud'] ?? null) === true && ($c['general'] ?? null) === true && ($c['email'] ?? null) === true
            && ($c['whatsapp'] ?? null) === true && ($c['texto_solicitud'] ?? null) === $followUp && ($c['texto_general'] ?? null) === $general);
        $this->check(self::SIM, 'ficha: «Comunicaciones comerciales» (casilla a) y «Otra información comercial: sí» (casilla b)',
            $both !== null && in_array(['Comunicaciones comerciales', 'correo: sí · WhatsApp: sí'], \App\Valuations\ValuationDossier::sections($both)['Consentimientos y origen'], true)
            && in_array(['Otra información comercial', 'sí'], \App\Valuations\ValuationDossier::sections($both)['Consentimientos y origen'], true));

        [$response, $only] = $post([...$box, 'general' => false]);
        $this->check(self::SIM, 'consentimientos: (b) sin marcar → 201 y general = false; la ficha dice «Otra información comercial: no»',
            $response->getStatusCode() === 201 && $only !== null && ($only->consent['comercial']['general'] ?? null) === false
            && in_array(['Otra información comercial', 'no'], \App\Valuations\ValuationDossier::sections($only)['Consentimientos y origen'], true));

        [$response, $refused] = $post([...$box, 'email' => false, 'whatsapp' => false, 'solicitud' => false, 'general' => true]);
        $this->check(self::SIM, 'consentimientos: formulario nuevo con (a) sin aceptar → 422 en consentimiento.comercial.solicitud; no se guarda',
            $response->getStatusCode() === 422 && isset($this->json($response)['errors']['consentimiento.comercial.solicitud']) && $refused === null);

        [$response, $old] = $post(['email' => true, 'whatsapp' => false, 'texto_email' => 'Quiero recibir por correo…']);
        [$responseNone, $none] = $post(null);
        $this->check(self::SIM, 'consentimientos: formularios antiguos (por canal, o sin bloque comercial) → 201; solicitud y general se guardan a false; la ficha sigue igual',
            $response->getStatusCode() === 201 && ($old?->consent['comercial'] ?? null) !== null && $old->consent['comercial']['email'] === true
            && ($old->consent['comercial']['solicitud'] ?? null) === false && ($old->consent['comercial']['general'] ?? null) === false
            && $responseNone->getStatusCode() === 201 && ($none?->consent['comercial']['solicitud'] ?? null) === false && ($none?->consent['comercial']['general'] ?? null) === false);
    }

    /**
     * Channels that cannot deliver (owner, 10/12/2026): WAHA «not on WhatsApp» (VAL-000019), generic WAHA 500, bounced
     * e-mail (DSN read by «Correo entrante»), report opened through its link, and the e-mail domain rule of the API.
     *
     * @param  array<string, mixed>  $property
     */
    private function undeliverable(array $property, Team $team, User $responsible): void
    {
        $post = function (string $email, string $phone) use ($property): ValuationRequest {
            $body = $this->body($property, ['nombre' => 'Prueba Ficticia Entrega', 'email' => $email, 'telefono' => $phone]);
            $this->api('POST', '/api/v1/valoraciones/solicitudes', $body);

            return ValuationRequest::query()->where('request_id', $body['request_id'])->firstOrFail();
        };
        $calls = fn (ValuationRequest $r, string $method, string $suffix): array => array_values(array_filter($this->ghlContactCalls, fn (array $c): bool => $c[0] === $method && $c[1] === '/contacts/'.$r->ghl_contact_id.$suffix));
        $tags = fn (ValuationRequest $r): array => array_merge([], ...array_map(fn (array $c): array => (array) ($c[2]['tags'] ?? []), $calls($r->refresh(), 'POST', '/tags')));
        $notes = fn (ValuationRequest $r): string => implode("\n", array_map(fn (array $c): string => (string) ($c[2]['body'] ?? ''), $calls($r->refresh(), 'POST', '/notes')));
        $field = fn (ValuationRequest $r, string $id): ?string => collect($this->opportunities[$r->refresh()->ghl_opportunity_id]['customFields'] ?? [])->firstWhere('id', $id)['field_value'] ?? null;
        $notice = fn (ValuationRequest $r, string $title): int => Mail::sent(\App\Valuations\ValuationTeamNoticeMail::class, fn ($m): bool => $m->valuation->is($r) && str_starts_with($m->title, $title))->count();
        $links = fn (ValuationRequest $r, ?string $origin = null): int => \App\Valuations\ReportLink::query()->where('valuation_request_id', $r->getKey())->when($origin, fn ($q) => $q->where('origin', $origin))->count();
        $wa = fn (ValuationRequest $r): array => ValuationDelivery::state($r->refresh())['whatsapp'];
        $email = fn (ValuationRequest $r): array => ValuationDelivery::state($r->refresh())['email'];

        // 1. The number has no WhatsApp; the e-mail went out.
        $noWa = $post('sin.whatsapp@clarto-prueba.test', '600 00 00 99');
        \App\Valuations\ReportLinks::forget();   // as a new worker would
        (new ValuationDelivery)->deliver($noWa->refresh());
        Artisan::call('clarto:valoraciones-reenviar');
        $state = $wa($noWa);
        $this->check(self::SIM, 'Sin WhatsApp · WAHA 500 «2 UNKNOWN: recipient is not on WhatsApp» (más allá de los 120 caracteres que guarda el error HTTP): estado definitivo «sin_whatsapp», UN intento; ni el reintento ni «clarto:valoraciones-reenviar» lo repiten',
            ($this->wahaFailures['34600000099@c.us'] ?? 0) === 1 && $state['estado'] === ValuationDelivery::NO_WHATSAPP && $state['intentos'] === 1
            && ! ValuationDelivery::pending($noWa) && $email($noWa)['estado'] === ValuationDelivery::SENT);
        $this->check(self::SIM, 'Sin WhatsApp · la ficha del panel dice «Sin WhatsApp: el número no tiene WhatsApp»',
            __('clarto.valoraciones.envio.estados.'.$state['estado'], [], 'es') === 'Sin WhatsApp: el número no tiene WhatsApp');
        $this->check(self::SIM, 'Sin WhatsApp con el correo enviado: NO «entrega-error»; etiqueta informativa «sin-whatsapp», nota en GHL y entrega_whatsapp_estado = sin_whatsapp',
            in_array('sin-whatsapp', $tags($noWa), true) && ! in_array('entrega-error', $tags($noWa), true) && str_contains($notes($noWa), 'no tiene WhatsApp') && $field($noWa, 'f-wa-estado') === 'sin_whatsapp');
        $this->check(self::SIM, 'Sin WhatsApp con el correo enviado: aviso a la responsable para llamar al cliente (correo + campana del panel), una sola vez',
            $notice($noWa, 'Sin WhatsApp '.$noWa->reference) === 1 && $responsible->notifications()->where('data->title', 'like', 'Sin WhatsApp '.$noWa->reference.'%')->count() === 1);

        // 2. Same, but the e-mail did not arrive either: «entrega-error» at once (the request is minutes old).
        $noWa2 = $post('sin.whatsapp.dos@clarto-prueba.test', '600 00 00 99');
        $before = in_array('entrega-error', $tags($noWa2), true);
        $s = ValuationDelivery::state($noWa2);
        $s['email'] = ['estado' => ValuationDelivery::ERROR, 'error' => 'SMTP simulado: 554'] + $s['email'];
        $noWa2->forceFill(['delivery' => $s, 'ghl_delivery_reported' => null])->save();
        (new GhlValuationSync)->reportDelivery($noWa2);
        $this->check(self::SIM, 'Sin WhatsApp y el correo tampoco salió: «entrega-error» al momento, sin esperar las 2 horas',
            ! $before && in_array('entrega-error', $tags($noWa2), true) && $noWa2->created_at->gt(now()->subHours(2)));

        // 3. Any other WAHA 500: retried as before; and a failed WhatsApp leaves no short link behind.
        $generic = $post('error.generico@clarto-prueba.test', '600 00 00 98');
        $linksBefore = $links($generic);
        foreach ([1, 2] as $retry) {
            \App\Valuations\ReportLinks::forget();
            (new ValuationDelivery)->deliver($generic->refresh());
        }
        $g = $wa($generic);
        $this->check(self::SIM, 'WAHA 500 genérico: sigue en «error» y se reintenta (3 intentos), sin «entrega-error» antes de 2 horas',
            $g['estado'] === ValuationDelivery::ERROR && $g['intentos'] === 3 && ($this->wahaFailures['34600000098@c.us'] ?? 0) === 3 && ValuationDelivery::pending($generic) && ! in_array('entrega-error', $tags($generic), true));
        $this->check(self::SIM, 'Enlaces (VAL-000019 dejó uno por reintento): los WhatsApp que no salen no crean enlace; el del correo sigue',
            $linksBefore >= 1 && $links($generic) === $linksBefore && $links($generic, 'whatsapp') === 0 && $links($noWa, 'whatsapp') === 0);

        // 4. Opened = the client opened «Ver mi valoración» (no tracking pixel).
        $link = (string) Mail::sent(ValuationReportMail::class, fn (ValuationReportMail $m): bool => $m->valuation->is($generic))->first()?->link;
        $was = ValuationDelivery::emailStatus($generic->refresh());
        $this->api('GET', $link, key: null, ip: '198.51.100.40');
        (new GhlValuationSync)->reportOpens($generic->refresh());   // the controller queues it after the response
        $this->check(self::SIM, 'Abierto: al abrir el enlace del correo pasa de «enviado» a «abierto»; la ficha dice «Informe abierto el dd/mm hh:mm (1 vez)» y GHL entrega_email_estado = abierto',
            $was === ValuationDelivery::SENT && ValuationDelivery::emailStatus($generic) === ValuationDelivery::OPENED && ValuationDelivery::summary($generic)['email'] === 'abierto'
            && preg_match('#^Informe abierto el \d\d/\d\d \d\d:\d\d \(1 vez\)$#', (string) ValuationDelivery::openedLine($generic)) === 1 && $field($generic, 'f-email-estado') === 'abierto');

        // 5. Bounces read from the sender's mailbox.
        $inbound = fn (string $raw) => \App\InboundMail\InboundMails::ingest($team->id, $raw);
        $bounced = $post('rebote.id@clarto-prueba.test', '600 00 00 97');
        $in = $inbound($this->dsn('rebote.id@clarto-prueba.test', 'failed', '5.1.1', '550 5.1.1 <rebote.id@clarto-prueba.test>: Recipient address rejected: User unknown in virtual mailbox table', 'clarto-val-'.$bounced->reference.'.ab12cd34ef56@clarto.es'));
        $e = $email($bounced);
        $this->check(self::SIM, 'Rebote (DSN) emparejado por Message-ID: correo «rebotado», motivo «la dirección no existe (5.1.1)», no se reintenta',
            $e['estado'] === ValuationDelivery::BOUNCED && $e['error'] === 'la dirección no existe (5.1.1)' && ! ValuationDelivery::pending($bounced));
        $this->check(self::SIM, 'Rebote: archivado como automático («rebote»), vinculado a la solicitud; no queda en la bandeja como correo de un cliente',
            $in->status === 'archivado' && $in->route === 'rebote' && $in->category === 'automatico' && $in->related_id === (string) $bounced->getKey() && $in->communication_id === null);
        $this->check(self::SIM, 'Rebote con el WhatsApp entregado: NO «entrega-error»; etiqueta «correo-rebotado», nota, aviso a la responsable y entrega_email_estado = rebotado',
            $wa($bounced)['estado'] === ValuationDelivery::SENT && in_array('correo-rebotado', $tags($bounced), true) && ! in_array('entrega-error', $tags($bounced), true)
            && str_contains($notes($bounced), 'el correo ha rebotado') && $notice($bounced, 'Correo rebotado '.$bounced->reference) === 1 && $field($bounced, 'f-email-estado') === 'rebotado');
        $inbound($this->dsn('sin.whatsapp@clarto-prueba.test', 'failed', '5.2.2', '552 5.2.2 Mailbox full', 'clarto-val-'.$noWa->reference.'.ff00ff00ff00@clarto.es'));
        $this->check(self::SIM, 'Rebote + sin WhatsApp (los dos canales fallan para siempre): «entrega-error» al momento; motivo «buzón lleno (5.2.2)»',
            in_array('entrega-error', $tags($noWa), true) && $email($noWa)['error'] === 'buzón lleno (5.2.2)');

        $byAddress = $post('rebote.direccion@clarto-prueba.test', '600 00 00 96');
        $reply = $inbound("From: Prueba Ficticia <rebote.direccion@clarto-prueba.test>\r\nTo: info@clarto.es\r\nSubject: Re: Tu valoración ya está lista\r\nMessage-ID: <respuesta-".Str::random(10)."@clarto-prueba.test>\r\nDate: ".now()->toRfc2822String()."\r\nContent-Type: text/plain; charset=utf-8\r\n\r\nGracias. ¿Podemos hablar mañana?\r\n");
        $delayed = $inbound($this->dsn('rebote.direccion@clarto-prueba.test', 'delayed', '4.4.1', '451 4.4.1 Connection timed out', null));
        $this->check(self::SIM, 'No son rebotes: la respuesta de un cliente y un aviso «retrasado» (Action: delayed) no cambian el correo',
            $email($byAddress)['estado'] === ValuationDelivery::SENT && $reply->route !== 'rebote' && $delayed->route !== 'rebote');
        $inbound($this->dsn('rebote.direccion@clarto-prueba.test', 'failed', '5.1.1', '550 5.1.1 User unknown', null));
        $this->check(self::SIM, 'Rebote sin Message-ID: emparejado por la dirección de destino y la fecha del envío', $email($byAddress)['estado'] === ValuationDelivery::BOUNCED);

        // 6. The API refuses an e-mail whose domain takes no mail; a DNS that does not answer never blocks.
        $bad = $this->api('POST', '/api/v1/valoraciones/solicitudes', $this->body($property, ['email' => 'lucia@dominio-sin-correo.test']));
        $down = $this->api('POST', '/api/v1/valoraciones/solicitudes', $this->body($property, ['email' => 'lucia@dns-caido.test', 'telefono' => '600 00 00 95']));
        $this->check(self::SIM, 'API: correo de un dominio sin MX (ni A) → 422 con mensaje claro; DNS caído → se acepta (201)',
            $bad->getStatusCode() === 422 && ($this->json($bad)['errors']['contacto.email'][0] ?? '') === __('clarto.valoraciones.email_sin_dominio') && $down->getStatusCode() === 201);
    }

    /** A delivery status notification as Hostinger's MTA sends it (multipart/report). */
    private function dsn(string $to, string $action, string $status, string $diagnostic, ?string $messageId): string
    {
        $b = 'dsn-'.Str::random(12);

        return "From: Mail Delivery System <MAILER-DAEMON@smtp.hostinger.com>\r\nTo: info@clarto.es\r\n"
            .'Subject: '.($action === 'delayed' ? 'Delayed Mail (still being retried)' : 'Undelivered Mail Returned to Sender')."\r\n"
            .'Message-ID: <'.Str::random(16)."@smtp.hostinger.com>\r\nDate: ".now()->toRfc2822String()."\r\nAuto-Submitted: auto-replied\r\nMIME-Version: 1.0\r\n"
            ."Content-Type: multipart/report; report-type=delivery-status; boundary=\"{$b}\"\r\n\r\n"
            ."--{$b}\r\nContent-Type: text/plain; charset=utf-8\r\n\r\nThis is the mail system at host smtp.hostinger.com.\r\n\r\n<{$to}>: {$diagnostic}\r\n"
            ."--{$b}\r\nContent-Type: message/delivery-status\r\n\r\nReporting-MTA: dns; smtp.hostinger.com\r\n\r\nFinal-Recipient: rfc822; {$to}\r\nOriginal-Recipient: rfc822;{$to}\r\n"
            ."Action: {$action}\r\nStatus: {$status}\r\nDiagnostic-Code: smtp; {$diagnostic}\r\n"
            ."--{$b}\r\nContent-Type: text/rfc822-headers\r\n\r\nFrom: CLARTO <info@clarto.es>\r\nTo: {$to}\r\nSubject: Tu valoración ya está lista\r\n"
            .($messageId !== null ? "Message-ID: <{$messageId}>\r\n" : '')."\r\n--{$b}--\r\n";
    }

    /** «¿Quieres vender tu casa en menos de 30 días?» from the website: GHL, WhatsApp to the person, notice to the team. */
    /** Notice to the person in charge, internal client file (PDF), «Valorar a mano», «Lo enviado» and the menu. */
    private function teamNoticeAndManual(ValuationRequest $failed, ValuationRequest $estimated, User $responsible): void
    {
        $notices = Mail::sent(\App\Valuations\ValuationTeamNoticeMail::class, fn ($m): bool => $m->valuation->is($failed));
        $notice = $notices->first()?->build();
        $this->check(self::SIM, 'aviso a la responsable (sin valorar): 1 correo a la persona de los ajustes, asunto «Valoración sin estimar…», motivo, lo enviado al cliente y la ficha interna en PDF',
            $notices->count() === 1 && $notice->hasTo((string) $responsible->email) && str_starts_with($notice->title, 'Valoración sin estimar '.$failed->reference)
            && str_contains($notice->text, 'Castielfabib') && str_contains($notice->text, 'Lo que se le ha enviado al cliente') && array_key_exists('ficha-'.$failed->reference.'.pdf', $notice->pdfs)
            && $failed->team_notified_at !== null);
        $this->check(self::SIM, 'aviso a la responsable: también en el panel (campana), con enlace a la ficha',
            $responsible->notifications()->where('data->title', 'like', 'Valoración sin estimar '.$failed->reference.'%')->exists());
        $this->check(self::SIM, 'aviso a la responsable: una sola vez por solicitud (los reintentos no lo repiten); a mano se puede repetir',
            \App\Valuations\ValuationTeamNotice::notify($failed->refresh()) === false && \App\Valuations\ValuationTeamNotice::notify($failed, force: true) === true
            && Mail::sent(\App\Valuations\ValuationTeamNoticeMail::class, fn ($m): bool => $m->valuation->is($failed))->count() === 2);
        $estimatedNotice = Mail::sent(\App\Valuations\ValuationTeamNoticeMail::class, fn ($m): bool => $m->valuation->is($estimated))->first()?->build();
        $this->check(self::SIM, 'aviso con estimación: asunto «Nueva valoración…» con el precio; adjunta ficha e informe',
            $estimatedNotice !== null && str_starts_with($estimatedNotice->title, 'Nueva valoración '.$estimated->reference) && count($estimatedNotice->pdfs) === 2);

        $pdf = \App\Valuations\ValuationDossier::pdf($failed);
        $text = $this->pdfText($pdf);
        $this->check(self::SIM, 'ficha interna (PDF): referencia, cliente (nombre, teléfono, correo), inmueble, motivo y aviso de documento interno',
            str_starts_with($pdf, '%PDF') && str_contains($text, $failed->reference) && str_contains($text, (string) $failed->contact['nombre']) && str_contains($text, (string) $failed->contact['email'])
            && str_contains($text, 'Castielfabib') && str_contains($text, 'Motivo') && str_contains($text, 'no reenviar'));
        $this->examples['ficha-interna-sin-valorar'] = $pdf;
        $sections = \App\Valuations\ValuationDossier::sections($failed);
        $this->check(self::SIM, 'ficha: secciones Cliente, Inmueble y Resultado con valores legibles (Casa, no «casa»)',
            isset($sections['Cliente'], $sections['Inmueble'], $sections['Resultado del cálculo']) && collect($sections['Inmueble'])->contains(fn (array $r): bool => $r === ['Tipo', 'Casa']));

        $sent = \App\Filament\Resources\ValuationRequestResource::sentMessages($estimated);
        $this->check(self::SIM, '«Lo enviado al cliente»: el correo con su asunto y texto exactos (enlace acortado)',
            collect($sent)->contains(fn (array $m): bool => $m['canal'] === 'Correo' && str_starts_with($m['asunto'], 'Tu valoración de ') && $m['texto'] !== '' && ! str_contains($m['texto'], 'signature=')));

        $engine = app(ValuationEngine::class);
        $bad = false;
        try {
            $engine->manual($failed, ['precio' => 200000, 'minimo' => 210000, 'maximo' => 230000, 'suficiencia' => 'media', 'resumen' => 'x'], (int) $responsible->getKey());
        } catch (\InvalidArgumentException) {
            $bad = true;
        }
        $this->check(self::SIM, 'valorar a mano: un precio fuera del intervalo se rechaza', $bad);
        // Nutrición sin valoración (§5.3.7): a revision plan of this request stops when the team values it by hand; a normal one does not.
        $nurture = fn (string $rama) => \App\Acquisition\NurturePlan::query()->create(['team_id' => $failed->team_id, 'contact_id' => 'ghl-prueba-mano-'.$rama,
            'valuation_request_id' => $failed->getKey(), 'phone' => '+34600999555', 'rama' => $rama, 'estado' => 'activo', 'started_at' => now(), 'eventos' => []]);
        $revisionPlan = $nurture('revision_activa');
        $wr1 = $revisionPlan->slots()->create(['codigo' => 'wr1', 'evento' => 'inicio', 'send_after' => now()->addDays(2), 'window_end' => now()->addDays(2)->addHour(), 'estado' => 'programado']);
        $normalPlan = $nurture('activa');
        $runs = $failed->runs()->count();
        $run = $engine->manual($failed, ['precio' => 151400, 'minimo' => 140000, 'maximo' => 162000, 'suficiencia' => 'media',
            'resumen' => 'Valoración preparada por el equipo con operaciones comparables de la comarca.'], (int) $responsible->getKey());
        $engine->improveSummary($run);
        $run->refresh();
        $this->check(self::SIM, 'valorar a mano: cálculo nuevo (historial conservado) «estimada», proveedor manual, precio redondeado (151.000 €), texto del equipo y PDF del informe; la solicitud pasa a estimada',
            $failed->runs()->count() === $runs + 1 && $run->status === 'estimada' && $run->provider === 'manual' && $run->trigger === 'manual' && $run->summary_source === 'equipo'
            && $run->result['precio_central'] === 151000 && $run->pdf_path !== null && Storage::disk(ValuationEngine::DISK)->exists($run->pdf_path)
            && $failed->refresh()->status === 'estimada' && $failed->current_run_id === $run->getKey());
        $this->check(self::SIM, 'valorar a mano: el plan de nutrición sin valoración de esa solicitud se cancela («Valorada a mano por el equipo», su WR1 también); un plan de nutrición normal sigue',
            $revisionPlan->refresh()->estado === 'cancelado' && $revisionPlan->motivo === 'Valorada a mano por el equipo' && $wr1->refresh()->estado === 'cancelado'
            && $normalPlan->refresh()->estado === 'activo');
        $report = (string) Storage::disk(ValuationEngine::DISK)->get((string) $run->pdf_path);
        $this->examples['informe-valoracion-manual'] = $report;
        $this->check(self::SIM, 'valorar a mano: el informe lleva el precio, el texto y el método del equipo', str_contains($this->pdfText($report), '151.000')
            && str_contains($this->pdfText($report), 'Valoración preparada por el equipo'));
        $this->check(self::SIM, 'valorar a mano: no se envía nada al cliente hasta pedirlo («Enviar este cálculo al cliente» queda disponible)',
            ValuationDelivery::state($failed)['run'] !== $run->number);

        $this->check(self::SIM, 'menú: «Valoraciones» vacía del paquete (…/valuations) oculta; «Valoraciones automáticas» (…/valoraciones) visible',
            \App\Filament\ClartoNavigation::hiddenFromMenu('https://panel.test/admin/1/valuations') && ! \App\Filament\ClartoNavigation::hiddenFromMenu('https://panel.test/admin/1/valoraciones'));
    }
    private function sellers(): void
    {
        $owner = User::query()->find(Team::query()->oldest()->value('user_id'));
        config(['tarmio.responsable_captacion' => $owner?->email]);
        $body = ['request_id' => (string) Str::uuid(), 'nombre' => 'Marta Vendedora Ficticia', 'email' => 'marta.vendedora@example.com', 'telefono' => '600 111 222',
            'ubicacion' => 'Puerto de Sagunto', 'consentimiento' => ['version' => 'vendedores-2026-12-02', 'fecha' => now()->toIso8601String()]];
        $this->check(self::SIM, 'vender en 30 días: sin ubicación del inmueble, 422', $this->api('POST', '/api/v1/valoraciones/vendedores', array_diff_key($body, ['ubicacion' => 1]))->getStatusCode() === 422);
        $sends = count($this->wahaSends);
        $creates = $this->opportunityCreates;
        $first = $this->api('POST', '/api/v1/valoraciones/vendedores', $body);
        $lead = \App\Valuations\SellerLead::query()->where('request_id', $body['request_id'])->first();
        $opportunity = collect($this->opportunities)->firstWhere('id', $lead?->ghl_opportunity_id);
        $this->check(self::SIM, 'vender en 30 días: 201 con referencia VEN-, y en GHL contacto con oportunidad en la primera etapa de captación de propietarios',
            $first->getStatusCode() === 201 && str_starts_with((string) $lead?->reference, 'VEN-') && $lead->phone === '+34600111222' && $lead->ghl_status === 'sincronizada'
            && ($opportunity['pipelineStageId'] ?? null) === 'STAGE-NUEVO' && str_contains((string) ($opportunity['name'] ?? ''), 'Vender en 30 días · Marta Vendedora Ficticia · Puerto de Sagunto'),
            json_encode([$first->getStatusCode(), $lead?->ghl_status, $lead?->ghl_error, $opportunity]));
        $contact = (string) $lead?->ghl_contact_id;
        $calls = array_map(fn (array $c): string => $c[0].' '.$c[1].' '.json_encode($c[2]['tags'] ?? $c[2]['city'] ?? null, JSON_UNESCAPED_UNICODE),
            array_values(array_filter($this->ghlContactCalls, fn (array $c): bool => $c[1] === '/contacts/upsert' || str_contains($c[1], $contact.'/tags'))));
        $this->check(self::SIM, '…en GHL: ubicación como ciudad y, al final, «vendedor» quitada y vuelta a poner (dispara el flujo WF-14 también si ya vendió antes)',
            array_slice($calls, -3) === ['POST /contacts/upsert "Puerto de Sagunto"', "DELETE /contacts/{$contact}/tags [\"vendedor\"]", "POST /contacts/{$contact}/tags [\"vendedor\",\"origen-web-vender-30-dias\"]"],
            json_encode(array_slice($calls, -3), JSON_UNESCAPED_UNICODE));
        $panelSent = \App\Models\Communication::query()->where('idempotency_key', 'like', "vendedor:{$lead?->getKey()}:%")->count();
        $this->check(self::SIM, '…y el WhatsApp de acuse y el aviso al equipo los envía GHL (WF-14): el panel no manda nada',
            $panelSent === 0 && count($this->wahaSends) === $sends, json_encode([$panelSent, array_slice($this->wahaSends, $sends)], JSON_UNESCAPED_UNICODE));
        $again = $this->api('POST', '/api/v1/valoraciones/vendedores', $body);
        $this->check(self::SIM, '…reenviar el mismo formulario no duplica nada (ni oportunidad ni etiqueta de nuevo)', $again->getStatusCode() === 200
            && $this->opportunityCreates === $creates + 1 && count(array_filter($this->ghlContactCalls, fn (array $c): bool => $c[0] === 'DELETE' && str_contains($c[1], $contact))) === 1);

        // GHL down: the panel sends both itself.
        $this->ghlDown = true;
        $sends = count($this->wahaSends);
        $down = ['request_id' => (string) Str::uuid(), 'nombre' => 'Pedro Vendedor Ficticio', 'email' => 'pedro.vendedor@example.com', 'telefono' => '600 333 444'] + $body;
        $this->api('POST', '/api/v1/valoraciones/vendedores', $down);
        $this->ghlDown = false;
        $lead = \App\Valuations\SellerLead::query()->where('request_id', $down['request_id'])->first();
        $toHim = array_values(array_filter(array_slice($this->wahaSends, $sends), fn (array $b): bool => ($b['chatId'] ?? '') === '34600333444@c.us'));
        $this->check(self::SIM, 'GHL caído: el panel le envía él mismo el WhatsApp «hemos recibido tu mensaje, en breve una persona del equipo te contactará»',
            $lead?->ghl_status === 'error' && count($toHim) === 1 && str_contains((string) $toHim[0]['text'], 'Hola, Pedro. Hemos recibido tu mensaje') && str_contains((string) $toHim[0]['text'], 'te contactará'),
            json_encode([$lead?->ghl_status, $toHim], JSON_UNESCAPED_UNICODE));
        $notice = \App\Models\Communication::query()->where('idempotency_key', "vendedor:{$lead?->getKey()}:equipo:email")->first();
        $this->check(self::SIM, '…y el responsable de captación recibe el aviso con todos los datos (y que GHL no lo ha recogido)',
            $notice?->status === 'enviado' && $notice->email === $owner?->email && str_contains((string) $notice->body, '+34600333444') && str_contains((string) $notice->body, 'Puerto de Sagunto'),
            json_encode([$notice?->status, $notice?->body], JSON_UNESCAPED_UNICODE));
    }

    /** Methodology v2: the whole of Spain (MIVAU municipal series, provincial context only, foral cadastres). */
    private function spain(): void
    {
        // Data and helpers.
        $data = InHouseEstimator::data();
        $withSeries = collect($data['ambitos'])->filter(fn (array $a): bool => collect($a['series'] ?? [])->contains('fuente', 'mivau_tasado'));
        $this->check(self::PRICES, 'instantánea nacional: '.$withSeries->count().' municipios con valor tasado MIVAU ('.($data['datos']['mivau_periodo'] ?? '?').'), las 52 provincias con su media (contexto) y el IPV de las 19 comunidades',
            $withSeries->count() >= 300 && count($data['provincias']) === 52 && collect($data['provincias'])->every(fn (array $p): bool => isset($p['mivau']['eur_m2'])) && count($data['ipv']) === 19
            && collect($withSeries)->keys()->every(fn ($c): bool => isset(Provinces::ALL[substr(str_pad((string) $c, 5, '0', STR_PAD_LEFT), 0, 2)])));
        $this->check(self::SIM, 'provincias en cualquier grafía → código INE y nombre de Catastro (Illes Balears, Santa Cruz de Tenerife, A Coruña, Alicante, CP 48001; Bizkaia y Navarra forales)',
            Provinces::catastroName(Provinces::code('Illes Balears')) === 'ILLES BALEARS' && Provinces::catastroName(Provinces::code('Santa Cruz de Tenerife')) === 'S.C. TENERIFE'
            && Provinces::code('A Coruña') === '15' && Provinces::catastroName(Provinces::code('Alicante')) === 'ALACANT' && Provinces::code('48001') === '48'
            && Provinces::foral(Provinces::code('Bizkaia')) && Provinces::foral(Provinces::code('Navarra')) && ! Provinces::foral(Provinces::code('Ceuta')));
        // The web's list (src/lib/valoraciones.ts, NOMBRES_PROVINCIAS) → the OVC's province names (ObtenerProvincias,
        // 2026-11-21) and the price data; null = foral, no Catastro.
        $web = ['A Coruña' => 'A CORUÑA', 'Álava' => null, 'Albacete' => 'ALBACETE', 'Alicante' => 'ALACANT', 'Almería' => 'ALMERIA', 'Asturias' => 'ASTURIAS',
            'Ávila' => 'AVILA', 'Badajoz' => 'BADAJOZ', 'Barcelona' => 'BARCELONA', 'Bizkaia' => null, 'Burgos' => 'BURGOS', 'Cáceres' => 'CACERES', 'Cádiz' => 'CADIZ',
            'Cantabria' => 'CANTABRIA', 'Castellón' => 'CASTELLO', 'Ceuta' => 'CEUTA', 'Ciudad Real' => 'CIUDAD REAL', 'Córdoba' => 'CORDOBA', 'Cuenca' => 'CUENCA',
            'Gipuzkoa' => null, 'Girona' => 'GIRONA', 'Granada' => 'GRANADA', 'Guadalajara' => 'GUADALAJARA', 'Huelva' => 'HUELVA', 'Huesca' => 'HUESCA',
            'Illes Balears' => 'ILLES BALEARS', 'Jaén' => 'JAEN', 'La Rioja' => 'LA RIOJA', 'Las Palmas' => 'LAS PALMAS', 'León' => 'LEON', 'Lleida' => 'LLEIDA',
            'Lugo' => 'LUGO', 'Madrid' => 'MADRID', 'Málaga' => 'MALAGA', 'Melilla' => 'MELILLA', 'Murcia' => 'MURCIA', 'Navarra' => null, 'Ourense' => 'OURENSE',
            'Palencia' => 'PALENCIA', 'Pontevedra' => 'PONTEVEDRA', 'Salamanca' => 'SALAMANCA', 'Santa Cruz de Tenerife' => 'S.C. TENERIFE', 'Segovia' => 'SEGOVIA',
            'Sevilla' => 'SEVILLA', 'Soria' => 'SORIA', 'Tarragona' => 'TARRAGONA', 'Teruel' => 'TERUEL', 'Toledo' => 'TOLEDO', 'Valencia' => 'VALENCIA',
            'València' => 'VALENCIA', 'Valladolid' => 'VALLADOLID', 'Zamora' => 'ZAMORA', 'Zaragoza' => 'ZARAGOZA'];
        $codes = array_map(fn (string $name): ?string => Provinces::code($name), array_keys($web));
        $wrong = array_keys(array_filter(array_combine(array_keys($web), $codes), fn (?string $code, string $name): bool => $code === null
            || Provinces::catastroName($code) !== $web[$name] || Provinces::foral($code) !== ($web[$name] === null) || ! isset($data['provincias'][$code]['mivau']), ARRAY_FILTER_USE_BOTH));
        $this->check(self::SIM, 'las 52 provincias de la web (+ «València») → nombre de Catastro, foral y datos de precios'.($wrong === [] ? '' : ': fallan '.implode(', ', $wrong)),
            $wrong === [] && count(array_unique($codes)) === 52);
        $xls = Xls::read((string) file_get_contents(resource_path('valoraciones/pruebas/fuentes/xls-prueba.xls')));
        $this->check(self::SIM, 'lector .xls (BIFF8, como las tablas del MIVAU): hojas, textos con acentos, números y «n.r»',
            array_keys($xls) === ['T1A2026', 'T2A2026'] && $xls['T2A2026'][301][2] === 'Alcalá de Henares' && $xls['T2A2026'][301][4] == 2897.9
            && $xls['T2A2026'][1][3] === 'n.r' && $xls['T2A2026'][2][2] === 'Municipio número 1 (ñ, ç, à)' && $xls['T2A2026'][300][5] == 2093);

        // Madrid city: address search (province mapping) and municipal MIVAU series.
        $search = $this->json($this->api('GET', '/api/v1/valoraciones/catastro?'.http_build_query(['direccion' => 'Calle de Ibiza 16, 2º B', 'municipio' => 'Madrid', 'provincia' => 'Madrid'])));
        $flat = $search['candidatos'][0] ?? [];
        $this->check(self::REAL, 'Madrid · «Calle de Ibiza 16, 2º B»: Catastro ok con una vivienda (42 + 2 comunes = 44 m², 1927, CP 28009)',
            ($search['estado'] ?? '') === 'ok' && count($search['candidatos']) === 1 && $flat['rc'] === '2645605VK4724F0025QY' && $flat['superficie_construida_m2'] == 44 && $flat['ano_construccion'] === 1927 && $flat['codigo_postal'] === '28009');
        $madrid = $this->request(['rc' => '2645605VK4724F0025QY', 'direccion_confirmada' => $flat['direccion'] ?? 'CL IBIZA 16', 'municipio' => 'Madrid', 'provincia' => 'Madrid', 'codigo_postal' => '28009', 'tipo' => 'piso',
            'planta' => '2', 'ascensor' => true, 'exterior' => true, 'conservacion' => 'buen_estado']);
        $answer = $this->outcome($madrid);
        $calc = $answer['resultado']['calculo'] ?? [];
        $this->check(self::REAL, 'Madrid · base municipal MIVAU (más de 5 años 5.395 €/m², 10.839 tasaciones) × 44 m² × 0,95 (antes de 1960) × 1,05 (< 50 m²) = 237.000 €, versión 2.0.0, contexto de Registradores de la provincia',
            $answer['estado'] === 'estimada' && $calc['base_nivel'] === 'municipio' && $calc['base_columna'] === 'mas_5_anos' && $calc['base_eur_m2_publicado'] == 5395 && $calc['base_muestras'] === 10839
            && $answer['resultado']['precio_central'] === 237000 && $answer['resultado']['version_calculo'] === '2.0.0' && $calc['provincia'] === 'Madrid' && $calc['indexacion_ipv'] === null
            && collect($answer['resultado']['limitaciones'])->contains(fn (string $l): bool => str_contains($l, 'provincia de Madrid') && str_contains($l, 'Registradores')));
        $this->pdfChecks('Madrid', $madrid['model'], 'madrid-ibiza-16');

        // Small municipality elsewhere (Sigüenza, Guadalajara, < 25.000 inhabitants): provincial data only → review.
        $search = $this->json($this->api('GET', '/api/v1/valoraciones/catastro?'.http_build_query(['direccion' => 'Calle Mayor 5', 'municipio' => 'Sigüenza', 'provincia' => 'Guadalajara'])));
        $this->check(self::REAL, 'Sigüenza · «Calle Mayor 5»: Catastro ok (vivienda unifamiliar, 132 m², CP 19250)',
            ($search['estado'] ?? '') === 'ok' && ($search['candidatos'][0]['rc'] ?? '') === '0365814WL3406N0001ZK' && $search['candidatos'][0]['superficie_construida_m2'] == 132);
        $siguenza = $this->request(['rc' => '0365814WL3406N0001ZK', 'direccion_confirmada' => 'CL MAYOR 5', 'municipio' => 'Sigüenza', 'provincia' => 'Guadalajara', 'codigo_postal' => '19250', 'tipo' => 'casa', 'conservacion' => 'buen_estado']);
        $answer = $this->outcome($siguenza);
        $http = $this->json($siguenza['response']);
        $context = (array) ($siguenza['model']->currentRun?->result['contexto'] ?? []);
        $this->check(self::REAL, 'Sigüenza · solo hay media provincial (MIVAU Guadalajara 1.755,3 €/m², contexto): «revision» sin precio, motivo_codigo «sin_datos_zona», mensaje claro con «Sigüenza» (INE, no «SIGUENZA» de Catastro) y la media guardada para el equipo',
            $answer['estado'] === 'revision' && $answer['resultado'] === null && $http['estado'] === 'revision' && $http['motivo_codigo'] === 'sin_datos_zona'
            && str_contains((string) $http['motivo'], 'Sigüenza') && str_contains((string) $http['motivo'], 'Guadalajara') && ($context['mivau']['eur_m2'] ?? null) == 1755.3);

        // Canary Islands (Las Palmas de Gran Canaria): province «Las Palmas» → OVC, municipal series.
        $search = $this->json($this->api('GET', '/api/v1/valoraciones/catastro?'.http_build_query(['direccion' => 'Calle León y Castillo 219, 1º 05', 'municipio' => 'Las Palmas de Gran Canaria', 'provincia' => 'Las Palmas'])));
        $this->check(self::REAL, 'Las Palmas de Gran Canaria · «Calle León y Castillo 219, 1º 05»: Catastro ok (132 m², 1955, CP 35005)',
            ($search['estado'] ?? '') === 'ok' && count($search['candidatos']) === 1 && $search['candidatos'][0]['rc'] === '8205606DS5180N0005ST' && $search['candidatos'][0]['superficie_construida_m2'] == 132);
        $canarias = $this->outcome($this->request(['rc' => '8205606DS5180N0005ST', 'direccion_confirmada' => 'CL LEON Y CASTILLO 219, Pl 01, Pt 05', 'municipio' => 'Las Palmas de Gran Canaria', 'provincia' => 'Las Palmas',
            'tipo' => 'piso', 'planta' => '1', 'ascensor' => true, 'exterior' => true, 'conservacion' => 'buen_estado']));
        $this->check(self::REAL, 'Las Palmas de Gran Canaria · MIVAU municipal (más de 5 años 2.320,5 €/m², 914) × 132 m² × 0,95 (1955) × 0,95 (> 120 m²) = 276.000 €',
            $canarias['estado'] === 'estimada' && $canarias['resultado']['calculo']['base_eur_m2_publicado'] == 2320.5 && $canarias['resultado']['precio_central'] === 276000
            && $canarias['resultado']['calculo']['provincia'] === 'Las Palmas');

        // Foral cadastres: Bilbao (Bizkaia) and Pamplona (Navarra) — not in the OVC → review even with a MIVAU series.
        $foral = $this->json($this->api('GET', '/api/v1/valoraciones/catastro?'.http_build_query(['direccion' => 'Gran Vía 10', 'municipio' => 'Bilbao', 'provincia' => 'Bizkaia'])));
        $this->check(self::SIM, 'Bilbao · búsqueda en Catastro: «no_encontrada» con motivo «catastro_foral», sin llamar a la Sede', ($foral['estado'] ?? '') === 'no_encontrada' && ($foral['motivo'] ?? '') === 'catastro_foral');
        foreach ([['Bilbao', 'Bizkaia', '48001'], ['Pamplona/Iruña', 'Navarra', '31001'], ['Vitoria-Gasteiz', 'Álava', null], ['Donostia/San Sebastián', 'Gipuzkoa', null]] as [$town, $province, $cp]) {
            $posted = $this->request(['rc' => null, 'confirmado_por_usuario' => false, 'direccion_confirmada' => 'Calle Prueba 1, 2º', 'municipio' => $town, 'provincia' => $province, 'codigo_postal' => $cp,
                'tipo' => 'piso', 'superficie_construida_m2' => 85, 'planta' => '2', 'ascensor' => true, 'conservacion' => 'buen_estado']);
            $http = $this->json($posted['response']);
            $this->check(self::PRICES, "{$town} ({$province}) · datos aportados a mano: «revision» con motivo_codigo «catastro_foral» aunque haya serie MIVAU del municipio; solicitud y oportunidad guardadas",
                $http['estado'] === 'revision' && $http['motivo_codigo'] === 'catastro_foral' && str_contains((string) $http['motivo'], $province) && $this->outcome($posted)['resultado'] === null
                && $posted['model']->refresh()->ghl_status === 'sincronizada');
        }
        $this->check(self::SIM, 'aviso al cliente: Sigüenza («sin_datos_zona») recibe «no hay datos oficiales para su zona»; un foral (hay datos, falta Catastro) recibe el aviso general de revisión',
            ValuationDelivery::noOfficialData($siguenza['model']->refresh()->currentRun) && ! ValuationDelivery::noOfficialData($posted['model']->refresh()->currentRun));

        // Ceuta (State Catastro, own MIVAU series) with manual data; a municipality written as people say it.
        $ceuta = $this->outcome($this->request(['rc' => null, 'confirmado_por_usuario' => false, 'direccion_confirmada' => 'Calle Real 1', 'municipio' => 'Ceuta', 'provincia' => 'Ceuta', 'tipo' => 'piso', 'superficie_construida_m2' => 90]));
        $this->check(self::PRICES, 'Ceuta · sin Catastro, con superficie aportada: estimada con la serie municipal (2.209,5 €/m², 163 tasaciones) y suficiencia baja',
            $ceuta['estado'] === 'estimada' && $ceuta['resultado']['calculo']['base_eur_m2_publicado'] == 2209.5 && $ceuta['resultado']['suficiencia'] === 'baja');
        $puerto = $this->outcome($this->request(['rc' => null, 'confirmado_por_usuario' => false, 'direccion_confirmada' => 'Calle Larga 3', 'municipio' => 'El Puerto de Santa María', 'provincia' => 'Cádiz', 'tipo' => 'piso', 'superficie_construida_m2' => 90]));
        $this->check(self::PRICES, '«El Puerto de Santa María» (INE: «Puerto de Santa María, El»): se encuentra su serie municipal', $puerto['estado'] === 'estimada' && $puerto['resultado']['calculo']['base_eur_m2_publicado'] == 2555);
    }

    /** Towns inside a municipality (VAL-000017, VAL-000018) and the Notariado as the panel's knowledge source. */
    private function notarial(): void
    {
        // Puerto de Sagunto is a town of Sagunto (> 60.000 inhabitants, MIVAU series); Crevillente is Crevillent's Spanish name.
        $sagunt = InHouseEstimator::area(null, 'Sagunto');
        $variants = ['puerto sagunto', 'Puerto de Sagunto', 'PUERTO DE SAGUNTO', 'el puerto de sagunto', 'El Puerto de Sagunto', 'Port de Sagunt', 'Puerto Sagunto', 'Sagunto/Sagunt', 'Grau de Sagunt'];
        $wrong = array_filter($variants, fn (string $v): bool => InHouseEstimator::area(null, $v, '46') !== $sagunt || InHouseEstimator::area(null, $v) !== $sagunt);
        $this->check(self::PRICES, 'municipio para los precios: Puerto de Sagunto en cualquier grafía ('.count($variants).') → Sagunto/Sagunt; «Crevillente» → Crevillent; el código INE de Catastro manda sobre el nombre'.($wrong === [] ? '' : ': fallan '.implode(', ', $wrong)),
            ($sagunt['nombre'] ?? '') === 'Sagunto/Sagunt' && $wrong === [] && (InHouseEstimator::area(null, 'Crevillente', '03')['nombre'] ?? '') === 'Crevillent'
            && InHouseEstimator::municipalityCode('46220', 'Otro municipio') === '46220' && InHouseEstimator::area(null, 'Municipio inexistente') === null);
        // The two real cases, with the data the visitors gave (no Catastro reference in either).
        $val17 = $this->outcome($this->request(['rc' => null, 'confirmado_por_usuario' => false, 'direccion_confirmada' => 'avenida 9 octubre 67', 'municipio' => 'puerto sagunto', 'provincia' => 'Valencia',
            'tipo' => 'piso', 'superficie_construida_m2' => 100, 'incluye_elementos_comunes' => false, 'planta' => '2', 'ascensor' => true, 'exterior' => true, 'terraza_m2' => 10,
            'garaje' => 'incluido', 'trastero' => true, 'conservacion' => 'reformado']));
        $r = (array) $val17['resultado'];
        $this->check(self::PRICES, 'VAL-000017 · «avenida 9 octubre 67», municipio «puerto sagunto» (sin Catastro): estimada con la serie MIVAU de Sagunto, no «sin_datos_zona»'
            .(isset($r['precio_central']) ? ' → '.number_format((float) $r['precio_central'], 0, ',', '.').' € ('.number_format((float) $r['intervalo']['min'], 0, ',', '.').'–'.number_format((float) $r['intervalo']['max'], 0, ',', '.').' €, suficiencia '.$r['suficiencia'].')' : ''),
            $val17['estado'] === 'estimada' && ($r['calculo']['base_ambito'] ?? '') === 'Sagunt/Sagunto' && $r['calculo']['base_tipo'] === 'tasacion');
        $posted = $this->request(['rc' => null, 'confirmado_por_usuario' => false, 'direccion_confirmada' => 'Calle Prueba 1', 'municipio' => 'Crevillente', 'provincia' => 'Alicante',
            'codigo_postal' => '03330', 'tipo' => 'casa', 'superficie_construida_m2' => 120, 'incluye_elementos_comunes' => false, 'exterior' => true, 'garaje' => 'no', 'trastero' => false,
            'conservacion' => 'buen_estado', 'ano_construccion' => 1940]);
        $run = (array) $posted['model']->refresh()->currentRun?->result;
        $this->check(self::PRICES, 'VAL-000018 · casa en «Crevillente» (sin Catastro): serie MIVAU de Crevillent (88 tasaciones); con pocos datos (25 puntos) se emite igual (decisión del propietario 10/12/2026): «estimada», fiabilidad baja, intervalo ±25 % y el aviso de «primera orientación» el primero'
            .(isset($run['precio_central']) ? ' → '.number_format((float) $run['precio_central'], 0, ',', '.').' €' : ''),
            $this->outcome($posted)['estado'] === 'estimada' && ($run['suficiencia'] ?? '') === 'baja' && ($run['fiabilidad_limitada'] ?? false) === true
            && ($run['limitaciones'][0] ?? '') === \App\Valuations\InHouseEstimator::LIMITED_NOTICE && $run['intervalo']['max'] > $run['precio_central'] * 1.2);
        $limitedMail = Mail::sent(ValuationReportMail::class, fn (ValuationReportMail $m): bool => $m->valuation->is($posted['model']))->first();
        $pdf = (string) Storage::disk(ValuationEngine::DISK)->get((string) $posted['model']->currentRun->pdf_path);
        $this->examples['crevillent-poco-fiable'] = $pdf;
        $this->check(self::SIM, 'poco fiable: el correo, el WhatsApp y la primera página del informe llevan el aviso; el aviso a la responsable pide llamar',
            $limitedMail !== null && str_contains($limitedMail->plainText(), ValuationReportMail::LIMITED) && str_contains($limitedMail->render(), 'primera orientación')
            && str_contains(ValuationDelivery::whatsAppText($posted['model'], $posted['model']->currentRun), ValuationReportMail::LIMITED)
            && str_contains($this->pdfText($pdf), 'primera orientación')
            && Mail::sent(\App\Valuations\ValuationTeamNoticeMail::class, fn ($m): bool => $m->valuation->is($posted['model']) && str_starts_with($m->title, 'Valoración poco fiable '))->count() === 1);

        // Import: never from penotariado.com; a source that does not answer changes nothing; invalid rows are skipped.
        $table = fn (): int => DB::table(\App\Valuations\NotarialPrices::TABLE)->count();
        $before = $table();
        $portal = Artisan::call('clarto:notariado-importar', ['--url' => 'https://penotariado.com/inmobiliario/buscador-precio-vivienda']);
        $down = Artisan::call('clarto:notariado-importar', ['--url' => 'https://notariado-caido.test/precios.csv']);
        $none = Artisan::call('clarto:notariado-importar');
        $this->check(self::SIM, 'clarto:notariado-importar · rechaza penotariado.com, la fuente caída (503 simulado) no cambia nada y sin fuente configurada no hace nada',
            $portal === self::FAILURE && $down === self::FAILURE && $none === self::SUCCESS && $table() === $before);
        $ok = Artisan::call('clarto:notariado-importar', ['--url' => 'https://notariado-prueba.test/precios.csv']);
        $output = Artisan::output();
        $sagRow = DB::table(\App\Valuations\NotarialPrices::TABLE)->where('codigo_postal', '46520')->where('periodo_fin', '2026-08-31')->first();
        $canet = DB::table(\App\Valuations\NotarialPrices::TABLE)->where('municipio_clave', 'CANET EN BERENGUER')->where('codigo_postal', '')->first();
        $this->check(self::SIM, 'clarto:notariado-importar (CSV simulado con «;», miles con punto y decimales con coma): 4 filas, 1 omitida, con provincia, periodo, fin de periodo, origen y fecha',
            $ok === self::SUCCESS && $table() === $before + 4 && str_contains($output, '1 omitidas') && $sagRow !== null && (float) $sagRow->eur_m2 === 1530.0 && (int) $sagRow->operaciones === 884
            && $sagRow->provincia === '46' && $canet !== null && (float) $canet->eur_m2 === 1790.5 && str_contains((string) $canet->origen, 'notariado-prueba.test') && filled($canet->importado_at));
        Artisan::call('clarto:notariado-importar', ['--url' => 'https://notariado-prueba.test/precios.csv']);
        $this->check(self::SIM, 'clarto:notariado-importar · repetir la importación no duplica filas', $table() === $before + 4);

        // A small municipality (no MIVAU series) with Notariado data: without the CGN's authorisation, a reference for the team.
        $small = ['rc' => null, 'confirmado_por_usuario' => false, 'direccion_confirmada' => 'Calle Prueba 2', 'municipio' => "Canet d'En Berenguer", 'provincia' => 'Valencia',
            'codigo_postal' => '46529', 'tipo' => 'piso', 'superficie_construida_m2' => 90];
        $posted = $this->request($small);
        $review = $this->outcome($posted);
        $http = $this->json($posted['response']);
        $reference = (array) ($posted['model']->refresh()->currentRun?->result['contexto']['notariado'] ?? []);
        $this->check(self::SIM, 'Canet d\'En Berenguer · con datos del Notariado sin autorización del CGN: «revision» («sin_datos_zona»), y el equipo tiene la referencia (CP 46529: 1.850 €/m² × 90 m² ≈ 167.000 €, y el municipio)',
            $review['estado'] === 'revision' && $review['resultado'] === null && $http['motivo_codigo'] === 'sin_datos_zona' && count($reference) === 2
            && $reference[0]['eur_m2'] == 1850 && $reference[0]['orientativo_eur'] === 167000 && str_contains((string) $reference[0]['texto'], 'autorización') && $reference[1]['eur_m2'] == 1790.5);

        config(['valoraciones.notariado.autorizado' => true]);
        $posted = $this->request($small);
        $answer = $this->outcome($posted);
        $calc = $answer['resultado']['calculo'] ?? [];
        $source = collect($answer['resultado']['fuentes'] ?? [])->first(fn (array $f): bool => str_contains((string) $f['nombre'], 'Notariado'));
        $pdf = $answer['estado'] === 'estimada' ? $this->pdfText((string) Storage::disk(ValuationEngine::DISK)->get((string) $posted['model']->refresh()->currentRun->pdf_path)) : '';
        $this->check(self::SIM, 'Canet d\'En Berenguer · con autorización: estimada con el Notariado del CP 46529 (compraventas 1.850 €/m² × 90 m² = 167.000 €), y «Fuentes» y observaciones dicen Notariado, ámbito, periodo y que es compraventa notarial',
            $answer['estado'] === 'estimada' && $answer['resultado']['precio_central'] === 167000 && $calc['base_tipo'] === 'compraventa' && $calc['base_nivel'] === 'codigo_postal'
            && str_contains((string) $calc['base_fuente'], 'Notariado') && $calc['base_periodo'] === '12 meses (sep 2025 - ago 2026)'
            && $source !== null && $source['tipo'] === 'compraventa' && str_contains((string) $source['ambito'], '46529') && str_contains((string) $source['fecha_datos'], 'ago 2026') && str_contains((string) $source['fecha_datos'], 'importado')
            && collect($answer['resultado']['limitaciones'])->contains(fn (string $l): bool => str_contains($l, 'compraventa de vivienda escriturada ante notario') && str_contains($l, '46529'))
            && ! collect($answer['resultado']['limitaciones'])->contains(fn (string $l): bool => str_contains($l, 'PRUEBA INTERNA'))
            && str_contains($pdf, 'Notariado'));
        $example = $this->outcome($this->request(['rc' => '9342915YJ3994S0002ZR', 'direccion_confirmada' => 'CL CASTELLON 2, Esc 1, Pl 01, Pt 02', 'municipio' => 'Sagunto', 'tipo' => 'piso',
            'planta' => '1', 'ascensor' => true, 'exterior' => true, 'conservacion' => 'buen_estado']));
        $this->check(self::REAL, 'Puerto de Sagunto con datos de Vivienda: el Notariado (CP 46520 1.530 €/m² o municipio 1.450, simulados) no cambia el cálculo (MIVAU, 170.000 €, ±10 %), solo una línea de contraste',
            $example['estado'] === 'estimada' && $example['resultado']['precio_central'] === 170000 && $example['resultado']['intervalo'] === ['min' => 153000, 'max' => 187000]
            && $example['resultado']['calculo']['base_tipo'] === 'tasacion' && in_array($example['resultado']['calculo']['contraste_notariado']['eur_m2'] ?? null, [1530, 1450])
            && collect($example['resultado']['limitaciones'])->contains(fn (string $l): bool => str_contains($l, 'Contraste, sin efecto en el cálculo') && str_contains($l, 'Sagunt')));
        $nothing = $this->request(['rc' => null, 'confirmado_por_usuario' => false, 'direccion_confirmada' => 'Calle Mayor 3', 'municipio' => 'Castielfabib', 'provincia' => 'Valencia', 'tipo' => 'casa', 'superficie_construida_m2' => 120]);
        $http = $this->json($nothing['response']);
        $this->check(self::PRICES, 'sin datos de ninguna fuente (Castielfabib, ni Vivienda ni Notariado), aun con autorización: sigue en «revision» «sin_datos_zona», sin referencia del Notariado',
            $this->outcome($nothing)['estado'] === 'revision' && $http['motivo_codigo'] === 'sin_datos_zona' && ! isset($nothing['model']->refresh()->currentRun?->result['contexto']['notariado']));
        config(['valoraciones.notariado.autorizado' => false]);
        DB::table(\App\Valuations\NotarialPrices::TABLE)->delete();
    }

    /** Official municipality (INE): autocomplete, the POST's check, polígono/parcela and the foral provinces. */
    private function municipalities(): void
    {
        $list = fn (string $province, string $q): array => $this->json($this->api('GET', '/api/v1/valoraciones/municipios?'.http_build_query(['provincia' => $province, 'q' => $q])));
        $url = '/api/v1/valoraciones/municipios?';
        $this->check(self::SIM, 'municipios · sin clave 401; «q» de una letra 422; provincia desconocida 422',
            $this->api('GET', $url.'provincia=Valencia&q=sa', key: '')->getStatusCode() === 401 && $this->api('GET', $url.'provincia=Valencia&q=s')->getStatusCode() === 422
            && $this->api('GET', $url.'provincia=Narnia&q=sa')->getStatusCode() === 422);
        $crev = $list('Alicante', 'crevillente');
        $this->check(self::REAL, 'municipios · «crevillente» (Alicante) → {nombre: Crevillent, ine: 03059, texto: Crevillent} el primero, sin núcleo, lista completa (INE)',
            ($crev['municipios'][0] ?? null) === ['nombre' => 'Crevillent', 'ine' => '03059', 'texto' => 'Crevillent'] && ! isset($crev['parcial']) && ! isset($crev['foral']));
        $port = $list('Valencia', 'puerto sagunto');
        $this->check(self::REAL, 'municipios · «puerto sagunto» (Valencia) → Sagunt/Sagunto 46220 (nombre del INE), texto «Sagunt/Sagunto (Puerto de Sagunto)», núcleo «Puerto de Sagunto»',
            ($port['municipios'][0] ?? null) === ['nombre' => 'Sagunt/Sagunto', 'ine' => '46220', 'texto' => 'Sagunt/Sagunto (Puerto de Sagunto)', 'nucleo' => 'Puerto de Sagunto']);
        $gandia = array_column($list('46', 'GANDÍA')['municipios'], 'nombre');
        $this->check(self::REAL, 'municipios · sin acentos ni mayúsculas, provincia por código: «GANDÍA» → Gandia el primero y luego El Real de Gandia y Palma de Gandía (INE, con tilde); castellano y valenciano (Alicante/Alacant, Elche/Elx, Jávea/Xàbia)',
            ($gandia[0] ?? '') === 'Gandia' && in_array('El Real de Gandia', $gandia, true) && in_array('Palma de Gandía', $gandia, true)
            && ($list('Alacant', 'alicante')['municipios'][0]['ine'] ?? '') === '03014' && ($list('03', 'elche')['municipios'][0]['nombre'] ?? '') === 'Elx/Elche'
            && ($list('Alicante', 'jávea')['municipios'][0]['nombre'] ?? '') === 'Xàbia/Jávea');
        $an = $list('Valencia', 'an')['municipios'];
        $starts = array_map(fn (array $m): bool => collect(explode('/', $m['nombre']))->contains(fn (string $p): bool => str_starts_with(InHouseEstimator::placeKey($p), 'AN')), $an);
        $sorted = $starts;
        rsort($sorted);
        $this->check(self::REAL, 'municipios · como máximo 15, primero los que empiezan por el texto y luego los que lo contienen', count($an) === 15 && $starts === $sorted && in_array(false, $starts, true));
        $names = array_column(\App\Valuations\Municipalities::entries([['nm' => "CANET D'EN BERENGUER", 'ine' => '46999'], ['nm' => "L'ALCUDIA", 'ine' => '46998'], ['nm' => 'EL REAL DE GANDIA', 'ine' => '46997'], ['nm' => 'SAGUNTO / SAGUNT', 'ine' => '46220']]), 'nombre');
        $this->check(self::SIM, 'municipios · nombres: el del INE cuando lo hay («SAGUNTO / SAGUNT» → «Sagunt/Sagunto»), si no Catastro en minúsculas legibles; «Puerto de Santa María, El» → «El Puerto de Santa María»',
            $names === ["Canet d'En Berenguer", "L'Alcudia", 'El Real de Gandia', 'Sagunt/Sagunto'] && \App\Valuations\Municipalities::officialName('Puerto de Santa María, El') === 'El Puerto de Santa María'
            && \App\Valuations\Municipalities::officialName('Vila Joiosa, la/Villajoyosa') === 'La Vila Joiosa/Villajoyosa');

        // INE names (municipios-ine.json): Catastro writes capitals without accents and cuts at 30 characters.
        $ine = \App\Valuations\Municipalities::ine();
        $areas = (array) InHouseEstimator::data()['ambitos'];
        $this->check(self::PRICES, 'municipios · lista del INE completa: '.count($ine).' municipios de las 52 provincias (forales incluidas), códigos de 5 cifras',
            count($ine) > 8100 && collect(array_keys($ine))->every(fn ($c): bool => (bool) preg_match('/^\d{5}$/', sprintf('%05d', (int) $c)))
            && collect(\App\Valuations\Provinces::ALL)->keys()->every(fn ($p): bool => collect(array_keys($ine))->contains(fn ($c): bool => str_starts_with(sprintf('%05d', (int) $c), (string) $p))));
        $beni = $list('Alicante', 'benitachell')['municipios'][0] ?? [];
        $this->check(self::REAL, 'municipios · «benitachell» → «El Poble Nou de Benitatxell/Benitachell» 03042 (INE), no «Benitachell/El Poble Nou de Be» (Catastro cortado); también por «poble nou de benitatxell»',
            ($beni['nombre'] ?? '') === 'El Poble Nou de Benitatxell/Benitachell' && ($beni['ine'] ?? '') === '03042' && ! isset($areas['03042'])
            && ($list('Alicante', 'poble nou de benitatxell')['municipios'][0]['ine'] ?? '') === '03042');
        $alfas = $list('Alicante', 'alfas del pi')['municipios'][0] ?? [];
        $callosa = $list('Alicante', 'callosa d en sarria')['municipios'][0] ?? [];
        $this->check(self::REAL, 'municipios · tildes y apóstrofos del INE fuera de precios.json: «alfas del pi» → «L\'Alfàs del Pi» 03011; «callosa d en sarria» → «Callosa d\'en Sarrià» 03048',
            ($alfas['nombre'] ?? '') === "L'Alfàs del Pi" && ($alfas['ine'] ?? '') === '03011' && ($callosa['nombre'] ?? '') === "Callosa d'en Sarrià" && ! isset($areas['03011']) && ! isset($areas['03048']));
        $old = (new ValuationRequest)->forceFill(['property' => ['direccion_confirmada' => 'CL MAJOR 1'], 'catastro' => ['municipio' => 'BENITACHELL/EL POBLE NOU DE BE', 'municipio_ine' => '03042']]);
        $this->check(self::SIM, 'solicitudes guardadas con el nombre de Catastro: ficha, informes, avisos y GHL muestran el del INE (municipality(), Municipalities::label()); sin código, Catastro en minúsculas legibles',
            $old->municipality() === 'El Poble Nou de Benitatxell/Benitachell' && str_ends_with($old->shortAddress(), ', El Poble Nou de Benitatxell/Benitachell')
            && \App\Valuations\Municipalities::label('SAGUNTO / SAGUNT') === 'Sagunto/Sagunt' && \App\Valuations\Municipalities::label('Crevillent', '03059') === 'Crevillent'
            && \App\Valuations\Municipalities::label('Pueblo Inventado') === 'Pueblo Inventado');

        // Foral provinces: not in the OVC, but in the INE's list: complete («foral» stays in the answer for the web).
        $bilbao = $list('Bizkaia', 'bilbao');
        $getxo = $list('Bizkaia', 'getxo');
        $none = $list('Navarra', 'zzz');
        $this->check(self::PRICES, 'municipios · foral con la lista completa del INE: «bilbao» → Bilbao 48020, «getxo» → Getxo 48044 (sin área de precios), con «foral»: true; sin coincidencias → [] con «foral»: true',
            ($bilbao['municipios'][0]['ine'] ?? '') === '48020' && ($bilbao['foral'] ?? false) === true && ! isset($bilbao['parcial'])
            && ($getxo['municipios'][0] ?? null) === ['nombre' => 'Getxo', 'ine' => '48044', 'texto' => 'Getxo'] && ($getxo['foral'] ?? false) === true
            && $none['municipios'] === [] && ($none['foral'] ?? false) === true);
        $foralTypo = $this->api('POST', '/api/v1/valoraciones/solicitudes', $this->body(['rc' => null, 'direccion_confirmada' => 'x', 'municipio' => 'Getxoo', 'provincia' => 'Bizkaia', 'tipo' => 'piso']));
        $this->check(self::SIM, 'POST foral con un municipio mal escrito («Getxoo», Bizkaia): 422 con la sugerencia Getxo (antes se aceptaba tal cual por ser lista parcial)',
            $foralTypo->getStatusCode() === 422 && in_array('Getxo', $this->json($foralTypo)['sugerencias'] ?? [], true));

        // POST with municipio_ine (chosen from the list).
        $posted = $this->request(['rc' => null, 'confirmado_por_usuario' => false, 'direccion_confirmada' => 'Calle Prueba 3', 'municipio' => 'Crevillente', 'municipio_ine' => '03059',
            'provincia' => 'Alicante', 'tipo' => 'piso', 'superficie_construida_m2' => 90]);
        $p = (array) $posted['model']->refresh()->property;
        $calc = (array) ($posted['model']->currentRun?->result['calculo'] ?? []);
        $this->check(self::PRICES, 'POST con municipio_ine 03059: 201, se guarda municipio «Crevillent», municipio_ine y lo escrito («Crevillente»); el cálculo usa la serie de Crevillent',
            $posted['response']->getStatusCode() === 201 && $p['municipio'] === 'Crevillent' && $p['municipio_ine'] === '03059' && ($p['municipio_escrito'] ?? '') === 'Crevillente'
            && ($calc['base_ambito'] ?? '') === 'Crevillent');
        $other = $this->api('POST', '/api/v1/valoraciones/solicitudes', $this->body(['rc' => null, 'direccion_confirmada' => 'x', 'municipio' => 'Sagunto', 'municipio_ine' => '46220', 'provincia' => 'Alicante', 'tipo' => 'piso']));
        $this->check(self::SIM, 'POST con municipio_ine de otra provincia (46220 con Alicante): 422 en inmueble.municipio_ine',
            $other->getStatusCode() === 422 && isset($this->json($other)['errors']['inmueble.municipio_ine']));
        $subject = app(ValuationEngine::class)->subject((new ValuationRequest)->forceFill(['property' => ['municipio' => 'Nombre que no existe', 'municipio_ine' => '46220', 'tipo' => 'piso']]));
        $this->check(self::PRICES, 'estimador: sin Catastro usa municipio_ine (segunda prioridad tras el INE de Catastro) aunque el nombre no se reconozca',
            $subject['ine'] === '46220' && $subject['provincia'] === '46' && (InHouseEstimator::area($subject['ine'], $subject['municipio'])['nombre'] ?? '') === 'Sagunto/Sagunt');

        // POST without it (old clients): resolved on the server.
        $port = $this->request(['rc' => null, 'confirmado_por_usuario' => false, 'direccion_confirmada' => 'avenida 9 octubre 67', 'municipio' => 'puerto sagunto', 'provincia' => 'Valencia',
            'tipo' => 'piso', 'superficie_construida_m2' => 100]);
        $model = $port['model']->refresh();
        $p = (array) $model->property;
        $this->check(self::REAL, 'POST sin municipio_ine, «puerto sagunto»: se resuelve en el servidor → Sagunt/Sagunto 46220, escrito «puerto sagunto»',
            $port['response']->getStatusCode() === 201 && $p['municipio'] === 'Sagunt/Sagunto' && $p['municipio_ine'] === '46220' && ($p['municipio_escrito'] ?? '') === 'puerto sagunto');
        $sections = \App\Valuations\ValuationDossier::sections($model);
        $notice = Mail::sent(\App\Valuations\ValuationTeamNoticeMail::class, fn ($m): bool => $m->valuation->is($model))->first()?->build();
        $this->check(self::SIM, 'ficha y aviso: «Municipio oficial (INE)», «Escrito por el cliente» y, sin Catastro, «'.\App\Valuations\ValuationDossier::SIN_CATASTRO.'» en la ficha (primera línea y PDF) y en el aviso a la responsable',
            ($sections['Inmueble'][0] ?? null) === ['Aviso', \App\Valuations\ValuationDossier::SIN_CATASTRO]
            && in_array(['Municipio oficial (INE)', 'Sagunt/Sagunto (46220)'], $sections['Inmueble'], true) && in_array(['Escrito por el cliente', 'puerto sagunto'], $sections['Inmueble'], true)
            && str_contains($this->pdfText(\App\Valuations\ValuationDossier::pdf($model)), 'SIN CONFIRMAR EN CATASTRO') && $notice !== null && str_contains($notice->text, \App\Valuations\ValuationDossier::SIN_CATASTRO));
        $typo = $this->api('POST', '/api/v1/valoraciones/solicitudes', $this->body(['rc' => null, 'direccion_confirmada' => 'x', 'municipio' => 'Crevilente', 'provincia' => 'Alicante', 'tipo' => 'piso']));
        $error = $this->json($typo);
        $this->check(self::REAL, 'POST con un municipio que no está en la lista («Crevilente»): 422 {message, errors: {inmueble.municipio: [...]}, sugerencias: [Crevillent]} en castellano; no se guarda',
            $typo->getStatusCode() === 422 && array_keys($error) === ['message', 'errors', 'sugerencias'] && array_keys($error['errors']) === ['inmueble.municipio']
            && str_contains((string) $error['message'], 'Elige tu municipio') && in_array('Crevillent', $error['sugerencias'], true) && count($error['sugerencias']) <= 5);

        // Catastro down: the INE's list alone is complete, so the autocomplete and the POST's check go on as usual.
        $this->catastroDown = true;
        \Illuminate\Support\Facades\Cache::flush();
        $down = $list('Valencia', 'sagunt');
        $crevDown = $list('Alicante', 'crevillente');
        $kept = $this->api('POST', '/api/v1/valoraciones/solicitudes', $this->body(['rc' => null, 'direccion_confirmada' => 'x', 'municipio' => 'Crevilente', 'provincia' => 'Alicante', 'tipo' => 'piso']));
        $this->catastroDown = false;
        $this->check(self::SIM, 'Catastro caído: municipios del INE sin «parcial» (Sagunt/Sagunto, «crevillente» → Crevillent); el POST con «Crevilente» sigue dando 422 con la sugerencia Crevillent',
            ! isset($down['parcial']) && ($down['municipios'][0]['nombre'] ?? '') === 'Sagunt/Sagunto' && ($crevDown['municipios'][0]['nombre'] ?? '') === 'Crevillent'
            && $kept->getStatusCode() === 422 && in_array('Crevillent', $this->json($kept)['sugerencias'] ?? [], true));

        // Polígono / parcela (rustic land, «partidas») and the address search by INE code.
        $parcel = $this->json($this->api('GET', '/api/v1/valoraciones/catastro?'.http_build_query(['modo' => 'parcela', 'municipio_ine' => '03059', 'poligono' => 12, 'parcela' => 20])));
        $home = $parcel['candidatos'][0] ?? [];
        $this->check(self::REAL, 'Catastro por polígono y parcela (Crevillent 12/20, partida El Boch): «varias», la vivienda primero (PD BOCH, EL 97, municipio «Crevillent» del INE y no «CREVILLENT», Residencial, 280 m², CP 03330, coordenadas) y después la parte agraria',
            ($parcel['estado'] ?? '') === 'varias' && count($parcel['candidatos']) === 2 && ($home['rc'] ?? '') === '03059A012000200001OO' && $home['uso'] === 'Residencial'
            && $home['direccion'] === 'PD BOCH, EL 97' && $home['municipio_ine'] === '03059' && $home['municipio'] === 'Crevillent' && $home['superficie_construida_m2'] == 280 && $home['codigo_postal'] === '03330'
            && isset($home['coordenadas']['lat']) && $parcel['candidatos'][1]['uso'] === 'Agrario' && isset($parcel['fuente']['nombre']));
        $field = $this->json($this->api('GET', '/api/v1/valoraciones/catastro?'.http_build_query(['modo' => 'parcela', 'municipio_ine' => '03059', 'poligono' => 10, 'parcela' => 50])));
        $none = $this->json($this->api('GET', '/api/v1/valoraciones/catastro?'.http_build_query(['modo' => 'parcela', 'municipio_ine' => '03059', 'poligono' => 3, 'parcela' => 100])));
        $this->check(self::REAL, 'Catastro por polígono y parcela sin dirección (Crevillent 10/50): «ok», dirección «Polígono 10 Parcela 50 BOCH», 212 m², coordenadas; una parcela inexistente: «no_encontrada»',
            ($field['estado'] ?? '') === 'ok' && ($field['candidatos'][0]['direccion'] ?? '') === 'Polígono 10 Parcela 50 BOCH' && $field['candidatos'][0]['superficie_construida_m2'] == 212
            && isset($field['candidatos'][0]['coordenadas']['lat']) && ($none['estado'] ?? '') === 'no_encontrada');
        $this->check(self::SIM, 'Catastro por parcela sin polígono: 422',
            $this->api('GET', '/api/v1/valoraciones/catastro?'.http_build_query(['modo' => 'parcela', 'municipio_ine' => '03059', 'parcela' => 20]))->getStatusCode() === 422);
        $byIne = $this->json($this->api('GET', '/api/v1/valoraciones/catastro?'.http_build_query(['direccion' => 'C/ Castellón 2', 'municipio_ine' => '46220'])));
        $this->check(self::REAL, 'Catastro por dirección con municipio_ine 46220 (sin nombre): «varias» con las 26 viviendas', ($byIne['estado'] ?? '') === 'varias' && count($byIne['candidatos']) === 26);
    }

    private function pdfChecks(string $area, ValuationRequest $request, string $example): void
    {
        $run = $request->refresh()->currentRun;
        $pdf = $run?->pdf_path ? (string) Storage::disk(ValuationEngine::DISK)->get($run->pdf_path) : '';
        $pages = BrandPdf::countPages($pdf);
        $text = $this->pdfText($pdf);
        $r = (array) $run?->result;
        $price = isset($r['precio_central']) ? number_format((float) $r['precio_central'], 0, ',', '.').' € ('.number_format((float) $r['intervalo']['min'], 0, ',', '.').'–'.number_format((float) $r['intervalo']['max'], 0, ',', '.').' €, suficiencia '.$r['suficiencia'].', '.$r['calculo']['superficie_m2'].' m²)' : '—';
        $this->check(self::REAL, "{$area} · {$price} · informe guardado en el formato del módulo («Con portada»): {$pages} páginas (portada + 2)",
            str_starts_with($pdf, '%PDF-') && $pages === 3 && $run->pdf_pages === 3 && str_contains($text, 'Preparado para'));
        $limits = ['compacta' => [1, 2], 'esencial' => [1, 2], 'portada' => [3, 3]];
        $counts = [];
        $ok = true;
        foreach ($limits as $format => [$min, $max]) {
            $bytes = ValuationReport::render($request, $run, $format);
            $text = $this->pdfText($bytes);
            $counts[] = $format.' '.BrandPdf::countPages($bytes);
            $ok = $ok && BrandPdf::countPages($bytes) >= $min && BrandPdf::countPages($bytes) <= $max
                && str_contains($text, 'ESTIMACIÓN ORIENTATIVA') && ! str_contains(mb_strtolower($text), 'automática orientativa')
                && str_contains($text, 'Solicitar una valoración personalizada con CLARTO') && str_contains($text, 'Observaciones') && str_contains($text, 'Fuentes')
                && str_contains($text, 'VENDA CON CLARTO') && str_contains($text, 'abogados, asesores y gestores') && ! str_contains($text, 'Tecnología actual')
                && ($format === 'compacta' || ! \App\Valuations\ValuationBrochure::$lastOverflow)
                && ! str_contains($text, 'Principales limitaciones') && ! str_contains($text, 'Versión del cálculo') && str_contains($text, 'no es una tasación oficial (Orden ECO/805/2003)')
                && str_contains($bytes, '/Subject (Estimador CLARTO');
            $this->examples["{$example}-{$format}"] = $bytes;
        }
        $this->check(self::REAL, "{$area} · los 3 formatos (".implode(', ', $counts).' págs.): compacta y esencial ≤ 2, con portada = 3; «Estimación orientativa», «Observaciones», sin la línea de versión (va en los metadatos)', $ok);
    }

    /** Text of our own PDFs (FlateDecode streams, WinAnsi strings). */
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

    /**
     * POST a request through the API.
     *
     * @param  array<string, mixed>  $property
     * @return array{response: \Symfony\Component\HttpFoundation\Response, model: ValuationRequest, body: array<string, mixed>}
     */
    private function request(array $property): array
    {
        $body = $this->body($property);
        $response = $this->api('POST', '/api/v1/valoraciones/solicitudes', $body);

        return ['response' => $response, 'model' => ValuationRequest::query()->where('request_id', $body['request_id'])->firstOrNew(), 'body' => $body];
    }

    /** @param array<string, mixed> $property */
    private function body(array $property, array $contact = []): array
    {
        return [
            'request_id' => (string) Str::uuid(),
            'operacion' => 'venta',
            'inmueble' => ['confirmado_por_usuario' => true, ...$property],
            'contacto' => ['nombre' => 'Lucía Prueba Ficticia', 'email' => 'lucia.prueba@example.com', 'telefono' => '600 00 00 00', 'canal' => 'whatsapp', 'franja' => 'tardes', ...$contact],
            'consentimiento' => ['version' => 'privacidad-2026-11', 'fecha' => now()->toIso8601String()],
            'atribucion' => ['utm' => ['source' => 'prueba'], 'landing' => '/inmuebles/valoraciones'],
        ];
    }

    /** @param array<string, mixed>|null $body */
    private function api(string $method, string $uri, ?array $body = null, ?string $key = self::KEY, string $agent = 'Mozilla/5.0 (prueba)', ?string $ip = null): \Symfony\Component\HttpFoundation\Response
    {
        Auth::forgetGuards();
        $server = ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => $ip ?? '10.0.0.'.random_int(2, 250), 'HTTP_X_CLIENTE_IP' => '192.0.2.'.random_int(2, 250), 'HTTP_USER_AGENT' => $agent];
        if ($key !== null) {
            $server['HTTP_X_VALORACIONES_CLAVE'] = $key;
        }

        return app(Kernel::class)->handle(Request::create($uri, $method, [], [], [], $server, $body === null ? null : (string) json_encode($body)));
    }

    private function panel(string $uri, ?User $user): \Symfony\Component\HttpFoundation\Response
    {
        Auth::forgetGuards();
        if ($user !== null) {
            Auth::guard('web')->setUser($user);
        }

        return app(Kernel::class)->handle(Request::create($uri, 'GET'));
    }

    /** @return array<string, mixed> */
    /**
     * What the engine decided for a POSTed request (the API no longer shows it): status, result, report link, reason.
     *
     * @param  array{response: \Symfony\Component\HttpFoundation\Response, model: ValuationRequest}  $posted
     * @return array<string, mixed>
     */
    private function outcome(array $posted): array
    {
        $model = $posted['model']->refresh();
        $run = $model->currentRun;

        return [
            'estado' => $run?->status ?? $model->status, 'referencia' => $model->reference, 'datos_simulados' => (bool) $run?->simulated,
            'resultado' => $run?->status === 'estimada' ? $run->result : null, 'informe_url' => $run?->status === 'estimada' ? $model->signedReportUrl() : null,
            'mensaje' => (string) ($run?->message ?? ''),
        ];
    }

    /** Simulated WAHA: the session is «WORKING» only once linked; sendText is recorded. */
    private function waha(HttpRequest $request): mixed
    {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        if ($request->method() === 'GET' && str_starts_with($path, '/api/sessions/')) {
            return $this->wahaLinked ? Http::response(['name' => 'default', 'status' => 'WORKING', 'me' => ['id' => '34960303131@c.us', 'pushName' => 'CLARTO']]) : Http::response(['message' => 'not found'], 404);
        }
        $chat = (string) (((array) $request->data())['chatId'] ?? '');
        if ($request->method() === 'POST' && $path === '/api/sendText' && $this->wahaLinked && isset(self::WAHA_500[$chat])) {
            $this->wahaFailures[$chat] = ($this->wahaFailures[$chat] ?? 0) + 1;
            // As WAHA answers (VAL-000019, 10/12/2026); the text is past the 120 characters RequestException keeps.
            return Http::response(self::WAHA_500[$chat] === 'sin_whatsapp'
                ? ['statusCode' => 500, 'timestamp' => '2026-12-10T09:15:42.123Z', 'path' => '/api/sendText', 'error' => 'Internal Server Error', 'exception' => ['message' => '2 UNKNOWN: recipient is not on WhatsApp', 'name' => 'Error', 'stack' => 'Error: 2 UNKNOWN']]
                : ['statusCode' => 500, 'timestamp' => '2026-12-10T09:15:42.123Z', 'exception' => ['message' => 'Internal server error', 'name' => 'Error']], 500);
        }
        if ($request->method() === 'POST' && $path === '/api/sendText' && $this->wahaLinked) {
            $this->wahaSends[] = (array) $request->data();

            return Http::response(['id' => 'true_'.((array) $request->data())['chatId'].'_'.count($this->wahaSends)], 201);
        }

        return Http::response(['message' => 'WAHA simulado: no disponible'], 422);
    }

    private function json(\Symfony\Component\HttpFoundation\Response $response): array
    {
        return (array) json_decode((string) $response->getContent(), true);
    }

    private function countOpportunities(ValuationRequest $request): int
    {
        return count(array_filter($this->opportunities, fn (array $o): bool => str_contains((string) $o['name'], GhlValuationSync::tag($request->request_id))));
    }

    /** Recorded real Catastro answers (2026-11-21), or a simulated timeout. */
    private function catastro(HttpRequest $request): mixed
    {
        return $this->catastroDown ? Http::failedConnection() : self::catastroRecording($request);
    }

    /** A recorded real Catastro answer (2026-11-21) for the request, or a 404 when none was recorded (also for the owner form's battery). */
    public static function catastroRecording(HttpRequest $request): mixed
    {
        $method = basename((string) parse_url($request->url(), PHP_URL_PATH));
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);
        $file = match ($method) {
            'ObtenerMunicipios' => 'municipios-'.Str::slug((string) $q['Provincia']).'-todos',   // the whole province (Municipalities)
            'Consulta_DNPPP' => 'dnppp-'.Str::slug((string) $q['Municipio']).'-'.$q['Poligono'].'-'.$q['Parcela'],
            'ObtenerCallejero' => ['VALENCIA|CUBA' => 'callejero-valencia-cuba', 'SAGUNTO / SAGUNT|CASTELLON' => 'callejero-sagunto-castellon', 'GANDIA|MARITIM NEPTU' => 'callejero-gandia-neptu', 'GANDIA|REPUBLICA ARGENTINA' => 'callejero-gandia-argentina', 'BELLREGUARD|MAJOR' => 'callejero-bellreguard-major',
                'MADRID|IBIZA' => 'callejero-madrid-ibiza', 'SIGUENZA|MAYOR' => 'callejero-guadalajara-siguenza-mayor', 'LAS PALMAS DE GRAN CANARIA|LEON Y CASTILLO' => 'callejero-laspalmas-leon-castillo'][$q['Municipio'].'|'.$q['NomVia']] ?? null,
            'Consulta_DNPLOC' => ['VALENCIA|CUBA|22' => 'dnploc-valencia-cuba22', 'SAGUNTO / SAGUNT|CASTELLON|2' => 'dnploc-sagunto-castellon2', 'GANDIA|MARITIM NEPTU|40' => 'dnploc-gandia-neptu40', 'GANDIA|REPUBLICA ARGENTINA DE LA|30' => 'dnploc-gandia-argentina30', 'BELLREGUARD|MAJOR|10' => 'dnploc-bellreguard-major10',
                'MADRID|IBIZA|16' => 'dnploc-madrid-ibiza16', 'SIGUENZA|MAYOR|5' => 'dnploc-siguenza-mayor5', 'LAS PALMAS DE GRAN CANARIA|LEON Y CASTILLO|219' => 'dnploc-laspalmas-leon-castillo219'][$q['Municipio'].'|'.$q['Calle'].'|'.$q['Numero']] ?? null,
            'Consulta_DNPRC' => 'dnprc-'.$q['RefCat'],
            'Consulta_CPMRC' => 'cpmrc-'.$q['RefCat'],
            default => null,
        };
        $path = resource_path("valoraciones/pruebas/catastro/{$file}.json");

        return $file !== null && is_file($path)
            ? Http::response((string) file_get_contents($path), 200, ['Content-Type' => 'application/json'])
            : Http::response(['error' => "sin grabación: {$method} ".json_encode($q)], 404);
    }

    /** Simulated GoHighLevel: contacts upsert, opportunities search / create / update / get. */
    private function ghl(HttpRequest $request): mixed
    {
        if ($this->ghlDown) {
            return Http::response(['message' => 'Internal error'], 500);
        }
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);
        $body = (array) $request->data();
        if (str_starts_with($path, '/contacts/')) {
            $this->ghlContactCalls[] = [$request->method(), $path, $body];
        }

        return match (true) {
            $request->method() === 'POST' && $path === '/contacts/upsert' => Http::response(['contact' => ['id' => 'CT-'.substr(md5((string) ($body['email'] ?? '')), 0, 8)]]),
            str_ends_with($path, '/customFields') => Http::response(['customFields' => []]),
            str_ends_with($path, '/tags') || str_ends_with($path, '/notes') => Http::response(['ok' => true]),
            $request->method() === 'PUT' && str_starts_with($path, '/contacts/') => Http::response(['contact' => ['id' => basename($path)]]),
            $request->method() === 'GET' && str_starts_with($path, '/contacts/') => Http::response(['contact' => ['id' => basename($path), 'name' => 'Lucía Prueba Ficticia', 'email' => 'lucia.prueba@example.com', 'phone' => '+34600000000']]),
            $request->method() === 'GET' && $path === '/opportunities/search' => Http::response(['opportunities' => array_values(array_filter($this->opportunities, fn (array $o): bool => $o['contactId'] === ($q['contact_id'] ?? '')))]),
            $request->method() === 'POST' && $path === '/opportunities/' => $this->createOpportunity($body),
            $request->method() === 'PUT' && str_starts_with($path, '/opportunities/') => $this->updateOpportunity(basename($path), $body),
            $request->method() === 'GET' && str_starts_with($path, '/opportunities/') => Http::response(['opportunity' => $this->opportunities[basename($path)] ?? []]),
            default => Http::response(['message' => 'no simulado'], 404),
        };
    }

    /** @param array<string, mixed> $body */
    private function createOpportunity(array $body): mixed
    {
        $id = 'OP-'.(++$this->opportunityCreates).'-'.Str::random(6);
        $this->opportunities[$id] = ['id' => $id, 'status' => 'open', 'locationId' => $body['locationId'], 'pipelineId' => $body['pipelineId'], ...$body,
            'customFields' => array_map(fn (array $f): array => ['id' => $f['id'], 'fieldValue' => $f['field_value'], 'field_value' => $f['field_value']], (array) ($body['customFields'] ?? []))];

        return Http::response(['opportunity' => ['id' => $id]], 201);
    }

    /** @param array<string, mixed> $body */
    private function updateOpportunity(string $id, array $body): mixed
    {
        if (! isset($this->opportunities[$id])) {
            return Http::response(['message' => 'not found'], 404);
        }
        $fields = collect($this->opportunities[$id]['customFields'] ?? [])->keyBy('id');   // GHL merges custom fields by id
        foreach ((array) ($body['customFields'] ?? []) as $f) {
            $fields[$f['id']] = ['id' => $f['id'], 'fieldValue' => $f['field_value'], 'field_value' => $f['field_value']];
        }
        $this->opportunities[$id] = [...$this->opportunities[$id], ...$body, 'customFields' => $fields->values()->all()];

        return Http::response(['opportunity' => ['id' => $id]]);
    }

    private function team(string $name): Team
    {
        $owner = $this->newUser("Titular {$name}");
        $team = Team::withoutEvents(fn () => Team::query()->forceCreate(['user_id' => $owner->id, 'name' => $name, 'personal_team' => false]));
        $owner->forceFill(['current_team_id' => $team->id])->saveQuietly();

        return $team;
    }

    private function user(string $name, Team $team, string $role): User
    {
        $user = $this->newUser($name);
        $user->forceFill(['current_team_id' => $team->id])->saveQuietly();
        DB::table('team_user')->insert(['team_id' => $team->id, 'user_id' => $user->id, 'role' => 'editor', 'created_at' => now(), 'updated_at' => now()]);
        $roleId = DB::table('roles')->where(['team_id' => $team->id, 'name' => $role, 'guard_name' => 'web'])->value('id')
            ?? DB::table('roles')->insertGetId(['team_id' => $team->id, 'name' => $role, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('model_has_roles')->insert(['role_id' => $roleId, 'model_type' => $user->getMorphClass(), 'model_id' => $user->id, 'team_id' => $team->id]);

        return $user;
    }

    private function newUser(string $name): User
    {
        return User::withoutEvents(fn () => User::query()->forceCreate([
            'name' => $name, 'email' => 'prueba-valoraciones-'.bin2hex(random_bytes(5)).'@example.com', 'password' => bcrypt(bin2hex(random_bytes(16))),
            'locale' => 'es', 'email_verified_at' => now(),
        ]));
    }

    private function check(string $data, string $label, bool $ok): void
    {
        $ok ? $this->pass++ : $this->fail++;
        $this->line(($ok ? 'PASS  ' : 'FAIL  ').$data.' '.$label);
    }
}
