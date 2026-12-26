<?php

use App\Capture\Agenda;
use App\Capture\Campaigns;
use App\Capture\CaptureAccess;
use App\Capture\CaptureException;
use App\Capture\Clock;
use App\Capture\Closers;
use App\Capture\Engine;
use App\Capture\Funnel;
use App\Capture\Ghl;
use App\Capture\Inbound;
use App\Capture\Ingest;
use App\Capture\Metrics;
use App\Capture\Models\Appointment;
use App\Capture\Models\Campaign;
use App\Capture\Models\Closer;
use App\Capture\Models\Event;
use App\Capture\Models\Line;
use App\Capture\Models\Message;
use App\Capture\Models\Opportunity;
use App\Capture\Models\Service;
use App\Capture\Models\Settings;
use App\Capture\Models\Text;
use App\Capture\PrivateSetup;
use App\Casafari\Models\Area;
use App\Casafari\Models\Call;
use App\Casafari\Models\Lead;
use App\Casafari\Models\Zone;
use App\Casafari\Period;
use App\Casafari\PrivateSellers;
use App\Filament\Capture\AgentPage;
use App\Filament\Capture\AreasPage;
use App\Filament\Capture\CampaignsPage;
use App\Filament\Capture\CaptureTask;
use App\Filament\Capture\FunnelPage;
use App\Filament\Capture\IntegrationsPage;
use App\Filament\Capture\OpportunityPage;
use App\Filament\Capture\ProfilesPage;
use App\Filament\Capture\ServicesTable;
use App\Filament\Capture\SettingsPage;
use App\Filament\Capture\StatsPage;
use App\Filament\Capture\SummaryPage;
use App\Filament\Capture\TeamPage;
use App\Filament\Capture\TextsPage;
use App\Intelligence\IntelligenceAccess;
use App\Models\User;
use App\Models\WhatsAppLine;
use App\Owners\OwnerIntakes;
use App\SearchRequests\SearchRequest;
use App\Signing\SignatureRequest;
use App\WhatsApp\WhatsApp;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\RealEstate\Parties\Models\Party;
use Livewire\Livewire;
use Tests\Feature\Intelligence\Ai\SimulatedCompleter;

const CAPTURE_SCREENS = [SummaryPage::class, FunnelPage::class, StatsPage::class, CampaignsPage::class, TextsPage::class, ProfilesPage::class, AreasPage::class, TeamPage::class, AgentPage::class, IntegrationsPage::class, SettingsPage::class];

function captureUser(Team $team, string $role): User
{
    $user = User::factory()->create();
    $roleId = DB::table('roles')->where('team_id', $team->id)->where('name', $role)->value('id')
        ?? DB::table('roles')->insertGetId(['team_id' => $team->id, 'name' => $role, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('model_has_roles')->insertOrIgnore(['role_id' => $roleId, 'model_type' => $user->getMorphClass(), 'model_id' => $user->id, 'team_id' => $team->id]);
    $team->users()->syncWithoutDetaching([$user->id => ['role' => 'editor']]);
    $user->forceFill(['current_team_id' => $team->id])->save();

    return $user->fresh();
}

/** WhatsApp and GoHighLevel, invented. Anything else, CASAFARI above all, makes the test fail. */
function fakeCapture(array $extra = []): void
{
    $n = 0;
    Http::fake([
        'https://waha.prueba/api/sendText' => function () use (&$n) {
            return Http::response(['id' => 'mensaje-'.(++$n)]);
        },
        'https://waha.prueba/api/sessions/*' => Http::response(['name' => 'captacion-1', 'status' => 'WORKING', 'me' => ['id' => '34600000099@c.us', 'pushName' => 'Captación']]),
        ...$extra,
    ]);
}

/** @return list<string> what went out by WhatsApp */
function captureSent(): array
{
    return Http::recorded(fn (Request $r): bool => str_ends_with($r->url(), '/api/sendText'))->map(fn (array $pair): string => (string) $pair[0]['text'])->values()->all();
}

function captureReason(Closure $work): ?string
{
    try {
        $work();
    } catch (CaptureException $e) {
        return $e->reason;
    }

    return null;
}

beforeEach(function () {
    app()->setLocale('es');
    Carbon::setTestNow(Carbon::parse('2027-01-12 11:00', 'Europe/Madrid')->utc());   // a Tuesday, within hours
    Http::preventStrayRequests();
    config(['services.casafari.key' => 'cf_sk_ficticia_1234', 'whatsapp.url' => 'https://waha.prueba', 'modules.enabled' => ['clarto-captacion-automatizada']]);
    $this->team = Team::factory()->create(['user_id' => User::factory()->create()->id]);
    IntelligenceAccess::ensureTeamRoles($this->team->id, newCompany: true);
    CaptureAccess::grantToRoles($this->team->id);
    $this->admin = captureUser($this->team, 'admin');
    $this->sales = captureUser($this->team, 'staff');
    $this->actingAs($this->admin);
    setPermissionsTeamId($this->team->id);
    Filament::setCurrentPanel('admin');
    Filament::setTenant($this->team, isQuiet: true);
    $this->zone = Zone::query()->create(['team_id' => $this->team->id, 'location_id' => 77, 'nombre' => 'Sagunto', 'operacion' => 'sale']);
    $this->area = Area::query()->create(['team_id' => $this->team->id, 'nombre' => 'Zona ficticia', 'municipios' => ['46220', '46082'], 'activa' => true]);
    $n = 0;
    $this->lead = function (array $a = []) use (&$n): Lead {
        $n++;
        $phone = array_key_exists('telefono', $a) ? $a['telefono'] : '60000000'.$n;

        return Lead::query()->create(['team_id' => $this->team->id, 'zone_id' => $this->zone->id, 'psl_id' => 'psl_'.$n, 'operacion' => 'sale', 'tipo' => 'apartment', 'titulo' => 'Piso ficticio '.$n, 'portal' => 'Portal ficticio', 'url' => 'https://portal.example/'.$n, 'visto_en' => now()->subDays(2)->toDateString(),
            'precio' => 100000, 'superficie' => 80, 'dormitorios' => 3, 'nombre' => 'Persona Ficticia', 'telefono' => $phone, 'telefono_hash' => PrivateSellers::phoneHash($phone), 'ciudad' => 'Sagunto', 'ine' => '46220', 'estado' => 'nuevo', 'borrar_en' => now()->addYear()->toDateString(), ...Arr::except($a, 'telefono')]);
    };
    $this->settings = fn (array $values = []): Settings => Settings::forTeam($this->team->id)->put(['analisis' => true, ...$values]);
    $this->of = fn (Lead $lead): Opportunity => Opportunity::query()->where('lead_id', $lead->id)->sole();
    // Everything ready to write for real: invented texts, a linked number and a campaign in use.
    $this->real = function (array $values = [], array $campaign = []): Campaign {
        $settings = ($this->settings)(['comunicacion' => true, 'simulacion' => false, 'privacidad_url' => 'https://ejemplo.es/privacidad', 'pie_inicial' => 'Datos: {enlace_privacidad}. Responde BAJA y no te escribimos más.', ...$values]);
        foreach (['inicial' => 'Hola, {nombre}: texto de prueba sobre {inmueble}.', 'seguimiento' => 'Segundo texto de prueba.', 'cita' => 'Cita: {fecha_cita}, {modalidad}.', 'recordatorio' => 'Recuerda: {fecha_cita}.'] as $stage => $body) {
            Text::draft(['team_id' => $this->team->id, 'etapa' => $stage, 'cuerpo' => $body])->approve();
        }
        Line::forTeam($this->team->id)->forceFill(['status' => 'WORKING', 'status_at' => now(), 'phone' => '+34600000099'])->save();
        $campaign = Campaign::query()->create(['team_id' => $this->team->id, 'nombre' => 'Campaña ficticia', 'perfiles' => ['nuevo', 'antiguo', 'bajada'], 'dias' => $settings->get('dias'), 'ventanas' => $settings->get('ventanas'), 'seguimiento_dias' => 3, ...$campaign]);
        Campaigns::activate($campaign);

        return $campaign;
    };
    $this->closer = fn (User $user, array $a = []): Closer => Closer::query()->create(['team_id' => $this->team->id, 'user_id' => $user->id, 'papel' => 'principal', 'capacidad' => 30, 'activo' => true, ...$a]);
    // An owner who asked for information.
    $this->allowed = function (array $lead = []): Opportunity {
        $row = ($this->lead)($lead);
        Ingest::run(Settings::forTeam($this->team->id));
        $on = ($this->of)($row);
        Funnel::grant($on, 'llamada', 'Lo pidió por teléfono el 12/01');

        return $on->refresh();
    };
    $this->writes = fn (string $body, string $phone = '34600000001', string $id = 'in-1'): string => WhatsApp::handleEvent(['event' => 'message', 'session' => 'captacion-'.$this->team->id, 'payload' => ['id' => $id, 'from' => $phone.'@c.us', 'body' => $body, 'fromMe' => false]], 'evento-'.$id);
});

afterEach(fn () => Carbon::setTestNow());

it('is off, in simulation and closed to everybody until it is turned on', function () {
    config(['modules.enabled' => []]);
    ($this->lead)();
    foreach (CAPTURE_SCREENS as $screen) {
        expect($screen::canAccess())->toBeFalse();
    }
    expect(CaptureTask::canView())->toBeFalse();

    config(['modules.enabled' => ['clarto-captacion-automatizada']]);
    Engine::tick();
    $settings = Settings::forTeam($this->team->id);
    expect(Opportunity::query()->count())->toBe(0)->and($settings->get('simulacion'))->toBeTrue()->and(Arr::only(Settings::DEFAULTS, Settings::SWITCHES))->each->toBeFalse();
});

it('classifies what CASAFARI already brought, once, without asking it for anything', function () {
    $new = ($this->lead)();
    $old = ($this->lead)(['visto_en' => now()->subDays(120)->toDateString()]);
    $drop = ($this->lead)(['visto_en' => now()->subDays(40)->toDateString(), 'precio' => 90000, 'precio_antes' => 100000]);
    $again = ($this->lead)(['visto_en' => now()->subDays(60)->toDateString()]);
    ($this->lead)(['visto_en' => now()->subDays(3)->toDateString(), 'duplicado_de' => $again->id, 'telefono' => $again->telefono]);
    $wanted = ($this->lead)(['tipo' => 'penthouse', 'precio' => 150000]);
    SearchRequest::query()->create(['team_id' => $this->team->id, 'title' => 'Ático ficticio', 'operation' => 'compra', 'property_type' => 'atico', 'municipality' => 'Sagunto', 'budget_max' => 160000, 'bedrooms_min' => 2, 'status' => 'abierta', 'respond_by' => now()->addMonth()->toDateString()]);
    $rent = ($this->lead)(['operacion' => 'rent']);
    ($this->settings)();
    $calls = Call::query()->count();

    Engine::tick();
    Engine::tick();

    $profile = fn (Lead $lead): array => ($this->of)($lead)->only(['estado', 'perfil']);
    expect($profile($new))->toBe(['estado' => 'elegible', 'perfil' => 'nuevo'])
        ->and($profile($old))->toBe(['estado' => 'elegible', 'perfil' => 'antiguo'])
        ->and($profile($drop))->toBe(['estado' => 'elegible', 'perfil' => 'bajada'])
        ->and($profile($again))->toBe(['estado' => 'elegible', 'perfil' => 'republicado'])
        ->and($profile($wanted))->toBe(['estado' => 'elegible', 'perfil' => 'demanda'])
        ->and(Opportunity::query()->where('lead_id', $rent->id)->exists())->toBeFalse()
        ->and(Opportunity::query()->count())->toBe(5)
        ->and(Event::query()->where('motivo', 'llega_de_casafari')->count())->toBe(5)
        ->and(Call::query()->count())->toBe($calls);
    Http::assertNothingSent();
});

it('goes on with the others when one advert is damaged', function () {
    $bad = ($this->lead)();
    $good = ($this->lead)();
    DB::table('clarto_casafari_leads')->where('id', $bad->id)->update(['nombre' => 'sin cifrar']);
    ($this->settings)();
    Engine::tick();
    expect(($this->of)($good)->estado)->toBe('elegible')->and(($this->of)($bad)->estado)->toBe('detectado')
        ->and(Event::query()->where('tipo', 'error')->pluck('motivo')->all())->toBe(['DecryptException']);
});

it('leaves out agencies, other places and whoever asks agencies to stay away, and gives the doubtful to a person', function () {
    $agency = ($this->lead)(['nombre' => 'Inmobiliaria Ficticia']);
    $far = ($this->lead)(['ine' => '28079', 'ciudad' => 'Madrid']);
    $unknown = ($this->lead)(['ine' => null, 'ciudad' => null]);
    $opposed = ($this->lead)(['titulo' => 'Piso céntrico. ABSTENERSE AGENCIAS']);
    $doubt = ($this->lead)(['titulo' => 'Piso con agencia o sin ella']);
    $many = array_map(fn (): Lead => ($this->lead)(['telefono' => '600000050']), range(1, 4));
    ($this->settings)();
    Engine::tick();

    expect(($this->of)($agency)->only(['estado', 'motivo']))->toBe(['estado' => 'descartado', 'motivo' => 'agencia'])
        ->and(($this->of)($far)->only(['estado', 'motivo']))->toBe(['estado' => 'descartado', 'motivo' => 'fuera_de_zona'])
        ->and(($this->of)($unknown)->only(['estado', 'motivo']))->toBe(['estado' => 'clasificado', 'motivo' => 'zona_desconocida'])
        ->and(($this->of)($opposed)->only(['estado', 'motivo', 'perfil']))->toBe(['estado' => 'clasificado', 'motivo' => 'oposicion_agencias', 'perfil' => 'rechaza_agencias'])
        ->and(($this->of)($doubt)->only(['estado', 'motivo', 'revision']))->toBe(['estado' => 'clasificado', 'motivo' => 'posible_agencia', 'revision' => true])
        ->and(($this->of)($many[0])->motivo)->toBe('varios_anuncios');

    // The opposed one: no by-hand way in, and a permission only when it is the owner who asks afterwards.
    $on = ($this->of)($opposed);
    expect(Funnel::options($on))->toBe(['descartado', 'baja'])
        ->and(captureReason(fn () => Funnel::grant($on, 'llamada', 'Lo dijo por teléfono')))->toBe('oposicion_agencias');
    Funnel::grant($on->refresh(), 'solicitud', 'Rellenó el formulario de la web', reversed: true);
    expect($on->refresh()->estado)->toBe('autorizado');

    Livewire::test(OpportunityPage::class, ['oportunidad' => ($this->of)($doubt)->id])->callAction('revisar', ['particular' => true])->assertHasNoActionErrors();
    expect(($this->of)($doubt)->only(['estado', 'revision']))->toBe(['estado' => 'elegible', 'revision' => false]);
    ($this->settings)(['limite_diario' => 5]);   // a new version classifies again and keeps what the person said
    Engine::tick();
    expect(($this->of)($doubt)->estado)->toBe('elegible');
});

it('shares them out by area, with a substitute, and nobody is written to without permission', function () {
    fakeCapture();
    ($this->real)();
    $other = captureUser($this->team, 'staff');
    ($this->closer)($this->sales, ['zonas' => [$this->area->id], 'capacidad' => 1]);
    ($this->closer)($other, ['papel' => 'suplente']);
    $first = ($this->lead)();
    $second = ($this->lead)();
    Engine::tick();

    expect(($this->of)($first)->only(['estado', 'responsable_id']))->toBe(['estado' => 'pendiente_permiso', 'responsable_id' => $this->sales->id])
        ->and(($this->of)($second)->responsable_id)->toBe($other->id)
        ->and($this->sales->notifications()->count())->toBe(1)
        ->and(Message::query()->count())->toBe(0)->and(captureSent())->toBe([]);

    // Each one sees only theirs.
    $this->actingAs($this->sales);
    expect(CaptureAccess::limit(Opportunity::query(), $this->sales, $this->team->id)->pluck('lead_id')->all())->toBe([$first->id])
        ->and(CampaignsPage::canAccess())->toBeFalse()->and(SettingsPage::canAccess())->toBeFalse()->and(SummaryPage::canAccess())->toBeFalse()->and(FunnelPage::canAccess())->toBeTrue();
    Livewire::test(FunnelPage::class)->assertOk()->assertSee(($this->of)($first)->reference())->assertDontSee(($this->of)($second)->reference());
    Livewire::test(OpportunityPage::class, ['oportunidad' => ($this->of)($second)->id])->assertNotFound();
});

it('writes to whoever allowed it, once, with the approved version, follows up once and closes', function () {
    fakeCapture();
    ($this->real)();
    $on = ($this->allowed)();
    Engine::tick();
    Engine::tick();

    expect(captureSent())->toBe(["Hola, Persona: texto de prueba sobre Piso ficticio 1.\n\nDatos: https://ejemplo.es/privacidad. Responde BAJA y no te escribimos más."])
        ->and($on->refresh()->estado)->toBe('contactado')->and($on->lead->estado)->toBe('contactado');
    $followUp = Message::query()->where('etapa', 'seguimiento')->sole();
    expect($followUp->enviar_en->timezone('Europe/Madrid')->format('Y-m-d H:i'))->toBe('2027-01-15 11:00');

    // A correction reaches what has not gone out yet.
    Text::draft(['team_id' => $this->team->id, 'etapa' => 'seguimiento', 'cuerpo' => 'Segundo texto, corregido.'])->approve();
    Carbon::setTestNow(Carbon::parse('2027-01-15 11:05', 'Europe/Madrid')->utc());
    Line::query()->update(['status_at' => now()]);
    Engine::tick();
    expect(captureSent()[1])->toBe('Segundo texto, corregido.')->and($followUp->refresh()->text->version)->toBe(2);

    Carbon::setTestNow(Carbon::parse('2027-01-21 11:00', 'Europe/Madrid')->utc());
    Engine::tick();
    expect(captureSent())->toHaveCount(2)->and($on->refresh()->only(['estado', 'motivo']))->toBe(['estado' => 'perdido', 'motivo' => 'sin_respuesta']);
});

it('holds a message back out of hours, on a holiday, over the limit, stopped, paused or without its number', function () {
    fakeCapture();
    $campaign = ($this->real)(['limite_diario' => 1]);
    $first = ($this->allowed)();
    $second = ($this->allowed)();
    Carbon::setTestNow(Carbon::parse('2027-01-12 21:00', 'Europe/Madrid')->utc());
    Engine::tick();
    expect(captureSent())->toBe([])->and(Message::query()->first()->enviar_en->timezone('Europe/Madrid')->format('Y-m-d H:i'))->toBe('2027-01-13 10:00');

    Carbon::setTestNow(Carbon::parse('2027-01-13 10:05', 'Europe/Madrid')->utc());
    Settings::forTeam($this->team->id)->stop('Prueba');
    Engine::tick();
    expect(captureSent())->toBe([]);
    Settings::forTeam($this->team->id)->resume();

    Line::query()->update(['status_at' => now(), 'suspendida_en' => now()]);
    Engine::tick();
    expect(captureSent())->toBe([])->and(Message::query()->first()->only(['estado', 'motivo']))->toBe(['estado' => 'pendiente', 'motivo' => 'linea_no_disponible']);

    Line::query()->update(['suspendida_en' => null]);
    Engine::tick();
    expect(captureSent())->toHaveCount(1)->and(Message::query()->where('opportunity_id', $second->id)->sole()->only(['estado', 'motivo']))->toBe(['estado' => 'pendiente', 'motivo' => 'limite_diario']);

    Campaigns::halt($campaign->refresh(), 'pausada');
    expect(Message::query()->where('estado', 'pendiente')->count())->toBe(0);
    Campaigns::activate($campaign);
    Engine::tick();
    expect(Message::query()->where('opportunity_id', $second->id)->sole()->estado)->toBe('pendiente')->and($first->refresh()->estado)->toBe('contactado');

    // Holidays and the change of hour (28/03/2027).
    $windows = [['desde' => '10:00', 'hasta' => '13:30']];
    expect(Clock::next(Carbon::parse('2027-01-05 20:00', 'Europe/Madrid'), [1, 2, 3, 4, 5], $windows)->timezone('Europe/Madrid')->format('Y-m-d H:i'))->toBe('2027-01-07 10:00')
        ->and(Clock::next(Carbon::parse('2027-03-26 20:00', 'Europe/Madrid'), [1, 2, 3, 4, 5, 6, 7], $windows)->utc()->format('Y-m-d H:i'))->toBe('2027-03-27 09:00')
        ->and(Clock::next(Carbon::parse('2027-03-27 20:00', 'Europe/Madrid'), [1, 2, 3, 4, 5, 6, 7], $windows)->utc()->format('Y-m-d H:i'))->toBe('2027-03-28 08:00');
});

it('does the whole way in simulation without anything leaving, and starts again when it is for real', function () {
    fakeCapture();
    ($this->real)(['simulacion' => true]);
    $on = ($this->allowed)();
    Engine::tick();
    expect(captureSent())->toBe([])->and(Message::query()->sole()->estado)->toBe('simulado')->and($on->refresh()->estado)->toBe('autorizado');
    Http::assertNothingSent();

    Settings::forTeam($this->team->id)->put(['simulacion' => false]);
    Engine::tick();
    expect(captureSent())->toHaveCount(1)->and($on->refresh()->estado)->toBe('contactado');
});

it('stops at once when the owner says so, everywhere and for good', function (string $words) {
    fakeCapture();
    ($this->real)();
    $on = ($this->allowed)();
    $twin = ($this->lead)(['telefono' => $on->phone()]);
    Engine::tick();
    expect(Message::query()->where('estado', 'pendiente')->count())->toBe(1);

    expect(($this->writes)($words))->toBe('procesado')->and(($this->writes)($words))->toBe('duplicado');
    $on->refresh();
    expect($on->only(['estado', 'lead_id', 'permiso_en']))->toBe(['estado' => 'baja', 'lead_id' => null, 'permiso_en' => null])
        ->and(Opportunity::query()->where('estado', 'baja')->count())->toBe(2)
        ->and(Lead::query()->whereKey([$twin->id])->exists())->toBeFalse()
        ->and(DB::table('clarto_whatsapp_optouts')->where('phone', '+34600000001')->exists())->toBeTrue()
        ->and(DB::table('clarto_casafari_objections')->count())->toBeGreaterThan(0)
        ->and(Message::query()->where('estado', 'pendiente')->count())->toBe(0)->and(Message::query()->whereNotNull('cuerpo')->count())->toBe(0);

    // Not even by hand, and writing again wakes nothing up.
    $test = fn () => Funnel::add($this->team->id, ['telefono' => '600000001', 'nombre' => 'Otra vez'], $this->admin);
    expect(captureReason(fn () => Funnel::grant($test(), 'escrito', 'Lo pidió por escrito')))->toBe('baja');
    ($this->writes)('Hola', id: 'in-2');
    Engine::tick();
    expect(captureSent())->toHaveCount(1)->and(Event::query()->where('motivo', 'escribe_tras_baja')->count())->toBe(1);
})->with(['BAJA', 'No me contactéis más, por favor']);

it('an answer ends what was going to be sent by itself, and a person carries on', function () {
    fakeCapture();
    ($this->real)();
    ($this->closer)($this->sales);
    $on = ($this->allowed)();
    Closers::assign($on);
    Engine::tick();
    ($this->writes)('Hola, ¿qué ofrecéis?');
    expect($on->refresh()->estado)->toBe('conversacion')->and(Message::query()->where('etapa', 'seguimiento')->sole()->only(['estado', 'motivo']))->toBe(['estado' => 'cancelado', 'motivo' => 'ha_respondido']);

    $this->actingAs($this->sales);
    $page = Livewire::test(OpportunityPage::class, ['oportunidad' => $on->id])->assertSee('¿qué ofrecéis?')
        ->callAction('escribir', ['cuerpo' => 'Te llamo mañana, {nombre}.'])->assertHasNoActionErrors();
    expect(captureSent()[1])->toBe('Te llamo mañana, Persona.');
    $page->callAction('mover', ['estado' => 'cualificado', 'motivo' => 'Quiere vender'])->assertHasNoActionErrors();
    expect($on->refresh()->estado)->toBe('cualificado')->and(Event::query()->where('a', 'cualificado')->sole()->only(['de', 'motivo', 'user_id']))->toBe(['de' => 'conversacion', 'motivo' => 'Quiere vender', 'user_id' => $this->sales->id]);

    // Somebody who writes first has asked for it: they get in and may be answered, but no campaign writes to them.
    ($this->writes)('Quiero vender mi piso', '34600000077', 'in-9');
    Engine::tick();
    expect(Opportunity::query()->where('origen', 'entrante')->sole()->only(['estado', 'permiso_origen']))->toBe(['estado' => 'conversacion', 'permiso_origen' => 'solicitud'])->and(captureSent())->toHaveCount(2);
});

it('never has the same owner in two sequences', function () {
    fakeCapture();
    ($this->real)();
    $a = ($this->allowed)(['telefono' => '600000060']);
    $b = ($this->allowed)(['telefono' => '600000060']);
    Engine::tick();
    Engine::tick();
    expect(captureSent())->toHaveCount(1)->and([$a->refresh()->estado, $b->refresh()->estado])->toBe(['contactado', 'autorizado']);
});

it('never writes a first message twice, whatever the campaign, nor when it is not known whether it arrived', function () {
    fakeCapture();
    $first = ($this->real)();
    $second = $first->fresh()->replicate()->fill(['nombre' => 'Otra ficticia']);
    $second->save();
    $on = ($this->allowed)();
    Carbon::setTestNow(Carbon::parse('2027-01-12 21:00', 'Europe/Madrid')->utc());
    $first->forceFill(['estado' => 'borrador'])->save();
    Engine::tick();
    $first->forceFill(['estado' => 'activa'])->save();
    Engine::tick();
    expect(Message::query()->sole()->campaign_id)->toBe($second->id);
    // Out of hours it waited; somebody forces the other one in: only one goes.
    Message::query()->create(['team_id' => $this->team->id, 'opportunity_id' => $on->id, 'campaign_id' => $first->id, 'etapa' => 'inicial', 'clave' => 'inicial:'.$first->id.':'.$on->id, 'enviar_en' => now()]);
    Carbon::setTestNow(Carbon::parse('2027-01-13 11:00', 'Europe/Madrid')->utc());
    Engine::tick();
    Engine::tick();
    expect(captureSent())->toHaveCount(1)->and($on->refresh()->estado)->toBe('contactado');

    $doubt = ($this->allowed)();
    Message::query()->create(['team_id' => $this->team->id, 'opportunity_id' => $doubt->id, 'campaign_id' => $first->id, 'etapa' => 'inicial', 'clave' => 'inicial:'.$first->id.':'.$doubt->id, 'estado' => 'error', 'motivo' => 'sin_confirmar', 'enviar_en' => now()]);
    Campaigns::halt($first, 'pausada');
    Engine::tick();
    expect(captureSent())->toHaveCount(1)->and($doubt->messages()->count())->toBe(1);
});

it('takes up again what never went out, and not what the owner or the team ended', function () {
    fakeCapture();
    ($this->real)();
    $on = ($this->allowed)();
    Carbon::setTestNow(Carbon::parse('2027-01-12 21:00', 'Europe/Madrid')->utc());
    Engine::tick();
    Funnel::withdraw($on, 'Se lo piensa');
    expect($on->messages()->sole()->motivo)->toBe('sin_permiso');
    Funnel::grant($on->refresh(), 'llamada', 'Vuelve a decir que sí por teléfono');
    $other = ($this->allowed)();
    Engine::tick();
    expect($on->messages()->sole()->estado)->toBe('pendiente');

    // A colleague notes on CASAFARI's list that they said no; the legal notice disappears.
    $other->lead->forceFill(['estado' => 'descartado', 'motivo' => 'no_quiere'])->save();
    Settings::forTeam($this->team->id)->put(['pie_inicial' => 'Sin instrucciones']);
    Carbon::setTestNow(Carbon::parse('2027-01-13 11:00', 'Europe/Madrid')->utc());
    Engine::tick();
    expect(captureSent())->toBe([])->and($on->messages()->sole()->only(['estado', 'motivo']))->toBe(['estado' => 'pendiente', 'motivo' => 'pie_incompleto'])
        ->and($other->messages()->sole()->only(['estado', 'motivo']))->toBe(['estado' => 'cancelado', 'motivo' => 'descartado_equipo']);
});

it('knows an opt-out in other words, from whoever came without an advert, and when WhatsApp hides the number', function () {
    foreach (['Baja por favor', 'BAJA, gracias', 'Quiero darme de baja', 'Hola, dadme de baja ya', 'Stop', 'Me doy de baja'] as $yes) {
        expect(Inbound::isOptOut($yes))->toBeTrue($yes);
    }
    foreach (['Es una planta baja', '¿Baja el precio?', 'Estoy de baja, llámame mañana', 'Quiero vender una planta baja', 'Hola'] as $no) {
        expect(Inbound::isOptOut($no))->toBeFalse($no);
    }
    fakeCapture(['https://waha.prueba/api/*/lids/*' => Http::response([], 404)]);
    ($this->real)();
    $advert = ($this->lead)(['telefono' => '600000071']);
    $byHand = Funnel::add($this->team->id, ['telefono' => '600000071', 'nombre' => 'Ficticia'], $this->admin);
    ($this->writes)('Baja por favor', '34600000071');
    expect($byHand->refresh()->estado)->toBe('baja')->and(Lead::query()->whereKey($advert->id)->exists())->toBeFalse();
    Engine::tick();
    expect(Opportunity::query()->where('estado', '!=', 'baja')->count())->toBe(0);

    // Objected on CASAFARI's own screen: the one added by hand is not written to either.
    $twin = ($this->allowed)(['telefono' => '600000072']);
    $mate = Opportunity::query()->create(['team_id' => $this->team->id, 'origen' => 'manual', 'telefono' => '+34600000072', 'telefono_hash' => $twin->telefono_hash, 'perfil' => 'nuevo', 'estado' => 'autorizado', 'permiso_en' => now()]);
    PrivateSellers::object($twin->lead);
    expect($mate->refusal())->toBe('baja')->and(captureReason(fn () => Funnel::add($this->team->id, ['telefono' => '600000072', 'nombre' => 'Ficticia'], $this->admin)))->toBe('baja');

    $hidden = fn (string $body, string $id): string => WhatsApp::handleEvent(['event' => 'message', 'session' => 'captacion-'.$this->team->id, 'payload' => ['id' => $id, 'from' => '999@lid', 'body' => $body, 'fromMe' => false]], 'evento-'.$id);
    $hidden('Hola', 'lid-1');
    expect(Line::forTeam($this->team->id)->ready())->toBeTrue();
    $hidden('BAJA', 'lid-2');
    expect(Line::forTeam($this->team->id)->suspendida_motivo)->toBe('baja_sin_identificar');
});

it('suspends its number when WhatsApp refuses or disconnects it and never uses another', function () {
    fakeCapture(['https://waha.prueba/api/sendText' => Http::response(['error' => 'no'], 500)]);
    WhatsAppLine::query()->forceCreate(['team_id' => $this->team->id, 'session' => 'default', 'status' => 'WORKING', 'phone' => '+34600000098']);
    ($this->real)();
    foreach (range(1, 4) as $i) {
        ($this->allowed)();
    }
    Engine::tick();
    Engine::tick();
    $line = Line::forTeam($this->team->id);
    expect($line->suspendida_motivo)->toBe('fallos_seguidos')->and($line->ready())->toBeFalse()
        ->and(Http::recorded(fn (Request $r): bool => str_ends_with($r->url(), '/sendText') && $r['session'] !== $line->session))->toBeEmpty()
        ->and(Message::query()->where('estado', 'error')->count())->toBe(3)->and($this->admin->notifications()->count())->toBeGreaterThan(0);

    $line->resume();
    WhatsApp::handleEvent(['event' => 'session.status', 'session' => $line->session, 'payload' => ['status' => 'FAILED']], 'estado-1');
    expect($line->refresh()->suspendida_motivo)->toBe('linea_desconectada');
    $line->resume();
    $line->applyStatus('WORKING', ['id' => '34600000098@c.us']);   // the company's own number
    expect($line->suspendida_motivo)->toBe('numero_de_otra_linea');
    expect($line->sharesNumber())->toBeTrue();
    $line->applyStatus('WORKING', ['id' => '34600000099@c.us']);   // the right one is linked: it can be taken up again
    expect($line->sharesNumber())->toBeFalse()->and($line->ready())->toBeFalse();
});

it('gives appointments in free hours, one at a time, with their reminders', function () {
    fakeCapture();
    ($this->real)();
    $closer = ($this->closer)($this->sales);
    $on = ($this->allowed)();
    $other = ($this->allowed)();
    $slots = Agenda::slots($closer, 'llamada');
    expect($slots[0]->format('Y-m-d H:i'))->toBe('2027-01-12 12:00');
    $at = Carbon::parse('2027-01-14 12:00', 'Europe/Madrid');
    $appointment = Agenda::book($on, $this->sales->id, 'llamada', $at);
    expect((int) $appointment->empieza_en->diffInMinutes($appointment->termina_en))->toBe(15)->and($on->refresh()->estado)->toBe('cita')
        ->and(captureReason(fn () => Agenda::book($other, $this->sales->id, 'videollamada', $at)))->toBe('hueco_ocupado')
        ->and(Message::query()->where('etapa', 'recordatorio')->orderBy('enviar_en')->get()->map(fn (Message $m): string => $m->enviar_en->timezone('Europe/Madrid')->format('d H:i'))->all())->toBe(['13 12:00', '14 11:00']);
    Engine::tick();
    expect(captureSent())->toContain('Cita: jueves, 14 de enero de 2027 12:00, llamada.');

    Agenda::book($on, $this->sales->id, 'videollamada', $at->copy()->addDay(), 'https://ejemplo.es/cita');
    expect($appointment->refresh()->estado)->toBe('reprogramada')->and(Appointment::query()->where('estado', 'confirmada')->count())->toBe(1);
    Agenda::close(Appointment::query()->where('estado', 'confirmada')->sole(), 'cancelada', 'No puede');
    expect($on->refresh()->estado)->toBe('cita_cancelada')->and(Message::query()->where('etapa', 'recordatorio')->where('estado', 'pendiente')->count())->toBe(0);
    // Monday first thing: the day before is a Sunday, so that one goes on Saturday evening; the other, that same morning.
    Agenda::book($other, $this->sales->id, 'llamada', Carbon::parse('2027-01-18 10:00', 'Europe/Madrid'));
    expect($other->messages()->where('etapa', 'recordatorio')->orderBy('enviar_en')->get()->map(fn (Message $m): string => $m->enviar_en->timezone('Europe/Madrid')->format('d H:i'))->all())->toBe(['16 20:15', '18 09:00']);
    $closer->update(['ausente_hasta' => '2027-01-31']);
    expect(Agenda::slots($closer->refresh(), 'llamada'))->toBe([]);
});

/** An invented GoHighLevel that remembers what it is told: contacts, opportunities and appointments. */
function fakeGhl(): stdClass
{
    $ghl = (object) ['calls' => [], 'opportunities' => [], 'contact' => [], 'events' => []];
    fakeCapture(['https://services.leadconnectorhq.com/*' => function (Request $r) use ($ghl) {
        $path = (string) parse_url($r->url(), PHP_URL_PATH);
        $id = basename($path);
        $ghl->calls[] = [$r->method(), $path, $r->data()];
        if (str_starts_with($path, '/opportunities/') && ! in_array($id, ['opportunities', 'search', 'pipelines'], true)) {
            if (! isset($ghl->opportunities[$id])) {
                return Http::response(['message' => 'Not found'], 404);
            }
            $r->method() === 'PUT' && $ghl->opportunities[$id] = [...$ghl->opportunities[$id], ...$r->data()];

            return Http::response(['opportunity' => $ghl->opportunities[$id]]);
        }
        if ($path === '/opportunities/' && $r->method() === 'POST') {
            $id = 'oportunidad-'.(count($ghl->opportunities) + 1);
            $ghl->opportunities[$id] = [...$r->data(), 'id' => $id];

            return Http::response(['opportunity' => $ghl->opportunities[$id]]);
        }
        if ($path === '/contacts/contactoFicticio' && $r->method() === 'PUT' && isset($r->data()['customFields'])) {
            $fields = array_column($r->data()['customFields'], 'fieldValue', 'id') + array_column($ghl->contact['customFields'] ?? [], 'value', 'id');
            $ghl->contact = ['customFields' => collect($fields)->filter()->map(fn (string $value, string $id): array => ['id' => $id, 'value' => $value])->values()->all()];
        }

        return Http::response(match (true) {
            $id === 'upsert' => ['contact' => ['id' => 'contactoFicticio']],
            $id === 'customFields' => ['customFields' => [['id' => 'campoResultado', 'fieldKey' => 'contact.captacion_resultado'], ['id' => 'campoFicha', 'fieldKey' => 'contact.captacion_ficha'], ['id' => 'campoResumen', 'fieldKey' => 'contact.captacion_resumen'], ['id' => 'campoInteres', 'fieldKey' => 'contact.captacion_interes']]],
            $id === 'search' => ['opportunities' => array_values($ghl->opportunities), 'meta' => []],
            $id === 'pipelines' => ['pipelines' => [['id' => 'embudoFicticio', 'name' => 'Captación', 'stages' => collect(['Autorizado', 'Contactado', 'Conversación', 'Cualificado', 'Cita concertada', 'Cita cancelada', 'Negociación', 'Captado', 'Perdido'])->map(fn (string $name): array => ['id' => 'fase-'.$name, 'name' => $name])->all()]]],
            $path === '/contacts/contactoFicticio/appointments' => ['events' => $ghl->events],
            $path === '/contacts/contactoFicticio' => ['contact' => ['id' => 'contactoFicticio', ...$ghl->contact]],
            default => [],
        });
    }]);
    config(['ghl.token' => 'ficticio', 'ghl.location_id' => 'ubicacionFicticia', 'ghl.pipeline_id' => 'embudoDeEncargos', 'ghl.webhook_secret' => 'secreto-ficticio']);

    return $ghl;
}

const CAPTURE_GHL = ['ghl' => true, 'ghl_pipeline' => 'embudoFicticio', 'ghl_etapas' => ['autorizado' => 'f-autorizado', 'contactado' => 'f-contactado', 'conversacion' => 'f-conversacion', 'cualificado' => 'f-cualificado', 'cita' => 'f-cita', 'cita_cancelada' => 'f-cancelada', 'negociacion' => 'f-negociacion', 'captado' => 'f-captado', 'perdido' => 'f-perdido']];

it('takes to GoHighLevel only whoever allowed it, in its own pipeline, and nothing while it is off', function () {
    $ghl = fakeGhl();
    ($this->real)();
    ($this->closer)($this->sales, ['calendario_llamada' => 'calendarioFicticio']);
    ($this->lead)();
    $on = ($this->allowed)();
    Engine::tick();
    expect($ghl->calls)->toBe([]);

    // Without a stage for each state it is not turned on: the two could say different things.
    Settings::forTeam($this->team->id)->put([...CAPTURE_GHL, 'ghl_etapas' => ['contactado' => 'f-contactado']]);
    Engine::tick();
    expect($ghl->calls)->toBe([])->and(Ghl::missing(Settings::forTeam($this->team->id)))->toBe('ghl_sin_fases');

    Settings::forTeam($this->team->id)->put(CAPTURE_GHL);
    $writes = fn (): int => collect($ghl->calls)->where(0, '!=', 'GET')->count();
    Engine::tick();
    $before = $writes();
    Engine::tick();
    expect($writes())->toBe($before)->and($on->refresh()->only(['ghl_contact_id', 'ghl_opportunity_id']))->toBe(['ghl_contact_id' => 'contactoFicticio', 'ghl_opportunity_id' => 'oportunidad-1'])
        ->and(collect($ghl->calls)->where(1, '/contacts/upsert'))->toHaveCount(1)
        ->and($ghl->opportunities['oportunidad-1'])->toMatchArray(['pipelineId' => 'embudoFicticio', 'pipelineStageId' => 'f-contactado', 'status' => 'open'])
        ->and(json_encode($ghl->calls))->not->toContain('Piso ficticio')
        ->and(json_encode(collect($ghl->calls)->where(0, 'POST')->values()))->not->toContain('captacion-particulares-agente');

    // Its agent talks only while everything is on: a stop silences it at once.
    Settings::forTeam($this->team->id)->put(['ia_ghl' => true, 'ia_aislamiento' => 'Probado el 12/01']);
    Engine::tick();
    expect($on->refresh()->ghl_agente)->toBeTrue();
    Settings::forTeam($this->team->id)->stop('Prueba');
    expect($on->refresh()->ghl_agente)->toBeFalse();
    Settings::forTeam($this->team->id)->resume();
    Settings::forTeam($this->team->id)->put(['ia_ghl' => false]);

    $tell = fn (array $body, string $key = 'secreto-ficticio') => $this->postJson(route('ghl.captacion'), $body, ['X-Clarto-Webhook-Secret' => $key]);
    $tell(['evento' => 'baja', 'contact_id' => 'contactoFicticio'], 'otro')->assertUnauthorized();
    $tell(['evento' => 'inventado', 'contact_id' => 'contactoFicticio'])->assertUnprocessable();
    $ghl->events = [['id' => 'citaDeOtro', 'calendarId' => 'calendarioDeOtroEquipo', 'appoinmentStatus' => 'confirmed', 'startTime' => '2027-01-14 09:00:00'], ['id' => 'citaFicticia', 'calendarId' => 'calendarioFicticio', 'appoinmentStatus' => 'confirmed', 'startTime' => '2027-01-14 12:00:00']];
    $tell(['evento' => 'cita', 'contact_id' => 'contactoFicticio', 'cita_id' => 'citaFicticia'])->assertOk();
    $tell(['evento' => 'cita', 'contact_id' => 'contactoFicticio', 'cita_id' => 'citaFicticia'])->assertOk();
    $appointment = Appointment::query()->sole();
    expect($appointment->only(['ghl_event_id', 'modalidad', 'user_id']))->toBe(['ghl_event_id' => 'citaFicticia', 'modalidad' => 'llamada', 'user_id' => $this->sales->id])
        ->and($appointment->empieza_en->timezone('Europe/Madrid')->format('d H:i'))->toBe('14 12:00')
        ->and($on->refresh()->estado)->toBe('cita')->and(Message::query()->whereIn('etapa', ['cita', 'recordatorio'])->pluck('etapa')->all())->toBe(['recordatorio', 'recordatorio']);

    // Another time there: its reminders move with it.
    $ghl->events[1]['startTime'] = '2027-01-15 12:00:00';
    $tell(['evento' => 'cita', 'contact_id' => 'contactoFicticio', 'cita_id' => 'citaFicticia'])->assertOk();
    expect(Message::query()->where('etapa', 'recordatorio')->where('estado', 'pendiente')->orderBy('enviar_en')->get()->map(fn (Message $m): string => $m->enviar_en->timezone('Europe/Madrid')->format('d H:i'))->all())->toBe(['14 12:00', '15 11:00']);

    // An opt-out counts with the module off too, and is told back.
    config(['modules.enabled' => []]);
    $tell(['evento' => 'humano', 'contact_id' => 'contactoFicticio'])->assertForbidden();
    $tell(['evento' => 'baja', 'contact_id' => 'contactoFicticio'])->assertOk();
    expect($on->refresh()->only(['estado', 'ghl_baja_pendiente']))->toBe(['estado' => 'baja', 'ghl_baja_pendiente' => true]);
    config(['modules.enabled' => ['clarto-captacion-automatizada']]);
    Engine::tick();
    expect($on->refresh()->ghl_baja_pendiente)->toBeFalse()->and($ghl->contact)->toBe(['customFields' => []])->and(collect($ghl->calls)->contains(fn (array $c): bool => isset($c[2]['dndSettings'])))->toBeTrue()
        ->and($ghl->opportunities['oportunidad-1'])->toMatchArray(['pipelineStageId' => 'f-perdido', 'status' => 'lost']);
});

it('keeps both funnels in the same place, whichever side it is moved from', function () {
    $ghl = fakeGhl();
    ($this->real)(CAPTURE_GHL);
    $on = ($this->allowed)();
    $there = fn (): array => Arr::only($ghl->opportunities[$on->refresh()->ghl_opportunity_id], ['pipelineStageId', 'status']);
    $drag = function (array $to) use ($ghl, $on): void {
        $ghl->opportunities[$on->refresh()->ghl_opportunity_id] = [...$ghl->opportunities[$on->ghl_opportunity_id], ...$to];
        Engine::tick();
    };
    expect($there())->toBe(['pipelineStageId' => 'f-autorizado', 'status' => 'open']);   // at once, without waiting for the round
    Engine::tick();
    expect($there())->toBe(['pipelineStageId' => 'f-contactado', 'status' => 'open']);

    // Here, and there at once.
    Funnel::move($on, 'conversacion', 'Ha llamado');
    expect($there()['pipelineStageId'])->toBe('f-conversacion');

    // There, and here on the next round.
    $drag(['pipelineStageId' => 'f-cualificado']);
    expect($on->refresh()->only(['estado', 'motivo']))->toBe(['estado' => 'cualificado', 'motivo' => 'movida_en_ghl'])->and($there()['pipelineStageId'])->toBe('f-cualificado');

    // Where it makes no sense (an appointment nobody has booked): put back.
    $drag(['pipelineStageId' => 'f-cita']);
    expect($on->refresh()->estado)->toBe('cualificado')->and($there()['pipelineStageId'])->toBe('f-cualificado')->and(Event::query()->where('motivo', 'ghl_devuelta')->count())->toBe(1);

    // Both at the same time: what was done here counts.
    Opportunity::query()->whereKey($on->id)->update(['estado' => 'negociacion']);
    $drag(['pipelineStageId' => 'f-conversacion']);
    expect($on->refresh()->estado)->toBe('negociacion')->and($there()['pipelineStageId'])->toBe('f-negociacion');

    // Given up there, and back when the owner writes, even if somebody had deleted it.
    $drag(['status' => 'lost']);
    expect($on->refresh()->estado)->toBe('perdido')->and($there())->toBe(['pipelineStageId' => 'f-perdido', 'status' => 'lost']);
    unset($ghl->opportunities[$on->ghl_opportunity_id]);
    ($this->writes)('Me lo he pensado mejor');
    expect($on->refresh()->estado)->toBe('conversacion')->and($there())->toBe(['pipelineStageId' => 'f-conversacion', 'status' => 'open']);

    // What has no stage there is closed there, and stays so.
    Funnel::move($on, 'descartado', 'No es suyo');
    expect($there())->toBe(['pipelineStageId' => 'f-perdido', 'status' => 'lost']);
    $drag(['pipelineStageId' => 'f-cualificado', 'status' => 'open']);
    expect($on->refresh()->estado)->toBe('descartado')->and($there()['status'])->toBe('lost');
});

it('goes from the first message to the signed mandate without anybody moving it', function () {
    $ghl = fakeGhl();
    ($this->real)([...CAPTURE_GHL, 'ia_ghl' => true, 'ia_aislamiento' => 'Probado con un contacto nuestro']);
    ($this->closer)($this->sales, ['calendario_llamada' => 'calendarioFicticio']);
    $on = ($this->allowed)();
    Engine::tick();
    ($this->writes)('Cuéntame más');
    expect($on->refresh()->only(['estado', 'ghl_agente']))->toBe(['estado' => 'conversacion', 'ghl_agente' => true]);

    // What the agent writes down in the contact, read once.
    $fields = fn (): array => array_column($ghl->contact['customFields'] ?? [], 'value', 'id');
    expect($fields()['campoFicha'])->toBe($on->sheet())->toContain('Municipio: ')->not->toContain('Piso ficticio');   // what is known, not the advert's words
    $ghl->contact['customFields'][] = ['id' => 'campoResultado', 'value' => 'interesado'];
    $ghl->contact['customFields'][] = ['id' => 'campoResumen', 'value' => "Motivación: se muda en primavera\nObjeciones: pagó mucho a una agencia"];
    Engine::tick();
    expect($on->refresh()->only(['estado', 'ghl_resumen']))->toBe(['estado' => 'cualificado', 'ghl_resumen' => "Motivación: se muda en primavera\nObjeciones: pagó mucho a una agencia"])->and($fields())->not->toHaveKeys(['campoResultado', 'campoResumen'])->toHaveKey('campoFicha');
    $ghl->contact['customFields'][] = ['id' => 'campoResumen', 'value' => "Motivación: se muda en marzo\nServicio adecuado: Standard"];   // completed later: nothing it said before is lost
    $ghl->contact['customFields'][] = ['id' => 'campoInteres', 'value' => 'alto'];
    $this->postJson(route('ghl.captacion'), ['evento' => 'lectura', 'contact_id' => 'contactoFicticio'], ['X-Clarto-Webhook-Secret' => 'secreto-ficticio'])->assertOk()->assertJson(['estado' => 'procesado']);   // told there: read without waiting
    expect($on->refresh()->analisis['interes'])->toBe('alto')->and($fields())->toHaveKey('campoFicha')->not->toHaveKeys(['campoInteres', 'campoResumen']);
    expect($on->ghl_resumen)->toBe("Motivación: se muda en marzo\nObjeciones: pagó mucho a una agencia\nServicio adecuado: Standard");

    // The appointment it books, the change of time and the one after, with only one alive.
    $ghl->events = [['id' => 'cita-1', 'calendarId' => 'calendarioFicticio', 'appoinmentStatus' => 'confirmed', 'startTime' => '2027-01-13 12:00:00', 'endTime' => '2027-01-13 12:15:00', 'dateAdded' => '2027-01-12T10:00:00Z']];
    Engine::tick();
    expect($on->refresh()->estado)->toBe('cita')->and($this->sales->notifications()->where('data->title', __('captacion.avisos.cita'))->count())->toBe(1);
    $this->actingAs($this->sales)->get(OpportunityPage::getUrl(['oportunidad' => $on->id], panel: 'admin', tenant: $this->team))->assertOk()->assertSee('Motivación: se muda en marzo');
    $ghl->events[] = ['id' => 'cita-2', 'calendarId' => 'calendarioFicticio', 'appoinmentStatus' => 'confirmed', 'startTime' => '2027-01-14 12:00:00', 'endTime' => '2027-01-14 12:15:00', 'dateAdded' => '2027-01-12T10:05:00Z'];
    Engine::tick();
    expect(Appointment::query()->orderBy('id')->pluck('estado', 'ghl_event_id')->all())->toBe(['cita-1' => 'reprogramada', 'cita-2' => 'confirmada']);

    Carbon::setTestNow(Carbon::parse('2027-01-14 18:00', 'Europe/Madrid')->utc());
    Engine::tick();
    expect($on->refresh()->estado)->toBe('cita');   // still time to say they did not turn up
    Carbon::setTestNow(Carbon::parse('2027-01-15 13:00', 'Europe/Madrid')->utc());
    Engine::tick();
    expect($on->refresh()->only(['estado', 'ghl_agente']))->toBe(['estado' => 'negociacion', 'ghl_agente' => false])->and($ghl->opportunities[$on->ghl_opportunity_id]['pipelineStageId'])->toBe('f-negociacion');

    $party = Party::query()->create(['team_id' => $this->team->id, 'created_by' => $this->admin->id, 'type' => 'vendor', 'name' => 'Persona Ficticia', 'phone' => '+34 600 000 001']);
    Funnel::mandateSigned(new SignatureRequest(['team_id' => $this->team->id, 'party_id' => $party->id, 'template_key' => 'otro-documento']));
    expect($on->refresh()->estado)->toBe('negociacion');
    Funnel::mandateSigned(new SignatureRequest(['team_id' => $this->team->id, 'party_id' => $party->id, 'template_key' => OwnerIntakes::SALE_TEMPLATE_KEY]));
    expect($on->refresh()->only(['estado', 'motivo']))->toBe(['estado' => 'captado', 'motivo' => 'encargo_firmado'])->and($ghl->opportunities[$on->ghl_opportunity_id])->toMatchArray(['pipelineStageId' => 'f-captado', 'status' => 'won'])
        ->and(Event::query()->where('tipo', 'estado')->where('opportunity_id', $on->id)->orderBy('id')->pluck('a')->all())->toBe(['detectado', 'clasificado', 'elegible', 'autorizado', 'contactado', 'conversacion', 'cualificado', 'cita', 'negociacion', 'captado']);
});

it('drops what the agent finds is not for us, and tells somebody when GoHighLevel keeps failing', function () {
    $ghl = fakeGhl();
    ($this->real)(CAPTURE_GHL);
    ($this->closer)($this->sales);
    $on = ($this->allowed)();
    Engine::tick();
    ($this->writes)('Ya lo vendí');
    $ghl->contact['customFields'][] = ['id' => 'campoInteres', 'value' => 'no_elegible'];
    Engine::tick();
    expect($on->refresh()->only(['estado', 'motivo']))->toBe(['estado' => 'descartado', 'motivo' => 'no_elegible']);
    Engine::tick();   // closed there in the round that follows
    expect($ghl->opportunities[$on->ghl_opportunity_id]['status'])->toBe('lost');

    $on->forceFill(['estado' => 'conversacion', 'ghl_intentos' => 4, 'responsable_id' => $this->sales->id])->save();
    config(['ghl.api_url' => 'https://ghl-caido.invalid']);
    Http::fake(['ghl-caido.invalid/*' => Http::response([], 500)]);
    Engine::tick();
    expect($this->sales->notifications()->where('data->title', __('captacion.avisos.ghl_falla'))->count())->toBe(1);
});

it('closes by itself what nobody answers, and offers another time once to whoever missed theirs', function () {
    fakeCapture();
    ($this->real)();
    Text::draft(['team_id' => $this->team->id, 'etapa' => 'reagendar', 'cuerpo' => 'Texto de prueba para otra cita.'])->approve();
    ($this->closer)($this->sales);
    $on = ($this->allowed)();
    $waiting = ($this->lead)();
    Engine::tick();
    $waiting = ($this->of)($waiting);
    expect($waiting->estado)->toBe('pendiente_permiso');
    ($this->writes)('Dime');
    foreach (['2027-01-13 12:00', '2027-01-14 12:00'] as $at) {
        Agenda::close(Agenda::book($on->refresh(), $this->sales->id, 'llamada', Carbon::parse($at, 'Europe/Madrid')), 'no_presentado', 'No contestó');
        Engine::tick();
    }
    expect($on->refresh()->estado)->toBe('cita_cancelada')->and(array_count_values(captureSent())['Texto de prueba para otra cita.'])->toBe(1);

    Carbon::setTestNow(now()->addDays(6));
    Engine::tick();
    expect($on->refresh()->estado)->toBe('cita_cancelada');
    Carbon::setTestNow(now()->addDays(2));
    Engine::tick();
    expect($on->refresh()->only(['estado', 'motivo']))->toBe(['estado' => 'perdido', 'motivo' => 'plazo_vencido']);

    // What was off does not count: after a month stopped nobody is closed on the first round.
    Settings::forTeam($this->team->id)->stop('Vacaciones');
    Carbon::setTestNow(now()->addDays(40));
    Settings::forTeam($this->team->id)->resume();
    Engine::tick();
    expect($waiting->refresh()->estado)->toBe('pendiente_permiso');
    Carbon::setTestNow(now()->addDays(31));
    $waiting->lead->update(['visto_en' => now()->subDay()->toDateString()]);
    Engine::tick();
    expect($waiting->refresh()->estado)->toBe('descartado');
});

it('reads the answers with the AI, simulado, only when asked to and without any number', function () {
    fakeCapture();
    ($this->real)();
    ($this->closer)($this->sales);
    $ai = SimulatedCompleter::install(['Interesado.', 'no_interesado', 'cualquier otra cosa']);
    $on = ($this->allowed)();
    Engine::tick();
    ($this->writes)('Sí, llámame al 600000001');
    Engine::tick();
    expect($ai->calls)->toBe([])->and($on->refresh()->estado)->toBe('conversacion');

    Settings::forTeam($this->team->id)->put(['ia_respuestas' => true]);
    Engine::tick();
    Engine::tick();
    expect($ai->calls)->toHaveCount(1)->and($ai->calls[0]['user'])->toBe('Sí, llámame al #########')->and($on->refresh()->only(['estado', 'motivo']))->toBe(['estado' => 'cualificado', 'motivo' => 'lee_interesado']);
    ($this->writes)('Al final no, gracias', id: 'in-2');
    Engine::tick();
    expect($on->refresh()->estado)->toBe('perdido');
    ($this->writes)('Hola de nuevo', id: 'in-3');
    Engine::tick();
    expect($on->refresh()->estado)->toBe('conversacion')->and(Message::query()->where('direccion', 'in')->latest('id')->value('motivo'))->toBe('lee_duda');
});

it('pairs the stages of GoHighLevel by their name', function () {
    fakeGhl();
    Livewire::test(IntegrationsPage::class)->callAction(TestAction::make('leer')->schemaComponent(true, 'content'))->set('data.ghl_pipeline', 'embudoFicticio')
        ->assertSet('data.ghl_etapas.cita', 'fase-Cita concertada')->assertSet('data.ghl_etapas.captado', 'fase-Captado')->call('save')->assertHasNoFormErrors();
    expect(Ghl::missing(Settings::forTeam($this->team->id)))->toBeNull();
});

it('counts what happened and leaves our own tests out', function () {
    $on = Funnel::add($this->team->id, ['telefono' => '600000070', 'nombre' => 'Real', 'ine' => '46220'], $this->admin);
    Funnel::add($this->team->id, ['telefono' => '600000071', 'nombre' => 'Prueba', 'prueba' => true], $this->admin);
    foreach (['conversacion', 'negociacion', 'captado'] as $state) {
        Funnel::move($on, $state, 'Prueba de cifras');
    }
    $on->forceFill(['honorarios' => 1500])->save();
    $metrics = new Metrics($this->team->id, now()->subDay(), now()->addMinute());
    expect([$metrics->count('elegible'), $metrics->count('captado'), $metrics->fees()])->toBe([1, 1, 1500.0])
        ->and($metrics->by('zona'))->toBe([['nombre' => 'Zona ficticia', 'elegibles' => 1, 'contactados' => 0, 'conversaciones' => 1, 'citas' => 0, 'captados' => 1, 'tasa_citas' => null, 'conversion' => 100.0]])
        ->and([$metrics->rate('captado', 'conversacion'), $metrics->rate('cualificado', 'conversacion'), $metrics->rate('respuesta', 'contactado')])->toBe([100.0, 0.0, null])
        ->and(Metrics::euros(1234.5))->toBe('1.234,50 €')
        ->and($metrics->series('captado', Period::of('semana')))->toBe([0, 0, 0, 0, 0, 0, 1]);
    foreach (['detectados', 'coste', 'inventada'] as $measure) {
        Livewire::withQueryParams(['periodo' => 'fechas', 'desde' => '2027-01-01', 'hasta' => '2027-01-12', 'medida' => $measure, 'corte' => 'zona'])->test(StatsPage::class)->assertOk()->assertSee('Zona ficticia');
    }
    Livewire::test(StatsPage::class)->assertOk()->assertSee('1.500,00 €')->set('periodo', 'inventado')->assertOk();

    // An appointment with somebody we never wrote to is an appointment, but not one out of the contacted.
    Appointment::query()->create(['team_id' => $this->team->id, 'opportunity_id' => $on->id, 'user_id' => $this->sales->id, 'modalidad' => 'llamada', 'empieza_en' => now()->addDay(), 'termina_en' => now()->addDay()->addMinutes(15)]);
    Event::query()->create(['team_id' => $this->team->id, 'opportunity_id' => Funnel::add($this->team->id, ['telefono' => '600000072', 'nombre' => 'Otro', 'ine' => '46220'], $this->admin)->id, 'tipo' => 'estado', 'a' => 'contactado']);
    $metrics = new Metrics($this->team->id, now()->subDay(), now()->addMinute());
    $row = $metrics->by('zona')[0];
    expect([$row['contactados'], $row['citas'], $row['tasa_citas'], $metrics->rate('cita_concertada', 'contactado')])->toBe([1, 1, 0.0, 0.0]);
});

it('looks at any time step by step, against the one before it', function () {
    $week = Period::of('semana');
    expect([$week->from->toDateString(), $week->to->toDateString(), $week->step, count($week->starts)])->toBe(['2027-01-06', '2027-01-12', 'dia', 7])
        ->and([$week->previous()->from->toDateString(), $week->previous()->to->toDateString()])->toBe(['2026-12-30', '2027-01-05'])
        ->and([Period::of('ano')->step, count(Period::of('ano')->starts), count(Period::of('ano')->previous()->starts)])->toBe(['mes', 12, 12])
        ->and(Period::of('fechas', '2027-01-10', '2027-01-08')->from->toDateString())->toBe('2027-01-08')
        ->and([Period::of('inventado')->preset, Period::of('fechas', '2027-02-31')->preset])->toBe(['mes', 'mes'])
        // Half past eleven at night in UTC is already tomorrow in Madrid; what falls outside is left out.
        ->and($week->fill([['2027-01-11 23:30:00', 2], ['2027-01-06 09:00:00', 1], ['2027-01-13 10:00:00', 5], ['2027-01-01 10:00:00', 5]]))->toBe([1, 0, 0, 0, 0, 0, 2]);
});

it('opens on each card what it stands for, and on each step of the board only its own', function () {
    ($this->lead)();
    ($this->settings)();
    ($this->closer)($this->sales);
    Engine::tick();
    foreach (['incidencias', 'revision', 'permiso', 'citas', 'nuevos', 'mensajes', 'captados', 'actividad', 'inventado'] as $panel) {
        Livewire::withQueryParams(['panel' => $panel])->test(SummaryPage::class)->assertOk();
    }
    Livewire::test(SummaryPage::class)->set('panel', 'permiso')->assertSee('CAP-');
    // The list, in another tab, always has them all: what changes is the board.
    $seen = fn (string $phase): int => substr_count(Livewire::withQueryParams(['fase' => $phase])->test(FunnelPage::class)->assertOk()->html(), 'CAP-');
    expect($seen('permiso'))->toBeGreaterThan($seen('cierre'))->and($seen('inventada'))->toBe($seen('permiso'));
    Livewire::withQueryParams(['vista' => 'lista', 'filters' => ['estado' => ['values' => ['captado']]]])->test(FunnelPage::class)->assertCanNotSeeTableRecords(Opportunity::query()->get());
    $this->actingAs($this->sales);
    Livewire::test(FunnelPage::class)->assertOk()->assertDontSee('Por entrar');
});

it('brings back an advert that ran out of time only once it fits a profile', function () {
    $lead = ($this->lead)(['visto_en' => now()->subDays(20)->toDateString()]);
    ($this->settings)();
    Engine::tick();
    expect(($this->of)($lead)->only(['estado', 'perfil']))->toBe(['estado' => 'clasificado', 'perfil' => null]);
    Funnel::move(($this->of)($lead), 'descartado', 'plazo_vencido');
    Carbon::setTestNow(now()->addDay());
    Engine::tick();
    expect(($this->of)($lead)->estado)->toBe('descartado');
    Carbon::setTestNow(now()->addMinute());
    $lead->update(['precio' => 90000, 'precio_antes' => 100000]);
    Engine::tick();
    expect(($this->of)($lead)->only(['estado', 'perfil']))->toBe(['estado' => 'elegible', 'perfil' => 'bajada']);
});

it('does not count as attended an appointment nobody has confirmed, asks about it and lets it be put right', function () {
    fakeCapture();
    ($this->real)();
    ($this->closer)($this->sales);
    $on = ($this->allowed)();
    $appointment = Agenda::book($on, $this->sales->id, 'llamada', Carbon::parse('2027-01-13 12:00', 'Europe/Madrid'));
    $told = $this->sales->notifications()->count();
    Carbon::setTestNow(Carbon::parse('2027-01-15 12:30', 'Europe/Madrid')->utc());
    Engine::tick();
    $metrics = new Metrics($this->team->id, now()->subWeek(), now());
    expect($appointment->refresh()->guessed())->toBeTrue()->and($on->refresh()->estado)->toBe('negociacion')
        ->and([$metrics->count('cita_realizada'), $metrics->count('cita_sin_confirmar')])->toBe([0, 1])->and($this->sales->notifications()->count())->toBeGreaterThan($told);
    Agenda::close($appointment, 'no_presentado', 'No contestó');
    expect($appointment->refresh()->estado)->toBe('no_presentado')->and($on->refresh()->estado)->toBe('cita_cancelada');
    Agenda::close($appointment, 'realizada', 'Tarde');
    expect($appointment->refresh()->estado)->toBe('no_presentado');
});

it('does not tell anybody about a buyer who is no longer looking', function () {
    fakeCapture();
    SearchRequest::query()->create(['team_id' => $this->team->id, 'title' => 'Ático ficticio', 'operation' => 'compra', 'property_type' => 'atico', 'municipality' => 'Sagunto', 'budget_max' => 160000, 'bedrooms_min' => 2, 'status' => 'abierta', 'respond_by' => now()->addMonth()->toDateString()]);
    ($this->real)([], ['perfiles' => ['demanda']]);
    $on = ($this->allowed)(['tipo' => 'penthouse', 'precio' => 150000]);
    expect($on->perfil)->toBe('demanda');
    SearchRequest::query()->update(['status' => 'cerrada']);
    Engine::tick();
    expect($on->refresh()->perfil)->toBe('nuevo')->and(captureSent())->toHaveCount(1);
});

it('brings the private texts in as drafts, once, and refuses phones and unknown variables', function () {
    $file = ['servicios' => [['clave' => 'uno', 'nombre' => 'Servicio ficticio', 'comision' => 7.5]], 'perfiles' => ['nuevo' => ['servicio' => 'uno']], 'textos' => [['etapa' => 'inicial', 'perfil' => 'nuevo', 'cuerpo' => 'Texto ficticio para {nombre}.']], 'ajustes' => ['pie_inicial' => 'Responde BAJA. {enlace_privacidad}']];
    $page = Livewire::test(SettingsPage::class)->callAction('importar', ['json' => json_encode($file)])->assertHasNoActionErrors();
    $page->callAction('importar', ['json' => json_encode($file)]);
    expect(Text::query()->sole()->estado)->toBe('borrador')->and(Service::query()->sole()->activo)->toBeFalse()->and(Settings::forTeam($this->team->id)->get('perfiles')['nuevo']['servicio_id'])->toBe(Service::query()->value('id'));
    foreach (['Llama al 600 000 001', 'Hola {inventada}'] as $body) {
        expect(captureReason(fn () => PrivateSetup::load($this->team->id, json_encode(['textos' => [['etapa' => 'inicial', 'cuerpo' => $body]]]))))->not->toBeNull();
    }
    expect(captureReason(fn () => PrivateSetup::load($this->team->id, 'no es json')))->toBe('archivo_no_valido');
});

it('does everything from the panel, without touching the code', function () {
    fakeCapture();
    Livewire::test(SettingsPage::class)->fillForm(['analisis' => true, 'comunicacion' => true, 'privacidad_url' => 'https://ejemplo.es/privacidad', 'pie_inicial' => 'Responde BAJA. {enlace_privacidad}'])->call('save')->assertHasNoFormErrors();
    Livewire::test(SettingsPage::class)->fillForm(['ghl' => true])->call('save')->assertHasFormErrors(['ghl']);
    Livewire::test(ServicesTable::class)->assertOk();
    Livewire::test(ProfilesPage::class)->fillForm(['perfiles.nuevo.umbral' => 5])->call('save')->assertHasNoFormErrors();
    Livewire::test(AreasPage::class)->fillForm(['zonas' => [$this->area->id]])->call('save')->assertHasNoFormErrors();
    expect(Settings::forTeam($this->team->id)->get('perfiles')['nuevo']['umbral'])->toBe(5)->and(Settings::forTeam($this->team->id)->get('zonas'))->toBe([$this->area->id]);
    Livewire::test(TeamPage::class)->callAction(TestAction::make('nuevo')->table(), ['user_id' => $this->sales->id, 'papel' => 'principal', 'capacidad' => 10, 'activo' => true])->assertHasNoActionErrors();

    Livewire::test(CampaignsPage::class)->callAction('nueva', ['nombre' => 'Desde el panel', 'perfiles' => ['nuevo'], 'idioma' => 'es', 'dias' => [1, 2, 3, 4, 5], 'ventanas' => [['desde' => '10:00', 'hasta' => '13:30']], 'seguimiento_dias' => null])->assertHasNoActionErrors();
    $campaign = Campaign::query()->sole();
    expect($campaign->estado)->toBe('borrador')->and(captureReason(fn () => Campaigns::activate($campaign)))->toContain('Aprobar el texto');
    Livewire::test(TextsPage::class)->callAction('nuevo', ['etapa' => 'inicial', 'idioma' => 'es', 'cuerpo' => 'Texto de prueba.'])->assertHasNoActionErrors()
        ->callAction(TestAction::make('aprobar')->table(Text::query()->sole()));
    Livewire::test(CampaignsPage::class)->callAction(TestAction::make('activar')->table($campaign), ['leido' => true])->assertHasNoActionErrors()
        ->callAction(TestAction::make('duplicar')->table($campaign));
    expect($campaign->refresh()->estado)->toBe('activa')->and(Campaign::query()->count())->toBe(2);

    // For real only with a linked number and every box ticked.
    $yes = ['textos' => true, 'permisos' => true, 'numero' => true, 'propietario' => true];
    Livewire::test(SettingsPage::class)->callAction('pasarAReal', [...$yes, 'propietario' => false])->assertHasActionErrors(['propietario']);
    Livewire::test(SettingsPage::class)->callAction('pasarAReal', $yes);
    expect(Settings::forTeam($this->team->id)->get('simulacion'))->toBeTrue();

    Livewire::test(FunnelPage::class)->callAction('anadir', ['nombre' => 'Contacto nuestro', 'telefono' => '600000080', 'ine' => '46220', 'perfil' => 'nuevo', 'prueba' => true])->assertHasNoActionErrors();
    $on = Opportunity::query()->sole();
    Livewire::test(OpportunityPage::class, ['oportunidad' => $on->id])->callAction('permiso', ['origen' => 'cliente', 'prueba' => 'Es uno de los nuestros', 'cierto' => true])->assertHasNoActionErrors();
    Engine::tick();
    expect(Message::query()->sole()->estado)->toBe('simulado');
    Livewire::test(SummaryPage::class)->callAction('parar', ['motivo' => 'Prueba'])->assertHasNoActionErrors()->assertSee('Todo parado')->callAction('reanudar');
    expect(Settings::forTeam($this->team->id)->stopped())->toBeFalse()->and(captureSent())->toBe([]);
});

it('opens every screen, empty and full, in the three languages', function (string $locale) {
    fakeCapture();
    app()->setLocale($locale);
    foreach (CAPTURE_SCREENS as $screen) {
        Livewire::test($screen)->assertOk()->assertDontSee('captacion.');
    }
    ($this->real)();
    ($this->closer)($this->sales);
    $on = ($this->allowed)();
    Agenda::book($on, $this->sales->id, 'llamada', Carbon::parse('2027-01-14 12:00', 'Europe/Madrid'));
    Engine::tick();
    foreach (CAPTURE_SCREENS as $screen) {
        Livewire::test($screen)->assertOk()->assertDontSee('captacion.');
    }
    Livewire::test(OpportunityPage::class, ['oportunidad' => $on->id])->assertOk()->assertDontSee('captacion.')->mountAction('cita')->assertOk();
    Livewire::test(CampaignsPage::class)->mountAction(TestAction::make('simular')->table(Campaign::query()->sole()))->assertOk();
    $this->get(OpportunityPage::getUrl(['oportunidad' => $on->id]))->assertOk();
    $this->get(SummaryPage::getUrl())->assertOk();
})->with(['es', 'en', 'tr']);

it('has the same texts in the three languages', function () {
    $keys = fn (string $locale): array => array_keys(Arr::dot(require lang_path($locale.'/captacion.php')));
    expect($keys('en'))->toBe($keys('es'))->and($keys('tr'))->toBe($keys('es'));
});
