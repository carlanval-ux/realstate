<?php

use App\Acquisition\GhlWhatsApp;
use App\Capture\Agenda;
use App\Capture\Campaigns;
use App\Capture\CaptureAccess;
use App\Capture\CaptureException;
use App\Capture\Clock;
use App\Capture\Closers;
use App\Capture\Drafts;
use App\Capture\Engine;
use App\Capture\Funnel;
use App\Capture\Ghl;
use App\Capture\Inbound;
use App\Capture\Ingest;
use App\Capture\Mandates;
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
use App\Capture\Notices;
use App\Capture\PrivateSetup;
use App\Capture\Proposals;
use App\Capture\SalesDocument;
use App\Capture\Sender;
use App\Capture\Sequences;
use App\Casafari\Models\Area;
use App\Casafari\Models\Call;
use App\Casafari\Models\Lead;
use App\Casafari\Models\Zone;
use App\Casafari\Period;
use App\Casafari\PrivateSellers;
use App\Documents\RecordDocument;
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
use App\Filament\Documents\RecordFiles;
use App\Filament\Owners\Pages\ViewOwner;
use App\Intelligence\IntelligenceAccess;
use App\Models\Communication;
use App\Models\PropertyTerms;
use App\Models\User;
use App\Models\WhatsAppLine;
use App\Owners\OwnerIntake;
use App\Owners\OwnerIntakes;
use App\Owners\OwnerProfile;
use App\Owners\Responsible;
use App\SearchRequests\SearchRequest;
use App\Signing\FormTemplate;
use App\Signing\SignatureRequest;
use App\Signing\Signing;
use App\Signing\SigningFailed;
use App\Signing\TemplateEditor;
use App\WeeklyReport\WeeklySettings;
use App\WhatsApp\WhatsApp;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Queue\CallQueuedClosure;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\RealEstate\Parties\Models\Party;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\Feature\Intelligence\Ai\SimulatedCompleter;
use Tests\Support\TransferDocx;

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
    Sleep::fake();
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

it('starts by itself from what the morning search brings, and writes one by one, from ten, only to whoever allowed it', function () {
    $advert = fn (int $n, array $a = []): array => ['id' => 'anuncio_'.$n, 'url' => 'https://portal.example/diario/'.$n, 'portal' => 'Portal ficticio', 'first_seen' => '2027-01-11', 'operation' => 'sale', 'property_type' => 'apartment',
        'area' => 80 + 20 * $n, 'bedrooms' => 3, 'price' => 100000 + 50000 * $n, 'title' => 'Piso ficticio '.$n, 'contact' => ['name' => 'Persona Ficticia', 'phone' => '60000010'.$n], ...$a];
    fakeCapture([
        '*/private-sellers/search' => Http::response(['listings' => [$advert(1), $advert(2), $advert(3, ['contact' => ['name' => 'Inmobiliaria Ficticia', 'phone' => '600000103']]), $advert(4, ['contact' => ['name' => 'Persona Ficticia']]),
            $advert(1, ['id' => 'anuncio_5', 'url' => 'https://otro.example/5'])], 'next' => null], 200, ['Casafari-Units-Charged' => '10', 'Casafari-Units-Remaining' => '700']),
        '*/v1/account' => Http::response(['plan' => ['id' => 'free', 'label' => 'Free'], 'can_call' => true]),
    ]);
    $at = function (string $time): void {
        Carbon::setTestNow(Carbon::parse($time, 'Europe/Madrid')->utc());
        Engine::tick();
    };
    Carbon::setTestNow(Carbon::parse('2027-01-12 07:30', 'Europe/Madrid')->utc());
    ($this->real)();
    ($this->closer)($this->sales);
    $this->zone->forceFill(['ine' => '46220', 'diaria' => true])->save();
    PrivateSellers::runDaily();
    $at('2027-01-12 07:35');

    $states = fn (): array => Opportunity::query()->orderBy('id')->get()->map(fn (Opportunity $on): string => $on->estado.':'.$on->motivo)->all();
    expect($states())->toBe(['pendiente_permiso:asignada', 'pendiente_permiso:asignada', 'perdido:agencia', 'perdido:sin_telefono'])
        ->and(Opportunity::query()->where('estado', 'pendiente_permiso')->pluck('responsable_id')->unique()->all())->toBe([$this->sales->id])
        ->and(Message::query()->count())->toBe(0);
    $at('2027-01-12 10:00');
    expect(captureSent())->toBe([])->and(Message::query()->count())->toBe(0);   // without permission nothing is even prepared

    // Both allow it early: nobody presses «send», and nothing leaves before ten.
    Carbon::setTestNow(Carbon::parse('2027-01-13 08:00', 'Europe/Madrid')->utc());
    Opportunity::query()->where('estado', 'pendiente_permiso')->get()->each(fn (Opportunity $on) => Funnel::grant($on, 'llamada', 'Lo pidió por teléfono el 13/01'));
    foreach (['08:05' => 0, '09:55' => 0, '10:00' => 1, '10:03' => 1, '10:10' => 2, '10:30' => 2] as $time => $sent) {
        $at('2027-01-13 '.$time);
        expect(captureSent())->toHaveCount($sent, $time);
    }
    expect(Http::recorded(fn (Request $r): bool => str_ends_with($r->url(), '/private-sellers/search')))->toHaveCount(1)   // the same search, paid for once
        ->and(Http::recorded(fn (Request $r): bool => str_ends_with($r->url(), '/api/sendText'))->map(fn (array $pair): string => $pair[0]['session'])->unique()->values()->all())->toBe(['captacion-'.$this->team->id]);

    $row = ['obtenidos' => 5, 'particulares' => 3, 'duplicados' => 1, 'agencias' => 1, 'sin_telefono' => 1, 'pendientes' => 0, 'mensajes' => 2, 'respuestas' => 0, 'citas' => 0, 'captados' => 0, 'coste' => 0.4];
    expect((new Metrics($this->team->id, now()->subWeek(), now()->addMinute()))->control())->toEqual([['nombre' => 'Sagunto', ...$row], ['nombre' => 'Total', ...$row]]);
    foreach (['hoy', 'semana'] as $period) {
        Livewire::withQueryParams(['periodo' => $period])->test(SummaryPage::class)->assertOk()->assertSee('Control diario por zona')->assertSee('Agencias excluidas')->assertSee($period === 'hoy' ? '0,00 €' : '0,40 €');
    }
});

it('names the town once, as somebody would say it', function (string $known, string $said) {
    fakeCapture();
    $on = ($this->allowed)();
    $on->lead->forceFill(['ciudad' => $known])->save();
    $text = (new Text())->forceFill(['cuerpo' => 'en venta[[ en {municipio}]]']);

    expect(Campaigns::compose(null, $on->refresh(), 'seguimiento', text: $text)['cuerpo'])->toBe('en venta en '.$said);
})->with([['Sagunt/Sagunto', 'Sagunto'], ['Castelló de la Plana/Castellón de la Plana', 'Castellón de la Plana'], ['Área de Puig', 'Puig'], ['València', 'València']]);

it('writes first under the criterion of the legal team, without anybody recording a permission nor passing it off as one', function () {
    $next = function (int $minutes = 20): void {
        Carbon::setTestNow(now()->addMinutes($minutes));
        Engine::tick();
    };
    fakeCapture();
    ($this->real)();
    ($this->closer)($this->sales);
    $first = ($this->lead)(['asignado_id' => $this->sales->id]);   // also on the day's list of calls
    $second = ($this->lead)();
    $opposed = ($this->lead)(['titulo' => 'Piso ficticio, abstenerse agencias']);
    $agency = ($this->lead)(['nombre' => 'Inmobiliaria Ficticia']);
    $out = ($this->lead)();
    Funnel::block($this->team->id, '+34600000005');
    Engine::tick();
    expect(captureSent())->toBe([])->and(($this->of)($first)->estado)->toBe('pendiente_permiso');

    ($this->settings)(['criterio_contacto' => 'Criterio ficticio del servicio jurídico, 12/01/2027']);
    $next();
    $next();
    $next();
    $on = ($this->of)($first);
    expect(captureSent())->toHaveCount(2)->and($on->only(['estado', 'permiso_origen', 'permiso_prueba', 'permiso_por']))->toBe(['estado' => 'contactado', 'permiso_origen' => 'juridico', 'permiso_prueba' => 'Criterio ficticio del servicio jurídico, 12/01/2027', 'permiso_por' => null])
        ->and(Opportunity::CONSENTS)->not->toContain('juridico')
        ->and(($this->of)($second)->estado)->toBe('contactado')->and(($this->of)($opposed)->only(['estado', 'permiso_en']))->toBe(['estado' => 'clasificado', 'permiso_en' => null])
        ->and(($this->of)($agency)->estado)->toBe('perdido')->and(Opportunity::query()->where('lead_id', $out->id)->whereNotNull('permiso_en')->exists())->toBeFalse()
        ->and($first->refresh()->only(['estado', 'asignado_id', 'contactado_en']))->toBe(['estado' => 'nuevo', 'asignado_id' => $this->sales->id, 'contactado_en' => null]);
    Livewire::test(OpportunityPage::class, ['oportunidad' => $on->id])->assertSee('no un permiso del propietario')->assertActionVisible('permiso');

    // Taken away from one by hand it does not come back by itself, and without the criterion nobody else is written to.
    Carbon::setTestNow(Carbon::parse('2027-01-13 08:00', 'Europe/Madrid')->utc());
    $third = ($this->lead)();
    $fourth = ($this->lead)();
    Engine::tick();
    Funnel::withdraw(($this->of)($third), 'Mejor no');
    ($this->settings)(['criterio_contacto' => null]);
    $next(180);
    expect(captureSent())->toHaveCount(2)->and(($this->of)($third)->only(['estado', 'permiso_en']))->toBe(['estado' => 'pendiente_permiso', 'permiso_en' => null])
        ->and(($this->of)($fourth)->refusal())->toBe('criterio_retirado');
    ($this->settings)(['criterio_contacto' => 'Criterio ficticio, otra vez']);
    $next();
    $next();
    expect(captureSent())->toHaveCount(3)->and(($this->of)($third)->permiso_en)->toBeNull();
});

it('goes on by itself whatever the calls of the other list say, except when it is about the owner', function () {
    fakeCapture();
    ($this->real)(['criterio_contacto' => 'Criterio ficticio del servicio jurídico']);
    ($this->closer)($this->sales);
    foreach (['descartado:precio' => 'contactado', 'no_contesta:' => 'contactado', 'contactado:' => 'contactado', 'descartado:no_quiere' => 'descartado', 'descartado:vendido' => 'descartado', 'captado:' => 'descartado'] as $noted => $state) {
        [$status, $why] = explode(':', $noted);
        $lead = ($this->lead)(['estado' => $status, 'motivo' => $why ?: null]);
        Carbon::setTestNow(now()->addMinutes(20));
        Engine::tick();
        expect(($this->of)($lead)->estado)->toBe($state, $noted)->and($lead->refresh()->estado)->toBe($status, $noted);
    }

    // What the owner says does reach the list: no, and later that they want to talk after all.
    $on = Opportunity::query()->where('estado', 'contactado')->orderBy('id')->firstOrFail();
    Funnel::move($on, 'perdido', 'sin_respuesta');
    expect($on->lead->refresh()->motivo)->toBe('precio');
    Funnel::move($on, 'conversacion', 'ha_respondido');
    Funnel::move($on, 'perdido', 'sin_interes');
    expect($on->lead->refresh()->only(['estado', 'motivo']))->toBe(['estado' => 'descartado', 'motivo' => 'no_quiere'])->and($on->refresh()->refusal())->toBe('descartado_equipo');
    Funnel::move($on, 'conversacion', 'ha_respondido');
    expect($on->refresh()->load('lead')->refusal())->toBeNull();
});

it('leaves to a person only the result of an appointment, the terms and whoever asks for one', function () {
    ($this->settings)(['ia_ghl' => true]);
    $this->actingAs($this->sales);
    $on = Funnel::add($this->team->id, ['nombre' => 'Persona Ficticia', 'telefono' => '600000091'], $this->admin);
    $on->forceFill(['responsable_id' => $this->sales->id])->save();
    foreach (['pendiente_permiso' => 0, 'autorizado' => 0, 'conversacion' => 0, 'cualificado' => 0, 'cita_cancelada' => 0, 'cita_pendiente' => 1] as $state => $n) {
        $on->forceFill(['estado' => $state])->save();
        expect(CaptureTask::query()->count())->toBe($n, $state);
    }
    $on->forceFill(['estado' => 'conversacion'])->remember(['humano' => true]);
    expect(CaptureTask::query()->count())->toBe(1);
    $on->remember(['humano' => null]);
    ($this->settings)(['ia_ghl' => false]);   // without its agent, answering is theirs
    expect(CaptureTask::query()->count())->toBe(1);
});

it('leaves a pause between two messages of the same round', function () {
    fakeCapture();
    ($this->real)();
    foreach ([1, 2] as $n) {
        $on = ($this->allowed)();
        Message::query()->create(['team_id' => $this->team->id, 'opportunity_id' => $on->id, 'etapa' => 'manual', 'clave' => 'prueba:'.$n, 'cuerpo' => 'Texto '.$n, 'enviar_en' => now()]);
    }
    Sender::run(Settings::forTeam($this->team->id));
    expect(captureSent())->toHaveCount(2);
    Sleep::assertSleptTimes(1);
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

    expect(($this->of)($agency)->only(['estado', 'motivo']))->toBe(['estado' => 'perdido', 'motivo' => 'agencia'])->and(Funnel::options(($this->of)($agency)))->toContain('clasificado')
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

it('withdraws whoever is no longer in an area in use, keeps what was said and lets go on whoever has answered', function () {
    fakeCapture();
    ($this->real)();
    $written = ($this->allowed)();
    Engine::tick();
    $talking = ($this->allowed)();
    Opportunity::query()->whereKey($talking->id)->update(['estado' => 'conversacion']);
    $waiting = ($this->lead)();
    Engine::tick();
    expect($written->refresh()->estado)->toBe('contactado')->and($written->messages()->where('estado', 'pendiente')->count())->toBe(1)->and(($this->of)($waiting)->estado)->toBe('elegible');

    $this->area->update(['municipios' => ['46082']]);
    Engine::tick();
    expect($written->refresh()->only(['estado', 'motivo']))->toBe(['estado' => 'descartado', 'motivo' => 'fuera_de_zona'])
        ->and($written->messages()->orderBy('id')->pluck('estado', 'etapa')->all())->toBe(['inicial' => 'enviado', 'seguimiento' => 'cancelado'])
        ->and(($this->of)($waiting)->only(['estado', 'motivo']))->toBe(['estado' => 'descartado', 'motivo' => 'fuera_de_zona'])
        ->and($talking->refresh()->estado)->toBe('conversacion');
    $moves = Event::query()->where('tipo', 'estado')->count();
    Engine::tick();   // once, not on every round
    expect(Event::query()->where('tipo', 'estado')->count())->toBe($moves);

    // Worked again: whoever had not been written to comes back; whoever had does not start again.
    $this->area->update(['municipios' => ['46082', '46220']]);
    Engine::tick();
    expect(($this->of)($waiting)->estado)->toBe('elegible')->and($written->refresh()->estado)->toBe('descartado')->and(captureSent())->toHaveCount(1);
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
        ->and($on->refresh()->estado)->toBe('contactado')->and($on->lead->estado)->toBe('nuevo');   // the list of calls goes on by itself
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
    Carbon::setTestNow(now()->addMinutes(15));   // one by one: the second is not even looked at until the campaign has rested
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
    // The first message and, once only, that it is done.
    expect(captureSent())->toHaveCount(2)->and(captureSent()[1])->toBe(GhlWhatsApp::OPT_OUT_REPLY)->and(Event::query()->where('motivo', 'baja_confirmada')->count())->toBe(1)
        ->and(Event::query()->where('motivo', 'escribe_tras_baja')->count())->toBe(1);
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
    expect(captureSent())->toHaveCount(1)->and([$a->refresh()->estado, $b->refresh()->estado, $b->motivo])->toBe(['contactado', 'perdido', 'mismo_propietario']);
});

it('gives up on whoever has no WhatsApp instead of leaving them waiting, and their phone stays on the list to be called', function () {
    fakeCapture(['https://waha.prueba/api/sendText' => Http::response(['message' => 'The number is not on WhatsApp'], 422)]);
    ($this->real)();
    $on = ($this->allowed)();
    Engine::tick();
    expect($on->refresh()->only(['estado', 'motivo', 'revision']))->toBe(['estado' => 'perdido', 'motivo' => 'sin_whatsapp', 'revision' => false])
        ->and($on->lead->refresh()->estado)->toBe('nuevo')->and(Line::forTeam($this->team->id)->ready())->toBeTrue();
});

it('does not silence its agent with an owner because another advert of theirs is over', function () {
    $ghl = fakeGhl();
    ($this->real)([...CAPTURE_GHL, 'agenda_ghl' => true, 'ia_ghl' => true, 'ia_aislamiento' => 'Probado']);
    ($this->closer)($this->sales, ['calendario_llamada' => 'calendarioFicticio']);
    $on = ($this->allowed)();
    Engine::tick();
    expect($on->refresh()->ghl_agente)->toBeTrue();
    $ghl->calls = [];
    $twin = ($this->allowed)(['telefono' => $on->phone()]);
    Engine::tick();
    $silenced = fn (): bool => collect($ghl->calls)->contains(fn (array $c): bool => $c[0] === 'DELETE' && str_ends_with($c[1], '/tags'));
    expect($twin->refresh()->only(['estado', 'ghl_contact_id']))->toBe(['estado' => 'perdido', 'ghl_contact_id' => 'contactoFicticio'])->and($silenced())->toBeFalse()->and($on->refresh()->ghl_agente)->toBeTrue();
    Funnel::move($on, 'perdido', 'sin_interes');
    expect($silenced())->toBeTrue();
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

it('confirms an opt-out at any hour with the module off, and tells a person when it cannot', function () {
    fakeCapture();
    ($this->real)();
    config(['modules.enabled' => []]);
    Carbon::setTestNow(Carbon::parse('2027-01-17 03:00', 'Europe/Madrid')->utc());   // Sunday, by night, from somebody we had nothing of
    ($this->writes)('BAJA', '34600000081');
    expect(captureSent())->toBe([GhlWhatsApp::OPT_OUT_REPLY]);

    Line::query()->update(['suspendida_en' => now()]);
    ($this->writes)('BAJA', '34600000082', 'in-2');
    expect(captureSent())->toHaveCount(1)->and(DB::table('clarto_whatsapp_optouts')->count())->toBe(2)
        ->and($this->admin->notifications()->where('data->title', Event::why('baja_sin_confirmar'))->count())->toBe(1);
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
    foreach (range(1, 4) as $round) {
        Engine::tick();
        expect(Message::query()->where('estado', 'error')->count())->toBe(min($round, 3));   // nor one right after another that failed
    }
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
    expect(captureSent())->toContain('Cita: jueves, 14 de enero de 2027, llamada.');

    Agenda::book($on, $this->sales->id, 'videollamada', $at->copy()->addDay(), 'https://ejemplo.es/cita');
    expect($appointment->refresh()->estado)->toBe('reprogramada')->and(Appointment::query()->where('estado', 'confirmada')->count())->toBe(1);
    Agenda::close(Appointment::query()->where('estado', 'confirmada')->sole(), 'cancelada', 'No puede');
    expect($on->refresh()->estado)->toBe('cita_cancelada')->and(Message::query()->where('etapa', 'recordatorio')->where('estado', 'pendiente')->count())->toBe(0);
    // Monday first thing: the day before is a Sunday, and nobody is written to before ten, so both would go on Saturday evening: one does.
    Agenda::book($other, $this->sales->id, 'llamada', Carbon::parse('2027-01-18 10:00', 'Europe/Madrid'));
    expect($other->messages()->where('etapa', 'recordatorio')->orderBy('enviar_en')->get()->map(fn (Message $m): string => $m->enviar_en->timezone('Europe/Madrid')->format('d H:i'))->all())->toBe(['16 20:15']);
    $closer->update(['ausente_hasta' => '2027-01-31']);
    expect(Agenda::slots($closer->refresh(), 'llamada'))->toBe([]);
});

/** An invented GoHighLevel that remembers what it is told: contacts, opportunities and appointments. */
function fakeGhl(): stdClass
{
    $ghl = (object) ['calls' => [], 'opportunities' => [], 'contact' => [], 'events' => [], 'slots' => []];
    // Its fields: what comes empty is emptied, the rest stays as it was.
    $fields = fn (array $before, array $now): array => collect(array_column($now, 'fieldValue', 'id') + array_column($before, 'value', 'id'))->filter(filled(...))->map(fn (string $value, string $id): array => ['id' => $id, 'value' => $value])->values()->all();
    $known = collect(['contact' => ['campoResultado' => 'resultado', 'campoFicha' => 'ficha', 'campoResumen' => 'resumen', 'campoInteres' => 'interes', 'campoVolver' => 'volver'],
        'opportunity' => ['opMotivo' => 'motivo', 'opLlamada' => 'resultado_llamada', 'opFecha' => 'fecha_seguimiento', 'opObjecion' => 'objecion', 'opMotivacion' => 'motivacion', 'opEncargo' => 'encargo', 'opPreparar' => 'preparar_encargo', 'opServicio' => 'servicio', 'opCita' => 'cita', 'opPropuesta' => 'propuesta', 'opModalidad' => 'propuesta_servicio', 'opComision' => 'propuesta_comision', 'opMeses' => 'propuesta_meses', 'opPrecio' => 'propuesta_precio', 'opResumen' => 'resumen', 'opInteres' => 'interes', 'opVolver' => 'volver']])
        ->flatMap(fn (array $some, string $model): array => array_map(fn (string $id, string $key): array => ['id' => $id, 'fieldKey' => $model.'.captacion_'.$key], array_keys($some), $some))->values()->all();
    fakeCapture(['https://services.leadconnectorhq.com/*' => function (Request $r) use ($ghl, $fields, $known) {
        $path = (string) parse_url($r->url(), PHP_URL_PATH);
        $id = basename($path);
        $ghl->calls[] = [$r->method(), $path, $r->data()];
        if (($ghl->down ?? false) && $r->method() === 'PUT') {
            return Http::response([], 500);
        }
        if (str_starts_with($path, '/opportunities/') && ! in_array($id, ['opportunities', 'search', 'pipelines'], true)) {
            if (! isset($ghl->opportunities[$id])) {
                return Http::response(['message' => 'Not found'], 404);
            }
            if ($r->method() === 'PUT') {
                $ghl->opportunities[$id] = [...$ghl->opportunities[$id], ...$r->data(), 'customFields' => $fields($ghl->opportunities[$id]['customFields'] ?? [], $r->data()['customFields'] ?? [])];
            }

            return Http::response(['opportunity' => $ghl->opportunities[$id]]);
        }
        if ($path === '/opportunities/' && $r->method() === 'POST') {
            $id = 'oportunidad-'.(count($ghl->opportunities) + 1);
            $ghl->opportunities[$id] = [...$r->data(), 'id' => $id, 'customFields' => $fields([], $r->data()['customFields'] ?? [])];

            return Http::response(['opportunity' => $ghl->opportunities[$id]]);
        }
        if ($path === '/contacts/contactoFicticio' && $r->method() === 'PUT' && isset($r->data()['customFields']) && ! ($ghl->forgets ?? false)) {
            $ghl->contact = [...$ghl->contact, 'customFields' => $fields($ghl->contact['customFields'] ?? [], $r->data()['customFields'])];
        }

        return Http::response(match (true) {
            $id === 'upsert' => ['contact' => ['id' => 'contactoFicticio']],
            $id === 'duplicate' => ['contact' => ($ghl->known ?? false) ? ['id' => 'contactoFicticio'] : null],
            $id === 'customFields' => ['customFields' => $known],
            $id === 'free-slots' => ['2027-01-14' => ['slots' => $ghl->slots]],
            $path === '/calendars/events/appointments' => ['id' => 'cita-liberu'],
            $id === 'search' => ['opportunities' => array_values($ghl->opportunities), 'meta' => []],
            $id === 'pipelines' => ['pipelines' => [['id' => 'embudoFicticio', 'name' => 'Captación', 'stages' => collect(['Autorizado', 'Contactado', 'Conversación', 'Cualificado', 'Cita concertada', 'Cita pendiente de resultado', 'Cita cancelada', 'Propuesta y seguimiento', 'Encargo de venta', 'Inmueble captado', 'Perdido', 'Descartado', 'Baja'])->map(fn (string $name): array => ['id' => 'fase-'.$name, 'name' => $name])->all()]]],
            $path === '/contacts/contactoFicticio/appointments' => ['events' => $ghl->events],
            $path === '/contacts/contactoFicticio' => ['contact' => ['id' => 'contactoFicticio', ...$ghl->contact]],
            default => [],
        });
    }]);
    config(['ghl.token' => 'ficticio', 'ghl.location_id' => 'ubicacionFicticia', 'ghl.pipeline_id' => 'embudoDeEncargos', 'ghl.webhook_secret' => 'secreto-ficticio']);

    return $ghl;
}

const CAPTURE_GHL = ['ghl' => true, 'ghl_pipeline' => 'embudoFicticio', 'ghl_etapas' => ['autorizado' => 'f-autorizado', 'contactado' => 'f-contactado', 'conversacion' => 'f-conversacion', 'cualificado' => 'f-cualificado', 'cita' => 'f-cita', 'cita_pendiente' => 'f-pendiente', 'cita_cancelada' => 'f-cancelada', 'negociacion' => 'f-negociacion', 'encargo' => 'f-encargo', 'captado' => 'f-captado', 'perdido' => 'f-perdido', 'descartado' => 'f-descartado', 'baja' => 'f-baja']];

/** What an invented owner writes in the form of a sale. */
const CAPTURE_OWNER = ['person_type' => 'fisica', 'tax_id_type' => 'nif', 'tax_id' => '33333333P', 'first_name' => 'Persona', 'last_name' => 'Ficticia', 'phone' => '+34 600 000 001', 'email' => 'persona.ficticia@example.com',
    'fiscal_address' => 'Calle Ficticia 1', 'fiscal_postal_code' => '46500', 'fiscal_city' => 'Sagunto', 'fiscal_country' => 'ES', 'property_address' => 'Calle Ficticia 7, 2.º', 'property_postal_code' => '46500', 'property_city' => 'Sagunto',
    'property_type' => 'apartment', 'cadastral_reference' => '9872023 VH5797S 0001 WX', 'privacy' => '1'];

/** An invented and approved sale mandate, with room for a second owner. */
function captureMandate(array $without = []): FormTemplate
{
    $role = fn (string $key, string $from, bool $optional = false): array => ['key' => $key, 'label' => $key, 'docuseal_role' => mb_strtoupper($key), 'from' => $from, 'optional' => $optional];
    $keys = array_diff(['propietario_nombre', 'propietario_documento', 'inmueble_tipo', 'venta_modalidad', 'inmueble_direccion', 'precio_venta', 'venta_comision_pct', 'venta_comision_total', 'venta_duracion_meses', 'venta_penalizacion_pct', 'venta_sin_plazo'], $without);
    $template = new FormTemplate();
    $template->forceFill(['key' => OwnerIntakes::SALE_TEMPLATE_KEY, 'version' => 1 + (int) FormTemplate::query()->max('version'), 'name' => 'Encargo ficticio', 'status' => 'activo', 'signature_level' => 'simple', 'source' => 'panel', 'fictitious' => true,
        'body' => 'DOCUMENTO FICTICIO de {{propietario_nombre}} ({{propietario_documento}}) por {{precio_venta}} €. {{Firma;type=signature;role=PROPIETARIO}} {{#propietario_2_nombre}}{{Firma 2;type=signature;role=PROPIETARIO_2}}{{/propietario_2_nombre}} {{Firma CLARTO;type=signature;role=CLARTO}}',
        'roles' => [$role('propietario', 'owner'), $role('propietario_2', 'other', true), $role('clarto', 'staff')],
        'fields' => array_values(array_map(fn (string $key): array => ['key' => $key, 'label' => $key, 'source' => '', 'required' => ! in_array($key, ['venta_penalizacion_pct', 'venta_sin_plazo'], true), 'role' => 'propietario'], $keys)),
    ])->save();

    return $template;
}

/** That mandate as a Word document, which is what is sent to be read. The PDF is made without LibreOffice: what matters is what goes in and out. */
function captureContract(): FormTemplate
{
    Storage::fake(config('firma.disk'));
    $word = sys_get_temp_dir().'/soffice-ficticio-'.getmypid();
    file_put_contents($word, "#!/bin/sh\nwhile [ \$# -gt 1 ]; do [ \"\$1\" = --outdir ] && out=\"\$2\"; shift; done\nprintf '%%PDF-ficticio' > \"\$out/documento.pdf\"\n");
    chmod($word, 0755);
    config(['clarto.documentacion.soffice' => $word]);
    $template = captureMandate();
    Storage::disk(config('firma.disk'))->put('firma/plantillas/encargo.docx', TransferDocx::make(['ENCARGO FICTICIO de {{propietario_nombre}} {{propietario_apellido1}}, con documento {{propietario_documento}}', 'Precio: {{precio_venta}} €. Servicio: {{venta_modalidad}}', '{{Firma;type=signature;role=PROPIETARIO}}', '{{Firma CLARTO;type=signature;role=CLARTO}}']));
    $template->forceFill(['source' => 'docx', 'pdf_path' => 'firma/plantillas/encargo.docx', 'fields' => [...$template->fields, ['key' => 'propietario_apellido1', 'label' => 'Apellido', 'source' => '', 'required' => true, 'role' => 'propietario']]])->save();

    return $template;
}

/** The service with the terms the company has set, invented. */
function captureService(int $teamId, array $more = []): Service
{
    return Service::query()->create(['team_id' => $teamId, 'nombre' => 'Servicio ficticio', 'comision' => 1, 'meses_min' => 6, 'meses_max' => 6, 'exclusiva' => true, 'prorroga' => 'escrita', 'penalizacion' => 1, 'activo' => true, ...$more]);
}

/** Everybody signs it, or whatever else is said of it. */
function captureSigns(SignatureRequest $request, string $status = 'completada'): void
{
    if ($status === 'completada') {
        $request->signers()->update(['status' => 'firmado', 'signed_at' => now()]);
    }
    $request->forceFill(['status' => $status])->save();
    Signing::make()->reconcile($request);
}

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
        ->and(str_replace(trim(json_encode(captureSent()[0]), '"'), '', json_encode($ghl->calls)))->not->toContain('Piso ficticio')   // of the advert, only what our own message says of it
        ->and(json_encode(collect($ghl->calls)->where(0, 'POST')->values()))->not->toContain('captacion-particulares-agente');

    // Its agent talks only while everything is on: a stop silences it at once.
    Settings::forTeam($this->team->id)->put(['ia_ghl' => true, 'ia_aislamiento' => 'Probado el 12/01']);
    Engine::tick();
    expect($on->refresh()->ghl_agente)->toBeFalse();   // without its calendars two people could be given the same hour
    Settings::forTeam($this->team->id)->put(['agenda_ghl' => true]);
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
        ->and($on->refresh()->estado)->toBe('cita')->and(Message::query()->whereIn('etapa', ['cita', 'recordatorio'])->pluck('etapa')->all())->toBe(['cita', 'recordatorio', 'recordatorio']);

    // Another time there: its reminders move with it.
    $ghl->events[1]['startTime'] = '2027-01-15 12:00:00';
    $tell(['evento' => 'cita', 'contact_id' => 'contactoFicticio', 'cita_id' => 'citaFicticia'])->assertOk();
    expect(Message::query()->where('etapa', 'recordatorio')->where('estado', 'pendiente')->orderBy('enviar_en')->get()->map(fn (Message $m): string => $m->enviar_en->timezone('Europe/Madrid')->format('d H:i'))->all())->toBe(['14 12:00', '15 11:00']);

    // An opt-out counts with the module off too, and is told back at once.
    $ghl->contact['source'] = 'Liberu · Captación';   // made from here and used for nothing else: only its number stays
    config(['modules.enabled' => []]);
    $tell(['evento' => 'humano', 'contact_id' => 'contactoFicticio'])->assertForbidden();
    $tell(['evento' => 'baja', 'contact_id' => 'contactoFicticio'])->assertOk();
    expect($on->refresh()->only(['estado', 'ghl_baja_pendiente']))->toBe(['estado' => 'baja', 'ghl_baja_pendiente' => false]);
    $put = collect($ghl->calls)->where(0, 'PUT')->where(1, '/contacts/contactoFicticio')->pluck(2)->last();
    expect($on->refresh()->ghl_baja_pendiente)->toBeFalse()->and($ghl->contact['customFields'])->toBe([])->and($put)->toMatchArray(['firstName' => 'Baja', 'lastName' => $on->reference(), 'email' => null])->and(collect($ghl->calls)->contains(fn (array $c): bool => ($c[2]['dnd'] ?? false) === true && isset($c[2]['dndSettings'])))->toBeTrue()
        ->and($ghl->opportunities['oportunidad-1'])->toMatchArray(['pipelineStageId' => 'f-baja', 'status' => 'lost', 'name' => 'Captación · '.$on->reference()]);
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

    // Not for us is not the same as lost; and it is taken up again there as here.
    Funnel::move($on, 'descartado', 'No es suyo');
    expect($there())->toBe(['pipelineStageId' => 'f-descartado', 'status' => 'abandoned']);
    $drag(['pipelineStageId' => 'f-cualificado', 'status' => 'open']);
    expect($on->refresh()->estado)->toBe('conversacion')->and($there())->toBe(['pipelineStageId' => 'f-conversacion', 'status' => 'open']);

    // With its reason, which can be put right afterwards on either side.
    $drag(['status' => 'lost', 'customFields' => [['id' => 'opMotivo', 'value' => 'Ha vendido por su cuenta']]]);
    expect($on->refresh()->only(['estado', 'motivo']))->toBe(['estado' => 'perdido', 'motivo' => 'Ha vendido por su cuenta']);
    $drag(['customFields' => [['id' => 'opMotivo', 'value' => 'Se queda en la casa']]]);
    $events = Event::query()->count();
    Engine::tick();
    Engine::tick();
    expect($on->refresh()->only(['estado', 'motivo']))->toBe(['estado' => 'perdido', 'motivo' => 'Se queda en la casa'])->and(Event::query()->count())->toBe($events);   // and nothing goes round and round
    $drag(['status' => 'abandoned']);
    expect($on->refresh()->estado)->toBe('descartado')->and($there())->toBe(['pipelineStageId' => 'f-descartado', 'status' => 'abandoned']);

    // Won there is not signed: it goes back and somebody is told.
    $other = ($this->allowed)();
    Carbon::setTestNow(now()->addMinutes(15));
    Engine::tick();
    $ghl->opportunities[$other->refresh()->ghl_opportunity_id]['status'] = 'won';
    Engine::tick();
    expect($other->refresh()->estado)->toBe('contactado')->and($ghl->opportunities[$other->ghl_opportunity_id]['status'])->toBe('open')
        ->and($this->admin->notifications()->where('data->title', __('captacion.avisos.ganada_sin_firma'))->count())->toBe(1);

    // No more messages, said there: gone from both, whatever else was being done.
    $drag(['pipelineStageId' => 'f-baja', 'status' => 'open']);
    Engine::tick();
    expect($on->refresh()->only(['estado', 'lead_id', 'ghl_baja_pendiente']))->toBe(['estado' => 'baja', 'lead_id' => null, 'ghl_baja_pendiente' => false])->and($there())->toBe(['pipelineStageId' => 'f-baja', 'status' => 'lost']);
});

it('goes from the first message to the signed mandate without anybody moving it', function () {
    $ghl = fakeGhl();
    Storage::fake(config('firma.disk'));
    captureMandate();
    $service = captureService($this->team->id);
    ($this->real)([...CAPTURE_GHL, 'agenda_ghl' => true, 'ia_ghl' => true, 'ia_aislamiento' => 'Probado con un contacto nuestro']);
    ($this->closer)($this->sales, ['calendario_llamada' => 'calendarioFicticio']);
    $on = ($this->allowed)();
    Engine::tick();
    ($this->writes)('Cuéntame más');
    expect($on->refresh()->only(['estado', 'ghl_agente']))->toBe(['estado' => 'conversacion', 'ghl_agente' => true]);

    // What the agent writes down in the contact, read once.
    $fields = fn (): array => array_column($ghl->contact['customFields'] ?? [], 'value', 'id');
    expect($fields()['campoFicha'])->toBe($on->sheet()."\n".__('captacion.ficha.enviado', ['fecha' => '12/01/2027 11:00', 'texto' => captureSent()[0]]))->and($on->sheet())->toContain('Municipio: ')->not->toContain('Piso ficticio');   // what is known, not the advert's words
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

    // Its time passes: it waits for whoever had it to say what came of it. Two days later too.
    foreach (['2027-01-14 18:00', '2027-01-16 13:00'] as $later) {
        Carbon::setTestNow(Carbon::parse($later, 'Europe/Madrid')->utc());
        Engine::tick();
        expect($on->refresh()->only(['estado', 'ghl_agente']))->toBe(['estado' => 'cita_pendiente', 'ghl_agente' => false])->and($ghl->opportunities[$on->ghl_opportunity_id]['pipelineStageId'])->toBe('f-pendiente');
    }

    // The result, written on its card there; then the terms agreed, the owner's form and the signature.
    $ghl->opportunities[$on->ghl_opportunity_id]['customFields'][] = ['id' => 'opLlamada', 'value' => __('captacion.resultados.acepta')];
    Engine::tick();
    $card = fn (): array => array_column($ghl->opportunities[$on->ghl_opportunity_id]['customFields'], 'value', 'id');
    expect($on->refresh()->estado)->toBe('encargo')->and($card())->not->toHaveKey('opLlamada')->and($card()['opPreparar'])->toContain('action=encargo')->and($ghl->opportunities[$on->ghl_opportunity_id])->not->toHaveKey('monetaryValue');
    expect(Mandates::prepare($on, ['servicio_id' => $service->id, 'comision' => 1, 'meses' => 6, 'precio' => 95000], $this->sales->id))->toBe('pendiente_datos')->and($card()['opEncargo'])->toBe(__('captacion.encargo.estados.pendiente_datos'))
        ->and($ghl->opportunities[$on->ghl_opportunity_id]['monetaryValue'])->toEqual(950);   // our 1 %, not the price of the home
    expect(OwnerIntakes::submit(OwnerIntake::query()->findOrFail($on->intake_id), CAPTURE_OWNER))->toBe(['ok' => true, 'errors' => []])->and($on->refresh()->encargo_estado)->toBe('pendiente_firma')->and($card()['opEncargo'])->toBe(__('captacion.encargo.estados.pendiente_firma'));
    captureSigns($on->firma);
    expect($on->refresh()->only(['estado', 'motivo']))->toBe(['estado' => 'captado', 'motivo' => 'encargo_firmado'])->and($ghl->opportunities[$on->ghl_opportunity_id])->toMatchArray(['pipelineStageId' => 'f-captado', 'status' => 'won'])
        ->and(Event::query()->where('tipo', 'estado')->where('opportunity_id', $on->id)->orderBy('id')->pluck('a')->all())->toBe(['detectado', 'clasificado', 'elegible', 'autorizado', 'contactado', 'conversacion', 'cualificado', 'cita', 'cita_pendiente', 'encargo', 'captado']);
});

it('takes a home from «they accept» to its signed mandate by its own ids, with the terms agreed and nothing else', function () {
    Storage::fake(config('firma.disk'));
    fakeCapture();
    captureMandate();
    $service = captureService($this->team->id);
    ($this->real)();
    foreach (['datos' => 'Tus datos: {enlace_datos}', 'firma' => 'Para firmar: {enlace_firma}', 'firma_1' => 'Te falta firmar: {enlace_firma}', 'firmado' => 'Gracias, {nombre}.'] as $stage => $body) {
        Text::draft(['team_id' => $this->team->id, 'etapa' => $stage, 'cuerpo' => $body])->approve();
    }
    ($this->closer)($this->sales);
    $on = ($this->allowed)(['tipo' => 'country_house']);
    $twin = ($this->allowed)(['telefono' => $on->phone()]);   // another home of the same owner
    Closers::assign($on);
    Funnel::move($on, 'conversacion', 'Ha llamado');

    // Anything can be agreed that makes sense, and only from here.
    $terms = ['servicio_id' => $service->id, 'comision' => 1, 'meses' => 6, 'precio' => 95000, 'email' => 'persona.ficticia@example.com'];
    foreach ([['comision' => -1], ['comision' => 101], ['meses' => -1], ['meses' => 61], ['meses' => 1.5], ['precio' => 0], ['servicio_id' => 999]] as $other) {
        expect(captureReason(fn () => Mandates::prepare($on, [...$terms, ...$other], $this->sales->id)))->toBe('condiciones_fuera');
    }
    $this->actingAs($this->sales);
    Livewire::withQueryParams(['action' => 'encargo'])->test(OpportunityPage::class, ['oportunidad' => $on->id])->assertSet('defaultAction', 'encargo')->callAction('encargo', $terms)->assertHasNoActionErrors();
    expect($on->refresh()->only(['estado', 'encargo_estado', 'party_id']))->toBe(['estado' => 'encargo', 'encargo_estado' => 'pendiente_datos', 'party_id' => null]);
    Engine::tick();
    $link = $on->encargo['enlace'];
    expect(captureSent())->toContain('Tus datos: '.$link)->and(Communication::query()->where('channel', 'email')->where('email', 'persona.ficticia@example.com')->where('related_id', (string) $on->id)->count())->toBe(1);

    // The form asks for no account and no terms; what somebody adds is not taken. The kind of home, as in the advert, for them to check: the document says it.
    $this->get(parse_url($link, PHP_URL_PATH))->assertOk()->assertSee('<option value="house" selected', false)->assertDontSee('name="iban"', false)->assertDontSee('name="sale_price"', false)->assertDontSee('name="early_start"', false);
    $intake = OwnerIntake::query()->findOrFail($on->intake_id);
    expect(OwnerIntakes::submit($intake, [...CAPTURE_OWNER, 'property_type' => 'house', 'iban' => 'ES9121000418450200051332', 'sale_price' => 1, 'sale_commission_pct' => 0])['ok'])->toBeTrue();
    $on->refresh();
    $request = $on->firma;
    expect($on->encargo_estado)->toBe('pendiente_firma')->and($intake->refresh()->signature_request_id)->toBe($request->id)
        ->and($intake->answers)->not->toHaveKey('iban')
        ->and([$request->party_id, $request->property_id])->toBe([$on->party_id, $on->property_id])
        ->and(Arr::only($request->values, ['inmueble_tipo', 'venta_modalidad', 'precio_venta', 'venta_comision_pct', 'venta_comision_total', 'venta_duracion_meses', 'venta_penalizacion_pct']))->toEqual(['inmueble_tipo' => 'Casa', 'venta_modalidad' => 'Servicio ficticio', 'precio_venta' => '95.000', 'venta_comision_pct' => '1', 'venta_comision_total' => '1.149,50', 'venta_duracion_meses' => '6', 'venta_penalizacion_pct' => '1'])
        ->and($request->signers()->pluck('role')->all())->toBe(['propietario', 'clarto'])->and($request->expires_at->toDateString())->toBe('2027-01-26')->and($twin->refresh()->estado)->toBe('perdido');

    // The invitation, and no reminder once it is signed. The other home goes on as it was.
    $request->signers()->where('role', 'propietario')->sole()->forceFill(['sign_url' => 'https://firma.example/1'])->save();
    Engine::tick();
    expect(captureSent())->toContain('Para firmar: https://firma.example/1')->and($on->messages()->where('etapa', 'firma_1')->where('canal', 'whatsapp')->sole()->estado)->toBe('pendiente');
    Storage::disk(config('firma.disk'))->put('firma/firmado-ficticio.pdf', '%PDF-ficticio');
    $request->documents()->create(['kind' => 'firmado', 'name' => 'Encargo ficticio', 'path' => 'firma/firmado-ficticio.pdf', 'sha256' => hash('sha256', '%PDF-ficticio'), 'size' => 13]);
    captureSigns($request);
    captureSigns($request->refresh());   // told twice
    expect($on->refresh()->only(['estado', 'encargo_estado', 'honorarios']))->toBe(['estado' => 'captado', 'encargo_estado' => 'firmado', 'honorarios' => 950.0])->and($twin->refresh()->estado)->toBe('perdido')
        ->and($on->messages()->where('etapa', 'firma_1')->where('estado', 'pendiente')->count())->toBe(0)->and(Party::query()->where('team_id', $this->team->id)->count())->toBe(1);
    Engine::tick();
    expect(array_count_values(captureSent())['Gracias, Persona.'])->toBe(1)->and($on->messages()->where('etapa', 'firmado')->where('canal', 'email')->sole()->estado)->toBe('enviado')
        ->and($this->sales->notifications()->where('data->title', __('captacion.avisos.firmado'))->count())->toBe(1);
});

it('sends how the company sells to whoever accepts, with the form for their data, and only that document by its link', function () {
    Storage::fake(config('firma.disk'));
    fakeCapture();
    captureMandate();
    $service = captureService($this->team->id);
    ($this->real)(['telefono_llamada' => '960 000 000']);
    Text::draft(['team_id' => $this->team->id, 'etapa' => 'datos', 'cuerpo' => '[[Revísalo: {enlace_propuestas} ]]Tus datos: {enlace_datos}[[ o llama al {telefono_llamada}]]'])->approve();
    ($this->closer)($this->sales);
    $terms = ['servicio_id' => $service->id, 'comision' => 1, 'meses' => 6, 'precio' => 95000, 'email' => 'persona.ficticia@example.com'];
    $accept = function () use ($terms): Opportunity {
        $on = ($this->allowed)();
        Closers::assign($on);
        Funnel::move($on, 'conversacion', 'Ha llamado');
        Mandates::prepare($on, $terms, $this->sales->id);
        Engine::tick();

        return $on->refresh();
    };

    // Without one there is only the form.
    $first = $accept();
    expect(captureSent())->toContain('Tus datos: '.$first->encargo['enlace'].' o llama al 960 000 000')->and(SalesDocument::link($this->team->id))->toBeNull();

    config(['livewire.temporary_file_upload.cleanup' => false]);   // the clock is ahead of the files: it would delete them as old
    // A file that is not a PDF is not taken, nor one of somebody else that is already on the disk.
    Livewire::test(SettingsPage::class)->fillForm(['documento_propuestas' => UploadedFile::fake()->create('propuestas.txt', 5, 'text/plain')])->call('save')->assertHasFormErrors(['documento_propuestas']);
    Storage::disk(config('firma.disk'))->put('firma/de-otra-persona.pdf', '%PDF-ajeno');
    Livewire::test(SettingsPage::class)->set('data.documento_propuestas', ['x' => 'firma/de-otra-persona.pdf'])->call('save');
    expect(Settings::forTeam($this->team->id)->get('documento_propuestas'))->not->toBe('firma/de-otra-persona.pdf');
    Settings::forTeam($this->team->id)->put(['documento_propuestas' => 'firma/de-otra-persona.pdf']);
    expect(SalesDocument::stored($this->team->id))->toBeNull();
    Settings::forTeam($this->team->id)->put(['documento_propuestas' => null]);

    Livewire::test(SettingsPage::class)->set('data.documento_propuestas.nuevo', UploadedFile::fake()->createWithContent('propuestas.pdf', "%PDF-1.4\n%%EOF\n"))->call('save')->assertHasNoFormErrors();
    Livewire::test(SettingsPage::class)->call('save')->assertHasNoFormErrors();   // saved again, it is still there
    expect(SalesDocument::stored($this->team->id))->toBe("%PDF-1.4\n%%EOF\n");

    $second = $accept();
    $said = collect(captureSent())->first(fn (string $text): bool => str_contains($text, $second->encargo['enlace']));
    expect($said)->toStartWith('Revísalo: http')->toEndWith(' o llama al 960 000 000');
    $link = Str::between($said, 'Revísalo: ', ' Tus datos');
    expect(strlen((string) parse_url($link, PHP_URL_PATH)))->toBeLessThan(30)->and($link)->not->toContain('?')   // short, as every link a client gets
        ->and(strlen((string) parse_url($second->encargo['enlace'], PHP_URL_PATH)))->toBeLessThan(30);
    auth()->logout();
    config(['app.staff_only' => true]);   // as the panel is: the owner has no account
    $this->get($link)->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertContent("%PDF-1.4\n%%EOF\n");
    $this->get(substr($link, 0, -1).'z')->assertNotFound();
    $mail = app('mail.manager')->mailer('array')->getSymfonyTransport()->messages()->last()->getOriginalMessage();
    expect($second->messages()->where('etapa', 'datos')->where('canal', 'email')->sole()->estado)->toBe('enviado')
        ->and($mail->getAttachments())->toHaveCount(1)->and($mail->getAttachments()[0]->getBody())->toBe("%PDF-1.4\n%%EOF\n");
});

it('lets the months and the fee be agreed with each owner, down to nothing', function (int $months, float $fee) {
    Storage::fake(config('firma.disk'));
    fakeCapture();
    captureMandate();
    $service = captureService($this->team->id);
    ($this->real)();
    ($this->closer)($this->sales);
    $on = ($this->allowed)();
    Closers::assign($on);
    Funnel::move($on, 'conversacion', 'Ha llamado');
    $this->actingAs($this->sales);
    Livewire::test(OpportunityPage::class, ['oportunidad' => $on->id])->mountAction('encargo')->assertActionDataSet(['comision' => 1.0, 'meses' => 6])
        ->setActionData(['servicio_id' => $service->id, 'comision' => $fee, 'meses' => $months, 'precio' => 95000, 'email' => 'persona.ficticia@example.com'])->callMountedAction()->assertHasNoActionErrors();
    expect(OwnerIntakes::submit(OwnerIntake::query()->findOrFail($on->refresh()->intake_id), CAPTURE_OWNER)['ok'])->toBeTrue();
    $open = $months === 0;
    $on->refresh();
    expect($on->encargo_estado)->toBe('pendiente_firma')->and($on->encargo)->toMatchArray(['comision' => $fee, 'meses' => $months, 'exclusiva' => ! $open, 'penalizacion' => $open ? null : 1])
        ->and($on->firma->values)->toMatchArray(['venta_duracion_meses' => (string) $months, 'venta_comision_pct' => (string) $fee, 'venta_penalizacion_pct' => $open ? null : '1', 'venta_sin_plazo' => $open ? '1' : null]);
    $sale = PropertyTerms::query()->where('property_id', $on->property_id)->sole()->saleTerms();
    expect(filled($sale['venta_exclusiva']))->toBe(! $open)->and(filled($sale['venta_sin_exclusiva']))->toBe($open)->and(filled($sale['venta_prorroga_escrita']))->toBe(! $open)
        ->and([filled($sale['venta_con_plazo']), filled($sale['venta_varios_meses'])])->toBe([! $open, $months > 1]);
    // What was agreed is what comes up the next time, also when it is nothing.
    Livewire::test(OpportunityPage::class, ['oportunidad' => $on->id])->assertSee($open ? 'Sin plazo mínimo ni exclusiva' : (string) $months)->mountAction('encargo')->assertActionDataSet(['comision' => $fee, 'meses' => $months]);
})->with([[3, 1.0], [1, 2.0], [0, 0.0]]);

it('does not send a mandate without a term on a document that does not say so', function () {
    Storage::fake(config('firma.disk'));
    fakeCapture();
    captureMandate(without: ['venta_sin_plazo']);
    $service = captureService($this->team->id);
    ($this->real)();
    ($this->closer)($this->sales);
    $on = ($this->allowed)();
    Closers::assign($on);
    Funnel::move($on, 'conversacion', 'Ha llamado');
    Mandates::prepare($on, ['servicio_id' => $service->id, 'comision' => 1, 'meses' => 0, 'precio' => 95000], $this->sales->id);
    expect(OwnerIntakes::submit(OwnerIntake::query()->findOrFail($on->intake_id), CAPTURE_OWNER)['ok'])->toBeTrue()->and($on->refresh()->encargo_estado)->toBe('preparado')->and(SignatureRequest::query()->count())->toBe(0);
});

it('gives an opportunity to anybody of the team, also without a calendar, and to nobody from outside', function () {
    fakeCapture();
    ($this->real)();
    ($this->closer)($this->sales);
    $on = ($this->allowed)();
    Closers::assign($on);
    $colleague = captureUser($this->team, 'admin');   // not in «Equipo comercial»
    $page = fn () => Livewire::test(OpportunityPage::class, ['oportunidad' => $on->id]);
    $page()->callAction('asignar', ['user_id' => $colleague->id])->assertHasNoActionErrors();
    expect($on->refresh()->responsable_id)->toBe($colleague->id);
    Closers::share(Settings::forTeam($this->team->id));
    expect($on->refresh()->responsable_id)->toBe($colleague->id);   // it stays theirs
    $page()->callAction('asignar', ['user_id' => User::factory()->create()->id])->assertHasActionErrors(['user_id']);
    // Calls and meetings stay with whoever has a calendar.
    $page()->mountAction('cita')->assertActionDataSet(['user_id' => $this->sales->id]);
    Livewire::test(FunnelPage::class)->selectTableRecords([$on->id])->callAction(TestAction::make('asignarVarias')->table()->bulk(), ['user_id' => $this->sales->id]);
    expect($on->refresh()->responsable_id)->toBe($this->sales->id);
});

it('lets the owner add the others with their share, and somebody of the team fill it in without accepting anything for them', function () {
    Storage::fake(config('firma.disk'));
    fakeCapture();
    captureMandate();
    $service = captureService($this->team->id);
    ($this->real)();
    ($this->closer)($this->sales);
    $on = ($this->allowed)();
    Closers::assign($on);
    Funnel::move($on, 'conversacion', 'Ha llamado');
    Mandates::prepare($on, ['servicio_id' => $service->id, 'comision' => 1, 'meses' => 6, 'precio' => 95000], $this->sales->id);
    $url = $on->refresh()->encargo['enlace'];
    $intake = OwnerIntake::query()->findOrFail($on->intake_id);
    $mine = $url.'?equipo='.$intake->teamToken($this->sales->id);
    $this->get($url)->assertOk()->assertSee(__('captacion.formulario.anadir'))->assertSee('name="privacy"', false)->assertDontSee(__('captacion.formulario.equipo_ayuda'));
    $this->get($url.'?equipo='.$this->sales->id.'.'.str_repeat('a', 64))->assertOk()->assertSee('name="privacy"', false);   // made up: it is the owner's form
    $this->get($mine)->assertOk()->assertSee(__('captacion.formulario.equipo_ayuda'))->assertDontSee('name="privacy"', false);

    $other = ['name' => 'Otra Ficticia', 'tax_id' => '44444444A', 'email' => 'otra.ficticia@example.com', 'phone' => '600000002', 'type' => 'propietario', 'share' => '60'];
    $form = [...array_diff_key(CAPTURE_OWNER, ['privacy' => 1]), 'holder_type' => 'propietario', 'ownership_pct' => '50', 'co_owners' => [$other], '_token' => $intake->formToken()];
    $by = ['equipo' => $intake->teamToken($this->sales->id)];
    $this->post($url, [...$form, 'first_name' => ['x'], 'co_owners' => [['name' => ['x'], 'share' => ['x']]]] + $by)->assertStatus(422);
    $form['co_owners'][0]['share'] = '50';
    $this->post($url, $form)->assertStatus(422);   // the owner does have to accept
    $this->post($url, $form + $by)->assertOk()->assertSee(__('captacion.formulario.equipo_gracias'));

    $profile = OwnerProfile::query()->where('party_id', $on->refresh()->party_id)->sole();
    expect($on->encargo_estado)->toBe('pendiente_firma')->and($profile->ownership_pct)->toBe(50.0)->and($profile->coOwners()['propietario_2'])->toMatchArray(['type' => 'propietario', 'share' => 50.0])
        ->and($profile->privacy_consent_at)->toBeNull()->and($profile->consent_evidence)->toBeNull()
        ->and($intake->refresh()->privacy_accepted_at)->toBeNull()->and($intake->consent)->toBeNull();
});

it('takes the form with what is missing or wrong in it, and tells whoever carries the lead what to look at before anybody signs', function () {
    Storage::fake(config('firma.disk'));
    fakeCapture();
    captureMandate();
    $service = captureService($this->team->id);
    ($this->real)();
    ($this->closer)($this->sales);
    $on = ($this->allowed)();
    Closers::assign($on);
    Funnel::move($on, 'conversacion', 'Ha llamado');
    Mandates::prepare($on, ['servicio_id' => $service->id, 'comision' => 1, 'meses' => 6, 'precio' => 95000], $this->sales->id);
    $intake = OwnerIntake::query()->findOrFail($on->refresh()->intake_id);
    $sent = [...CAPTURE_OWNER, 'tax_id' => '33333333X', 'email' => '', 'property_type' => '', 'cadastral_reference' => '', 'ownership_pct' => '50',
        'co_owners' => [['name' => 'Otra Ficticia', 'tax_id' => '44444444A', 'email' => 'otra', 'phone' => '', 'share' => '60']]];

    // Who they are, which home it is and their acceptance: without that there is nothing to take.
    foreach ([['first_name' => ''], ['property_address' => ''], ['privacy' => null], ['co_owners' => [['name' => '', 'phone' => '600000002']]]] as $without) {
        expect(OwnerIntakes::submit($intake, [...$sent, ...$without])['ok'])->toBeFalse();
    }
    // And only what is essential is asked for again.
    expect(OwnerIntakes::submit($intake, [...$sent, 'first_name' => ''])['errors'])->toHaveCount(1);
    app()->setLocale('en');
    expect(OwnerIntakes::submit($intake, $sent))->toBe(['ok' => true, 'errors' => []])->and(app()->getLocale())->toBe('en');
    app()->setLocale('es');
    $profile = OwnerProfile::query()->where('party_id', $on->refresh()->party_id)->sole();
    expect($on->encargo_estado)->toBe('datos_recibidos')->and(SignatureRequest::query()->count())->toBe(0)
        ->and($profile->only(['tax_id', 'ownership_pct']))->toBe(['tax_id' => '33333333X', 'ownership_pct' => 50.0])
        ->and($profile->coOwners()['propietario_2'])->toMatchArray(['email' => 'otra', 'phone' => null, 'share' => 60.0]);
    $told = Communication::query()->where('channel', 'email')->where('email', $this->sales->email)->pluck('body')->first(fn (string $body): bool => str_contains($body, __('captacion.avisos.encargo_parado')));
    expect($told)->toContain('110 %')->toContain(__('propietarios.formulario.documento_invalido'))->toContain('Propietario 2: ')->toContain($on->reference())->not->toContain('33333333X')
        ->and($this->sales->notifications()->where('data->title', __('captacion.avisos.encargo_parado'))->count())->toBe(1);
    Livewire::test(OpportunityPage::class, ['oportunidad' => $on->id])->assertOk()->assertSee('110 %')->assertSee(__('captacion.encargo.corregir_ficha'));

    // Sent again, what they leave blank does not erase what the file already had.
    Mandates::prepare($on, ['servicio_id' => $service->id, 'comision' => 1, 'meses' => 6, 'precio' => 95000, ...$on->only(['party_id', 'property_id'])], $this->sales->id);
    $again = OwnerIntake::query()->findOrFail($on->refresh()->intake_id);
    expect($again->is($intake))->toBeFalse()->and(OwnerIntakes::submit($again, [...$sent, 'fiscal_address' => '', 'ownership_pct' => '', 'co_owners' => []])['ok'])->toBeTrue();
    $profile->refresh();
    expect($profile->fiscal_address)->toBe(CAPTURE_OWNER['fiscal_address'])->and($profile->ownership_pct)->toBe(50.0)->and($profile->coOwners())->toHaveKey('propietario_2')
        ->and($on->refresh()->encargo_estado)->toBe('datos_recibidos');

    // Corrected on the file. A share is never needed; ones that do not add up do not reach the contract.
    $rows = $profile->co_owners;
    $rows[0] = [...$rows[0], 'email' => 'otra.ficticia@example.com'];
    $profile->fill(['tax_id' => '33333333P', 'co_owners' => $rows])->save();
    PropertyTerms::query()->where('property_id', $on->property_id)->sole()->fill(['cadastral_reference' => '9872023VH5797S0001WX'])->save();
    Party::query()->findOrFail($on->party_id)->update(['email' => 'persona.ficticia@example.com']);
    expect(Mandates::retry($on, $this->sales->id))->toBe('preparado')->and(SignatureRequest::query()->count())->toBe(0);
    $rows[0]['share'] = null;
    $profile->refresh()->fill(['ownership_pct' => null, 'co_owners' => $rows])->save();
    expect(Mandates::retry($on, $this->sales->id))->toBe('pendiente_firma')
        // Without a mobile they sign too, only by email and with no code by SMS.
        ->and(SignatureRequest::query()->sole()->signers->firstWhere('role', 'propietario_2')->only(['email', 'phone', 'require_phone_2fa']))->toBe(['email' => 'otra.ficticia@example.com', 'phone' => null, 'require_phone_2fa' => false]);
});

it('sends the form for their data on its own at any stage, and what comes back stays on their file with nothing to sign', function () {
    Storage::fake(config('firma.disk'));
    Storage::fake(RecordDocument::DISK);
    fakeCapture();
    captureMandate();
    $service = captureService($this->team->id);
    ($this->real)();
    ($this->closer)($this->sales);
    $on = ($this->allowed)();
    Closers::assign($on);
    Funnel::move($on, 'conversacion', 'Ha llamado');
    $page = fn () => Livewire::test(OpportunityPage::class, ['oportunidad' => $on->id]);
    $page()->callAction('formulario', ['canales' => ['whatsapp'], 'cuerpo' => 'Sin enlace'])->assertHasActionErrors(['cuerpo']);
    $page()->callAction('formulario', ['canales' => ['email'], 'email' => null])->assertHasActionErrors(['email']);
    expect($on->refresh()->intake_id)->toBeNull()->and(captureSent())->toBe([]);

    // One message, with a short link; the stage stays and nobody is chased.
    $pending = fn (): int => $on->messages()->where('estado', 'pendiente')->count();
    $before = [$on->estado, $pending()];
    $page()->callAction('formulario', ['canales' => ['whatsapp', 'email'], 'email' => 'persona.ficticia@example.com'])->assertHasNoActionErrors();
    $on->refresh();
    $sent = captureSent();
    preg_match('#https?://\S+#', $sent[0], $link);
    expect($sent)->toHaveCount(1)->and($sent[0])->toStartWith('Hola, Persona.')->and($link[0])->toContain('/alta/')
        ->and([$on->estado, $pending()])->toBe($before)->and($on->encargo_estado)->toBeNull()
        ->and($on->messages()->where('etapa', 'formulario')->pluck('estado', 'canal')->all())->toBe(['whatsapp' => 'enviado', 'email' => 'enviado']);
    $page()->assertSee(__('captacion.formulario.estados.activo'));

    // Again before they fill it in: the same link, not another.
    $page()->callAction('formulario', ['canales' => ['whatsapp']])->assertHasNoActionErrors();
    expect(captureSent()[1])->toContain($link[0])->and(OwnerIntake::query()->count())->toBe(1);

    // Whatever they send is taken, and whoever carries it is told what to look at.
    $intake = OwnerIntake::query()->sole();
    $path = parse_url($link[0], PHP_URL_PATH);
    $this->get($path.'?lang=es')->assertOk()->assertSee('anadir-titular')->assertSee('documentos[ibi][]', false)->assertDontSee(__('captacion.formulario.tras_enviar'));
    $this->post($path, ['_token' => $intake->formToken(), 'lang' => 'es', 'co_owners' => [['name' => 'Otra Ficticia', 'tax_id' => '44444444A', 'email' => '', 'phone' => '']],
        'documentos' => ['ibi' => [UploadedFile::fake()->createWithContent('ibi.pdf', "%PDF-1.4\n%%EOF\n")]]] + CAPTURE_OWNER)->assertOk()->assertDontSee(__('captacion.formulario.gracias'));
    $on->refresh();
    expect([$on->estado, $on->encargo_estado, $on->signature_request_id])->toBe([$before[0], null, null])->and(SignatureRequest::query()->count())->toBe(0)
        ->and($on->party_id)->not->toBeNull()->and($on->property_id)->not->toBeNull()->and($intake->refresh()->outcome)->toBe('pendiente_agencia')
        ->and(OwnerProfile::query()->where('party_id', $on->party_id)->sole()->coOwners())->toHaveKey('propietario_2')
        ->and(RecordDocument::query()->sole()->property_id)->toBe($on->property_id)
        ->and($this->sales->notifications()->where('data->title', __('captacion.avisos.formulario_recibido'))->count())->toBe(1);
    $page()->assertSee(__('captacion.formulario.estados.usado'))->assertSee(__('captacion.formulario.por_revisar'))->assertSee(__('captacion.formulario.abrir_ficha'));

    // The mandate, afterwards, starts from that owner and that home, with no more terms than the usual ones.
    $page()->mountAction('encargo')->assertActionDataSet(['party_id' => $on->party_id, 'property_id' => $on->property_id]);

    // Once it is being prepared, the same button sends the form of the mandate.
    $other = ($this->allowed)(['telefono' => '600000072']);
    Closers::assign($other);
    Funnel::move($other, 'conversacion', 'Ha llamado');
    Mandates::sendForm($other, ['canales' => ['whatsapp'], 'cuerpo' => Mandates::formMessage($other), 'clave' => 'uno'], $this->sales->id);
    $loose = $other->refresh()->intake_id;
    Mandates::prepare($other, ['servicio_id' => $service->id, 'comision' => 1, 'meses' => 6, 'precio' => 95000], $this->sales->id);
    expect(OwnerIntake::query()->findOrFail($loose)->state())->toBe('revocado')->and($other->refresh()->encargo_estado)->toBe('pendiente_datos');
    $asked = $other->intake_id;
    Mandates::sendForm($other, ['canales' => ['whatsapp'], 'cuerpo' => Mandates::formMessage($other), 'clave' => 'dos'], $this->sales->id);
    expect($other->refresh()->intake_id)->toBe($asked);
    // Nobody is asked after opting out, and their link stops working.
    Funnel::move($other, 'baja', 'Prueba');
    expect(Mandates::mayAsk($other->refresh()))->toBeFalse()->and(OwnerIntake::query()->findOrFail($asked)->state())->toBe('revocado');

    // On the client's file it is at the top.
    Livewire::test(ViewOwner::class, ['record' => $on->party_id])->assertOk()->assertActionVisible('send_owner_form');
});

it('keeps the papers attached to the form on the files of the owner and of the home, and never holds the mandate for them', function () {
    Storage::fake(config('firma.disk'));
    Storage::fake(RecordDocument::DISK);
    fakeCapture();
    captureMandate();
    $service = captureService($this->team->id);
    ($this->real)();
    ($this->closer)($this->sales);
    $on = ($this->allowed)();
    Closers::assign($on);
    Funnel::move($on, 'conversacion', 'Ha llamado');
    Mandates::prepare($on, ['servicio_id' => $service->id, 'comision' => 1, 'meses' => 6, 'precio' => 95000], $this->sales->id);
    $intake = OwnerIntake::query()->findOrFail($on->refresh()->intake_id);
    $url = parse_url($on->encargo['enlace'], PHP_URL_PATH);
    $pdf = fn (string $name): UploadedFile => UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n%%EOF\n");
    $sent = ['_token' => $intake->formToken(), 'lang' => 'es'] + CAPTURE_OWNER;
    $this->get($url.'?lang=es')->assertOk()->assertSee(__('captacion.formulario.adjuntar_texto'))->assertSee('documentos[ibi][]', false);

    // Nothing is kept of a form that is not taken, and it is said.
    $this->post($url, [...$sent, 'property_address' => '', 'documentos' => ['ibi' => [$pdf('ibi.pdf')]]])->assertStatus(422)->assertSee(__('captacion.formulario.archivos_otra_vez'));
    expect(RecordDocument::query()->count())->toBe(0);

    $this->post($url, [...$sent, 'documentos' => [
        'dni_nie' => [UploadedFile::fake()->image('cara.jpg'), UploadedFile::fake()->image('dorso.jpg')], 'ibi' => [$pdf('ibi.pdf')], 'otra_cosa' => [$pdf('nadie.pdf')],
        'nota_simple' => [UploadedFile::fake()->createWithContent('nota.pdf', '<html><script>1</script></html>')], 'escritura' => 'texto',
    ]])->assertOk()->assertSee('nota.pdf')->assertDontSee('cara.jpg');
    $on->refresh();
    $kept = RecordDocument::query()->orderBy('id')->get();
    expect($on->encargo_estado)->toBe('pendiente_firma')
        ->and($kept->map->only(['category', 'original_name', 'party_id', 'property_id'])->all())->toBe([
            ['category' => 'dni_nie', 'original_name' => 'cara.jpg', 'party_id' => $on->party_id, 'property_id' => null],
            ['category' => 'dni_nie', 'original_name' => 'dorso.jpg', 'party_id' => $on->party_id, 'property_id' => null],
            ['category' => 'ibi', 'original_name' => 'ibi.pdf', 'party_id' => null, 'property_id' => $on->property_id]])
        ->and(Storage::disk(RecordDocument::DISK)->allFiles(RecordDocument::folder($this->team->id)))->toHaveCount(3)
        ->and($this->sales->notifications()->where('data->title', __('captacion.formulario.archivos_titulo'))->count())->toBe(1);
    // The owner's file shows both, the home's too: the home's only to whoever may work on it.
    Livewire::test(ViewOwner::class, ['record' => $on->party_id])->assertOk()->assertDontSee(__('documentos.sections.homes'));
    $this->admin->givePermissionTo(Permission::findOrCreate('Update:Property', 'web'));
    $this->actingAs($this->admin->fresh());
    Livewire::test(ViewOwner::class, ['record' => $on->party_id])->assertOk()->assertSee(__('documentos.sections.homes'));
    Livewire::test(RecordFiles::class, ['owner' => 'property', 'ownerId' => $on->property_id])->assertCanSeeTableRecords($kept->where('category', 'ibi'));
});

it('stops asking for the details of whoever sends them in a message', function (string $said, bool $stops) {
    Storage::fake(config('firma.disk'));
    fakeCapture();
    $service = captureService($this->team->id);
    ($this->real)();
    foreach (['datos_1', 'datos_2', 'datos_3'] as $stage) {
        Text::draft(['team_id' => $this->team->id, 'etapa' => $stage, 'cuerpo' => 'Te faltan tus datos: {enlace_datos}'])->approve();
    }
    ($this->closer)($this->sales);
    $on = ($this->allowed)();
    Closers::assign($on);
    Funnel::move($on, 'conversacion', 'Ha llamado');
    Mandates::prepare($on, ['servicio_id' => $service->id, 'comision' => 1, 'meses' => 6, 'precio' => 95000], $this->sales->id);
    $left = fn (): int => $on->messages()->where('estado', 'pendiente')->whereIn('etapa', ['datos_1', 'datos_2', 'datos_3'])->count();
    $before = $left();
    ($this->writes)($said);
    expect($before)->toBeGreaterThan(0)->and($left())->toBe($stops ? 0 : $before);
})->with([['Mi DNI es 33333333-P', true], ['x1234567l', true], ['', true], ['Vale, luego lo miro. Mi móvil es el 600000001', false]]);

it('does not send a mandate that does not say what was agreed, nor without all its owners, and takes it up again', function () {
    Storage::fake(config('firma.disk'));
    fakeCapture();
    captureMandate(without: ['venta_penalizacion_pct']);
    $service = captureService($this->team->id);
    ($this->real)();
    ($this->closer)($this->sales);
    $on = ($this->allowed)();
    Closers::assign($on);
    Funnel::move($on, 'conversacion', 'Ha llamado');
    Mandates::prepare($on, ['servicio_id' => $service->id, 'comision' => 1, 'meses' => 6, 'precio' => 95000], $this->sales->id);
    $two = [...CAPTURE_OWNER, 'co_owners' => [['name' => 'Otra Ficticia', 'tax_id' => '44444444A', 'email' => 'otra.ficticia@example.com', 'phone' => '600000002'], ['name' => '', 'tax_id' => '']]];
    expect(OwnerIntakes::submit(OwnerIntake::query()->findOrFail($on->intake_id), $two)['ok'])->toBeTrue()
        ->and($on->refresh()->encargo_estado)->toBe('preparado')->and(SignatureRequest::query()->count())->toBe(0)
        ->and($this->sales->notifications()->where('data->title', __('captacion.avisos.encargo_parado'))->count())->toBe(1);

    captureMandate();
    expect(Mandates::retry($on, $this->sales->id))->toBe('pendiente_firma')->and($on->firma->signers()->pluck('email', 'role')->all())->toMatchArray(['propietario' => 'persona.ficticia@example.com', 'propietario_2' => 'otra.ficticia@example.com'])
        ->and($on->firma->values)->toMatchArray(['propietario_2_nombre' => 'Otra Ficticia', 'propietario_2_documento' => '44444444A']);

    // Declined, sent again and given up: it stops being possible to sign it.
    captureSigns($on->firma, 'rechazada');
    expect($on->refresh()->only(['estado', 'encargo_estado']))->toBe(['estado' => 'encargo', 'encargo_estado' => 'rechazado']);
    Mandates::retry($on, $this->sales->id);
    $last = $on->refresh()->firma;
    Funnel::move($on, 'perdido', 'Ya no vende', byHand: true);
    expect($last->refresh()->status)->toBe('anulada')->and($on->refresh()->encargo_estado)->toBeNull();
});

it('never leaves two mandates to sign for one home, nor sends one with the module off, and keeps a client as a client', function () {
    Storage::fake(config('firma.disk'));
    fakeCapture();
    captureMandate();
    $service = captureService($this->team->id);
    ($this->real)();
    ($this->closer)($this->sales);
    $on = ($this->allowed)();
    Closers::assign($on);
    Funnel::move($on, 'conversacion', 'Ha llamado');
    $terms = ['servicio_id' => $service->id, 'comision' => 1, 'meses' => 6, 'precio' => 95000];
    Mandates::prepare($on, $terms, $this->sales->id);
    $first = OwnerIntake::query()->findOrFail($on->intake_id);

    // Off: prepared, and nothing to sign. A form of a mandate made again since never brings a rental contract.
    config(['modules.enabled' => []]);
    expect(OwnerIntakes::submit($first, CAPTURE_OWNER)['ok'])->toBeTrue()->and($on->refresh()->encargo_estado)->toBe('preparado')
        ->and(Mandates::retry($on, $this->sales->id))->toBe('preparado')->and(SignatureRequest::query()->count())->toBe(0);
    config(['modules.enabled' => ['clarto-captacion-automatizada']]);
    $known = [...$terms, 'party_id' => $on->party_id, 'property_id' => $on->property_id];
    expect(Mandates::prepare($on, $known, $this->sales->id))->toBe('pendiente_firma');
    $first->forceFill(['outcome' => 'error_firma'])->save();
    expect(fn () => OwnerIntakes::retry($first))->toThrow(SigningFailed::class)->and(SignatureRequest::query()->count())->toBe(1);

    // The one already out cannot be cancelled: there is no other one.
    $out = $on->firma;
    $out->forceFill(['environment' => 'otro'])->save();
    expect(captureReason(fn () => Mandates::prepare($on, [...$known, 'precio' => 90000], $this->sales->id)))->toBe('firma_sin_anular')->and($on->refresh()->only(['encargo_estado', 'signature_request_id']))->toBe(['encargo_estado' => 'pendiente_firma', 'signature_request_id' => $out->id]);
    $out->forceFill(['environment' => null])->save();
    Mandates::prepare($on, [...$known, 'precio' => 90000], $this->sales->id);
    expect($out->refresh()->status)->toBe('anulada')->and(SignatureRequest::query()->where('status', '!=', 'anulada')->sole()->id)->toBe($on->refresh()->signature_request_id);

    // Another opportunity of theirs that turns out to be the same home.
    $twin = ($this->allowed)(['telefono' => $on->phone()]);
    Closers::assign($twin);
    Funnel::move($twin, 'conversacion', 'Ha llamado');
    Mandates::prepare($twin, [...$terms, 'precio' => 80000, 'party_id' => $on->party_id], $this->sales->id);
    expect(OwnerIntakes::submit(OwnerIntake::query()->findOrFail($twin->intake_id), CAPTURE_OWNER)['errors'])->toBe([])
        ->and($twin->refresh()->only(['encargo_estado', 'property_id']))->toBe(['encargo_estado' => 'datos_recibidos', 'property_id' => null])
        ->and((float) PropertyTerms::query()->where('property_id', $on->property_id)->sole()->sale_price)->toBe(90000.0)->and(SignatureRequest::query()->count())->toBe(2);
    Funnel::move($twin, 'perdido', 'Es el mismo piso', byHand: true);

    // Signed, and whoever had to tell failed: the next round sees it. What they write afterwards does not make them new.
    $on->firma->forceFill(['status' => 'completada', 'completed_at' => now()])->save();
    Engine::tick();
    expect($on->refresh()->only(['estado', 'encargo_estado']))->toBe(['estado' => 'captado', 'encargo_estado' => 'firmado']);
    $count = Opportunity::query()->count();
    ($this->writes)('Muchas gracias');
    expect(Opportunity::query()->count())->toBe($count)->and($on->messages()->where('direccion', 'in')->sole()->cuerpo)->toBe('Muchas gracias')->and($on->refresh()->estado)->toBe('captado')->and($twin->refresh()->estado)->toBe('perdido')
        ->and($this->sales->notifications()->where('data->title', __('captacion.avisos.respuesta'))->count())->toBe(1);
    ($this->writes)('BAJA', id: 'in-2');
    expect($on->refresh()->estado)->toBe('captado')->and(DB::table('clarto_whatsapp_optouts')->count())->toBe(1);
});

it('goes on with the appointment to come whatever is said of the one before, and takes the same day twice', function () {
    fakeCapture();
    ($this->real)();
    Text::draft(['team_id' => $this->team->id, 'etapa' => 'retomar', 'cuerpo' => 'Quedamos en volver a hablar.'])->approve();
    ($this->closer)($this->sales);
    $on = ($this->allowed)();
    $first = Agenda::book($on, $this->sales->id, 'llamada', Carbon::parse('2027-01-13 12:00', 'Europe/Madrid'));
    Carbon::setTestNow(Carbon::parse('2027-01-13 12:30', 'Europe/Madrid')->utc());
    Agenda::close($first, 'realizada', 'desde_ghl');
    expect($on->refresh()->estado)->toBe('cita_pendiente');
    Agenda::book($on, $this->sales->id, 'llamada', Carbon::parse('2027-01-14 12:00', 'Europe/Madrid'));
    $reminders = fn (): int => $on->messages()->where('etapa', 'recordatorio')->where('estado', 'pendiente')->count();
    $before = $reminders();
    Engine::tick();
    Agenda::result($first->refresh(), 'pensarlo');
    expect($before)->toBeGreaterThan(0)->and($reminders())->toBe($before)->and($on->refresh()->estado)->toBe('cita')->and($first->refresh()->resultado)->toBe('pensarlo');

    // One held with the mandate already under way is asked about too, and does not take it back.
    Funnel::move($on, 'encargo', 'Acepta');
    Carbon::setTestNow(Carbon::parse('2027-01-14 13:20', 'Europe/Madrid')->utc());
    Engine::tick();
    expect($on->refresh()->estado)->toBe('encargo')->and($this->sales->notifications()->where('data->title', __('captacion.avisos.sin_resultado'))->count())->toBe(1);

    $other = ($this->allowed)();
    Funnel::move($other, 'conversacion', 'Ha llamado');
    $day = Carbon::parse('2027-01-25 09:00', 'Europe/Madrid');
    Sequences::later($other, $day);
    Funnel::cancelMessages($other, 'ha_respondido');
    Carbon::setTestNow(now()->addMinute());
    Sequences::later($other, $day);
    expect($other->messages()->where('etapa', 'retomar')->where('estado', 'pendiente')->count())->toBe(1);
});

it('keeps what an owner writes whichever of its two WhatsApp notices arrives first, and what is written on the phone without a recipient', function () {
    fakeCapture();
    ($this->real)();
    $on = ($this->allowed)(['telefono' => '600000060']);
    $notice = fn (string $event, array $payload, string $id): string => WhatsApp::handleEvent(['id' => $id, 'event' => $event, 'session' => 'captacion-'.$this->team->id, 'payload' => $payload]);
    $says = ['id' => 'false_34600000060@c.us_A1', 'from' => '34600000060@c.us', 'body' => '¿Cuánto cobráis?', 'fromMe' => false];
    $notice('message.any', $says, 'evt_1');
    $notice('message', $says, 'evt_1');
    $notice('message', $says, 'evt_1');
    expect($on->messages()->where('direccion', 'in')->count())->toBe(1);

    $notice('message.any', ['id' => 'true_34600000060@c.us_B2', 'from' => '34600000099@c.us', 'to' => null, 'body' => 'Te llamo yo', 'fromMe' => true, 'source' => 'app'], 'evt_2');
    expect($on->messages()->where('etapa', 'manual')->count())->toBe(1);
});

it('applies once what GoHighLevel says even if it fails, refuses what makes no sense there, and is quiet when a person writes on the phone', function () {
    $ghl = fakeGhl();
    ($this->real)([...CAPTURE_GHL, 'agenda_ghl' => true, 'ia_ghl' => true, 'ia_aislamiento' => 'Probado']);
    Text::draft(['team_id' => $this->team->id, 'etapa' => 'tras_llamada', 'cuerpo' => 'Texto de prueba tras la llamada.'])->approve();
    ($this->closer)($this->sales);
    $on = ($this->allowed)(['telefono' => '600000060']);
    Closers::assign($on);
    Engine::tick();
    expect($on->refresh()->ghl_agente)->toBeTrue();
    Carbon::setTestNow(now()->addMinutes(15));
    WhatsApp::handleEvent(['event' => 'message.any', 'session' => 'captacion-'.$this->team->id, 'payload' => ['id' => 'movil-1', 'from' => '34600000099@c.us', 'to' => '34600000060@c.us', 'body' => 'Soy yo, desde el móvil', 'fromMe' => true, 'source' => 'app']], 'evento-movil-1');
    expect($on->messages()->where('provider_id', 'movil-1')->sole()->etapa)->toBe('manual')->and($on->messages()->where('etapa', 'agente')->count())->toBe(0)->and($on->refresh()->ghl_agente)->toBeFalse();

    Funnel::move($on, 'conversacion', 'Ha llamado');
    Engine::tick();
    $card = (string) $on->refresh()->ghl_opportunity_id;
    $write = function (string $result) use ($ghl, $card): void {
        $ghl->opportunities[$card]['customFields'][] = ['id' => 'opLlamada', 'value' => __('captacion.resultados.'.$result)];
    };
    $write('pensarlo');
    $ghl->down = true;
    Engine::tick();
    Engine::tick();
    $told = fn (): int => Event::query()->where('motivo', 'resultado_en_ghl')->count();
    expect($on->refresh()->estado)->toBe('negociacion')->and($on->messages()->where('etapa', 'tras_llamada')->count())->toBe(1)->and($told())->toBe(1);
    $ghl->down = false;
    Engine::tick();
    Engine::tick();
    expect($on->refresh()->estado)->toBe('negociacion')->and($on->messages()->where('etapa', 'tras_llamada')->count())->toBe(1)->and($told())->toBe(1)
        ->and(array_column($ghl->opportunities[$card]['customFields'], 'id'))->not->toContain('opLlamada')->and($on->analisis)->not->toHaveKey('ghl_resultado');

    // From «discarded» to «lost» is another reason, not another chance.
    Funnel::move($on, 'descartado', 'no_elegible');
    Engine::tick();
    $ghl->opportunities[$card] = [...$ghl->opportunities[$card], 'pipelineStageId' => 'f-perdido', 'status' => 'lost'];
    Engine::tick();
    expect($on->refresh()->estado)->toBe('perdido')->and($ghl->opportunities[$card])->toMatchArray(['pipelineStageId' => 'f-perdido', 'status' => 'lost']);
    $write('acepta');
    Engine::tick();
    Engine::tick();
    expect($on->refresh()->estado)->toBe('perdido')->and(array_column($ghl->opportunities[$card]['customFields'], 'id'))->not->toContain('opLlamada')
        ->and($this->sales->notifications()->where('data->title', __('captacion.avisos.resultado_no_valido'))->count())->toBe(1);
});

it('leaves the mandate prepared while simulating, except with one of our own contacts', function () {
    Storage::fake(config('firma.disk'));
    fakeCapture();
    captureMandate();
    $service = captureService($this->team->id);
    ($this->real)(['simulacion' => true]);
    foreach (['600000081' => false, '600000082' => true] as $phone => $ours) {
        $on = Funnel::add($this->team->id, ['telefono' => (string) $phone, 'nombre' => 'Contacto', 'prueba' => $ours], $this->admin);
        Funnel::grant($on, 'cliente', 'Es uno de los nuestros');
        Funnel::move($on, 'conversacion', 'Prueba');
        Mandates::prepare($on, ['servicio_id' => $service->id, 'comision' => 1, 'meses' => 6, 'precio' => 95000], $this->admin->id);
        $data = [...CAPTURE_OWNER, 'phone' => (string) $phone, ...($ours ? ['tax_id' => '44444444A', 'email' => 'otra.ficticia@example.com', 'cadastral_reference' => '9872023VH5797S0002EM'] : [])];
        expect(OwnerIntakes::submit(OwnerIntake::query()->findOrFail($on->intake_id), $data)['errors'])->toBe([])->and($on->refresh()->encargo_estado)->toBe($ours ? 'pendiente_firma' : 'preparado');
    }
    expect(SignatureRequest::query()->count())->toBe(1);
    Http::assertNothingSent();
});

it('gives each result of the call its own way on, said here or in GoHighLevel, and stops when the owner answers', function (string $result, string $state, string $stage, array $waiting, string $where) {
    $ghl = fakeGhl();
    ($this->real)(CAPTURE_GHL);
    foreach (['tras_llamada', 'seguir_1', 'propuesta_1', 'retomar', 'reagendar'] as $one) {
        Text::draft(['team_id' => $this->team->id, 'etapa' => $one, 'cuerpo' => 'Texto de prueba: '.$one.'.'])->approve();
    }
    ($this->closer)($this->sales);
    $on = ($this->allowed)();
    Agenda::book($on, $this->sales->id, 'llamada', Carbon::parse('2027-01-13 12:00', 'Europe/Madrid'));
    Engine::tick();
    $on->refresh();
    Carbon::setTestNow(Carbon::parse('2027-01-13 12:20', 'Europe/Madrid')->utc());
    Line::query()->update(['status_at' => now()]);
    if ($where === 'liberu') {
        $this->actingAs($this->sales);
        Livewire::test(OpportunityPage::class, ['oportunidad' => $on->id])->callAction('resultado', ['resultado' => $result, ...($result === 'seguimiento' ? ['dia' => '2027-01-25'] : [])])->assertHasNoActionErrors();
    } else {
        $ghl->opportunities[$on->ghl_opportunity_id]['customFields'] = [...$ghl->opportunities[$on->ghl_opportunity_id]['customFields'], ['id' => 'opLlamada', 'value' => __('captacion.resultados.'.$result)], ...($result === 'seguimiento' ? [['id' => 'opFecha', 'fieldValueDate' => 1800835200000]] : [])];
    }
    Engine::tick();
    $events = Event::query()->where('tipo', 'estado')->count();
    Engine::tick();
    expect($on->refresh()->estado)->toBe($state)->and(Event::query()->where('tipo', 'estado')->count())->toBe($events)->and(Appointment::query()->sole()->resultado)->toBe($result)
        ->and($ghl->opportunities[$on->ghl_opportunity_id]['pipelineStageId'])->toBe($stage)->and(array_column($ghl->opportunities[$on->ghl_opportunity_id]['customFields'], 'id'))->not->toContain('opLlamada')
        ->and($on->messages()->whereIn('etapa', ['tras_llamada', 'seguir_1', 'propuesta_1', 'retomar', 'reagendar'])->orderBy('id')->pluck('etapa')->all())->toBe($waiting)
        ->and($this->sales->notifications()->where('data->title', __('captacion.avisos.preparar_encargo'))->count())->toBe($result === 'acepta' ? 1 : 0);
    if ($result === 'seguimiento') {
        expect($on->seguir_en->timezone('Europe/Madrid')->format('Y-m-d H:i'))->toBe('2027-01-25 10:00');
    }
    if ($result === 'pensarlo') {
        expect(captureSent())->toContain('Texto de prueba: tras_llamada.');
        ($this->writes)('Lo he hablado en casa');
        expect($on->messages()->where('etapa', 'seguir_1')->sole()->only(['estado', 'motivo']))->toBe(['estado' => 'cancelado', 'motivo' => 'ha_respondido'])->and($on->refresh()->estado)->toBe('negociacion');
    }
})->with([
    ['no_asiste', 'cita_cancelada', 'f-cancelada', ['reagendar']],
    ['acepta', 'encargo', 'f-encargo', []],
    ['propuesta', 'negociacion', 'f-negociacion', []],
    ['pensarlo', 'negociacion', 'f-negociacion', ['tras_llamada', 'seguir_1']],
    ['seguimiento', 'negociacion', 'f-negociacion', ['retomar']],
    ['no_interesado', 'perdido', 'f-perdido', []],
    ['no_elegible', 'descartado', 'f-descartado', []],
])->with(['liberu', 'ghl']);

it('leaves the home with whoever GoHighLevel gives the call to, in turns or by hand', function () {
    $ghl = fakeGhl();
    ($this->real)([...CAPTURE_GHL, 'agenda_ghl' => true]);
    $calendars = ['calendario_llamada' => 'calendarioFicticio', 'calendario_video' => 'videoFicticio'];
    ($this->closer)($this->sales, [...$calendars, 'ghl_user_id' => 'usuarioUno']);
    $second = ($this->closer)($this->admin, [...$calendars, 'ghl_user_id' => 'usuarioDos']);
    $on = ($this->allowed)();
    Closers::assign($on);
    Engine::tick();
    expect($on->refresh()->responsable_id)->toBe($this->sales->id);
    $now = fn (): array => [Appointment::query()->sole()->user_id, $on->refresh()->responsable_id, $ghl->opportunities[$on->ghl_opportunity_id]['assignedTo']];
    $told = fn (User $user): int => $user->notifications()->where('data->title', __('captacion.avisos.cita'))->count();
    $reminders = fn (): int => $on->messages()->where('etapa', 'recordatorio')->where('estado', 'pendiente')->count();

    $ghl->events = [['id' => 'cita-1', 'calendarId' => 'videoFicticio', 'assignedUserId' => 'usuarioDos', 'appoinmentStatus' => 'confirmed', 'startTime' => '2027-01-14 12:00:00', 'address' => 'https://meet.google.com/abc-defg-hij']];
    Engine::tick();
    Engine::tick();
    expect($now())->toBe([$this->admin->id, $this->admin->id, 'usuarioDos'])->and([$told($this->sales), $told($this->admin), $reminders()])->toBe([0, 1, 2])
        ->and(Appointment::query()->sole()->only(['modalidad', 'enlace']))->toBe(['modalidad' => 'videollamada', 'enlace' => 'https://meet.google.com/abc-defg-hij']);

    // Given to the other by hand, at the same time: told once, and the owner's reminders are still there.
    $ghl->events[0]['assignedUserId'] = 'usuarioUno';
    Engine::tick();
    Engine::tick();
    expect($now())->toBe([$this->sales->id, $this->sales->id, 'usuarioUno'])->and([$told($this->sales), $told($this->admin), $reminders()])->toBe([1, 1, 2]);

    // The free hours asked for are those of that person, not of anybody in the calendar.
    Agenda::slots($second, 'llamada');
    expect(collect($ghl->calls)->last(fn (array $call): bool => str_ends_with($call[1], '/free-slots'))[2]['userId'])->toBe('usuarioDos');
});

it('tells whoever has the appointment on time, asks what came of it, and takes the hour in GoHighLevel too', function () {
    $ghl = fakeGhl();
    ($this->real)([...CAPTURE_GHL, 'agenda_ghl' => true]);
    $closer = ($this->closer)($this->sales, ['calendario_llamada' => 'calendarioFicticio']);
    $on = ($this->allowed)();
    Engine::tick();
    $ghl->slots = ['2027-01-14T12:00:00+01:00'];
    expect(array_map(fn (Carbon $at): string => $at->format('d H:i'), Agenda::slots($closer, 'llamada')))->toBe(['14 12:00'])
        ->and(captureReason(fn () => Agenda::book($on->refresh(), $this->sales->id, 'llamada', Carbon::parse('2027-01-14 13:00', 'Europe/Madrid'))))->toBe('hueco_ocupado');
    Agenda::book($on, $this->sales->id, 'llamada', Carbon::parse('2027-01-14 12:00', 'Europe/Madrid'));
    expect(Appointment::query()->sole()->ghl_event_id)->toBe('cita-liberu')->and(Agenda::slots($closer, 'llamada'))->toBe([])
        ->and(Communication::query()->where('channel', 'email')->where('email', $this->sales->email)->count())->toBe(1);

    $told = fn (string $what): int => $this->sales->notifications()->where('data->title', __('captacion.avisos.'.$what))->count();
    foreach (['2027-01-13 12:05' => 1, '2027-01-13 18:00' => 1, '2027-01-14 11:05' => 2] as $at => $times) {
        Carbon::setTestNow(Carbon::parse($at, 'Europe/Madrid')->utc());
        Engine::tick();
        expect($told('cita_proxima'))->toBe($times);
    }
    foreach (['2027-01-14 12:20' => 0, '2027-01-14 13:20' => 1, '2027-01-15 12:20' => 2, '2027-01-17 12:20' => 3, '2027-01-19 12:20' => 3] as $at => $times) {
        Carbon::setTestNow(Carbon::parse($at, 'Europe/Madrid')->utc());
        Engine::tick();
        expect($told('sin_resultado'))->toBe($times)->and($on->refresh()->estado)->toBe('cita_pendiente');
    }
});

it('does not guess which home an appointment is about, and stops its agent at the limit of the month', function () {
    $ghl = fakeGhl();
    ($this->real)([...CAPTURE_GHL, 'agenda_ghl' => true, 'ia_ghl' => true, 'ia_aislamiento' => 'Probado', 'ia_max_mes' => 1]);
    ($this->closer)($this->sales, ['calendario_llamada' => 'calendarioFicticio']);
    $on = ($this->allowed)(['telefono' => '600000060']);
    Closers::assign($on);
    Engine::tick();
    expect($on->refresh()->ghl_agente)->toBeTrue();

    // What its agent says reaches the conversation here.
    $says = fn (string $id): string => WhatsApp::handleEvent(['event' => 'message.any', 'session' => 'captacion-'.$this->team->id, 'payload' => ['id' => $id, 'from' => '34600000099@c.us', 'to' => '34600000060@c.us', 'body' => 'Respuesta ficticia', 'fromMe' => true]], 'evento-'.$id);
    Carbon::setTestNow(now()->addMinutes(15));
    expect($says('ag-1'))->toBe('procesado')->and($says('mensaje-1'))->toBe('ignorado')->and($on->messages()->where('etapa', 'agente')->sole()->cuerpo)->toBe('Respuesta ficticia');
    Engine::tick();
    expect($on->refresh()->ghl_agente)->toBeFalse()->and($this->admin->notifications()->where('data->title', __('captacion.avisos.ia_agotada'))->count())->toBe(1);

    $twin = ($this->allowed)(['telefono' => '600000060']);
    Funnel::move($twin, 'conversacion', 'Ha llamado');
    $ghl->events = [['id' => 'cita-1', 'calendarId' => 'calendarioFicticio', 'appoinmentStatus' => 'confirmed', 'startTime' => '2027-01-14 12:00:00']];
    Engine::tick();
    Engine::tick();
    expect(Appointment::query()->count())->toBe(0)->and($twin->refresh()->ghl_contact_id)->toBe('contactoFicticio')->and(DB::table('notifications')->where('data', 'like', '%'.trim((string) json_encode(__('captacion.avisos.cita_ambigua')), '"').'%')->count())->toBe(1);

    // With its reference in the title it is known.
    $ghl->events[0]['title'] = 'Llamada '.$twin->reference();
    Engine::tick();
    expect(Appointment::query()->sole()->opportunity_id)->toBe($twin->id);
});

it('never puts down to one home what an owner with several has said of who knows which', function () {
    $ghl = fakeGhl();
    ($this->real)(CAPTURE_GHL);
    ($this->closer)($this->sales);
    $on = ($this->allowed)(['telefono' => '600000060']);
    $twin = ($this->allowed)(['telefono' => '600000060']);
    foreach ([$on, $twin] as $one) {
        Closers::assign($one);
        Funnel::move($one, 'conversacion', 'Ha llamado');
    }
    Engine::tick();
    $states = fn (): array => [$on->refresh()->estado, $twin->refresh()->estado];
    $notices = fn (): int => $this->sales->notifications()->where('data->title', __('captacion.avisos.varios_inmuebles'))->count();
    $tell = fn (string $what, ?string $card = null): string => Ghl::told(['evento' => $what, 'contact_id' => 'contactoFicticio', 'cita_id' => null, 'oportunidad_id' => $card]);
    expect($twin->refresh()->ghl_opportunity_id)->not->toBe($on->refresh()->ghl_opportunity_id);

    expect($tell('sin_interes'))->toBe('ambiguo')->and($tell('sin_interes'))->toBe('ambiguo')->and($states())->toBe(['conversacion', 'conversacion'])->and($notices())->toBe(1);
    // What its agent writes on the contact is not about any of them either, and does not stay there to be applied later.
    $ghl->contact['customFields'][] = ['id' => 'campoResultado', 'value' => 'interesado'];
    $tell('lectura');
    expect($states())->toBe(['conversacion', 'conversacion'])->and($notices())->toBe(2)->and(array_column($ghl->contact['customFields'], 'id'))->not->toContain('campoResultado');

    // By its id there is no doubt, and one that is not theirs changes nothing.
    expect($tell('sin_interes', 'oportunidad-de-otro'))->toBe('ignorado')->and($tell('sin_interes', $on->ghl_opportunity_id))->toBe('procesado')->and($states())->toBe(['perdido', 'conversacion']);
    Funnel::move($on, 'conversacion', 'Vuelve');
    // Wanting no more messages is about the person.
    expect($tell('baja'))->toBe('procesado')->and($states())->toBe(['baja', 'baja']);
});

it('knows which home an answer is about by what it answers to, by its reference or because its agent has asked', function () {
    $ghl = fakeGhl();
    ($this->real)(CAPTURE_GHL);
    ($this->closer)($this->sales, ['calendario_llamada' => 'calendarioFicticio']);
    $on = ($this->allowed)(['telefono' => '600000060']);
    $twin = ($this->allowed)(['telefono' => '600000060']);
    foreach ([$on, $twin] as $i => $one) {
        Closers::assign($one);
        Funnel::move($one, 'contactado', 'Primer mensaje');
        $one->messages()->create(['team_id' => $this->team->id, 'direccion' => 'out', 'etapa' => 'inicial', 'cuerpo' => 'Texto', 'estado' => 'enviado', 'clave' => 'ini-'.$i, 'provider_id' => 'true_34600000060@c.us_ABCDEF'.$i, 'enviado_en' => now()]);
    }
    Engine::tick();
    $answers = fn (string $body, string $id, array $more = []): string => WhatsApp::handleEvent(['event' => 'message', 'session' => 'captacion-'.$this->team->id, 'payload' => ['id' => $id, 'from' => '34600000060@c.us', 'body' => $body, 'fromMe' => false, ...$more]], 'evento-'.$id);
    $states = fn (): array => [$on->refresh()->estado, $twin->refresh()->estado];
    $said = fn (Opportunity $one): array => $one->messages()->where('direccion', 'in')->orderBy('id')->get()->pluck('cuerpo')->all();

    // Of neither for sure: none is moved, and whoever carries it is told once.
    $answers('Sí, cuéntame', 'v-1');
    $answers('¿Seguís ahí?', 'v-2');
    expect($states())->toBe(['contactado', 'contactado'])->and($this->sales->notifications()->where('data->title', __('captacion.avisos.varios_inmuebles'))->count())->toBe(1);

    // Its agent has asked them and writes the reference: the summary, the messages and the appointment are of that one.
    $ghl->contact['customFields'] = [['id' => 'campoResumen', 'value' => "Inmueble: {$on->reference()}\nMotivación: se muda"], ['id' => 'campoInteres', 'value' => 'alto']];
    $ghl->events = [['id' => 'cita-9', 'calendarId' => 'calendarioFicticio', 'appoinmentStatus' => 'confirmed', 'startTime' => '2027-01-14 12:00:00']];
    Ghl::told(['evento' => 'lectura', 'contact_id' => 'contactoFicticio', 'cita_id' => null, 'oportunidad_id' => null]);
    expect($states())->toBe(['cita', 'contactado'])->and($said($on))->toBe(['Sí, cuéntame', '¿Seguís ahí?'])->and($said($twin))->toBe([])
        ->and(Appointment::query()->sole()->opportunity_id)->toBe($on->id)->and($on->ghl_resumen)->toContain('se muda')->and($twin->ghl_resumen)->toBeNull();

    // An answer to a message of ours, or with its reference, needs nobody.
    $answers('Este también', 'v-3', ['replyTo' => ['id' => 'ABCDEF1']]);
    expect($states())->toBe(['cita', 'conversacion'])->and($said($twin))->toBe(['Este también']);
    $answers('Lo del '.$on->reference().' lo vemos en la llamada', 'v-4');
    expect($said($on))->toHaveCount(3);

    // A day later it is not taken for granted any more; a person says it from the panel.
    Carbon::setTestNow(now()->addDays(2));
    $answers('Una cosa más', 'v-5');
    expect(Message::query()->where('motivo', 'varios_inmuebles')->count())->toBe(1);
    $this->actingAs($this->sales);
    Livewire::test(OpportunityPage::class, ['oportunidad' => $twin->id])->assertActionVisible('aclarar')->callAction('aclarar')->assertHasNoActionErrors()->assertActionHidden('aclarar');
    expect($said($twin))->toBe(['Este también', 'Una cosa más']);
});

it('keeps on the card what its agent has found out, and the day the owner asks for even if the agent does not write it', function () {
    $ghl = fakeGhl();
    ($this->real)(CAPTURE_GHL);
    Text::draft(['team_id' => $this->team->id, 'etapa' => 'retomar', 'cuerpo' => 'Quedamos en volver a hablar.'])->approve();
    ($this->closer)($this->sales);
    $on = ($this->allowed)();
    Engine::tick();
    ($this->writes)('Ahora no puedo. Escríbeme mejor el 20 de enero, por favor');
    $card = fn (): array => array_column($ghl->opportunities[$on->refresh()->ghl_opportunity_id]['customFields'], 'value', 'id');
    Engine::tick();
    expect($on->refresh()->seguir_en->timezone('Europe/Madrid')->format('Y-m-d H:i'))->toBe('2027-01-20 10:00')->and($on->messages()->where('etapa', 'retomar')->where('estado', 'pendiente')->count())->toBe(1)
        ->and(array_column($ghl->contact['customFields'], 'value', 'id')['campoFicha'])->toContain('20/01/2027');
    $ghl->contact['customFields'][] = ['id' => 'campoResumen', 'value' => 'Motivación: se muda'];
    $ghl->contact['customFields'][] = ['id' => 'campoInteres', 'value' => 'medio'];
    Engine::tick();
    expect(array_column($ghl->contact['customFields'], 'id'))->toBe(['campoFicha'])->and($card())->toMatchArray(['opResumen' => 'Motivación: se muda', 'opInteres' => __('captacion.intereses.medio'), 'opVolver' => '2027-01-20']);
});

it('understands the day an owner asks for, and nothing else', function (string $said, ?string $day) {
    expect(Clock::asked($said, Carbon::parse('2027-01-12 11:00', 'Europe/Madrid'))?->toDateString())->toBe($day);
})->with([
    ['Escríbeme el 20 de enero', '2027-01-20'], ['mejor me escribís en febrero', '2027-02-01'], ['Contáctame dentro de dos semanas', '2027-01-26'], ['Hablamos a mediados de marzo', '2027-03-15'],
    ['escribidme el 3/2', '2027-02-03'], ['Ahora no, vuelve a escribirme la semana que viene', '2027-01-18'], ['Llámame en un mes', '2027-02-12'],
    ['Llámame el 14 de enero', null], ['Escríbeme el 25 de enero a las 10', null], ['Me mudo en marzo. Escríbeme cuando quieras', null], ['Me escribisteis el 10 de enero', null],
    ['Quiero vender antes de marzo', null], ['Escríbeme el 31 de febrero', null], ['Hablamos en diciembre', null], ['Sí, cuéntame', null],
]);

it('follows up a proposal only once it is said to have been sent, with what the owner said on the call', function (string $where) {
    $ghl = fakeGhl();
    ($this->real)(CAPTURE_GHL);
    Text::draft(['team_id' => $this->team->id, 'etapa' => 'propuesta_1', 'cuerpo' => 'Texto general.'])->approve();
    Text::draft(['team_id' => $this->team->id, 'etapa' => 'propuesta_1', 'objecion' => 'honorarios', 'cuerpo' => 'Texto de honorarios para {motivacion}.'])->approve();
    ($this->closer)($this->sales);
    $on = ($this->allowed)();
    Closers::assign($on);
    Funnel::move($on, 'conversacion', 'Ha llamado');
    Engine::tick();
    Agenda::after($on->refresh(), 'propuesta');
    $waiting = fn (): int => $on->messages()->where('etapa', 'propuesta_1')->count();
    $late = fn (): int => $this->sales->notifications()->where('data->title', __('captacion.avisos.propuesta_espera'))->count();
    expect($waiting())->toBe(0)->and($late())->toBe(0);

    // Ours to send: whoever has it is reminded, and the owner is not given up for it.
    foreach (['2027-01-15 12:30' => 1, '2027-01-20 12:30' => 2, '2027-01-27 12:30' => 3, '2027-02-24 12:30' => 3] as $at => $times) {
        Carbon::setTestNow(Carbon::parse($at, 'Europe/Madrid')->utc());
        Line::query()->update(['status_at' => now()]);
        Engine::tick();
        expect($late())->toBe($times)->and($on->refresh()->estado)->toBe('negociacion');
    }
    expect($waiting())->toBe(0);

    if ($where === 'liberu') {
        $this->actingAs($this->sales);
        Livewire::test(OpportunityPage::class, ['oportunidad' => $on->id])->callAction('propuestaEnviada', ['objecion' => 'honorarios', 'motivacion' => 'mudarte pronto, mira https://ejemplo.es'])->assertHasActionErrors(['motivacion']);
        Livewire::test(OpportunityPage::class, ['oportunidad' => $on->id])->callAction('propuestaEnviada', ['objecion' => 'honorarios', 'motivacion' => 'mudarte antes de verano'])->assertHasNoActionErrors()->assertActionHidden('propuestaEnviada');
    } else {
        $ghl->opportunities[$on->ghl_opportunity_id]['customFields'] = [['id' => 'opLlamada', 'value' => 'Propuesta enviada'], ['id' => 'opObjecion', 'value' => 'Los honorarios'], ['id' => 'opMotivacion', 'value' => 'mudarte antes de verano']];
        Engine::tick();
        expect($ghl->opportunities[$on->ghl_opportunity_id]['customFields'])->not->toContain(['id' => 'opObjecion', 'value' => 'Los honorarios']);
    }
    expect($waiting())->toBe(1)->and($on->refresh()->motivacion)->toBe('mudarte antes de verano')->and(DB::table('clarto_captacion_opportunities')->where('id', $on->id)->value('motivacion'))->not->toContain('verano');
    Carbon::setTestNow(Carbon::parse('2027-02-26 13:00', 'Europe/Madrid')->utc());
    Line::query()->update(['status_at' => now()]);
    Engine::tick();
    expect(captureSent())->toContain('Texto de honorarios para mudarte antes de verano.')->not->toContain('Texto general.');

    // Now it is the owner's turn: with no word from them it closes fourteen working days after the proposal (24 February), not after our last reminder.
    foreach (['2027-03-16 12:00' => 'negociacion', '2027-03-16 13:00' => 'perdido'] as $at => $state) {
        Carbon::setTestNow(Carbon::parse($at, 'Europe/Madrid')->utc());
        Engine::tick();
        expect($on->refresh()->estado)->toBe($state);
    }
    expect($on->motivo)->toBe('plazo_vencido');
})->with(['liberu', 'ghl']);

it('counts the time to close from the last thing the owner said, even with a reminder of ours after it', function (bool $answers, string $state) {
    fakeCapture();
    ($this->real)();
    $on = ($this->allowed)();
    $start = now();
    $row = ['team_id' => $this->team->id, 'enviar_en' => $start];
    $last = $on->messages()->create([...$row, 'etapa' => 'datos_3', 'clave' => 'datos-3', 'estado' => 'enviado', 'enviado_en' => $start->copy()->addDays(7)]);
    $on->forceFill(['estado' => 'encargo', 'estado_en' => $start, 'encargo_estado' => 'pendiente_datos', 'encargo_en' => $start, 'ultima_interaccion' => $last->enviado_en])->save();
    if ($answers) {
        Carbon::setTestNow($start->copy()->addDays(6));
        $on->messages()->create([...$row, 'direccion' => 'in', 'etapa' => 'respuesta', 'clave' => 'in-6', 'estado' => 'recibido', 'enviado_en' => now()]);
    }
    Carbon::setTestNow($start->copy()->addDays(21));
    Engine::tick();
    expect($on->refresh()->estado)->toBe($state);
})->with(['calla' => [false, 'perdido'], 'contesta' => [true, 'encargo']]);

it('lets its agent talk only once GoHighLevel has, word for word, what the owner has read from us', function () {
    $ghl = fakeGhl();
    $ghl->forgets = true;
    ($this->real)([...CAPTURE_GHL, 'agenda_ghl' => true, 'ia_ghl' => true, 'ia_aislamiento' => 'Probado']);
    ($this->closer)($this->sales, ['calendario_llamada' => 'calendarioFicticio']);
    $on = ($this->allowed)();
    $tagged = fn (): bool => collect($ghl->calls)->contains(fn (array $c): bool => $c[0] === 'POST' && in_array('captacion-particulares-agente', (array) ($c[2]['tags'] ?? []), true));
    Engine::tick();
    expect(captureSent())->toHaveCount(1)->and($on->refresh()->only(['estado', 'ghl_agente']))->toBe(['estado' => 'contactado', 'ghl_agente' => false])->and($tagged())->toBeFalse()
        ->and(Event::query()->where('motivo', 'GoHighLevel: '.__('captacion.motivos.ghl_sin_ficha'))->exists())->toBeTrue();

    $ghl->forgets = false;
    Engine::tick();
    $sheet = fn (): string => array_column($ghl->contact['customFields'], 'value', 'id')['campoFicha'];
    expect($on->refresh()->ghl_agente)->toBeTrue()->and($tagged())->toBeTrue()->and($sheet())->toContain('«'.captureSent()[0].'»');

    // What a person writes is not told as ours, and another home of the same owner goes with its own reference and message.
    ($this->writes)('Cuéntame más');
    $twin = ($this->allowed)(['telefono' => $on->phone()]);
    $twin->messages()->create(['team_id' => $this->team->id, 'etapa' => 'inicial', 'cuerpo' => 'Sobre la otra casa.', 'estado' => 'entregado', 'clave' => 'inicial:gemela', 'enviado_en' => now()]);
    $on->messages()->create(['team_id' => $this->team->id, 'etapa' => 'manual', 'cuerpo' => 'Escrito a mano.', 'estado' => 'enviado', 'clave' => 'mano', 'enviado_en' => now()]);
    $twin->forceFill(['ghl_contact_id' => 'contactoFicticio'])->save();
    Engine::tick();
    expect($sheet())->toContain($on->reference(), $twin->reference(), captureSent()[0], 'Sobre la otra casa.')->not->toContain('Escrito a mano.');
});

it('greets at once whoever writes first, and its agent says nothing until that has gone out', function () {
    fakeGhl();
    ($this->real)([...CAPTURE_GHL, 'agenda_ghl' => true, 'ia_ghl' => true, 'ia_aislamiento' => 'Probado']);
    Text::draft(['team_id' => $this->team->id, 'etapa' => 'entrante', 'cuerpo' => 'Saludo de prueba.'])->approve();
    ($this->closer)($this->sales, ['calendario_llamada' => 'calendarioFicticio']);
    Line::query()->update(['status' => 'STOPPED']);
    ($this->writes)('Hola', '34600000077', 'in-9');
    $on = Opportunity::query()->where('origen', 'entrante')->sole();
    expect(captureSent())->toBe([])->and($on->ghl_contact_id)->not->toBeNull()->and($on->ghl_agente)->toBeFalse();

    Line::query()->update(['status' => 'WORKING', 'status_at' => now()]);
    Engine::tick();
    expect(captureSent())->toBe(['Saludo de prueba.'])->and($on->refresh()->ghl_agente)->toBeTrue();

    ($this->writes)('Buenas', '34600000078', 'in-10');   // without any round
    expect(captureSent())->toBe(['Saludo de prueba.', 'Saludo de prueba.']);
});

it('confirms by WhatsApp what its agent books, and again when the link of the video call or the time is another', function () {
    $ghl = fakeGhl();
    ($this->real)([...CAPTURE_GHL, 'agenda_ghl' => true]);
    $calendars = ['calendario_llamada' => 'calendarioFicticio', 'calendario_video' => 'videoFicticio'];
    ($this->closer)($this->sales, $calendars);
    Text::draft(['team_id' => $this->team->id, 'etapa' => 'cita', 'cuerpo' => 'Confirmada a las {hora_cita}.[[ Entra en {enlace_videollamada}]][[ Te llamaremos desde el {telefono_llamada}]]'])->approve();
    Settings::forTeam($this->team->id)->put(['telefono_llamada' => '900 000 000']);
    $on = ($this->allowed)();
    Closers::assign($on);
    Engine::tick();
    $confirmed = fn (): array => array_values(array_filter(captureSent(), fn (string $text): bool => str_starts_with($text, 'Confirmada')));

    // Without an e-mail of theirs, and without a link: they are told anyway, and whoever has it knows what is missing.
    $ghl->events = [['id' => 'cita-1', 'calendarId' => 'videoFicticio', 'appoinmentStatus' => 'confirmed', 'startTime' => '2027-01-14 12:00:00', 'address' => '']];
    Engine::tick();
    expect($confirmed())->toBe(['Confirmada a las 12:00.'])
        ->and($this->sales->notifications()->where('data->body', 'like', '%'.__('captacion.avisos.sin_enlace').'%')->count())->toBe(1);

    $ghl->events[0]['address'] = 'https://meet.google.com/abc-defg-hij';
    Engine::tick();
    Engine::tick();
    expect(array_slice($confirmed(), 1))->toBe(['Confirmada a las 12:00. Entra en https://meet.google.com/abc-defg-hij']);

    $ghl->events[0]['startTime'] = '2027-01-14 17:00:00';
    Engine::tick();
    Engine::tick();
    expect(array_slice($confirmed(), 2))->toBe(['Confirmada a las 17:00. Entra en https://meet.google.com/abc-defg-hij']);

    // Of a phone call they are told the number instead, so that they know who it is.
    $ghl->events[] = ['id' => 'cita-2', 'calendarId' => 'calendarioFicticio', 'appoinmentStatus' => 'confirmed', 'startTime' => '2027-01-13 12:00:00', 'address' => ''];
    Engine::tick();
    expect(last($confirmed()))->toBe('Confirmada a las 12:00. Te llamaremos desde el 900 000 000');
});

it('leaves the WhatsApp and the e-mail to the team for working hours', function (string $now, string $goes) {
    ($this->real)();
    ($this->closer)($this->sales);
    $on = ($this->allowed)();
    Closers::assign($on);
    Queue::fake();
    Carbon::setTestNow(Carbon::parse($now, 'Europe/Madrid')->utc());
    Notices::closer($on->refresh(), 'prueba', 'Aviso de prueba');
    Queue::assertPushed(CallQueuedClosure::class, fn (CallQueuedClosure $job): bool => Carbon::instance($job->delay)->setTimezone('Europe/Madrid')->format('Y-m-d H:i') === $goes);
})->with([
    'in hours' => ['2027-01-12 11:00', '2027-01-12 11:00'],
    'at night' => ['2027-01-12 23:11', '2027-01-13 10:00'],
    'too early' => ['2027-01-13 09:59', '2027-01-13 10:00'],
    'a Friday evening' => ['2027-01-15 20:00', '2027-01-18 10:00'],
    'a Sunday' => ['2027-01-17 12:00', '2027-01-18 10:00'],
]);

it('leaves any other WhatsApp to the team for working hours too, unless its hour was chosen', function () {
    config(['modules.enabled' => ['clarto-captacion-automatizada', 'clarto-whatsapp']]);
    fakeCapture();
    WhatsAppLine::forTeam($this->team->id)->forceFill(['status' => WhatsAppLine::WORKING])->save();
    WeeklySettings::forTeam($this->team->id)->fill(['partners' => [['user_id' => $this->sales->id, 'whatsapp' => '+34 600 000 077']]])->save();
    Queue::fake();
    Carbon::setTestNow(Carbon::parse('2027-01-16 10:00', 'Europe/Madrid')->utc());   // a Saturday
    expect(Responsible::whatsApp($this->team->id, $this->sales, 'Aviso', 'prueba-1'))->toBeNull()->and(captureSent())->toBe([]);
    Queue::assertPushed(CallQueuedClosure::class, fn (CallQueuedClosure $job): bool => Carbon::instance($job->delay)->setTimezone('Europe/Madrid')->format('Y-m-d H:i') === '2027-01-18 10:00');
    Responsible::whatsApp($this->team->id, $this->sales, 'Informe', 'prueba-2', anytime: true);
    expect(captureSent())->toBe(['Informe']);
});

it('gives a result to the appointment its card says, and to no other', function () {
    $ghl = fakeGhl();
    ($this->real)(CAPTURE_GHL);
    Text::draft(['team_id' => $this->team->id, 'etapa' => 'tras_llamada', 'cuerpo' => 'Texto de prueba tras la llamada.'])->approve();
    ($this->closer)($this->sales);
    $on = ($this->allowed)();
    $held = fn (string $at): Appointment => Appointment::query()->create(['team_id' => $this->team->id, 'opportunity_id' => $on->id, 'user_id' => $this->sales->id, 'modalidad' => 'llamada', 'empieza_en' => Carbon::parse($at, 'Europe/Madrid')->utc(), 'termina_en' => Carbon::parse($at, 'Europe/Madrid')->addMinutes(15)->utc()]);
    [$first, $second] = [$held('2027-01-11 10:00'), $held('2027-01-12 10:00')];
    Closers::assign($on);
    Funnel::move($on, 'cita_pendiente', 'Prueba');
    Engine::tick();
    $card = fn (): array => array_column($ghl->opportunities[$on->refresh()->ghl_opportunity_id]['customFields'], 'value', 'id');
    $say = function (array $fields) use ($ghl, $on): void {
        $there = &$ghl->opportunities[$on->ghl_opportunity_id]['customFields'];
        $there = [...array_filter($there, fn (array $f): bool => ! array_key_exists($f['id'], $fields)), ...array_map(fn (string $id, string $value): array => ['id' => $id, 'value' => $value], array_keys($fields), $fields)];
        Engine::tick();
        Engine::tick();
    };
    expect($card()['opCita'])->toBe('12/01/2027 10:00 · #'.$second->id);

    // Of another one, or of none: nothing is touched and somebody is told, once.
    $say(['opLlamada' => __('captacion.resultados.pensarlo'), 'opCita' => '11/01/2027 10:00 · #'.$first->id]);
    expect([$first->refresh()->resultado, $second->refresh()->resultado, $on->refresh()->estado])->toBe([null, null, 'cita_pendiente'])->and($card())->not->toHaveKey('opLlamada')->and($card()['opCita'])->toEndWith('#'.$second->id)
        ->and($this->sales->notifications()->where('data->title', __('captacion.avisos.cita_sin_identificar'))->count())->toBe(1);

    // We fail halfway: nothing is kept and nothing is lost. The next round does it, once.
    $broken = true;
    Message::creating(function (Message $message) use (&$broken): void {
        throw_if($broken && $message->etapa === 'tras_llamada', RuntimeException::class, 'A medias');
    });
    $say(['opLlamada' => __('captacion.resultados.pensarlo')]);
    expect([$second->refresh()->only(['resultado', 'estado']), $on->refresh()->estado])->toBe([['resultado' => null, 'estado' => 'confirmada'], 'cita_pendiente'])->and($card())->toHaveKey('opLlamada');
    $broken = false;
    Engine::tick();
    Engine::tick();
    expect([$first->refresh()->resultado, $second->refresh()->resultado, $on->refresh()->estado])->toBe([null, 'pensarlo', 'negociacion'])->and($on->messages()->where('etapa', 'tras_llamada')->count())->toBe(1)
        ->and(Event::query()->where('motivo', 'resultado_en_ghl')->count())->toBe(1)->and($card())->not->toHaveKey('opLlamada')->and($card()['opCita'])->toEndWith('#'.$first->id);

    // The screen answers the one it was opened with, and not one already answered.
    $this->actingAs($this->sales);
    $page = Livewire::test(OpportunityPage::class, ['oportunidad' => $on->id])->mountAction('resultado')->assertActionDataSet(['cita' => $first->id]);
    Agenda::result($first, 'no_interesado');
    $page->setActionData(['resultado' => 'acepta'])->callMountedAction();
    expect($first->refresh()->resultado)->toBe('no_interesado')->and($on->refresh()->estado)->toBe('perdido');
});

it('takes an appointment given another time in GoHighLevel after its result for another one', function () {
    $ghl = fakeGhl();
    ($this->real)([...CAPTURE_GHL, 'agenda_ghl' => true]);
    Text::draft(['team_id' => $this->team->id, 'etapa' => 'tras_llamada', 'cuerpo' => 'Texto de prueba tras la llamada.'])->approve();
    ($this->closer)($this->sales, ['calendario_llamada' => 'calendarioFicticio']);
    $on = ($this->allowed)();
    $ghl->events = [['id' => 'cita-1', 'calendarId' => 'calendarioFicticio', 'appointmentStatus' => 'confirmed', 'startTime' => '2027-01-13 12:00:00']];
    Engine::tick();
    Engine::tick();
    Carbon::setTestNow(Carbon::parse('2027-01-13 12:20', 'Europe/Madrid')->utc());
    Agenda::result(Appointment::query()->sole(), 'pensarlo');
    $ghl->events[0]['startTime'] = '2027-01-15 12:00:00';
    Engine::tick();
    Engine::tick();
    expect(Appointment::query()->orderBy('id')->get()->map->only(['ghl_event_id', 'estado', 'resultado'])->all())->toBe([['ghl_event_id' => null, 'estado' => 'realizada', 'resultado' => 'pensarlo'], ['ghl_event_id' => 'cita-1', 'estado' => 'confirmada', 'resultado' => null]])
        ->and($on->refresh()->estado)->toBe('cita');
});

it('sends the draft of the contract to whoever asks for a proposal, and follows it up from then on, said here or in GoHighLevel', function (string $where) {
    $ghl = fakeGhl();
    ($this->real)(CAPTURE_GHL);
    foreach (['propuesta_envio' => 'La propuesta en PDF de antes.', 'propuesta_1' => 'Seguimiento de prueba.'] as $stage => $body) {
        Text::draft(['team_id' => $this->team->id, 'etapa' => $stage, 'cuerpo' => $body])->approve();   // the first one is still approved in production
    }
    $service = captureService($this->team->id, ['comision' => 3, 'comision_max' => 5, 'meses_min' => 3, 'alcance' => 'Trabajo de prueba.']);
    captureContract();
    ($this->closer)($this->sales);
    $on = ($this->allowed)();
    Agenda::book($on, $this->sales->id, 'llamada', Carbon::parse('2027-01-13 12:00', 'Europe/Madrid'));
    Engine::tick();
    Carbon::setTestNow(Carbon::parse('2027-01-13 12:20', 'Europe/Madrid')->utc());
    Line::query()->update(['status_at' => now()]);
    $terms = ['servicio_id' => $service->id, 'comision' => 4, 'meses' => 5, 'precio' => 95000];
    $this->actingAs($this->sales);
    $page = fn () => Livewire::test(OpportunityPage::class, ['oportunidad' => $on->id]);
    if ($where === 'liberu') {
        $page()->callAction('resultado', ['resultado' => 'propuesta'])->assertHasNoActionErrors();
    } else {
        array_push($ghl->opportunities[$on->refresh()->ghl_opportunity_id]['customFields'], ['id' => 'opLlamada', 'value' => __('captacion.resultados.propuesta')], ['id' => 'opModalidad', 'value' => 'Servicio ficticio'], ['id' => 'opComision', 'value' => '4'], ['id' => 'opMeses', 'value' => '5'], ['id' => 'opPrecio', 'value' => '95000']);
    }
    Engine::tick();
    Sequences::one($on->refresh(), 'propuesta_envio', 'vieja', now());   // one left in the queue by the version before
    Engine::tick();
    $on->refresh();
    $followUps = fn (): array => $on->messages()->where('etapa', 'propuesta_1')->pluck('estado')->all();
    expect($on->estado)->toBe('negociacion')->and(Appointment::query()->sole()->resultado)->toBe('propuesta')->and($on->analisis['propuesta_pendiente'])->toBeTrue()
        ->and($on->messages()->where('etapa', 'propuesta_envio')->pluck('estado')->all())->toBe(['cancelado'])->and(captureSent())->not->toContain('La propuesta en PDF de antes.')->and($followUps())->toBe([])
        ->and($this->sales->notifications()->where('data->title', __('captacion.avisos.preparar_propuesta'))->count())->toBe(1);

    // The draft opens with what was said in GoHighLevel. Sent again, the follow-ups do not begin again.
    $page()->callAction('borrador', ['canales' => ['whatsapp'], ...($where === 'liberu' ? $terms : [])])->assertHasNoActionErrors();
    $page()->callAction('borrador', ['canales' => ['whatsapp']])->assertHasNoActionErrors();
    $on->refresh();
    expect($on->borrador)->toMatchArray(['servicio' => 'Servicio ficticio', 'comision' => 4.0, 'meses' => 5, 'precio' => 95000.0])->and($on->propuesta)->toBeNull()
        ->and($on->analisis)->not->toHaveKey('propuesta_pendiente')->and($on->estado)->toBe('negociacion')->and($followUps())->toBe(['pendiente']);
    $page()->mountAction('encargo')->assertSet('mountedActions.0.data.comision', 4)->assertSet('mountedActions.0.data.meses', 5);   // what was sent is what is prepared
    Engine::tick();
    $card = array_column($ghl->opportunities[$on->ghl_opportunity_id]['customFields'], 'value', 'id');
    expect($ghl->opportunities[$on->ghl_opportunity_id]['monetaryValue'])->toEqual(3800)->and($card['opPropuesta'])->toStartWith('WhatsApp ')->and($card)->not->toHaveKeys(['opLlamada', 'opModalidad', 'opComision', 'opMeses', 'opPrecio'])->and(json_encode($ghl->contact))->not->toContain('95');
    Carbon::setTestNow(Carbon::parse('2027-01-15 13:00', 'Europe/Madrid')->utc());
    Line::query()->update(['status_at' => now()]);
    Engine::tick();
    expect(captureSent())->toContain('Seguimiento de prueba.');
})->with(['liberu', 'ghl']);

it('still opens the proposals sent as a PDF before, until the owner gets a draft or asks for no more', function () {
    fakeCapture();
    ($this->real)();
    $on = ($this->allowed)();
    $on->forceFill(['propuesta' => ['servicio' => 'Servicio ficticio', 'alcance' => null, 'comision' => 4.0, 'meses' => 5, 'precio' => 95000.0, 'exclusiva' => true, 'penalizacion' => 1, 'clave' => 'ficticia', 'estado' => 'enviada', 'en' => now()->toIso8601String()]])->save();
    expect($on->fee())->toBe(3800.0);
    config(['app.staff_only' => true]);   // as the panel is in production
    $link = Proposals::link($on);
    expect($this->get($link)->assertOk()->assertHeader('Content-Type', 'application/pdf')->getContent())->toStartWith('%PDF');
    $this->get(str_replace('signature=', 'signature=0', $link))->assertNotFound();
    Funnel::move($on, 'baja', 'Prueba');
    $this->get($link)->assertNotFound();
});

it('shows the contract in the window and sends it as a draft by WhatsApp and e-mail, with nothing to sign', function () {
    fakeCapture();
    ($this->real)();
    captureService($this->team->id, ['alcance' => 'Trabajo de prueba.']);
    ($this->closer)($this->sales);
    $on = ($this->allowed)();
    $on->lead->forceFill(['precio' => 95000, 'cp' => '46500'])->save();
    Closers::assign($on);
    Funnel::move($on, 'conversacion', 'Ha llamado');
    $page = fn () => Livewire::test(OpportunityPage::class, ['oportunidad' => $on->id]);
    $page()->assertActionHidden('borrador');   // there is no contract to send yet
    $template = captureContract();

    // What it says is in the window, with the terms as they are changed.
    $page()->mountAction('borrador')->assertMountedActionModalSee(['ENCARGO FICTICIO de', 'Persona', 'Ficticia', ', con documento', '__________', '95.000'])
        ->setActionData(['precio' => 90000, 'nombre' => 'Persona Cambiada'])->assertMountedActionModalSee(['90.000', 'Cambiada']);
    $page()->callAction('borrador', ['canales' => ['email'], 'email' => null])->assertHasActionErrors(['email']);
    $page()->callAction('borrador', ['canales' => ['whatsapp'], 'cuerpo' => 'Sin enlace'])->assertHasActionErrors(['cuerpo']);
    expect($on->refresh()->borrador)->toBeNull()->and(captureSent())->toBe([]);

    $before = $on->only(['estado', 'encargo_estado', 'signature_request_id']);
    $page()->callAction('borrador', ['email' => 'persona.ficticia@example.com'])->assertHasNoActionErrors();
    $on->refresh();
    $sent = captureSent();
    expect($sent)->toHaveCount(1)->and($sent[0])->toStartWith('Hola, Persona.')->toContain('/borrador/'.$on->id.'-')
        ->and($on->messages()->where('etapa', 'borrador')->pluck('estado', 'canal')->all())->toBe(['whatsapp' => 'enviado', 'email' => 'enviado'])
        ->and($on->email())->toBe('persona.ficticia@example.com')->and($on->only(['estado', 'encargo_estado', 'signature_request_id']))->toBe($before)
        ->and(SignatureRequest::query()->count())->toBe(0)->and($template->refresh()->used_at)->toBeNull()
        ->and(DB::table('clarto_captacion_opportunities')->where('id', $on->id)->value('borrador'))->not->toContain('95000');
    $page()->assertSee('Borrador del contrato')->assertSee(Drafts::status($on));

    // Its link opens without a session, always the last one; and it goes away with their data.
    preg_match('#https?://\S+#', $sent[0], $link);
    $path = $on->borrador['path'];
    $page()->callAction('borrador', ['canales' => ['whatsapp']])->assertHasNoActionErrors();
    expect($on->refresh()->borrador['path'])->toBe($path);
    auth()->logout();
    config(['app.staff_only' => true]);
    expect($this->get($link[0])->assertOk()->assertHeader('Content-Type', 'application/pdf')->getContent())->toStartWith('%PDF');
    expect(strlen((string) parse_url($link[0], PHP_URL_PATH)))->toBeLessThan(35)->and($link[0])->not->toContain('?');   // short, as every link a client gets
    $this->get(substr($link[0], 0, -1))->assertNotFound();
    $this->travel(61)->days();
    $this->get($link[0])->assertNotFound();
    $this->travel(-61)->days();
    $this->get($link[0])->assertOk();
    Funnel::move($on, 'baja', 'Prueba');
    $this->get($link[0])->assertNotFound();
    expect(Storage::disk(config('firma.disk'))->exists($path))->toBeFalse()->and($on->refresh()->borrador)->toBeNull()->and(Drafts::ready($on))->toBeFalse();
});

it('does not follow up a draft that has not gone out, and tells whoever has it', function () {
    $ghl = fakeGhl();
    ($this->real)(CAPTURE_GHL);
    Text::draft(['team_id' => $this->team->id, 'etapa' => 'propuesta_1', 'cuerpo' => 'Seguimiento de prueba.'])->approve();
    captureService($this->team->id);
    ($this->closer)($this->sales);
    $on = ($this->allowed)();
    $on->lead->forceFill(['precio' => 95000])->save();
    Closers::assign($on);
    Funnel::move($on, 'conversacion', 'Ha llamado');
    Engine::tick();

    // Terms that cannot be, written there: what came of the call counts, and nothing goes out.
    array_push($ghl->opportunities[$on->refresh()->ghl_opportunity_id]['customFields'], ['id' => 'opLlamada', 'value' => __('captacion.resultados.propuesta')], ['id' => 'opModalidad', 'value' => 'Servicio ficticio'], ['id' => 'opComision', 'value' => '150']);
    Engine::tick();
    expect($on->refresh()->only(['estado', 'propuesta']))->toBe(['estado' => 'negociacion', 'propuesta' => null])->and($on->analisis['propuesta_pendiente'])->toBeTrue()
        ->and($this->sales->notifications()->where('data->title', __('captacion.avisos.propuesta_fallida'))->count())->toBe(1);

    // Without a contract in use there is no draft to send: it is only marked as sent. With it, the notice opens the draft.
    expect(Drafts::action($on))->toBe('propuestaEnviada');
    captureContract();
    expect(Drafts::action($on))->toBe('borrador');

    // Neither while simulating nor with WhatsApp down has it gone out.
    $this->actingAs($this->sales);
    $send = fn () => Livewire::test(OpportunityPage::class, ['oportunidad' => $on->id])->callAction('borrador', ['canales' => ['whatsapp']])->assertHasNoActionErrors();
    $followUps = fn (): int => $on->messages()->where('etapa', 'propuesta_1')->count();
    Settings::forTeam($this->team->id)->put(['simulacion' => true]);
    $send();
    Settings::forTeam($this->team->id)->put(['simulacion' => false]);
    $status = Line::query()->value('status');
    Line::query()->update(['status' => 'STOPPED']);
    $send();
    expect($followUps())->toBe(0)->and($on->refresh()->analisis['propuesta_pendiente'])->toBeTrue()->and($on->borrador['enviado'])->toBe([]);
    Line::query()->update(['status' => $status, 'status_at' => now()]);
    $send();
    expect($followUps())->toBe(1)->and($on->refresh()->analisis)->not->toHaveKey('propuesta_pendiente');
});

it('tells GoHighLevel at once who has asked on WhatsApp for no more messages, stopped or with the module off', function (string $how) {
    $ghl = fakeGhl();
    ($this->real)(CAPTURE_GHL);
    $on = ($this->allowed)();
    Engine::tick();
    $how === 'parada' ? Settings::forTeam($this->team->id)->stop('Prueba') : config(['modules.enabled' => []]);
    ($this->writes)('BAJA');
    expect($on->refresh()->only(['estado', 'telefono', 'ghl_baja_pendiente']))->toBe(['estado' => 'baja', 'telefono' => null, 'ghl_baja_pendiente' => false])
        ->and(collect($ghl->calls)->contains(fn (array $c): bool => ($c[2]['dnd'] ?? false) === true && isset($c[2]['dndSettings'])))->toBeTrue()->and(DB::table('clarto_whatsapp_optouts')->count())->toBe(1);
})->with(['parada', 'apagado']);

it('hears there who wants no more messages even with the module off', function () {
    $ghl = fakeGhl();
    ($this->real)(CAPTURE_GHL);
    $on = ($this->allowed)();
    Engine::tick();
    expect($on->refresh()->ghl_contact_id)->not->toBeNull();
    config(['modules.enabled' => []]);
    $ghl->contact['dnd'] = true;
    Carbon::setTestNow(now()->addHours(2));
    Ghl::settle(Settings::forTeam($this->team->id));
    expect($on->refresh()->only(['estado', 'telefono', 'ghl_baja_pendiente']))->toBe(['estado' => 'baja', 'telefono' => null, 'ghl_baja_pendiente' => false])->and(DB::table('clarto_whatsapp_optouts')->count())->toBe(1);
});

it('tells apart wanting no more messages, having the data deleted and ending what was signed', function () {
    Storage::fake(config('firma.disk'));
    fakeCapture();
    captureMandate();
    $service = captureService($this->team->id);
    ($this->real)();
    ($this->closer)($this->sales);
    $notices = fn (User $who, string $what): int => $who->notifications()->where('data->title', __('captacion.avisos.'.$what))->count();

    // Nobody signed anything: gone, and somebody has to answer them.
    $on = ($this->allowed)();
    Engine::tick();
    ($this->writes)('Quiero que eliminéis todos mis datos');
    expect($on->refresh()->only(['estado', 'motivo', 'telefono']))->toBe(['estado' => 'baja', 'motivo' => 'supresion_pedida', 'telefono' => null])->and($notices($this->admin, 'supresion'))->toBe(1);

    // Under way: asking to end it neither ends it nor counts as the other two, and a person calls them.
    $client = ($this->allowed)(['telefono' => '600000060']);
    Closers::assign($client);
    Funnel::move($client, 'conversacion', 'Ha llamado');
    Mandates::prepare($client, ['servicio_id' => $service->id, 'comision' => 1, 'meses' => 6, 'precio' => 95000], $this->sales->id);
    expect(OwnerIntakes::submit(OwnerIntake::query()->findOrFail($client->intake_id), [...CAPTURE_OWNER, 'phone' => '+34 600 000 060'])['errors'])->toBe([]);
    $request = $client->refresh()->firma;
    ($this->writes)('Quiero cancelar el contrato', '34600000060', 'in-2');
    expect($client->refresh()->only(['estado', 'encargo_estado']))->toBe(['estado' => 'encargo', 'encargo_estado' => 'pendiente_firma'])->and($request->refresh()->isFinal())->toBeFalse()
        ->and($client->messages()->where('estado', 'pendiente')->count())->toBe(0)->and($notices($this->sales, 'pide_resolver'))->toBe(1);

    // Signed: their data asked to be deleted, the messages stop, the document stays and somebody tells them so.
    captureSigns($request);
    ($this->writes)('Borrad mis datos', '34600000060', 'in-3');
    expect($client->refresh()->estado)->toBe('captado')->and($request->refresh()->status)->toBe('completada')->and($notices($this->admin, 'supresion'))->toBe(2)
        ->and(DB::table('notifications')->where('data', 'like', '%'.trim((string) json_encode(__('captacion.avisos.supresion_con_contrato')), '"').'%')->count())->toBeGreaterThan(0)
        ->and(DB::table('clarto_whatsapp_optouts')->where('phone', '+34600000060')->exists())->toBeTrue();
});

it('goes to signing with what the owner fills in, never on a template without the penalty, and asks once who else owns it', function () {
    Storage::fake(config('firma.disk'));
    fakeCapture();
    captureMandate(without: ['venta_penalizacion_pct']);
    $service = captureService($this->team->id);
    ($this->real)();
    ($this->closer)($this->sales);
    $on = ($this->allowed)();
    Closers::assign($on);
    Funnel::move($on, 'conversacion', 'Ha llamado');
    $terms = ['servicio_id' => $service->id, 'comision' => 1, 'meses' => 6, 'precio' => 95000];
    Mandates::prepare($on, $terms, $this->sales->id);
    expect(OwnerIntakes::submit(OwnerIntake::query()->findOrFail($on->intake_id), CAPTURE_OWNER)['errors'])->toBe([]);

    // A template that would not say it is not used.
    expect($on->refresh()->encargo_estado)->toBe('preparado')->and(SignatureRequest::query()->count())->toBe(0);
    captureMandate();
    expect(Mandates::retry($on, $this->sales->id))->toBe('pendiente_firma')->and($on->refresh()->firma->values)->toMatchArray(['venta_modalidad' => 'Servicio ficticio']);

    // Prepared again, it goes straight to signing; only while nobody has said who else owns it, they are asked.
    $terms += ['party_id' => $on->party_id, 'property_id' => $on->property_id];
    $on->firma->forceFill(['status' => 'rechazada'])->save();
    expect(Mandates::prepare($on->refresh(), $terms, $this->sales->id))->toBe('pendiente_firma')->and(SignatureRequest::query()->count())->toBe(2);
    $on->refresh()->firma->forceFill(['status' => 'rechazada'])->save();
    $on->forceFill(['encargo' => array_diff_key($on->encargo, ['titulares' => 1])])->save();
    expect(Mandates::prepare($on->refresh(), $terms, $this->sales->id))->toBe('pendiente_datos');
});

it('waits for the day the owner asked for, and lets a person add the phone an advert did not have', function () {
    $ghl = fakeGhl();
    ($this->real)(CAPTURE_GHL);
    Text::draft(['team_id' => $this->team->id, 'etapa' => 'retomar', 'cuerpo' => 'Quedamos en volver a hablar.'])->approve();
    ($this->closer)($this->sales);
    $on = ($this->allowed)();
    Engine::tick();
    ($this->writes)('Escríbeme en febrero');
    $ghl->contact['customFields'][] = ['id' => 'campoVolver', 'value' => '2027-02-10'];
    Engine::tick();
    expect($on->refresh()->seguir_en->timezone('Europe/Madrid')->format('Y-m-d H:i'))->toBe('2027-02-10 10:00');
    Carbon::setTestNow(Carbon::parse('2027-02-08 11:00', 'Europe/Madrid')->utc());
    Engine::tick();
    expect($on->refresh()->estado)->toBe('conversacion');   // 27 days without a word, and it is not lost
    Carbon::setTestNow(Carbon::parse('2027-02-10 10:05', 'Europe/Madrid')->utc());
    Line::query()->update(['status_at' => now()]);
    Engine::tick();
    expect(captureSent())->toContain('Quedamos en volver a hablar.')->and($on->refresh()->seguir_en)->toBeNull();

    $mute = ($this->lead)(['telefono' => null]);
    Engine::tick();
    $quiet = ($this->of)($mute);
    expect($quiet->only(['estado', 'motivo']))->toBe(['estado' => 'perdido', 'motivo' => 'sin_telefono']);
    Carbon::setTestNow(now()->addMinute());
    Funnel::reach($quiet, '600 000 091', 'Persona@Example.com');
    Engine::tick();
    expect($quiet->refresh()->only(['estado', 'telefono_hash']))->toBe(['estado' => 'pendiente_permiso', 'telefono_hash' => PrivateSellers::phoneHash('+34600000091')])->and($quiet->email())->toBe('persona@example.com');
});

it('moves its card in the same go after a result or what the agent writes, and leaves whoever was already there as they were', function () {
    $ghl = fakeGhl();
    $ghl->known = true;
    ($this->real)(CAPTURE_GHL);
    $on = ($this->allowed)();
    Engine::tick();
    expect($on->refresh()->ghl_contact_id)->toBe('contactoFicticio')->and(collect($ghl->calls)->where(1, '/contacts/upsert'))->toHaveCount(0)
        ->and(collect($ghl->calls)->contains(fn (array $c): bool => str_starts_with($c[1], '/contacts/') && (isset($c[2]['name']) || isset($c[2]['source']))))->toBeFalse();
    ($this->writes)('Cuénteme');
    $place = fn (): string => $ghl->opportunities[$on->refresh()->ghl_opportunity_id]['pipelineStageId'];
    $tell = fn (string $what): string => Ghl::told(['evento' => $what, 'contact_id' => 'contactoFicticio', 'cita_id' => null, 'oportunidad_id' => $on->ghl_opportunity_id]);
    $agent = function (string $result) use ($ghl, $tell): void {
        $ghl->contact['customFields'][] = ['id' => 'campoResultado', 'value' => $result];
        $tell('lectura');
    };

    // Nothing here waits for the round of every five minutes.
    $agent('interesado');
    expect($on->refresh()->estado)->toBe('cualificado')->and($place())->toBe('f-cualificado');
    Funnel::move($on, 'cita_pendiente', 'Prueba');
    $ghl->opportunities[$on->ghl_opportunity_id]['customFields'] = [['id' => 'opLlamada', 'value' => __('captacion.resultados.no_interesado')]];
    $tell('oportunidad');
    expect($on->refresh()->estado)->toBe('perdido')->and($place())->toBe('f-perdido');
    Funnel::move($on, 'conversacion', 'Prueba');
    $agent('baja');
    expect($on->refresh()->only(['estado', 'ghl_baja_pendiente']))->toBe(['estado' => 'baja', 'ghl_baja_pendiente' => false])->and($place())->toBe('f-baja')
        ->and(collect($ghl->calls)->contains(fn (array $c): bool => ($c[2]['dnd'] ?? false) === true && isset($c[2]['dndSettings'])))->toBeTrue();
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
    expect($ghl->opportunities[$on->ghl_opportunity_id]['status'])->toBe('abandoned');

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
        ->assertSet('data.ghl_etapas.cita', 'fase-Cita concertada')->assertSet('data.ghl_etapas.captado', 'fase-Inmueble captado')->assertSet('data.ghl_etapas.negociacion', 'fase-Propuesta y seguimiento')->assertSet('data.ghl_etapas', fn (array $pairs): bool => count(array_filter($pairs)) === 13)->call('save')->assertHasNoFormErrors();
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

it('finds a lead by whatever is known of it, wherever it is in the funnel', function () {
    $ana = ($this->lead)(['nombre' => 'Ana Ficticia Núñez', 'telefono' => '600111222', 'email' => 'ana@ejemplo.es', 'titulo' => 'Ático ficticio con terraza', 'precio' => 250000]);
    $blas = ($this->lead)(['nombre' => 'Blas Inventado', 'telefono' => '600333444', 'ciudad' => 'Canet de Berenguer', 'ine' => '46082']);
    ($this->settings)();
    Ingest::run(Settings::forTeam($this->team->id));
    [$ana, $blas] = [($this->of)($ana), ($this->of)($blas)];
    Funnel::move($blas, 'descartado', 'No encaja', byHand: true);
    $manual = Funnel::add($this->team->id, ['nombre' => 'Contacto nuestro', 'telefono' => '600555666', 'ine' => '46220', 'ciudad' => 'Sagunto'], $this->admin);
    $found = fn (string $text): array => Opportunity::matching(Opportunity::query()->where('team_id', $this->team->id), $text);

    foreach (['ana nunez', 'NÚÑEZ', '600 11 12 22', '+34 600-111-222', '0034600111222', '34600111222', '111222', 'ana@ejemplo', 'atico terraza', $ana->reference(), 'cap-'.$ana->id] as $text) {
        expect($found($text))->toBe([$ana->id], $text);
    }
    expect($found('canet blas'))->toBe([$blas->id])->and($found('contacto nuestro'))->toBe([$manual->id])
        ->and($found('ana inventado'))->toBe([])->and($found(' '))->toBe([])->and($found('+'))->toBe([]);

    // Half a reference is enough, and a phone with those digits in it does not get in the way.
    $carla = Opportunity::query()->forceCreate(['id' => 33, 'team_id' => $this->team->id, 'nombre' => 'Carla Inventada', 'telefono' => '600777888', 'estado' => 'contactado', 'estado_en' => now(), 'origen' => 'manual']);
    foreach (['33', '033', '000033', 'cap 33', 'CAP-33', 'cap33', 'cap-00003', 'CÁRLA'] as $text) {
        expect($found($text))->toContain($carla->id)->not->toContain($blas->id);
    }
    expect($found('33'))->toBe([33])->and($found('3334'))->toBe([$blas->id]);

    // One search for the three tabs. Who is out of the board shows too, only while looking for someone.
    $page = Livewire::test(FunnelPage::class)->assertOk()->assertDontSee('Fuera del tablero')
        ->set('fase', 'cierre')->set('buscar', 'blas')->assertSet('fase', '')->assertSee('1 encontrado')->assertSee('Fuera del tablero')
        ->assertCanSeeTableRecords([$blas])->assertCanNotSeeTableRecords([$ana, $manual])->assertDontSee($ana->reference())
        ->set('buscar', 'nadie con ese nombre')->assertSee('Nadie coincide')
        ->call('limpiar')->assertSet('buscar', '')->assertCanSeeTableRecords([$ana, $blas, $manual])->assertDontSee('Fuera del tablero');
    $page->filterTable('ine', ['46082'])->assertCanSeeTableRecords([$blas])->assertCanNotSeeTableRecords([$ana, $manual])->assertSee('1 encontrado')->assertDontSee($ana->reference())
        ->call('limpiar')->filterTable('precio', ['desde' => '200000'])->assertCanSeeTableRecords([$ana])->assertCanNotSeeTableRecords([$blas, $manual])->assertSee('Precio desde 200.000 €')
        ->call('limpiar')->filterTable('entrada', ['hasta' => now()->subDay()->toDateString()])->assertCanNotSeeTableRecords([$ana, $blas, $manual])
        ->call('limpiar')->filterTable('origen', 'manual')->assertCanSeeTableRecords([$manual])->assertCanNotSeeTableRecords([$ana, $blas]);

    // It is still there on coming back from a lead, and gone when a card of «Resumen» opens its own list.
    Livewire::test(FunnelPage::class)->set('buscar', 'blas');
    Livewire::test(FunnelPage::class)->assertSet('buscar', 'blas');
    Livewire::withQueryParams(['filters' => ['estado' => ['values' => ['descartado']]]])->test(FunnelPage::class)->assertSet('buscar', '')->assertCanSeeTableRecords([$blas]);

    // Nobody finds what is not theirs to see.
    $ana->forceFill(['responsable_id' => $this->sales->id])->save();
    $this->actingAs($this->sales);
    Livewire::withQueryParams([])->test(FunnelPage::class)->set('buscar', 'blas')->assertSee('Nadie coincide')->assertDontSee($blas->reference())->set('buscar', 'ana')->assertSee($ana->reference());
});

it('brings back an advert that ran out of time only once it fits a profile', function () {
    $lead = ($this->lead)(['visto_en' => now()->subDays(20)->toDateString()]);
    ($this->settings)();
    Engine::tick();
    expect(($this->of)($lead)->only(['estado', 'perfil']))->toBe(['estado' => 'elegible', 'perfil' => 'generico']);   // like none of the others is still somebody who sells
    Opportunity::query()->delete();
    ($this->settings)(['perfiles' => ['generico' => ['activo' => false]]]);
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

it('does not count as held an appointment nobody has given a result of, and lets it be put right', function () {
    fakeCapture();
    ($this->real)();
    ($this->closer)($this->sales);
    $on = ($this->allowed)();
    $appointment = Agenda::book($on, $this->sales->id, 'llamada', Carbon::parse('2027-01-13 12:00', 'Europe/Madrid'));
    $told = $this->sales->notifications()->count();
    Carbon::setTestNow(Carbon::parse('2027-01-15 12:30', 'Europe/Madrid')->utc());
    Engine::tick();
    $metrics = new Metrics($this->team->id, now()->subWeek(), now());
    expect($appointment->refresh()->unanswered())->toBeTrue()->and($on->refresh()->estado)->toBe('cita_pendiente')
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

it('keeps what is written on the contract of one owner in their draft and in what they sign', function () {
    fakeCapture();
    ($this->real)();
    $service = captureService($this->team->id);
    ($this->closer)($this->sales);
    $on = ($this->allowed)();
    $on->lead->forceFill(['precio' => 95000, 'cp' => '46500'])->save();
    Closers::assign($on);
    Funnel::move($on, 'conversacion', 'Ha llamado');
    $template = captureContract();
    $read = TemplateEditor::read($template, 'es');
    $says = fn (string $text): string => (string) json_encode(['sha' => $read['sha'], 'parrafo' => [1 => $text]]);
    $this->actingAs($this->sales);
    $page = fn () => Livewire::test(OpportunityPage::class, ['oportunidad' => $on->id]);

    $page()->callAction('borrador', ['canales' => ['whatsapp'], 'contrato' => $says('Precio pactado: {{precio_venta}} €')])->assertHasNoActionErrors();
    expect($on->refresh()->borrador['texto']['parrafo'])->toBe([1 => 'Precio pactado: {{precio_venta}} €']);
    // What the owner read is what is prepared.
    $page()->mountAction('encargo')->assertMountedActionModalSee('Precio pactado:')
        ->setActionData(['servicio_id' => $service->id, 'comision' => 1, 'meses' => 6, 'precio' => 95000, 'email' => 'persona.ficticia@example.com'])->callMountedAction()->assertHasNoActionErrors();
    expect(OwnerIntakes::submit(OwnerIntake::query()->findOrFail($on->refresh()->intake_id), CAPTURE_OWNER)['ok'])->toBeTrue();
    expect($on->refresh()->encargo_estado)->toBe('pendiente_firma')->and($on->firma->template_snapshot['texto']['parrafo'])->toBe([1 => 'Precio pactado: {{precio_venta}} €'])
        ->and(TemplateEditor::read($template->refresh(), 'es'))->toBe($read);
})->skipOnWindows();
