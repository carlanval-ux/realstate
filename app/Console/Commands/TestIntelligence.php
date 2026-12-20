<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Ai\Contracts\TextCompleter;
use App\Intelligence\Ai\AiRun;
use App\Intelligence\Ai\StudyAnalyst;
use App\Intelligence\Ai\StudyAssistant;
use App\Intelligence\Data\Contracts\DataProvider;
use App\Intelligence\Data\Contracts\ListingSource;
use App\Intelligence\Data\Contracts\MarketQuery;
use App\Intelligence\Data\Contracts\ProviderMode;
use App\Intelligence\Data\Dedup\PropertyLinks;
use App\Intelligence\Data\Models\Listing;
use App\Intelligence\Data\Models\Study;
use App\Intelligence\Data\Models\Transaction;
use App\Intelligence\Data\ProviderRegistry;
use App\Intelligence\Data\Providers\MviImport;
use App\Intelligence\Documents\StudyLinks;
use App\Intelligence\Documents\StudyPdf;
use App\Intelligence\Documents\StudyReport;
use App\Intelligence\History\ValuationLinks;
use App\Intelligence\IntelligenceAccess;
use App\Intelligence\Studies\InvestmentInputs;
use App\Intelligence\Studies\ManualComparables;
use App\Intelligence\Studies\StudyChange;
use App\Intelligence\Studies\StudyFlow;
use App\Models\User;
use App\Modules\ClartoModules;
use App\Modules\ModuleDisabled;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationManager;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Command;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\RealEstate\Properties\Models\Property;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * «Inteligencia inmobiliaria», phase 1 end to end (#200) with FICTITIOUS data, marked as such («Ficticio»): a test company
 * with «analista» and «responsable», studies in Russafa, Puerto de Sagunto and Gandia, manual comparables (one from
 * Lystos) and a synthetic MVI file, valuation and indicators (block 3), investment with the standard scenarios (block 1),
 * validation by the «responsable», client documents without the Lystos comparable and the shared link (block 5), the AI
 * analyst with a SIMULATED provider (block 6) and inside the studies («Pregunta al analista», «Explicar con IA»), edge cases (no data, duplicates, surfaces that disagree, a source down,
 * another company) and permissions. No provider is called (Http::preventStrayRequests). Database rolled back, the private
 * disk faked.
 *
 *   php artisan clarto:inteligencia-prueba
 */
final class TestIntelligence extends Command
{
    protected $signature = 'clarto:inteligencia-prueba';

    protected $description = 'Test «Inteligencia inmobiliaria» end to end (fictitious data, simulated AI, no provider called, database rolled back)';

    private int $pass = 0;

    private int $fail = 0;

    /** @var list<string> */
    private array $pending = [];

    private string $tag;

    private Team $team;

    private Team $otherTeam;

    private User $analyst;

    private User $manager;

    private User $plain;

    private User $outsider;

    public function handle(): int
    {
        config(['mail.default' => 'array', 'queue.default' => 'sync', 'inteligencia.reintentos' => 1]);
        Http::preventStrayRequests();
        Sleep::fake();
        $root = sys_get_temp_dir().'/clarto-inteligencia-prueba-'.bin2hex(random_bytes(4));
        Storage::fake('local', ['root' => $root]);

        DB::beginTransaction();
        try {
            $this->scenarios();
        } catch (Throwable $e) {
            $this->check('sin excepciones inesperadas', false, $e::class.': '.$e->getMessage().' @ '.basename($e->getFile()).':'.$e->getLine());
        } finally {
            DB::rollBack();
            app()->forgetInstance(TextCompleter::class);
            auth()->guard('web')->logout();
            File::deleteDirectory($root);
        }
        foreach ($this->pending as $item) {
            $this->warn('PENDIENTE: '.$item);
        }
        $this->line(sprintf('RESULT: %d passed, %d failed, %d pending (fictitious data, simulated AI, no provider called; database rolled back)',
            $this->pass, $this->fail, count($this->pending)));

        return $this->fail === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function scenarios(): void
    {
        $this->tag = Str::upper(Str::random(5));
        $this->companies();
        $russafa = $this->russafa();
        $sagunto = $this->puertoDeSagunto();
        $this->gandia();
        $this->alzira();
        $this->edgeCases();
        $investment = $this->investment();
        $this->validation($russafa, $investment);
        $this->documents($russafa);
        $this->analyst($russafa);
        $this->permissions($russafa, $sagunto);
    }

    /** 1. The module on for a test company, with «analista», «responsable», a member without «inteligencia.*» and another company. */
    private function companies(): void
    {
        $this->info('1. Módulo, empresa de prueba y roles');
        $owner = $this->user("Titular Ficticio {$this->tag}", null, []);
        $this->team = Team::withoutEvents(fn () => Team::query()->forceCreate(['user_id' => $owner->id, 'name' => "Inmobiliaria Ficticia Inteligencia {$this->tag}", 'personal_team' => false]));
        $this->otherTeam = Team::withoutEvents(fn () => Team::query()->forceCreate(['user_id' => $owner->id, 'name' => "Otra Inmobiliaria Ficticia {$this->tag}", 'personal_team' => false]));
        IntelligenceAccess::ensureTeamRoles($this->team->id);
        IntelligenceAccess::ensureTeamRoles($this->otherTeam->id);
        // «analista» and «responsable» alone open /admin (no «staff» needed); «staff» here holds nothing (created by hand, not by the company).
        $this->analyst = $this->user("Analista Ficticia {$this->tag}", $this->team, [IntelligenceAccess::ANALYST]);
        $this->manager = $this->user("Responsable Ficticio {$this->tag}", $this->team, [IntelligenceAccess::MANAGER]);
        $this->plain = $this->user("Comercial Ficticio Sin Inteligencia {$this->tag}", $this->team, ['staff']);
        $this->outsider = $this->user("Analista Ficticio Otra Empresa {$this->tag}", $this->otherTeam, [IntelligenceAccess::ANALYST]);

        ClartoModules::disable(IntelligenceAccess::MODULE);
        $refused = $this->throws(fn () => StudyFlow::start('mercado', $this->team->id, $this->analyst, null, ['ambito' => 'municipio', 'municipio_ine' => '46131']), ModuleDisabled::class);
        ClartoModules::enable(IntelligenceAccess::MODULE);
        $this->check('módulo apagado: no se puede empezar un estudio; encendido, el menú «Inteligencia» aparece', $refused
            && ClartoModules::switchedOn(IntelligenceAccess::MODULE) && IntelligenceAccess::menuVisible($this->analyst, $this->team->id));

        $can = fn (User $u, string $p): bool => IntelligenceAccess::allows($u, $this->team->id, $p);
        $this->check('analista: ver, crear, comparables, validar y compartir; no gestiona proveedores', $can($this->analyst, IntelligenceAccess::VIEW)
            && $can($this->analyst, IntelligenceAccess::CREATE) && $can($this->analyst, IntelligenceAccess::COMPARABLES) && $can($this->analyst, IntelligenceAccess::VALIDATE)
            && $can($this->analyst, IntelligenceAccess::SHARE) && ! $can($this->analyst, IntelligenceAccess::PROVIDERS));
        $this->check('responsable: valida y ve el consumo de proveedores; el analista no lo ve', $can($this->manager, IntelligenceAccess::VALIDATE)
            && IntelligenceAccess::canViewUsage($this->manager, $this->team->id) && ! IntelligenceAccess::canViewUsage($this->analyst, $this->team->id));
        $this->check('sin «inteligencia.*»: ningún permiso y sin menú', collect(IntelligenceAccess::PERMISSIONS)->every(fn (string $p): bool => ! $can($this->plain, $p))
            && ! IntelligenceAccess::menuVisible($this->plain, $this->team->id));
        $this->check('el analista de otra empresa no tiene permisos en la primera', ! $can($this->outsider, IntelligenceAccess::VIEW)
            && IntelligenceAccess::allows($this->outsider, $this->otherTeam->id, IntelligenceAccess::VIEW));
        $entered = array_map(fn (User $u): int => $this->get('/admin/'.$this->team->id.'/inteligencia/estudios', $u)->getStatusCode(), [$this->analyst, $this->manager]);
        $this->check('con solo «analista» o solo «responsable» se entra en /admin y en «Inteligencia»', $entered === [200, 200], json_encode($entered));

        // A company created now (with its events, as from the panel): «staff» gets the comercial set and the property permissions.
        $fresh = Team::query()->forceCreate(['user_id' => $owner->id, 'name' => "Inmobiliaria Ficticia Nueva {$this->tag}", 'personal_team' => false]);
        $held = fn (string $role): array => DB::table('roles as r')->join('role_has_permissions as rp', 'rp.role_id', '=', 'r.id')->join('permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('r.team_id', $fresh->id)->where('r.name', $role)->pluck('p.name')->all();
        $properties = array_values(array_intersect(IntelligenceAccess::PROPERTY_PERMISSIONS, DB::table('permissions')->pluck('name')->all()));
        $this->check('empresa nueva: «staff», «analista» y «responsable» creados con sus permisos de Inteligencia y de inmuebles', $properties !== []
            && array_diff([...IntelligenceAccess::ROLE_PERMISSIONS['staff'], ...$properties], $held('staff')) === []
            && array_diff([...IntelligenceAccess::ROLE_PERMISSIONS[IntelligenceAccess::ANALYST], ...$properties], $held(IntelligenceAccess::ANALYST)) === []
            && ! in_array(IntelligenceAccess::PROVIDERS, $held('staff'), true) && ! in_array('Delete:Property', $held(IntelligenceAccess::MANAGER), true),
            json_encode(['staff' => $held('staff'), 'analista' => $held(IntelligenceAccess::ANALYST)]));
    }

    /** 2. Russafa (València): manual offers (one from Lystos, one duplicate), a closing, a valuation with indicators. */
    private function russafa(): Study
    {
        $this->info('2. Russafa: comparables a mano (uno de Lystos), valoración e indicadores');
        $offer = fn (array $data): array => ['tipo' => 'oferta', 'operacion' => 'venta', 'superficie_tipo' => 'construida', 'tipologia' => 'piso',
            'fecha' => now()->subDays(12)->toDateString(), 'consultado_en' => now()->toDateString(), 'fuente_tipo' => 'portal', 'fuente' => "Portal Ficticio {$this->tag}",
            'codigo_postal' => '46006', 'municipio_ine' => '46250', 'barrio' => 'Russafa', 'dormitorios' => 3, 'planta' => '2', 'ascensor' => 'si', ...$data];
        $rows = [
            ['precio' => 249000, 'superficie' => 90, 'coordenadas' => '39.4629, -0.3742', 'enlace' => 'https://portal.ficticio.test/anuncio/1'],
            ['precio' => 275000, 'superficie' => 98, 'coordenadas' => '39.4618, -0.3729', 'enlace' => 'https://portal.ficticio.test/anuncio/2'],
            ['precio' => 232000, 'superficie' => 85, 'coordenadas' => '39.4640, -0.3755', 'enlace' => 'https://portal.ficticio.test/anuncio/3'],
            ['precio' => 258000, 'superficie' => 92, 'coordenadas' => '39.4612, -0.3748', 'enlace' => 'https://portal.ficticio.test/anuncio/4'],
            ['precio' => 241000, 'superficie' => 88, 'coordenadas' => '39.4635, -0.3735', 'fuente_tipo' => 'lystos', 'fuente' => 'Lystos (consulta manual) ficticia', 'enlace' => null],
        ];
        $saved = array_map(fn (array $r): Listing => ManualComparables::create($offer($r), $this->team->id, $this->analyst), $rows);
        $lystos = $saved[4];
        $this->check('ofertas a mano: del equipo, observadas, con fuente, enlace y fecha de consulta', collect($saved)->every(fn (Listing $l): bool => $l->team_id === $this->team->id
            && $l->procedencia->value === 'observado' && (((array) $l->atributos)['alta'] ?? null) === 'manual' && filled(((array) $l->atributos)['consultado_en'] ?? null)));
        $this->check('la oferta de Lystos queda marcada como solo interna; la del portal no', ManualComparables::internalOnly((array) $lystos->atributos)
            && ! ManualComparables::internalOnly((array) $saved[0]->atributos));

        // The same flat, seen through another agency: the form warns; the engine counts it once.
        $twin = $offer(['precio' => 249000, 'superficie' => 90, 'coordenadas' => '39.46291, -0.37421', 'fuente_tipo' => 'agencia', 'fuente' => "Agencia Ficticia {$this->tag}"]);
        $warned = ManualComparables::duplicates($twin, $this->team->id)->pluck('id')->all() === [$saved[0]->id];
        $duplicate = ManualComparables::create($twin, $this->team->id, $this->analyst);
        $closing = ManualComparables::create($offer(['tipo' => 'cierre', 'evidencia' => 'escritura', 'fuente_tipo' => 'otra', 'fuente' => "Operación Ficticia {$this->tag}",
            'precio' => 236000, 'superficie' => 87, 'fecha' => now()->subMonths(2)->toDateString(), 'coordenadas' => '39.4625, -0.3740']), $this->team->id, $this->analyst);
        $this->check('anuncio duplicado: el alta avisa del posible duplicado', $warned);

        $property = $this->property("Piso ficticio en Russafa {$this->tag}", 'Carrer Ficticio de Sueca, 12', '46006', 39.4627, -0.3741, 250000, 90);
        $study = StudyFlow::start('valoracion', $this->team->id, $this->analyst, $property, ['municipio_ine' => '46250', 'municipio' => 'València', 'barrio' => 'Russafa']);
        StudyFlow::calculate($study, $this->analyst);
        $study->refresh();
        $v = (array) data_get($study->resultado, 'valoracion', []);
        $row = fn (Model $m): array => (array) collect($v['comparables'] ?? [])->firstWhere('id', ($m instanceof Listing ? 'listing:' : 'transaction:').$m->getKey());
        $this->check('valoración calculada y «para revisar», con valor, horquilla, confianza y escenarios', $study->estado === 'para_revisar' && ($v['estado'] ?? null) === 'calculado'
            && (float) data_get($v, 'resultado.valor_redondeado') > 0 && data_get($v, 'resultado.intervalo.inferior') < data_get($v, 'resultado.intervalo.superior')
            && filled(data_get($v, 'resultado.confianza.nivel')) && (float) data_get($v, 'escenarios.mercado.precio') > 0,
            json_encode([$study->estado, $v['estado'] ?? null, $v['motivo'] ?? null, $study->faltas]));
        $lystosItem = $study->items()->where('listing_id', $lystos->id)->first();
        $this->check('el comparable de Lystos no cuenta en el valor: excluido con «Uso interno…», a la vista del equipo', $row($lystos) === [] && $lystosItem !== null
            && ! $lystosItem->incluido && $lystosItem->motivo === 'Uso interno: Lystos no autoriza aún su uso en valoraciones para clientes', json_encode($lystosItem?->only(['incluido', 'motivo'])));
        $this->check('el duplicado se cuenta una vez (código «duplicado»)', ($row($duplicate)['codigo'] ?? null) === 'duplicado' || ($row($saved[0])['codigo'] ?? null) === 'duplicado',
            json_encode([$row($duplicate), $row($saved[0])]));
        $this->check('el cierre a mano llega al motor con su prueba', $row($closing) !== [], json_encode(array_column($v['comparables'] ?? [], 'id')));
        $this->check('cada comparable guarda similitud y ajustes', $study->items()->count() >= 7 && $study->items()->whereNull('puntuacion')->count() === 1);   // Lystos: never scored
        $sheets = collect((array) data_get($study->resultado, 'indicadores', []));
        $this->check('indicadores de mercado calculados con los comparables incluidos; los demás dicen por qué no', $sheets->where('estado', 'calculado')->isNotEmpty()
            && $sheets->where('estado', '!=', 'calculado')->every(fn (array $s): bool => filled($s['motivo'] ?? null)), json_encode($sheets->pluck('estado', 'clave')));
        $this->check('avisos del motor a la vista (muestra pequeña o pocos datos)', collect($v['avisos'] ?? [])->isNotEmpty(), json_encode($v['avisos'] ?? null));

        return $study;
    }

    /** 3. Puerto de Sagunto: a synthetic MVI file (with a wrong row), imported twice, and a market study by postcode. */
    private function puertoDeSagunto(): Study
    {
        $this->info('3. Puerto de Sagunto: fichero sintético del MVI y estudio de mercado');
        $csv = "Fecha inscripción;Dirección;Municipio;CP;Superficie construida;Precio\n"
            ."14/05/2026;Calle Sintética Ficticia 4;Sagunto;46520;90;158.000\n"
            ."02/03/2026;Avenida Sintética Ficticia 12;Sagunto;46520;100;172.000\n"
            ."21/01/2026;Calle Sintética Ficticia 8;Sagunto;46520;78;139.500\n"
            ."09/06/2026;Plaza Sintética Ficticia 2;Sagunto;46520;95;165.000\n"
            ."30/07/2026;Calle Sintética Ficticia 15;Sagunto;46520;84;149.900\n"
            ."31/02/2026;Calle Sintética Ficticia 1;Sagunto;46520;80;150.000\n";
        $first = MviImport::import($csv, "mvi-ficticio-{$this->tag}.csv", $this->team->id, $this->analyst->id, Carbon::now()->toImmutable(), '46220');
        $again = MviImport::import($csv, "mvi-ficticio-{$this->tag}.csv", $this->team->id, $this->analyst->id, Carbon::now()->toImmutable(), '46220');
        $this->check('MVI: 5 cierres importados y la fila con fecha imposible rechazada con su motivo', $first['importadas'] === 5 && $first['rechazadas'] === 1
            && filled($first['rechazos'][0]['motivo'] ?? null), json_encode($first));
        $this->check('MVI: el mismo fichero otra vez no repite nada', $again['importadas'] === 0 && $again['repetidas'] === 5, json_encode($again));
        $closings = Transaction::query()->where('team_id', $this->team->id)->where('atributos->cita', MviImport::CITATION)->get();
        $this->check('los cierres del MVI son del equipo, con prueba registral y procedencia oficial', $closings->count() === 5
            && $closings->every(fn (Transaction $t): bool => $t->evidencia === 'registral' && $t->procedencia->value === 'oficial'));

        $study = StudyFlow::start('mercado', $this->team->id, $this->analyst, null, ['ambito' => 'codigo_postal', 'codigo_postal' => '46520', 'municipio_ine' => '46220',
            'municipio' => 'Sagunto', 'tipologia' => null]);
        StudyFlow::calculate($study, $this->analyst);
        $study->refresh();
        $sheets = collect((array) data_get($study->resultado, 'indicadores', []));
        $this->check('estudio de mercado del Puerto de Sagunto con los 5 cierres del MVI e indicadores', $study->estado === 'para_revisar'
            && (int) data_get($study->resultado, 'comparables.incluidos', $study->items()->where('incluido', true)->count()) === 5
            && $sheets->where('estado', 'calculado')->isNotEmpty(), json_encode([$study->estado, $study->faltas, data_get($study->resultado, 'comparables')]));

        return $study;
    }

    /** 4. Gandia: without data first (says why, no figure), then with offers. */
    private function gandia(): void
    {
        $this->info('4. Gandia: sin datos y con datos');
        $study = StudyFlow::start('mercado', $this->team->id, $this->analyst, null, ['ambito' => 'municipio', 'municipio_ine' => '46131', 'municipio' => 'Gandia', 'tipologia' => 'piso']);
        StudyFlow::calculate($study, $this->analyst);
        $study->refresh();
        $this->check('sin datos: «datos insuficientes» con el motivo y sin cifras', $study->estado === 'datos_insuficientes'
            && collect((array) $study->faltas)->contains(fn (array $f): bool => $f['source'] === 'muestra') && data_get($study->resultado, 'indicadores.oferta_precio_m2.estado') !== 'calculado',
            json_encode([$study->estado, $study->faltas]));

        foreach ([[159000, 82], [172000, 90], [148000, 75], [185000, 96]] as $i => [$price, $m2]) {
            ManualComparables::create(['tipo' => 'oferta', 'precio' => $price, 'superficie' => $m2, 'fecha' => now()->subDays(5 + $i)->toDateString(), 'tipologia' => 'piso',
                'fuente_tipo' => 'agencia', 'fuente' => "Agencia Ficticia de Gandia {$this->tag}", 'codigo_postal' => '46730', 'municipio_ine' => '46131', 'barrio' => 'Grau de Gandia',
                'coordenadas' => (38.995 + $i / 1000).', -0.155'], $this->team->id, $this->analyst);
        }
        StudyFlow::calculate($study->fresh(), $this->analyst);
        $study->refresh();
        $this->check('con 4 ofertas: estudio para revisar con indicadores', $study->estado === 'para_revisar'
            && collect((array) data_get($study->resultado, 'indicadores', []))->where('estado', 'calculado')->isNotEmpty(), json_encode([$study->estado, $study->faltas]));
    }

    /**
     * 4b. Phase 2 in Alzira (#205, #206): five flats offered and later sold (manual offer + manual closing with the same
     * cadastral reference), the first one also offered by another agency, a sixth pair whose offer is from Lystos; a
     * market study counts each home once, pairs offers with their sales (never the Lystos one), gives the market
     * history, and a salesperson undoes a join.
     */
    private function alzira(): void
    {
        $this->info('4b. Alzira: duplicados entre fuentes, pares oferta-cierre e histórico de la oferta');
        $rc = fn (int $i): string => sprintf('%07dYJ2799N%04dZZ', 9990000 + $i, $i);
        $base = fn (int $i, array $data): array => ['operacion' => 'venta', 'superficie_tipo' => 'construida', 'tipologia' => 'piso',
            'consultado_en' => now()->toDateString(), 'codigo_postal' => '46600', 'municipio_ine' => '46017', 'municipio' => 'Alzira', 'dormitorios' => 3,
            'referencia_catastral' => $rc($i), 'coordenadas' => (39.150 + $i / 500).', -0.435', 'superficie' => 80 + 4 * $i, ...$data];
        $offers = [];
        $closings = [];
        foreach (range(1, 6) as $i) {
            $asking = 120000 + 8000 * $i;
            $lystos = $i === 6;
            $offers[$i] = ManualComparables::create($base($i, ['tipo' => 'oferta', 'precio' => $asking, 'fecha' => now()->subDays(200 - 10 * $i)->toDateString(),
                'fuente_tipo' => $lystos ? 'lystos' : 'portal', 'fuente' => $lystos ? 'Lystos (consulta manual) ficticia' : "Portal Ficticio {$this->tag}",
                'enlace' => $lystos ? null : "https://portal.ficticio.test/alzira/{$i}"]), $this->team->id, $this->analyst);
            $closings[$i] = ManualComparables::create($base($i, ['tipo' => 'cierre', 'evidencia' => 'escritura', 'precio' => round($asking * (1 - 0.02 * $i)),
                'fecha' => now()->subDays(60 - 5 * $i)->toDateString(), 'fuente_tipo' => 'otra', 'fuente' => "Operación Ficticia {$this->tag}"]), $this->team->id, $this->analyst);
        }
        $twin = ManualComparables::create($base(1, ['tipo' => 'oferta', 'precio' => 127000, 'fecha' => now()->subDays(185)->toDateString(),
            'fuente_tipo' => 'agencia', 'fuente' => "Agencia Ficticia de Alzira {$this->tag}"]), $this->team->id, $this->analyst);

        $study = StudyFlow::start('mercado', $this->team->id, $this->analyst, null, ['ambito' => 'municipio', 'municipio_ine' => '46017', 'municipio' => 'Alzira', 'tipologia' => 'piso']);
        StudyFlow::calculate($study, $this->analyst);
        $study->refresh();
        $twinItem = $study->items()->where('listing_id', $twin->id)->first();
        $pairOf1 = $study->items()->where('listing_id', $offers[1]->id)->first();
        $this->check('duplicados: el mismo piso anunciado por dos agencias (misma referencia catastral) queda unido y cuenta una vez, con el motivo',
            $twinItem !== null && $pairOf1 !== null && $twinItem->incluido !== $pairOf1->incluido && str_starts_with((string) ($twinItem->incluido ? $pairOf1 : $twinItem)->motivo, 'Mismo inmueble que listing:'),
            json_encode([$twinItem?->only(['incluido', 'motivo']), $pairOf1?->only(['incluido', 'motivo'])]));
        $links = PropertyLinks::linksOf($this->team->id, 'listing:'.$twin->id);
        $this->check('la unión no borra nada: los dos anuncios siguen guardados, con su fuente y la puntuación explicada',
            Listing::query()->whereKey([$twin->id, $offers[1]->id])->count() === 2 && $links->contains(fn ($l): bool => $l->estado === PropertyLinks::JOINED
                && collect($l->criterios)->contains('criterio', 'referencia_catastral')), json_encode($links->toArray()));
        $this->check('oferta y su cierre (mismo piso) siguen contando cada uno en lo suyo en el estudio de mercado',
            $study->items()->whereIn('transaction_id', collect($closings)->pluck('id'))->where('incluido', true)->count() === 6
            && $study->items()->whereIn('listing_id', collect($offers)->pluck('id'))->where('incluido', true)->count() === 6);
        $sheets = collect((array) data_get($study->resultado, 'indicadores', []));
        $gap = (array) $sheets->get('diferencia_oferta_cierre', []);
        $this->check('diferencia oferta-cierre con 5 pares del mismo inmueble (el de Lystos no entra), mediana −6 %',
            ($gap['estado'] ?? null) === 'calculado' && ($gap['muestra'] ?? null) === 5 && abs((float) ($gap['valor'] ?? 0) + 6.0) < 0.01, json_encode($gap));
        $time = (array) $sheets->get('tiempo_comercializacion', []);
        $this->check('tiempo de comercialización calculado con las ventas de esos anuncios (días hasta el cierre)',
            ($time['estado'] ?? null) === 'calculado' && (float) ($time['valor'] ?? 0) > 100, json_encode($time));
        $this->check('histórico: altas de 12 meses calculadas; meses de inventario estimados con fiabilidad baja; ningún indicador sin dato da cifra',
            data_get($sheets, 'altas_12m.estado') === 'calculado' && data_get($sheets, 'meses_inventario.tipo') === 'estimado'
            && in_array(data_get($sheets, 'meses_inventario.fiabilidad'), ['baja', 'insuficiente'], true)
            && $sheets->where('estado', '!=', 'calculado')->every(fn (array $s): bool => $s['valor'] === null && filled($s['motivo'] ?? null)),
            json_encode($sheets->map(fn (array $s): array => [$s['estado'], $s['valor'], $s['motivo']])->only(['altas_12m', 'meses_inventario', 'bajadas_precio_12m'])));
        $this->check('otra empresa no ve las uniones de esta', PropertyLinks::linksOf($this->otherTeam->id, 'listing:'.$twin->id)->isEmpty());

        PropertyLinks::separate($this->team->id, 'listing:'.$twin->id, 'listing:'.$offers[1]->id, $this->analyst, 'Ficticio: son dos pisos distintos');
        StudyFlow::calculate($study->fresh(), $this->analyst);
        $this->check('deshacer la unión: los dos anuncios vuelven a contar y la unión automática no se rehace',
            $study->items()->whereIn('listing_id', [$twin->id, $offers[1]->id])->where('incluido', true)->count() === 2
            && PropertyLinks::linksOf($this->team->id, 'listing:'.$twin->id)->first(fn ($l): bool => $l->other('listing:'.$twin->id) === 'listing:'.$offers[1]->id)?->estado === PropertyLinks::SEPARATED);
        $this->check('quien no tiene «inteligencia.comparables» no puede deshacer una unión',
            $this->throws(fn () => PropertyLinks::join($this->team->id, 'listing:'.$twin->id, 'listing:'.$offers[1]->id, $this->plain), AuthorizationException::class));
    }

    /** 5. A source that is down and a property whose surfaces disagree. */
    private function edgeCases(): void
    {
        $this->info('5. Fuente caída y superficies que no cuadran');
        $registry = app(ProviderRegistry::class);
        $registry->register(new class() implements DataProvider, ListingSource
        {
            public function key(): string
            {
                return 'prueba_caida';
            }

            public function isPaid(): bool
            {
                return false;
            }

            public function cost(string $capability): float
            {
                return 0.0;
            }

            public function ping(ProviderMode $mode): string
            {
                throw new RuntimeException('Fuente ficticia caída');
            }

            public function listings(MarketQuery $query, ProviderMode $mode): array
            {
                throw new RuntimeException('Fuente ficticia caída (503)');
            }
        });
        $study = StudyFlow::start('mercado', $this->team->id, $this->analyst, null, ['ambito' => 'municipio', 'municipio_ine' => '46131', 'municipio' => 'Gandia', 'tipologia' => 'piso']);
        StudyFlow::calculate($study, $this->analyst);
        $study->refresh();
        config(['inteligencia.prueba_caida.modo' => 'off']);
        $this->check('fuente caída: el estudio se calcula igual y dice qué fuente faltó y por qué', $study->estado === 'para_revisar'
            && collect((array) $study->faltas)->contains(fn (array $f): bool => $f['source'] === 'prueba_caida' && str_contains($f['reason'], 'caída')), json_encode([$study->estado, $study->faltas]));

        $property = $this->property("Piso ficticio con superficies dispares {$this->tag}", 'Carrer Ficticio de Cuba, 30', '46006', 39.4615, -0.3738, 240000, 95);
        $study = StudyFlow::start('valoracion', $this->team->id, $this->analyst, $property, ['municipio_ine' => '46250', 'barrio' => 'Russafa',
            'sujeto' => ['superficie_catastral' => 74, 'superficie_catastral_origen' => 'catastro']]);
        StudyFlow::calculate($study, $this->analyst);
        $study->refresh();
        $this->check('superficies que no cuadran: la valoración lo avisa (construida frente a catastral)',
            collect((array) data_get($study->resultado, 'valoracion.inmueble.discrepancias', []))->contains(fn (string $d): bool => str_contains($d, 'catastral')),
            json_encode(data_get($study->resultado, 'valoracion.inmueble.discrepancias')));
    }

    /** 6. Investment with the financial engine and the standard scenarios. */
    private function investment(): ?Study
    {
        $this->info('6. Análisis de inversión con el motor financiero y los escenarios estándar');
        if (! InvestmentInputs::available()) {
            $this->check('motor financiero disponible', false);

            return null;
        }
        $property = $this->property("Piso ficticio para invertir en Russafa {$this->tag}", 'Carrer Ficticio de Dénia, 5', '46006', 39.4632, -0.3760, 180000, 80);
        $study = StudyFlow::start('inversion', $this->team->id, $this->analyst, $property);
        $standard = ((array) $study->definicion)['inversion']['escenarios'] === InvestmentInputs::standardScenarios();
        $value = fn (string $v, string $p = 'hipotesis_usuario', ?string $s = null): array => ['valor' => $v, 'procedencia' => $p, 'fuente' => $s, 'fecha' => null];
        $inputs = ['precio_compra' => $value('180000', 'dato_verificado', 'Nota simple ficticia'), 'notaria' => $value('900'), 'registro' => $value('500'), 'gestoria' => $value('400'),
            'otros_gastos_compra' => $value('0'), 'reforma' => $value('15000'), 'financiacion_porcentaje' => $value('70'), 'tipo_interes' => $value('3,2'),
            'plazo_prestamo_anos' => $value('25'), 'comision_apertura' => $value('0'), 'renta_mensual' => $value('1100'), 'vacancia' => $value('5'),
            'ibi' => $value('450'), 'comunidad' => $value('720'), 'seguro' => $value('250'), 'mantenimiento' => $value('600'), 'gestion_alquiler' => $value('0'),
            'crecimiento_renta' => $value('2'), 'crecimiento_gastos' => $value('2'), 'anos_tenencia' => $value('10'), 'precio_reventa' => $value('220000'),
            'gastos_venta' => $value('3'), 'tasa_descuento' => $value('6')];
        StudyFlow::update($study, $this->analyst, array_replace_recursive((array) $study->definicion, ['inversion' => ['entradas' => $inputs, 'objetivo' => ['metrica' => 'tir', 'valor' => '8']]]));
        StudyFlow::calculate($study->fresh(), $this->analyst);
        $study->refresh();
        $analysis = (array) data_get($study->resultado, 'inversion', []);
        $this->check('empieza con los escenarios estándar del motor como valores por defecto', $standard);
        $this->check('inversión calculada: rentabilidad bruta exacta, escenarios, sensibilidad y precio máximo', $study->estado === 'para_revisar'
            && round((float) data_get($analysis, 'base.metricas.rentabilidad_bruta.valor'), 4) === round(1100 * 12 / 180000, 4)
            && array_key_exists('tir', (array) data_get($analysis, 'escenarios.resumen')) && count((array) ($analysis['sensibilidad'] ?? [])) === 3
            && filled(data_get($analysis, 'precio_maximo.estado')), json_encode([$study->estado, $study->faltas]));
        $this->check('cada entrada conserva su procedencia (dato verificado frente a hipótesis)', data_get($analysis, 'base.entradas.precio_compra.procedencia') === 'dato_verificado'
            && data_get($analysis, 'base.entradas.renta_mensual.procedencia') === 'hipotesis_usuario');

        return $study;
    }

    /** 7. Validation by the «responsable»: the figure stays, the study is locked, the history reads it. */
    private function validation(Study $russafa, ?Study $investment): void
    {
        $this->info('7. Validación por el responsable');
        $this->check('quien no tiene «inteligencia.validar» no puede validar', $this->throws(fn () => StudyFlow::validate($russafa->fresh(), $this->plain), AuthorizationException::class));
        StudyFlow::validate($russafa->fresh(), $this->manager);
        $russafa->refresh();
        $this->check('validado por el responsable, con el valor en resultado.valor', $russafa->estado === 'validado' && (int) $russafa->validado_por === $this->manager->id
            && is_numeric(data_get($russafa->resultado, 'valor')) && data_get($russafa->resultado, 'valor') === data_get($russafa->resultado, 'valoracion.resultado.valor_redondeado'));
        $this->check('un estudio validado no se puede cambiar (se hace una versión nueva)', $this->throws(fn () => StudyFlow::update($russafa, $this->analyst, (array) $russafa->definicion, 'Otro título'), Throwable::class)
            && StudyFlow::newVersion($russafa, $this->analyst)->version === 2);
        $this->check('el histórico propio lee el valor validado', rescue(fn (): array => ValuationLinks::deviations($this->team->id), null, false) !== null);
        if ($investment !== null) {
            StudyFlow::validate($investment->fresh(), $this->manager);
            $this->check('inversión validada por el responsable', $investment->fresh()->estado === 'validado');
        }
    }

    /** 8. Client documents without the Lystos comparable and the shared link (block 5, #226). */
    private function documents(Study $russafa): void
    {
        $this->info('8. Informe, dosier y enlace compartido');
        if (! class_exists(StudyReport::class)) {
            $this->pending[] = 'documentos y enlace (bloque 5, PR #226 sin fusionar)';
            StudyFlow::share($russafa->fresh(), $this->analyst);
            $this->check('compartir pasa el estudio validado a «compartido» (sin el bloque 5, solo el estado)', $russafa->fresh()->estado === 'compartido');

            return;
        }
        $lystos = fn (array $rows): int => collect($rows)->filter(fn (array $r): bool => str_contains(Str::lower(Str::ascii(json_encode($r, JSON_UNESCAPED_UNICODE) ?: '')), 'lystos'))->count();
        $team = StudyReport::from($russafa->fresh(), 'informe_valoracion', 'es', StudyReport::TEAM);
        $this->check('versión del equipo: el comparable de Lystos no cuenta (excluido del valor)', $lystos($team->included) === 0, (string) $lystos($team->included));
        foreach (['informe_valoracion', 'dosier_propietario'] as $document) {
            $client = StudyReport::from($russafa->fresh(), $document, 'es', StudyReport::THIRD_PARTY);
            $pdf = StudyPdf::render($client);
            $this->check("{$document} para el cliente: sin el comparable de Lystos y con el mismo valor", $client->withheld === 1 && $lystos($client->included) === 0
                && str_starts_with($pdf, '%PDF') && data_get($client->r, 'cifras.central') == data_get($russafa->fresh()->resultado, 'valor'),
                json_encode(['retirados' => $client->withheld, 'lystos' => $lystos($client->included)]));
        }
        $offers = fn (StudyReport $r): mixed => data_get(collect((array) data_get($r->r, 'mercado.indicadores', []))->first(fn (array $i): bool => str_contains((string) $i['nombre'], 'oferta activa')), 'valor');
        $client = StudyReport::from($russafa->fresh(), 'informe_valoracion', 'es', StudyReport::THIRD_PARTY);
        $this->check('indicadores: ya calculados sin el comparable de Lystos, iguales para el equipo y para el cliente', is_numeric($offers($team)) && $offers($client) == $offers($team)
            && $client->r['mercado']['indicadores'] == $team->r['mercado']['indicadores'], json_encode(['equipo' => $offers($team), 'cliente' => $offers($client)]));

        $link = StudyLinks::prepare($russafa->fresh(), 'informe_valoracion', 'es', $this->analyst);
        $approved = StudyLinks::approve($link, $this->analyst, reviewed: true);
        $code = basename((string) parse_url($approved['url'], PHP_URL_PATH));
        auth()->guard('web')->logout();
        $page = $this->get($approved['url'], null);
        $this->check('enlace compartido: abre sin sesión, sin Lystos, y el estudio queda «compartido»', $page->getStatusCode() === 200
            && ! str_contains(Str::lower((string) $page->getContent()), 'lystos') && $russafa->fresh()->estado === 'compartido' && (int) $approved['link']->comparables_retirados === 1,
            $page->getStatusCode().' '.$russafa->fresh()->estado);
        StudyLinks::revoke($approved['link'], $this->analyst);
        $this->check('enlace revocado: deja de abrirse', in_array($this->get($approved['url'], null)->getStatusCode(), [404, 410], true));
    }

    /** 9. The AI analyst with a SIMULATED provider: a query into a definition, a comment that may only cite known figures. */
    private function analyst(Study $russafa): void
    {
        $this->info('9. Analista de IA (proveedor simulado)');
        $value = (int) data_get($russafa->fresh()->resultado, 'valor');
        $fake = new class() implements TextCompleter
        {
            /** @var list<string> */
            public array $answers = [];

            /** @var list<string> */
            public array $sent = [];

            public ?string $missing = null;

            public function complete(string $task, string $system, string $user): array
            {
                $this->sent[] = $user;

                return ['content' => array_shift($this->answers) ?? '{}', 'model' => 'simulado/modelo-ficticio', 'usage' => ['entrada' => 100, 'salida' => 30, 'coste' => 0.001]];
            }

            public function missingConfiguration(): ?string
            {
                return $this->missing;
            }
        };
        app()->instance(TextCompleter::class, $fake);
        $runsBefore = AiRun::query()->where('team_id', $this->team->id)->count();

        $fake->answers = [(string) json_encode(['operacion' => 'venta', 'tipologia' => 'piso', 'municipio' => 'Gandia', 'dormitorios_min' => 3, 'precio_max' => 180000, 'preguntas' => []])];
        $proposal = StudyAnalyst::make()->propose('Pisos en venta en Gandia de 3 dormitorios hasta 180.000 €; avisa a ana.ficticia@example.test', $this->analyst, $this->team->id);
        $this->check('consulta en lenguaje natural → definición del estudio (municipio por INE, filtros)', $proposal->origen === 'ia'
            && $proposal->definicion['municipioIne'] === '46131' && ($proposal->definicion['filtros']['precio_max'] ?? null) == 180000, json_encode($proposal->definicion));
        $this->check('a la IA no le llegan datos de contacto', ! str_contains(implode(' ', $fake->sent), 'ana.ficticia@example.test'));

        $template = 'Texto automático ficticio de la valoración.';
        $fake->answers = ['El valor estimado es de '.number_format($value, 0, ',', '.').' €.', 'El valor estimado es de 999.999 €.'];
        $good = StudyAnalyst::make()->explain((array) $russafa->fresh()->resultado, $template, $this->analyst, $this->team->id);
        $made = StudyAnalyst::make()->explain((array) $russafa->fresh()->resultado, $template, $this->analyst, $this->team->id);
        $this->check('comentario de la IA con cifras del resultado: se usa', $good->origen === 'ia', $good->texto);
        $this->check('comentario con una cifra inventada: se descarta y sale el texto automático', $made->origen === 'plantilla' && $made->texto === $template);

        $fake->missing = 'Sin clave de IA (simulado).';
        $none = StudyAnalyst::make()->propose('Pisos en Gandia', $this->analyst, $this->team->id);
        $this->check('sin IA: lo dice y deja el formulario', $none->origen === 'formulario' && str_contains((string) $none->aviso, 'Sin clave'));
        $this->check('cada llamada queda auditada sin textos (clarto_ai_runs)', AiRun::query()->where('team_id', $this->team->id)->count() - $runsBefore === 4);

        // Inside the studies: «Pregunta al analista» fills the market, «Explicar con IA» comments the stored figures.
        $this->info('9b. El analista dentro de los estudios (proveedor simulado)');
        $fake->missing = null;
        $question = 'pisos de 3 habitaciones en Russafa vendidos en el último año';
        $fake->answers = [(string) json_encode(['operacion' => 'venta', 'tipologia' => 'piso', 'barrio' => 'Russafa', 'dormitorios_min' => 3, 'dormitorios_max' => 3, 'preguntas' => []])];
        $out = StudyAssistant::propose($question, $this->analyst, $this->team->id);
        $this->check('«Pregunta al analista»: barrio, tipología, dormitorios y periodo en el mercado del estudio; pregunta el municipio en vez de inventarlo',
            $out['origen'] === 'ia' && ($out['definicion']['ambito'] ?? null) === 'barrio' && $out['definicion']['municipio_ine'] === null
            && ($out['definicion']['filtros']['desde'] ?? null) === now()->subYear()->toDateString() && str_contains(implode(' ', $out['preguntas']), 'municipio'), json_encode($out));
        $asked = StudyFlow::start('mercado', $this->team->id, $this->analyst, null, [...$out['definicion'], 'municipio_ine' => '46250']);
        StudyAssistant::logProposal($asked, $out, $this->analyst);
        $this->check('al aceptarlo (con el municipio corregido) se crea el estudio y su historial dice de qué consulta salió', data_get($asked->definicion, 'barrio') === 'Russafa'
            && StudyChange::query()->where('study_id', $asked->id)->where('accion', 'ia')->first()?->despues['consulta'] === $question);

        $closed = $russafa->fresh();
        $before = [$closed->estado, $closed->resultado];
        $fake->answers = ['El valor estimado es de '.number_format($value, 0, ',', '.').' €.', 'Según Idealista, el valor es de '.number_format($value, 0, ',', '.').' €.'];
        $draft = StudyAssistant::explain($closed, $this->analyst);
        $this->check('«Explicar con IA» en el estudio validado: queda en el historial como texto de IA y el valor validado no cambia', $draft->origen === 'ia'
            && StudyAssistant::latestExplanation($closed)?->despues['texto'] === $draft->texto && [$russafa->fresh()->estado, $russafa->fresh()->resultado] === $before, $draft->texto);
        $this->check('a la IA no le llega el nombre de ningún proveedor de pago', ! preg_match(StudyAssistant::PAID, (string) end($fake->sent)));
        $this->check('una explicación que nombra un proveedor de pago se descarta', StudyAssistant::explain($closed, $this->analyst)->origen === 'plantilla');
        $fake->missing = 'Sin clave de IA (simulado).';
        $this->check('sin IA: aviso claro y el estudio sigue a mano', StudyAssistant::explain($closed, $this->analyst)->motivo === 'Sin clave de IA (simulado).'
            && StudyAssistant::propose($question, $this->analyst, $this->team->id)['origen'] === 'formulario');
        $this->check('otra empresa no pide explicaciones de este estudio', $this->throws(fn () => StudyAssistant::explain($closed, $this->outsider), AuthorizationException::class));
        $create = $this->get("/admin/{$this->team->id}/inteligencia/estudios/nuevo", $this->analyst);
        $screen = $this->get("/admin/{$this->team->id}/inteligencia/estudios/{$russafa->id}", $this->analyst);
        $this->check('pantallas: «Pregunta al analista» al crear; «Explicar con IA» y el texto marcado como IA en el estudio',
            str_contains((string) $create->getContent(), 'Pregunta al analista') && str_contains((string) $screen->getContent(), 'Explicar con IA')
            && str_contains((string) $screen->getContent(), 'Texto generado por IA'), $this->describe($create).' | '.$this->describe($screen));
        app()->forgetInstance(TextCompleter::class);
    }

    /** 10. Permissions: without «inteligencia.*» nothing is seen; another company sees nothing of the first. */
    private function permissions(Study $russafa, Study $sagunto): void
    {
        $this->info('10. Permisos y separación entre empresas');
        $a = $this->team->id;
        $list = $this->get("/admin/{$a}/inteligencia/estudios", $this->analyst);
        $this->check('analista: ve la lista de estudios de su empresa', $list->getStatusCode() === 200 && str_contains((string) $list->getContent(), 'Carrer Ficticio de Sueca'), $this->describe($list));
        $this->check('analista: abre un estudio y la pantalla de comparables', $this->get("/admin/{$a}/inteligencia/estudios/{$sagunto->id}", $this->analyst)->getStatusCode() === 200
            && $this->get("/admin/{$a}/inteligencia/comparables", $this->analyst)->getStatusCode() === 200);
        $file = $this->get("/admin/{$a}/properties/{$russafa->property_id}/edit", $this->analyst);
        $this->check('analista: abre la ficha del inmueble (con su sección «Inteligencia»); no puede borrarlo', $file->getStatusCode() === 200
            && str_contains((string) $file->getContent(), 'Inteligencia') && ! $this->analyst->can('delete', Property::query()->find($russafa->property_id)), $this->describe($file));
        $plain = array_map(fn (string $path): Response => $this->get("/admin/{$a}/inteligencia/{$path}", $this->plain), ['estudios', "estudios/{$sagunto->id}", 'comparables']);
        $this->check('sin «inteligencia.*»: ni lista, ni estudio, ni comparables', collect($plain)->every(fn (Response $r): bool => $this->denied($r)),
            implode(' | ', array_map(fn (Response $r): string => $this->describe($r), $plain)));
        $this->check('sin «inteligencia.*»: no puede empezar estudios ni dar de alta comparables', $this->throws(fn () => StudyFlow::start('mercado', $a, $this->plain), AuthorizationException::class)
            && $this->throws(fn () => ManualComparables::create(['tipo' => 'oferta', 'precio' => 1, 'superficie' => 1, 'fecha' => now()->toDateString(), 'fuente' => 'x'], $a, $this->plain), AuthorizationException::class));

        $b = $this->otherTeam->id;
        $cross = [$this->get("/admin/{$a}/inteligencia/estudios", $this->outsider), $this->get("/admin/{$a}/inteligencia/estudios/{$russafa->id}", $this->outsider),
            $this->get("/admin/{$b}/inteligencia/estudios/{$russafa->id}", $this->outsider)];
        $this->check('otra empresa: no entra en la primera ni ve sus estudios por enlace directo', collect($cross)->every(fn (Response $r): bool => $this->denied($r))
            && Study::query()->visibleTo($this->outsider)->where('team_id', $a)->doesntExist(), implode(' | ', array_map(fn (Response $r): string => $this->describe($r), $cross)));
        $theirs = $this->get("/admin/{$b}/inteligencia/comparables", $this->outsider);
        $this->check('otra empresa: sus comparables no muestran los de la primera', $theirs->getStatusCode() === 200 && ! str_contains((string) $theirs->getContent(), "Portal Ficticio {$this->tag}"),
            $this->describe($theirs));
        $study = StudyFlow::start('mercado', $b, $this->outsider, null, ['ambito' => 'codigo_postal', 'codigo_postal' => '46520', 'municipio_ine' => '46220']);
        StudyFlow::calculate($study, $this->outsider);
        $mine = Transaction::query()->where('team_id', $a)->pluck('id');
        $this->check('otra empresa: su estudio del Puerto de Sagunto no usa el MVI ni los comparables de la primera', $study->items()->whereIn('transaction_id', $mine)->doesntExist()
            && $study->fresh()->estado === 'datos_insuficientes', json_encode([$study->fresh()->estado]));
        $this->check('otra empresa: no puede dar de alta comparables en la primera', $this->throws(fn () => ManualComparables::create(['tipo' => 'oferta', 'precio' => 1, 'superficie' => 1,
            'fecha' => now()->toDateString(), 'fuente' => 'x'], $a, $this->outsider), AuthorizationException::class));
    }

    /** @param list<string> $roles */
    private function user(string $name, ?Team $team, array $roles): User
    {
        $user = User::withoutEvents(fn () => User::query()->forceCreate(['name' => $name, 'email' => 'inteligencia-'.Str::lower(Str::random(10)).'@example.test',
            'password' => bcrypt(Str::random(32)), 'locale' => 'es', 'email_verified_at' => now(), 'current_team_id' => $team?->id]));
        if ($team === null) {
            return $user;
        }
        DB::table('team_user')->insert(['team_id' => $team->id, 'user_id' => $user->id, 'role' => 'editor', 'created_at' => now(), 'updated_at' => now()]);
        foreach ($roles as $role) {
            $roleId = DB::table('roles')->where(['team_id' => $team->id, 'name' => $role, 'guard_name' => 'web'])->value('id')
                ?? DB::table('roles')->insertGetId(['team_id' => $team->id, 'name' => $role, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('model_has_roles')->insert(['role_id' => $roleId, 'model_type' => $user->getMorphClass(), 'model_id' => $user->id, 'team_id' => $team->id]);
        }

        return $user->fresh();
    }

    private function property(string $title, string $address, string $postcode, float $lat, float $lng, int $price, int $m2): Property
    {
        return Property::query()->create(['team_id' => $this->team->id, 'created_by' => $this->analyst->id, 'title' => $title, 'address' => $address, 'postal_code' => $postcode,
            'latitude' => $lat, 'longitude' => $lng, 'property_type' => 'apartment', 'status' => 'available', 'deal_type' => 'sale', 'price' => $price, 'area_sqft' => $m2,
            'bedrooms' => 3, 'bathrooms' => 2]);
    }

    /** A GET through the HTTP kernel as $user (null = without a session), as a real request. */
    private function get(string $uri, ?User $user): Response
    {
        app('session.store')->flush();   // each request its own session, as two people would (Filament ties a session to one password hash)
        $user !== null ? auth()->guard('web')->setUser($user) : auth()->guard('web')->forgetUser();
        $request = Request::create($uri, 'GET', server: ['HTTP_ACCEPT_LANGUAGE' => 'es-ES']);
        $request->setUserResolver(fn ($guard = null) => auth()->guard($guard === 'sanctum' ? 'web' : $guard)->user());
        app()->forgetInstance(NavigationManager::class);
        try {
            return app(Kernel::class)->handle($request);
        } finally {
            Filament::setCurrentPanel(Filament::getPanel('admin'));
        }
    }

    /** Refused (403/404), or sent away from «Inteligencia» (Filament redirects a page the user may not open). */
    private function denied(Response $r): bool
    {
        return in_array($r->getStatusCode(), [403, 404], true)
            || ($r->isRedirection() && ! str_contains((string) $r->headers->get('Location'), '/inteligencia'));
    }

    private function describe(Response $r): string
    {
        return $r->getStatusCode().' '.$r->headers->get('Location').' '.mb_substr(trim((string) preg_replace('/\s+/', ' ', strip_tags((string) $r->getContent()))), 0, 200);
    }

    /** @param class-string<Throwable> $class */
    private function throws(callable $fn, string $class): bool
    {
        try {
            $fn();
        } catch (Throwable $e) {
            return $e instanceof $class;
        }

        return false;
    }

    private function check(string $label, bool $ok, string $detail = ''): void
    {
        $ok ? $this->pass++ : $this->fail++;
        $this->line(($ok ? 'PASS  ' : 'FAIL  ').$label.(! $ok && $detail !== '' ? '  ['.$detail.']' : ''));
    }
}
