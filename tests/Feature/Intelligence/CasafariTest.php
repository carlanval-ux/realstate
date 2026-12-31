<?php

use App\Casafari\Alerts;
use App\Casafari\Answer;
use App\Casafari\Casafari;
use App\Casafari\CasafariException;
use App\Casafari\DailyReport;
use App\Casafari\Models\Area;
use App\Casafari\Models\Call;
use App\Casafari\Models\Daily;
use App\Casafari\Models\Feed;
use App\Casafari\Models\Lead;
use App\Casafari\Models\Report;
use App\Casafari\Models\Zone;
use App\Casafari\PrivateSellers;
use App\Casafari\Reports;
use App\Casafari\Spending;
use App\Casafari\Territory;
use App\Casafari\Tools;
use App\Filament\Casafari\AlertsTable;
use App\Filament\Casafari\AreasTable;
use App\Filament\Casafari\CallBackTask;
use App\Filament\Casafari\PrivateSellersPage;
use App\Filament\Casafari\PrivateSellersTask;
use App\Filament\Casafari\ReportPage;
use App\Filament\Casafari\ReportsPage;
use App\Filament\Casafari\SpendingPage;
use App\Filament\Casafari\ToolsPage;
use App\Filament\Casafari\ZonesPage;
use App\Intelligence\IntelligenceAccess;
use App\Models\Communication;
use App\Models\ProviderSetting;
use App\Models\User;
use App\Models\WhatsAppLine;
use App\Support\ProviderSettings;
use App\Valuations\Municipalities;
use App\WeeklyReport\WeeklySettings;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Liberu\Foundation\Organizations\Models\Team;
use Livewire\Livewire;

function casafariUser(Team $team, string $role): User
{
    $user = User::factory()->create();
    $roleId = DB::table('roles')->where('team_id', $team->id)->where('name', $role)->value('id')
        ?? DB::table('roles')->insertGetId(['team_id' => $team->id, 'name' => $role, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('model_has_roles')->insertOrIgnore(['role_id' => $roleId, 'model_type' => $user->getMorphClass(), 'model_id' => $user->id, 'team_id' => $team->id]);
    $team->users()->syncWithoutDetaching([$user->id => ['role' => 'editor']]);
    $user->forceFill(['current_team_id' => $team->id])->save();

    return $user->fresh();
}

/** CASAFARI, invented: a plan with tokens left, private sellers by page and what each tool answers. */
function fakeCasafari(int $left = 900, string $plan = 'Free', int $pages = 1): void
{
    Http::fake(function (Request $request) use ($left, $plan, $pages) {
        $url = $request->url();
        if (str_starts_with($url, 'https://waha.prueba/')) {
            return Http::response(['id' => 'mensaje-1']);   // WhatsApp, invented
        }
        if (str_contains($url, 'cartociudad.es')) {   // the State's map, which puts every advert in the port
            return Http::response(str_contains($url, '/find')
                ? ['muni' => 'Sagunt/Sagunto', 'type' => 'portal', 'address' => 'MEDITERRANEO', 'portalNumber' => 101, 'poblacion' => 'el Port de Sagunt', 'lat' => 39.6616, 'lng' => -0.2112]
                : ['muni' => 'Sagunt/Sagunto', 'muniCode' => '46220', 'poblacion' => 'el Port de Sagunt', 'postalCode' => '46520']);
        }
        if (str_contains($url, '/locations/77/children')) {
            return Http::response(['location_id' => 77, 'children' => [['id' => 501, 'name' => 'Centro', 'kind' => 'neighbourhood']]]);
        }
        $charged = fn (int $n): array => ['Casafari-Units-Charged' => (string) $n, 'Casafari-Units-Remaining' => (string) ($left - $n)];
        if (str_ends_with($url, '/v1/account')) {
            return Http::response(['account_id' => 'acc', 'plan' => ['id' => strtolower($plan), 'label' => $plan], 'standing' => 'ok', 'can_call' => true, 'units' => ['remaining' => $left]]);
        }
        if (str_contains($url, '/locations/search')) {
            return Http::response(['results' => match (mb_strtolower((string) $request['query'])) {
                // Burjassot, twice and without its surroundings: they are asked for apart.
                'burjassot' => [['location_id' => 88, 'name' => 'Burjassot', 'kind' => 'city'], ['location_id' => 89, 'name' => 'Burjassot', 'kind' => 'city'], ['location_id' => 90, 'name' => 'Burjassot', 'kind' => 'district']],
                'gilet' => [],
                // As CASAFARI really answers (24/12/2026): the city, inside its municipality, and the province.
                'valència', 'valencia' => [['id' => 45, 'name' => 'València', 'kind' => 'city', 'parent_id' => 44, 'breadcrumbs' => [['name' => 'España'], ['name' => 'Comunidad Valenciana'], ['name' => 'València Ciudad']]],
                    ['id' => 44, 'name' => 'València Ciudad', 'kind' => 'city', 'parent_id' => 46, 'breadcrumbs' => [['name' => 'España'], ['name' => 'Comunidad Valenciana'], ['name' => 'Provincia de Valencia']]],
                    ['id' => 46, 'name' => 'Provincia de Valencia', 'kind' => 'province', 'parent_id' => 40, 'breadcrumbs' => [['name' => 'España'], ['name' => 'Comunidad Valenciana']]]],
                default => [['id' => 77, 'name' => 'Sagunto', 'kind' => 'city', 'parent_id' => 70, 'breadcrumbs' => [['name' => 'España'], ['name' => 'Comunidad Valenciana'], ['name' => 'Provincia de Valencia'], ['name' => 'Camp de Morvedre']]],
                    ['id' => 78, 'name' => 'Puerto de Sagunto', 'kind' => 'city', 'parent_id' => 70, 'breadcrumbs' => [['name' => 'España'], ['name' => 'Comunidad Valenciana'], ['name' => 'Provincia de Valencia'], ['name' => 'Camp de Morvedre']]]],
            }]);
        }
        if (str_contains($url, '/v1/locations/50')) {   // where an advert of a whole province is: a neighbourhood, and a town with another spelling
            return Http::response(match (true) {
                str_contains($url, '/501') => ['id' => 501, 'name' => 'Centro', 'kind' => 'neighbourhood', 'parents' => [['name' => 'Provincia de Valencia', 'kind' => 'province'], ['name' => 'Burjassot', 'kind' => 'city']]],
                str_contains($url, '/503') => ['id' => 503, 'name' => 'Benifaraig', 'kind' => 'neighbourhood', 'parents' => [['name' => 'València Ciudad', 'kind' => 'city'], ['name' => 'Pobles del Nord', 'kind' => 'city']]],
                str_contains($url, '/504') => ['id' => 504, 'name' => 'Playa Puerto de Sagunto', 'kind' => 'neighbourhood', 'parents' => [['name' => 'Camp de Morvedre', 'kind' => 'region'], ['name' => 'Puerto de Sagunto', 'kind' => 'city']]],
                str_contains($url, '/505') => ['id' => 505, 'name' => "Área de Canet d'En Berenguer", 'kind' => 'city', 'parents' => [['name' => 'Camp de Morvedre', 'kind' => 'region']]],
                default => ['id' => 502, 'name' => 'Sagunto', 'kind' => 'city', 'parents' => []],
            });
        }
        if (str_contains($url, '/v1/locations/8')) {
            return Http::response(['parents' => [['name' => 'España'], ['name' => str_contains($url, '/88') ? 'Comunidad Valenciana' : 'Aragón']]]);
        }
        if (str_contains($url, '/alerts/')) {
            return match (true) {
                str_ends_with($url, '/alerts/webhooks') => Http::response(['webhook' => ['url' => $request['url'], 'signing_secret' => 'whsec_'.base64_encode('clave-ficticia')]]),
                str_ends_with($url, '/rotate-secret') => Http::response(['secret' => 'whsec_'.base64_encode('clave-ficticia')]),
                $request->method() === 'GET' => Http::response(['feeds' => array_map(fn (Feed $feed): array => ['id' => 900 + $feed->id, 'feed_name' => 'CLARTO #'.$feed->id.' · '.$feed->nombre], Feed::query()->where('parada_por', 'sin_respuesta')->get()->all()), 'next_url' => null]),
                str_ends_with($url, '/alerts/feeds') => Http::response(['feed_id' => 901, 'feed_name' => $request['feed_name'], 'filters' => $request['filters']], 200, $charged(25)),
                default => Http::response('', 204),
            };
        }
        if (str_ends_with($url, '/private-sellers/search')) {
            $page = (int) str_replace('p', '', (string) ($request['cursor'] ?? 'p1'));
            $listing = fn (int $n, string $phone): array => ['location_id' => (int) $request['location_id'] === 46 ? 500 + $n : null, 'id' => "psl_{$page}_{$n}", 'url' => "https://portal.example/{$page}/{$n}", 'portal' => 'Portal ficticio', 'first_seen' => now()->subDay()->toDateString(), 'operation' => 'sale',
                'property_type' => 'apartment', 'price' => 100000 + $n, 'area' => 80, 'bedrooms' => 3, 'bathrooms' => 1, 'coordinates' => ['lat' => 39.68, 'lon' => -0.27], 'title' => "Piso ficticio {$page}-{$n}", 'contact' => ['name' => 'Persona Ficticia', 'phone' => $phone, 'email' => null]];

            return Http::response(['listings' => [$listing(1, '+34 600 000 001'), $listing(2, '600000002')], 'next' => $page < $pages ? 'p'.($page + 1) : null], 200, $charged(10));
        }
        if (str_ends_with($url, '/comparables/search')) {
            return Http::response(['estimated_prices' => ['fast_sell_price' => 95000, 'fair_market_price' => 101000, 'out_of_market_price' => 115000], 'statistics' => ['average_price' => 100500, 'average_price_per_sqm' => 1250, 'average_time_on_the_market' => 42],
                'results' => [['address' => 'Calle Inventada', 'property_url' => 'https://portal.example/c', 'distance' => 0.3, 'total_area' => 82, 'bedrooms' => 3, 'bathrooms' => 1, 'sale_price' => 99000, 'sale_price_per_sqm' => 1207, 'sale_status' => 'active']]], 200, $charged(25));
        }
        $answer = match ($request['params']['name']) {
            'property-sourcing_search' => ['results' => [['id' => 'prop_ficticio', 'title' => '=Piso ficticio', 'price' => ['amount' => 98000], 'bedrooms' => 3, 'type' => 'apartment', 'url' => 'https://portal.example/9', 'description' => 'Llamar al 600 999 999', 'contact' => ['phone' => '600999999']]], 'total' => 30, 'next' => 'marca-2'],
            'property-sourcing_next_page' => ['results' => [['id' => 'prop_otro', 'price' => ['amount' => 99000]]]],
            'agencygraph_resolve_agency' => ['matches' => [['agency_id' => 'ag_1', 'name' => 'Agencia Inventada', 'phone' => '960000000']]],
            'property-sourcing_resolve_listing' => ['results' => [['id' => 'prop_ficticio']]],
            'property-sourcing_get_property' => ['id' => 'prop_ficticio', 'type' => 'apartment', 'operation' => 'sale', 'price' => ['amount' => 98000, 'per_sqm' => 1225], 'bedrooms' => 3, 'bathrooms' => 1, 'total_area_sqm' => 80,
                'location' => ['name' => 'Barrio Ficticio', 'coordinates' => ['lat' => 39.68, 'lon' => -0.27]], 'status' => 'active', 'contact' => ['phone' => '600999999'],
                'listings' => [['source' => 'Portal ficticio', 'agency' => 'Agencia Inventada', 'url' => 'javascript:alert(1)', 'price' => ['amount' => 98000], 'status' => 'active', 'first_seen' => '2026-10-01']],
                'history' => [['date' => '2026-11-01', 'event' => 'price_change', 'action' => 'decrease', 'old_value' => 105000, 'new_value' => 98000, 'source' => 'Portal ficticio']]],
            'area-insights_get_time_series_data' => ['result' => [['date_start' => '2026-10-01', 'value' => 1200.5], ['date_start' => '2026-11-01', 'value' => 1230]]],
            'area-insights_get_price_distribution' => ['result' => [['lower_bound' => 50000, 'upper_bound' => 100000, 'properties_count' => 12, 'is_mean' => true]]],
            'area-insights_get_time_on_market_distribution' => ['result' => [['lower_bound' => 50000, 'upper_bound' => 100000, 'days_on_market' => 60, 'properties_count' => 12]]],
        };

        // As a stream of events, which is how an MCP server may answer.
        return Http::response("event: message\ndata: ".json_encode(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['content' => [['type' => 'text', 'text' => json_encode($answer)]], 'isError' => false]])."\n\n", 200, ['Content-Type' => 'text/event-stream']);
    });
}

/** Requests that cost tokens. */
function casafariPaid(): int
{
    return Http::recorded(fn (Request $r): bool => ! str_ends_with($r->url(), '/v1/account') && ! str_contains($r->url(), '/locations/search') && ! str_contains($r->url(), 'cartociudad.es'))->count();
}

beforeEach(function () {
    app()->setLocale('es');
    Http::preventStrayRequests();
    config(['services.casafari.key' => 'cf_sk_ficticia_1234']);
    $this->team = Team::factory()->create(['user_id' => User::factory()->create()->id]);
    IntelligenceAccess::ensureTeamRoles($this->team->id, newCompany: true);
    $this->admin = casafariUser($this->team, 'admin');
    $this->sales = casafariUser($this->team, 'staff');
    $this->actingAs($this->admin);
    setPermissionsTeamId($this->team->id);
    Filament::setCurrentPanel('admin');
    Filament::setTenant($this->team, isQuiet: true);
    $this->zone = fn (array $a = []): Zone => Zone::query()->create(['team_id' => $this->team->id, 'location_id' => 77, 'nombre' => 'Sagunto', 'operacion' => 'sale', ...$a]);
});

it('shows the price, asks twice and only then runs what costs money', function () {
    fakeCasafari();
    $page = Livewire::test(ReportsPage::class)
        ->mountAction('informe_anuncio')->assertMountedActionModalSee('1,16 € (29 tokens)')->assertMountedActionModalSee('no se paga nada aparte')
        ->fillForm(['enlace' => 'https://portal.example/anuncio/1', 'valoracion' => false])->assertMountedActionModalSee('0,16 € (4 tokens)')
        ->fillForm(['valoracion' => true])
        ->callMountedAction();
    expect(casafariPaid())->toBe(0)->and(Report::query()->count())->toBe(0);

    $page->assertActionMounted('confirmarGasto')->assertMountedActionModalSee('Te recordamos que esta ejecución tiene un coste de 1,16 € (29 tokens)')
        ->callMountedAction();
    $report = Report::query()->sole();
    $page->assertRedirect(ReportPage::getUrl(['informe' => $report->id]));
    expect($report->tokens)->toBe(29)->and(Spending::spent('diario'))->toBe(29)->and(Call::query()->pluck('operacion')->all())->toBe(['resolver', 'inmueble', 'comparables'])
        ->and(Call::query()->distinct()->pluck('user_id')->all())->toBe([$this->admin->id])
        ->and(json_encode($report->datos))->not->toContain('600999999');

    Livewire::test(ReportPage::class, ['informe' => $report->id])->assertOk()->assertSee('101.000 €')->assertSee('Agencia Inventada')->assertSee('Baja de precio')->assertSee('no una tasación oficial')->assertDontSee('javascript:alert', false);
});

it('lets the team see and call, but only administrators spend', function () {
    fakeCasafari();
    $zone = ($this->zone)();
    PrivateSellers::run($zone, $this->admin);
    $lead = Lead::query()->orderBy('id')->first();

    $this->actingAs($this->sales);
    expect(Casafari::mayRun($this->sales, $this->team->id))->toBeFalse()->and(ZonesPage::canAccess())->toBeFalse()->and(SpendingPage::canAccess())->toBeFalse()->and(ReportsPage::canAccess())->toBeTrue()
        ->and(fn () => Reports::fromLink('https://portal.example/a/1', false, $this->team->id, $this->sales))->toThrow(CasafariException::class, 'Solo un administrador');
    Livewire::test(ReportsPage::class)->assertActionHidden('informe_anuncio')->assertActionHidden('informe_cartera')->assertActionHidden('informe_zona');
    $spent = casafariPaid();
    Livewire::test(PrivateSellersPage::class)->assertCanSeeTableRecords([$lead])->assertSee('Antes de llamar')
        ->assertActionHidden(TestAction::make('informe')->table($lead))
        ->mountAction('confirmarGasto', ['tipo' => 'anuncio', 'datos' => ['enlace' => 'https://portal.example/a/1']])->callMountedAction()->assertForbidden();
    expect(casafariPaid())->toBe($spent);

    // The call: whoever talks has to have said where the data comes from.
    $call = TestAction::make('llamada')->table($lead);
    Livewire::test(PrivateSellersPage::class)->callAction($call, ['estado' => 'contactado', 'informado' => false, 'nota' => 'Llamar el martes'])->assertHasFormErrors(['informado']);
    Livewire::test(PrivateSellersPage::class)->callAction($call, ['estado' => 'contactado', 'informado' => true, 'nota' => 'Llamar el martes'])->assertHasNoFormErrors();
    expect($lead->refresh()->estado)->toBe('contactado')->and($lead->informado_en)->not->toBeNull()->and($lead->contactado_por)->toBe($this->sales->id);
});

it('brings each private seller once, encrypted, and never again whoever objects', function () {
    fakeCasafari();
    $zone = ($this->zone)();
    expect(PrivateSellers::run($zone, $this->admin))->toBe('2 anuncios nuevos; 0 ya estaban.');
    $lead = Lead::query()->where('psl_id', 'psl_1_1')->sole();
    $lead->forceFill(['estado' => 'cita', 'nota' => 'nuestra'])->save();
    expect($lead->telefono)->toBe('+34 600 000 001')->and($lead->getRawOriginal('telefono'))->not->toContain('600')->and($lead->borrar_en->isSameDay(now()->addYear()))->toBeTrue()
        ->and(PrivateSellers::run($zone, $this->admin))->toBe('0 anuncios nuevos; 2 ya estaban.')->and($lead->refresh()->estado)->toBe('cita');

    Livewire::test(PrivateSellersPage::class)->callAction(TestAction::make('oposicion')->table($lead));
    expect(Lead::query()->pluck('psl_id')->all())->toBe(['psl_1_2'])->and(json_encode(DB::table('clarto_casafari_objections')->get()))->not->toContain('600000001')->not->toContain('psl_1_1');
    PrivateSellers::run($zone, $this->admin);
    expect(Lead::query()->pluck('psl_id')->all())->toBe(['psl_1_2']);

    Lead::query()->update(['borrar_en' => now()->subDay()->toDateString()]);
    expect(PrivateSellers::purgeExpired())->toBe(1);
});

it('never goes over the maximum that was accepted, and searches daily only where it was turned on', function () {
    $this->travelTo(Carbon::parse('2027-01-12 07:30', 'Europe/Madrid'));   // a Tuesday
    fakeCasafari(pages: 9);
    $zone = ($this->zone)();
    $this->artisan('clarto:casafari-particulares')->assertSuccessful();
    expect(casafariPaid())->toBe(0);

    Livewire::test(ZonesPage::class)->mountAction(TestAction::make('encender')->table($zone))->assertMountedActionModalSee('entre 0,40 € y 1,60 € (10–40 tokens) cada vez; al mes, entre 8,00 € y 36,80 €')
        ->callMountedAction()->assertActionMounted('confirmarGasto')->callMountedAction();
    expect($zone->refresh()->diaria)->toBeTrue()->and(casafariPaid())->toBe(0);
    $this->artisan('clarto:casafari-particulares')->assertSuccessful();
    $this->artisan('clarto:casafari-particulares')->assertSuccessful();   // once a day
    expect(casafariPaid())->toBe(PrivateSellers::MAX_PAGES)->and(Spending::spent('mensual'))->toBe(40)->and($zone->refresh()->ultimo_resultado)->toContain('se paró en el gasto máximo')
        ->and(Call::query()->whereNotNull('user_id')->count())->toBe(0);
});

it('stops at the monthly limit and warns once per period', function () {
    fakeCasafari(left: 150);
    config(['services.casafari.aviso_diario' => 1, 'services.casafari.limite_mensual' => 2, 'services.casafari.aviso_saldo' => 200]);
    $zone = ($this->zone)();
    foreach (range(1, 5) as $n) {
        PrivateSellers::run($zone, $this->admin);
    }
    expect(Spending::spent('mensual'))->toBe(50)->and(PrivateSellers::run($zone, $this->admin))->toContain('tope mensual de 2,00 €')->and(casafariPaid())->toBe(5);
    $titles = $this->admin->notifications()->get()->map(fn ($n) => $n->data['title'])->sort()->values()->all();
    expect($titles)->toHaveCount(3)->and(implode('|', $titles))->toContain('hoy se han gastado 1,20 €')->toContain('tope del mes alcanzado')->toContain('quedan 150 tokens')
        ->and($this->sales->notifications()->count())->toBe(0);
});

it('counts what is spent outside the panel and says when it has to be paid', function () {
    $left = 500;
    Http::fake(function () use (&$left) {
        return Http::response(['plan' => ['id' => 'ai_agent', 'label' => 'AI Agent'], 'can_call' => true, 'units' => ['remaining' => $left]]);
    });
    Spending::watch();
    Call::query()->create(['operacion' => 'comparables', 'tokens' => 25, 'resultado' => 'ok']);
    $left = 440;   // 25 from the panel, 35 from Claude
    Spending::watch();
    Spending::watch();
    expect(Call::query()->where('operacion', 'fuera_del_panel')->pluck('tokens')->all())->toBe([35])->and(Spending::spent('semanal'))->toBe(60);

    expect(Spending::coverage(29))->toContain('no se paga nada aparte');
    $left = 9;
    Cache::forget('casafari.saldo');
    expect(Spending::coverage(29))->toContain('0,80 € se pagan aparte');
});

it('makes the area report from the cheap channel and keeps what was paid if a step is refused', function () {
    fakeCasafari();
    Livewire::test(ReportsPage::class)->mountAction('informe_zona')->assertMountedActionModalSee('0,60 € (15 tokens)');
    expect(Casafari::places('Sagunto'))->toBe([77 => 'Sagunto (Camp de Morvedre, Provincia de Valencia) · Municipio', 78 => 'Puerto de Sagunto (Camp de Morvedre, Provincia de Valencia) · Municipio']);
    $report = Reports::fromPlace(77, 'Sagunto', 'sale', 'vivienda', $this->team->id, $this->admin);
    expect($report->tokens)->toBe(15)->and($report->datos['evolucion'])->toHaveCount(2);
    Livewire::test(ReportPage::class, ['informe' => $report->id])->assertOk()->assertSee('1.230 €/m²')->assertSee('Tiempo en el mercado');

    $other = Report::query()->create(['team_id' => Team::factory()->create(['user_id' => $this->admin->id])->id, 'tipo' => 'zona', 'titulo' => 'Ajeno', 'datos' => []]);
    Livewire::test(ReportPage::class, ['informe' => $other->id])->assertNotFound();
});

it('writes down what CASAFARI refuses without charging it, and explains it', function () {
    Http::fake(['*/v1/account' => Http::response(['units' => ['remaining' => 3], 'plan' => ['id' => 'free']]),
        '*/mcp' => Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['isError' => true, 'structuredContent' => ['code' => 'payment_required', 'detail' => 'x']]])]);
    expect(fn () => Reports::fromLink('https://portal.example/a/1', true, $this->team->id, $this->admin))->toThrow(CasafariException::class, 'Se han acabado los tokens')
        ->and(fn () => Reports::fromLink('javascript:alert(1)', true, $this->team->id, $this->admin))->toThrow(CasafariException::class, 'no es la dirección')
        ->and(Call::query()->sole()->only(['tokens', 'resultado']))->toBe(['tokens' => 0, 'resultado' => 'payment_required']);
});

it('opens every screen, with and without a key, in the three languages', function () {
    fakeCasafari();
    ($this->zone)();
    Spending::watch();
    foreach (['es', 'en', 'tr'] as $locale) {
        app()->setLocale($locale);
        expect(array_keys(Arr::dot(require lang_path($locale.'/casafari.php'))))->toBe(array_keys(Arr::dot(require lang_path('es/casafari.php'))));
        foreach ([PrivateSellersPage::class, ReportsPage::class, ZonesPage::class, SpendingPage::class] as $page) {
            expect(Livewire::test($page)->assertOk()->html())->not->toMatch('/casafari(_captacion)?\.(?!com)[a-z]/');   // no text without its translation
        }
        expect(array_keys(Arr::dot(require lang_path($locale.'/casafari_captacion.php'))))->toBe(array_keys(Arr::dot(require lang_path('es/casafari_captacion.php'))));
        foreach ([AreasTable::class, AlertsTable::class] as $part) {
            expect(Livewire::test($part)->assertOk()->html())->not->toMatch('/casafari_captacion\.[a-z]/');
        }
    }
    app()->setLocale('es');
    foreach (['publicados', 'captados', 'inventada'] as $measure) {
        Livewire::withQueryParams(['vista' => 'graficas', 'medida' => $measure, 'periodo' => 'trimestre'])->test(PrivateSellersPage::class)->assertOk();
    }
    Livewire::test(SpendingPage::class)->set('periodo', 'ano')->assertOk()->assertSee('Plan gratuito · ahora')->assertSee('Qué cuesta cada ejecución')->assertSee('1,16 € (29 tokens)');
    config(['services.casafari.key' => null]);
    foreach ([PrivateSellersPage::class, ReportsPage::class, ZonesPage::class, SpendingPage::class] as $page) {
        Livewire::test($page)->assertOk()->assertSee('Falta la clave de CASAFARI');
    }
});

it('spends nothing on weekends and holidays, and the next working day searches from the last search', function () {
    fakeCasafari();
    $zone = ($this->zone)(['diaria' => true]);
    $day = fn (string $date) => $this->travelTo(Carbon::parse($date.' 07:30', 'Europe/Madrid'));
    foreach (['2027-01-06', '2027-01-09', '2027-01-10'] as $off) {   // Epiphany, Saturday and Sunday
        $day($off);
        PrivateSellers::runDaily();
    }
    expect(casafariPaid())->toBe(0);
    $day('2027-01-15');   // Friday
    PrivateSellers::runDaily();
    foreach (['2027-01-16', '2027-01-17', '2027-01-18'] as $date) {
        $day($date);
        PrivateSellers::runDaily();
    }
    // Whole days, each one paid for once.
    $read = Http::recorded(fn (Request $r): bool => str_ends_with($r->url(), '/private-sellers/search'))->map(fn (array $pair): array => [$pair[0]['since'], $pair[0]['until']])->values()->all();
    expect($read)->toBe([['2027-01-08', '2027-01-14'], ['2027-01-15', '2027-01-17']])->and($zone->refresh()->buscado_hasta->toDateString())->toBe('2027-01-17');
});

it('tells the head of sales by e-mail, WhatsApp, panel and task, without owners\' data outside the panel', function () {
    config(['clarto.responsable_venta' => $this->sales->id, 'whatsapp.url' => 'https://waha.prueba', 'modules.enabled' => ['clarto-whatsapp']]);
    WeeklySettings::forTeam($this->team->id)->fill(['partners' => [['user_id' => $this->sales->id, 'whatsapp' => '+34 600 000 190']]])->save();
    WhatsAppLine::forTeam($this->team->id)->forceFill(['status' => WhatsAppLine::WORKING])->save();
    fakeCasafari();
    $this->travelTo(Carbon::parse('2027-01-12 07:30', 'Europe/Madrid'));
    ($this->zone)(['diaria' => true]);
    PrivateSellers::runDaily();
    PrivateSellers::runDaily();   // once a day, one notice
    DailyReport::sendPending();
    expect(Mail::mailer()->getSymfonyTransport()->messages())->toHaveCount(0)->and($this->sales->notifications()->count())->toBe(0);   // not before ten
    $this->travelTo(Carbon::parse('2027-01-12 10:00', 'Europe/Madrid'));
    DailyReport::sendPending();
    DailyReport::sendPending();   // and only once

    $daily = Daily::query()->sole();
    $url = DailyReport::url($daily);
    $link = DailyReport::link($daily);
    expect($daily->only(['nuevos', 'zonas']))->toBe(['nuevos' => 2, 'zonas' => [['Sagunto', '2 anuncios nuevos; 0 ya estaban.']]])
        ->and(Lead::query()->where('asignado_id', $this->sales->id)->count())->toBe(2)->and($this->sales->notifications()->count())->toBe(1);
    $mail = Mail::mailer()->getSymfonyTransport()->messages()->sole()->getOriginalMessage();
    $whatsapp = (string) Http::recorded(fn (Request $r): bool => str_ends_with($r->url(), '/api/sendText'))->sole()[0]['text'];
    expect($mail->getTo()[0]->getAddress())->toBe($this->sales->email)->and($mail->getSubject())->toBe('2 particulares nuevos por llamar')
        ->and($mail->getHtmlBody())->toContain('Piso ficticio 1-1')->toContain('Ver en Portal ficticio')->toContain('Piso · Venta · 100.001 € · 80 m² · 3 dorm.')->toContain(e($link))->and($whatsapp)->toContain('2 particulares nuevos por llamar')->toContain($link)->toContain('vale 7 días');
    foreach ([$mail->getHtmlBody(), $whatsapp, json_encode($this->sales->notifications()->first()->data)] as $outside) {
        expect($outside)->not->toContain('600 000 001')->not->toContain('600000002')->not->toContain('Persona Ficticia');
    }

    expect(Communication::query()->sole()->body)->toContain($url)->not->toContain('signature=');   // the register never keeps the signed link

    // The PDF by the link they are sent: without a session, for a few days, and never by changing its number. As in production, where the panel is closed to guests.
    config(['app.staff_only' => true]);
    auth()->logout();
    expect($this->get($link)->assertOk()->assertHeader('Content-Type', 'application/pdf')->getContent())->toContain('tel:+34600000001');
    $this->get(str_replace('signature=', 'signature=0', $link))->assertRedirect($url);
    $this->get(route('casafari.informe', ['daily' => $daily->getKey()]))->assertRedirect($url);
    $this->travel(DailyReport::LINK_DAYS)->days();
    $this->travel(1)->minutes();
    $this->get($link)->assertRedirect($url);
    $this->travelTo(Carbon::parse('2027-01-12 10:05', 'Europe/Madrid'));

    // The PDF in the panel: only the company's staff.
    $this->actingAs($this->sales);
    $pdf = $this->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect($pdf->getContent())->toStartWith('%PDF')->toContain('https://portal.example/1/1')->toContain('tel:+34600000001');
    $this->actingAs(User::factory()->create())->get($url)->assertStatus(403);
    auth()->logout();
    expect($this->get($url)->isRedirect())->toBeTrue();

    // The task: only theirs, until nobody is left to call.
    $this->actingAs($this->admin);
    Filament::setTenant($this->team, isQuiet: true);
    expect(PrivateSellersTask::canView())->toBeFalse();
    $this->actingAs($this->sales);
    expect(PrivateSellersTask::canView())->toBeTrue();
    Livewire::test(PrivateSellersTask::class)->assertCanSeeTableRecords([$daily])->assertSee('Tarea: llamar a los particulares nuevos')->callAction(TestAction::make('hecha')->table($daily));
    expect($daily->refresh()->hecha_en)->not->toBeNull()->and(PrivateSellersTask::canView())->toBeFalse();
    $daily->forceFill(['hecha_en' => null])->save();
    Lead::query()->update(['estado' => 'no_contesta']);
    expect(PrivateSellersTask::canView())->toBeFalse();

    // Nothing new the next day: only the bell. Whoever objects is no longer in the PDF.
    PrivateSellers::object(Lead::query()->where('psl_id', 'psl_1_1')->sole());
    expect(array_map(Lead::portalName(...), ['Fotocasa for Sale', 'Milanuncios FSBO', 'Idealista', 'Pisos', null]))->toBe(['Fotocasa', 'Milanuncios', 'Idealista', 'Pisos.com', null])
        ->and(Lead::query()->where('psl_id', 'psl_1_2')->sole()->seeIt())->toBe('Ver en Portal ficticio');
    expect(DailyReport::pdf($daily))->not->toContain('https://portal.example/1/1')->toContain('https://portal.example/1/2');
    $this->travelTo(Carbon::parse('2027-01-13 07:30', 'Europe/Madrid'));
    PrivateSellers::runDaily();
    expect(Daily::query()->count())->toBe(1)->and(Mail::mailer()->getSymfonyTransport()->messages())->toHaveCount(1)->and($this->sales->notifications()->count())->toBe(2);
});

it('lets an administrator choose the towns, measures their volume and only spends where it is turned on', function () {
    (require database_path('migrations/2027_02_13_000001_create_clarto_casafari_dailies_table.php'))->down();
    (require database_path('migrations/2027_02_13_000001_create_clarto_casafari_dailies_table.php'))->up();
    fakeCasafari();
    $this->travelTo(Carbon::parse('2027-01-12 10:00', 'Europe/Madrid'));
    $zones = fn () => Zone::query()->where('team_id', $this->team->id)->orderBy('id');
    expect($zones()->pluck('nombre')->all())->toBe(['Sagunt/Sagunto', 'València'])->and($zones()->where('diaria', true)->exists())->toBeFalse();

    Livewire::test(ZonesPage::class)->assertSee('Sin medir')->assertSee('Ahora no hay ninguna programada')
        ->mountAction('ciudades')->assertSchemaStateSet(['ciudades' => ['46220', '46250'], 'operacion' => 'sale'])
        ->fillForm(['ciudades' => ['46220', '28079']])->callMountedAction()->assertHasFormErrors()   // Madrid is not offered
        ->fillForm(['ciudades' => ['46220', '46078', '46134']])->callMountedAction();
    expect($zones()->pluck('nombre')->all())->toBe(['Sagunt/Sagunto', 'Burjassot', 'Gilet'])->and(casafariPaid())->toBe(0);

    // A whole province is one place, not its capital.
    Livewire::test(ZonesPage::class)->mountAction('ciudades')->fillForm(['ciudades' => ['46220', '46078', '46134', '46']])->callMountedAction();
    $province = $zones()->where('ine', '46')->sole();
    expect($province->nombre)->toBe('Provincia de Valencia/València')->and(PrivateSellers::locate($province))->toBe(46);
    $province->delete();
    expect(Casafari::town('València'))->toBe(44);   // the whole municipality, not only the city inside it

    // A comarca is one place too, and the only one with both Sagunto and Puerto de Sagunto.
    Livewire::test(ZonesPage::class)->mountAction('ciudades')->fillForm(['ciudades' => ['46220', '46078', '46134', '46C01']])->callMountedAction()->assertHasNoFormErrors();
    $comarca = $zones()->where('ine', '46C01')->sole();
    expect($comarca->nombre)->toBe('Comarca Camp de Morvedre')->and(PrivateSellers::locate($comarca))->toBe(3681491)->and(casafariPaid())->toBe(0);
    $comarca->delete();

    // One search measures the town: 2 adverts in the last 7 days.
    [$sagunto, $burjassot, $gilet] = $zones()->get()->all();
    PrivateSellers::run($burjassot, $this->admin);
    expect($burjassot->refresh()->location_id)->toBe(88)->and($burjassot->diaria)->toBeFalse()->and(round(PrivateSellers::volume($burjassot), 2))->toBe(0.29)->and(PrivateSellers::volume($sagunto))->toBeNull()
        ->and(PrivateSellers::monthlyTokens(0.29))->toBe(210)->and(PrivateSellers::monthlyTokens(10))->toBe(252)->and(PrivateSellers::monthlyTokens(1000))->toBe(840);
    Livewire::test(ZonesPage::class)->assertSee('0,3')->assertSee('8,40 €');
    Lead::query()->where('zone_id', $burjassot->id)->oldest('id')->first()->update(['operacion' => 'rent']);   // only what is searched counts
    expect($burjassot->operacion)->toBe('sale')->and(round(PrivateSellers::volume($burjassot), 2))->toBe(0.14);

    // A town CASAFARI does not know is not turned on, nor paid for, until its place is chosen.
    $paid = casafariPaid();
    Livewire::test(ZonesPage::class)->mountAction(TestAction::make('encender')->table($gilet))->callMountedAction()->callMountedAction()->assertNotified('No hemos encontrado con seguridad «Gilet» en CASAFARI. Pulsa los tres puntos de su fila y «Elegir el lugar a mano». No se ha gastado nada.');
    expect($gilet->refresh()->diaria)->toBeFalse()->and(PrivateSellers::run($gilet, $this->admin))->toContain('No hemos encontrado')->and(casafariPaid())->toBe($paid);
    Livewire::test(ZonesPage::class)->mountAction(TestAction::make('encender')->table($sagunto))->callMountedAction()->callMountedAction()->assertSee('Programada 1 ciudad');
    expect($sagunto->refresh()->only(['diaria', 'location_id']))->toBe(['diaria' => true, 'location_id' => 77]);
});

it('searches each town as often as it was chosen, at its price', function () {
    fakeCasafari();
    $zone = ($this->zone)();
    $this->travelTo(Carbon::parse('2027-01-13 10:00', 'Europe/Madrid'));   // Wednesday
    PrivateSellers::run($zone, $this->admin);
    $paid = casafariPaid();
    Livewire::test(ZonesPage::class)->assertSee('Una vez por semana: 1,68 €')->mountAction(TestAction::make('encender')->table($zone))
        ->assertSchemaStateSet(['dias' => [1, 2, 3, 4, 5]])->assertMountedActionModalSee('entre 8,00 € y 36,80 €')
        ->fillForm(['dias' => []])->callMountedAction()->assertHasFormErrors(['dias'])
        ->fillForm(['dias' => [3]])->assertMountedActionModalSee('entre 1,60 € y 8,00 €')
        ->callMountedAction()->assertMountedActionModalSee('entre 1,60 € y 8,00 €')->callMountedAction()
        ->assertSee('Una vez por semana: miércoles')->assertSee('1,68 €');
    expect($zone->refresh()->only(['diaria', 'dias']))->toBe(['diaria' => true, 'dias' => [3]])->and(casafariPaid())->toBe($paid);

    config(['valoraciones.nutricion_whatsapp.festivos' => ['2027-01-20']]);
    $searched = [];
    foreach (range(14, 28) as $day) {
        $this->travelTo(Carbon::parse("2027-01-{$day} 07:30", 'Europe/Madrid'));
        PrivateSellers::runDaily();
        if (casafariPaid() > $paid) {
            [$paid, $searched[]] = [casafariPaid(), $day];
        }
    }
    expect($searched)->toBe([21, 27]);   // the Wednesday holiday moves to Thursday
});

it('tells everyone chosen, who share the task, and the head of sales when nobody is left', function () {
    config(['clarto.responsable_venta' => $this->sales->id]);
    fakeCasafari();
    $this->travelTo(Carbon::parse('2027-01-12 07:30', 'Europe/Madrid'));
    Livewire::test(ZonesPage::class)->assertSee('Avisos a: '.$this->sales->name)
        ->mountAction('avisos')->assertSchemaStateSet(['personas' => [$this->sales->id]])
        ->fillForm(['personas' => [User::factory()->create()->id]])->callMountedAction()->assertHasFormErrors()   // not of the team
        ->fillForm(['personas' => []])->callMountedAction()->assertHasFormErrors(['personas'])
        ->fillForm(['personas' => [$this->sales->id, $this->admin->id]])->callMountedAction()->assertHasNoFormErrors();

    ($this->zone)(['diaria' => true]);
    PrivateSellers::runDaily();
    $this->travelTo(Carbon::parse('2027-01-12 10:00', 'Europe/Madrid'));
    DailyReport::sendPending();
    $to = Mail::mailer()->getSymfonyTransport()->messages()->map(fn ($m): string => $m->getOriginalMessage()->getTo()[0]->getAddress())->sort()->values()->all();
    expect($to)->toBe(collect([$this->sales->email, $this->admin->email])->sort()->values()->all())->and(Lead::query()->whereNotNull('asignado_id')->exists())->toBeFalse()
        ->and($this->sales->notifications()->count())->toBe(1)->and($this->admin->notifications()->count())->toBe(1);
    foreach ([$this->sales, $this->admin] as $user) {
        $this->actingAs($user);
        Filament::setTenant($this->team, isQuiet: true);
        expect(PrivateSellersTask::canView())->toBeTrue();
    }

    DB::table('clarto_casafari_recipients')->delete();
    expect(DailyReport::recipients($this->team->id)->modelKeys())->toBe([$this->sales->id])->and(PrivateSellersTask::canView())->toBeFalse();
});

it('brings back whoever has to be called again on that day, and asks why a private seller is discarded', function () {
    fakeCasafari();
    $this->travelTo(Carbon::parse('2027-01-15 10:00', 'Europe/Madrid'));   // Friday
    PrivateSellers::run(($this->zone)(), $this->admin);
    [$one, $two] = Lead::query()->orderBy('id')->get()->all();
    $this->actingAs($this->sales);
    $list = fn (Lead $lead) => Livewire::test(PrivateSellersPage::class)->mountAction(TestAction::make('llamada')->table($lead));

    $list($one)->fillForm(['estado' => 'no_contesta'])->assertSchemaStateSet(['volver_en' => '2027-01-18'])   // the next working day
        ->fillForm(['volver_en' => '2027-01-14'])->callMountedAction()->assertHasFormErrors(['volver_en'])
        ->fillForm(['volver_en' => '2027-01-18'])->callMountedAction()->assertHasNoFormErrors();
    expect($one->refresh()->volver_en->toDateString())->toBe('2027-01-18')->and($one->asignado_id)->toBe($this->sales->id)->and(CallBackTask::canView())->toBeFalse();
    $list($two)->fillForm(['estado' => 'descartado'])->callMountedAction()->assertHasFormErrors(['motivo'])
        ->fillForm(['motivo' => 'no_quiere'])->callMountedAction()->assertHasFormErrors(['informado'])
        ->fillForm(['motivo' => 'agencia'])->callMountedAction()->assertHasNoFormErrors()->assertSee('Es una agencia');
    expect($two->refresh()->only(['estado', 'motivo', 'volver_en']))->toBe(['estado' => 'descartado', 'motivo' => 'agencia', 'volver_en' => null]);

    // Nobody dealt with it on Monday: on Tuesday it is still there, for whoever handles it only.
    $this->travelTo(Carbon::parse('2027-01-19 08:00', 'Europe/Madrid'));
    expect(CallBackTask::canView())->toBeTrue();
    $this->actingAs($this->admin);
    Filament::setTenant($this->team, isQuiet: true);
    expect(CallBackTask::canView())->toBeFalse();
    $this->actingAs($this->sales);
    Livewire::test(CallBackTask::class)->assertCanSeeTableRecords([$one])->assertCanNotSeeTableRecords([$two])->assertSee('18/01/2027')
        ->mountAction(TestAction::make('llamada')->table($one))->assertSchemaStateSet(['estado' => 'no_contesta', 'volver_en' => '2027-01-20'])->unmountAction()   // no answer again: not lost
        ->callAction(TestAction::make('llamada')->table($one), ['estado' => 'cita', 'informado' => true])->assertHasNoFormErrors();
    expect($one->refresh()->only(['estado', 'volver_en']))->toBe(['estado' => 'cita', 'volver_en' => null])->and(CallBackTask::canView())->toBeFalse();
});

it('filters and sorts who to call by operation, price, town and day, also in the search of a whole province', function () {
    fakeCasafari();
    $this->travelTo(Carbon::parse('2027-01-15 10:00', 'Europe/Madrid'));
    PrivateSellers::run(($this->zone)(['ine' => '46', 'location_id' => 46, 'nombre' => 'Provincia de Valencia/València']), $this->admin);
    [$one, $two] = Lead::query()->orderBy('id')->get()->all();
    // The map's answer first; CASAFARI's own place, which is surer, over it.
    expect([$one->ciudad, $one->lugar, $two->ciudad, $two->lugar])->toBe(['Burjassot', 'Centro', 'Sagunt/Sagunto', '']);
    Livewire::test(PrivateSellersPage::class)->assertSee('Centro')->searchTable('Centro')->assertCanSeeTableRecords([$one])->assertCanNotSeeTableRecords([$two]);
    PrivateSellers::fillTowns();
    expect(Http::recorded(fn (Request $r): bool => str_contains($r->url(), '/v1/locations/50')))->toHaveCount(2)   // each place, once
        ->and(array_map(fn (int $id): string => Casafari::townOf($id)['ciudad'], [503, 504, 505]))->toBe(['València', 'Puerto de Sagunto', "Canet d'En Berenguer"]);

    $one->forceFill(['precio' => 90000, 'visto_en' => '2027-01-10', 'estado' => 'no_contesta', 'volver_en' => '2027-01-15', 'asignado_id' => $this->admin->id])->save();
    $two->forceFill(['precio' => 700, 'operacion' => 'rent', 'visto_en' => '2027-01-14', 'estado' => 'contactado', 'volver_en' => '2027-01-14', 'asignado_id' => $this->admin->id])->save();
    foreach ([PrivateSellersPage::class, CallBackTask::class] as $screen) {
        foreach ([['operacion', 'rent', $two], ['ciudad', ['Burjassot'], $one], ['precio', ['desde' => 1000], $one], ['precio', ['hasta' => 700], $two],
            ['publicado', ['desde' => '2027-01-11'], $two], ['publicado', ['hasta' => '2027-01-10'], $one]] as [$filter, $value, $found]) {
            Livewire::test($screen)->filterTable($filter, $value)->assertCanSeeTableRecords([$found])->assertCountTableRecords(1);
        }
        Livewire::test($screen)->sortTable('precio')->assertCanSeeTableRecords([$two, $one], inOrder: true)->sortTable('ciudad')->assertCanSeeTableRecords([$one, $two], inOrder: true)
            ->sortTable('visto_en', 'desc')->assertCanSeeTableRecords([$two, $one], inOrder: true);
    }

    // The day's task opens the list with whoever is left to call.
    $two->forceFill(['estado' => 'nuevo'])->save();
    Livewire::withQueryParams(['filters' => ['estado' => ['values' => ['nuevo']]]])->test(PrivateSellersPage::class)->assertCanSeeTableRecords([$two])->assertCanNotSeeTableRecords([$one]);
});

it('discards at once whoever the filters show, without touching appointments, and brings them back', function () {
    fakeCasafari();
    PrivateSellers::run(($this->zone)(), $this->admin);
    [$one, $two] = Lead::query()->orderBy('id')->get()->all();
    $one->forceFill(['ciudad' => 'Burjassot', 'estado' => 'no_contesta', 'volver_en' => now()->subDay()->toDateString(), 'asignado_id' => $this->admin->id])->save();
    $two->forceFill(['ciudad' => 'Burjassot', 'estado' => 'cita'])->save();

    Livewire::test(PrivateSellersPage::class)->filterTable('ciudad', ['Burjassot'])->selectTableRecords([$one->id, $two->id])
        ->callAction(TestAction::make('descartar')->table()->bulk(), ['motivo' => 'no_quiere'])->assertHasFormErrors(['motivo'])   // only after speaking to them
        ->unmountAction()->callAction(TestAction::make('descartar')->table()->bulk(), ['motivo' => 'zona'])->assertHasNoFormErrors();
    expect([$one->refresh()->estado, $one->motivo, $one->volver_en, $one->contactado_en, $two->refresh()->estado])->toBe(['descartado', 'zona', null, null, 'cita'])
        ->and(CallBackTask::query()->exists())->toBeFalse();

    Livewire::test(PrivateSellersPage::class)->assertCanSeeTableRecords([$two])->assertCanNotSeeTableRecords([$one])   // out of sight until asked for
        ->filterTable('motivo', ['zona'])->assertCanSeeTableRecords([$one])->removeTableFilters()
        ->filterTable('estado', ['descartado', 'cita'])->selectTableRecords([$one->id, $two->id])->callAction(TestAction::make('recuperar')->table()->bulk());
    expect([$one->refresh()->estado, $one->motivo, $two->refresh()->estado])->toBe(['nuevo', null, 'cita']);

    $one->forceFill(['estado' => 'contactado', 'volver_en' => now()->toDateString()])->save();
    Livewire::test(CallBackTask::class)->selectTableRecords([$one->id])->callAction(TestAction::make('descartar')->table()->bulk(), ['motivo' => 'precio']);
    expect($one->refresh()->motivo)->toBe('precio');

    // Only what is in sight is touched: $one is discarded, so it is not until asked for.
    Livewire::test(PrivateSellersPage::class)->selectTableRecords([$one->id, $two->id])->callAction(TestAction::make('asignar_varios')->table()->bulk(), ['asignado_id' => $this->sales->id]);
    expect([$one->refresh()->asignado_id, $two->refresh()->asignado_id])->toBe([$this->admin->id, $this->sales->id]);
    Livewire::test(PrivateSellersPage::class)->filterTable('estado', ['descartado', 'cita'])->selectTableRecords([$one->id, $two->id])->callAction(TestAction::make('asignar_varios')->table()->bulk(), ['asignado_id' => $this->sales->id]);
    expect(Lead::query()->where('asignado_id', $this->sales->id)->count())->toBe(2);
});

it('says the town of each advert of a comarca at once, from its coordinates', function () {
    fakeCasafari();
    PrivateSellers::run(($this->zone)(['ine' => 'c-25', 'location_id' => 70, 'nombre' => 'Comarca Camp de Morvedre']), $this->admin);
    $lead = Lead::query()->firstOrFail();
    expect($lead->only(['ciudad', 'lugar']))->toBe(['ciudad' => 'Sagunt/Sagunto', 'lugar' => 'el Port de Sagunt'])->and($lead->exactPlace())->toBe('Sagunt/Sagunto · el Port de Sagunt');
    $lead->forceFill(['ciudad' => null, 'lugar' => null])->save();
    expect($lead->refresh()->place())->toBeNull();   // a comarca is not a town: better nothing
});

it('has a form, a price and a name in every language for each of CASAFARI\'s tools', function () {
    fakeCasafari();
    $listed = array_merge(...array_values(Tools::FAMILIES));
    expect(array_diff(array_keys(Tools::all()), $listed))->toBe(array_filter(array_keys(Tools::all()), fn (string $key): bool => str_ends_with($key, '_siguiente')));
    foreach (Tools::all() as $key => $tool) {
        foreach (['es', 'en', 'tr'] as $lang) {
            expect(trans('casafari_api.herramientas.'.$key, [], $lang))->toBeArray()->toHaveCount(2);
        }
        Livewire::test(ToolsPage::class)->mountAction('consulta', ['h' => $key])->assertActionMounted('consulta')->assertMountedActionModalSee($tool['tokens'] > 0 ? $tool['tokens'].' tokens' : 'Gratis');
    }
    expect(casafariPaid())->toBe(0);
});

it('asks any of CASAFARI\'s tools in two windows, keeps the answer without contacts and follows it', function () {
    fakeCasafari();
    $page = Livewire::test(ToolsPage::class)->mountAction('consulta', ['h' => 'buscar_inmuebles'])
        ->fillForm(['location_ids' => [77], 'operation' => 'sale', 'price' => ['min' => '90000', 'max' => null], 'private' => '1'])->callMountedAction()
        ->assertActionMounted('confirmarGasto')->assertMountedActionModalSee('0,20');
    expect(Call::query()->count())->toBe(0);
    $page->callMountedAction();
    $report = Report::query()->sole();
    $page->assertRedirect(ReportPage::getUrl(['informe' => $report]));
    $sent = Http::recorded(fn (Request $r): bool => ($r['params']['name'] ?? '') === 'property-sourcing_search')->sole()[0]['params']['arguments'];
    $sent = json_decode(json_encode($sent), true);
    expect(Arr::only($sent, ['location_ids', 'operation', 'price', 'private', 'types']))->toBe(['location_ids' => [77], 'operation' => 'sale', 'price' => ['min' => 90000], 'private' => true])
        ->and(Call::query()->sole()->only(['operacion', 'tokens']))->toBe(['operacion' => 'buscar_inmuebles', 'tokens' => 5])
        ->and(json_encode($report->datos))->not->toContain('600')->not->toContain('phone')
        ->and(Answer::csv($report->datos['respuesta']))->toContain("'=Piso ficticio")
        ->and(Tools::next($report))->toBe(['h' => 'inmuebles_siguiente', 'datos' => ['cursor' => 'marca-2']]);
    Livewire::test(ReportPage::class, ['informe' => $report->id])->assertSee('98.000')->assertSee('Piso')->assertSee('actionArguments')->assertActionVisible('csv')->assertActionVisible('siguiente');
    Livewire::test(SpendingPage::class)->assertSee(Tools::name('buscar_inmuebles'));

    // The next page is asked for with its mark alone, and paid apart.
    Livewire::test(ToolsPage::class)->mountAction('consulta', Tools::next($report))->callMountedAction()->assertActionMounted('confirmarGasto')->callMountedAction();
    expect((array) Http::recorded(fn (Request $r): bool => ($r['params']['name'] ?? '') === 'property-sourcing_next_page')->sole()[0]['params']['arguments'])->toBe(['cursor' => 'marca-2'])
        ->and(Call::query()->sum('tokens'))->toEqual(10)->and(Tools::next(Report::query()->latest('id')->first()))->toBeNull();

    // What is missing is said before the price; the rest of the team reads, and does not ask.
    Livewire::test(ToolsPage::class)->mountAction('consulta', ['h' => 'ficha_inmueble'])->callMountedAction()->assertHasFormErrors(['property_id']);
    $this->actingAs($this->sales);
    Livewire::test(ToolsPage::class)->assertSee('Solo los administradores')->assertDontSee('mountAction(\'consulta\'', false)
        ->call('mountAction', 'consulta', ['h' => 'buscar_inmuebles'])->assertActionNotMounted();
    expect(fn () => Tools::run('buscar_inmuebles', ['operation' => 'sale'], $this->team->id, $this->sales))->toThrow(CasafariException::class);
});

it('runs free questions at once and writes no charge, and reads addresses and outlines', function () {
    fakeCasafari();
    Livewire::test(ToolsPage::class)->mountAction('consulta', ['h' => 'buscar_agencia'])->fillForm(['q' => 'Inventada'])->callMountedAction()->assertRedirect();
    expect(Report::query()->sole()->datos['respuesta']['matches'][0]['phone'])->toBe('960000000')->and(Call::query()->count())->toBe(0);   // a firm's phone stays
    Tools::run('lugares_dentro', ['location_id' => 77], $this->team->id, $this->admin);
    Http::assertSent(fn (Request $r): bool => str_contains($r->url(), '/v1/locations/77/children') && ! str_contains($r->url(), 'location_id'));

    $form = Livewire::test(ToolsPage::class)->mountAction('consulta', ['h' => 'bajadas_precio'])->fillForm(['direccion_punto' => 'Avenida Mediterráneo, 100, 46520 Sagunt/Sagunto']);
    $form->assertSchemaStateSet(['lat' => 39.6616, 'lon' => -0.2112])->fillForm(['direccion_punto' => 'Calle Mayor, 1, Burjassot'])->assertSchemaStateSet(['lat' => null, 'lon' => null]);   // the map answered another town

    // The same field, in metres for one tool and in kilometres for another.
    Livewire::test(ToolsPage::class)->mountAction('consulta', ['h' => 'precios_zona'])->assertMountedActionModalSee('(metros)');
    Livewire::test(ToolsPage::class)->mountAction('consulta', ['h' => 'valorar_comparables'])->assertMountedActionModalSee('(kilómetros)');

    expect(Tools::arguments('valorar_comparables', ['comparables_count' => '10', 'operation' => 'sale', 'comparables_types' => ['apartment'], 'location_boundary' => ['circle' => ['distance' => '1.5', 'target_point' => ['cadastral_reference' => ['cadastral_reference' => '9341807YJ3994A']]]]])['location_boundary'])
        ->toEqual(['circle' => ['distance' => 1.5, 'target_point' => ['cadastral_reference' => ['country_code' => 'ES', 'cadastral_reference' => '9341807YJ3994A']]]]);
    $outline = Tools::arguments('analisis_zona', ['types' => ['apartment'], 'business_type' => 'sale', 'custom_location_boundary' => ['polygon' => "39.6, -0.2\n39.7, -0.2\n39.7, -0.3"]])['custom_location_boundary']['polygon'];
    expect($outline)->toHaveCount(4)->and($outline[3])->toBe($outline[0])
        ->and(fn () => Tools::arguments('precios_zona', ['type_group' => 'apartment', 'business_type' => 'sale']))->toThrow(CasafariException::class, 'Zona')
        ->and(fn () => Tools::arguments('leer_requisitos', ['content_base64' => '../.env']))->toThrow(CasafariException::class);
});

it('knows which municipality is in which search, with an outline for the map, and none in two', function () {
    $towns = array_merge(...array_values(Territory::COMARCAS));
    expect(array_unique($towns))->toHaveCount(count($towns))->and(array_filter($towns, fn (string $ine): bool => Municipalities::name($ine) === null))->toBe([])
        ->and(array_map(count(...), Territory::COMARCAS))->toBe(['46C01' => 16, '46C02' => 16, '46C06' => 22, '46C07' => 9, '46C08' => 12]);
    $areas = array_merge(...array_column(Territory::defaultAreas(), 0));
    $shapes = json_decode((string) file_get_contents(public_path('casafari/municipios.json')), true);
    expect(array_diff($areas, array_map(strval(...), array_keys($shapes))))->toBe([])->and(array_unique($areas))->toHaveCount(count($areas))
        // The five searches of the corridor bring every town of the areas in use.
        ->and(array_diff(array_merge(...array_column(array_filter(Territory::defaultAreas(), fn (array $a): bool => $a[1]), 0)), [...Territory::COMARCAS['46C01'], '46250', ...Territory::COMARCAS['46C06'], ...Territory::COMARCAS['46C07'], ...Territory::COMARCAS['46C08']]))->toBe([]);
    expect(array_map(Territory::ineOf(...), ['Sagunto', 'Puerto de Sagunto', 'València', 'Alboraya', 'Alfara de Algimia', 'Ninguna']))->toBe(['46220', '46220', '46250', '46013', '46024', null]);
});

it('turns the corridor on in two windows with its monthly price, spends nothing until the morning and pauses it', function () {
    fakeCasafari();
    $this->travelTo(Carbon::parse('2027-01-14 10:00', 'Europe/Madrid'));   // Thursday
    ($this->zone)(['ine' => '46C01', 'location_id' => 3681491, 'nombre' => 'Comarca Camp de Morvedre', 'operacion' => null]);
    expect($html = Livewire::test(ZonesPage::class)->html())->toContain('wire:partial="action-modals"')->and(strpos($html, 'wire:partial="action-modals"'))->toBeLessThan(strpos($html, 'Resumen y mapa'));   // the windows open from any tab
    $page = Livewire::test(ZonesPage::class)->assertSee('Resumen y mapa')->assertSee('0 / 16')->assertSee('Apagada')
        ->mountAction('corredor')->assertMountedActionModalSee('entre 36,96 € y 53,76 €')->assertMountedActionModalSee('8,00 € como mucho')->assertMountedActionModalSee('900 tokens del plan gratuito: dan para unas 2–4 semanas')->callMountedAction()->assertActionMounted('confirmarGasto');
    expect(Zone::query()->where('diaria', true)->exists())->toBeFalse();
    $page->callMountedAction()->assertActionHidden('corredor')->assertSee('16 / 16')->assertSee('36,96–53,76 €');
    expect(Zone::query()->where('diaria', true)->orderBy('id')->pluck('dias', 'ine')->all())->toEqual(['46C01' => [1, 2, 3, 4, 5], '46250' => [1, 2, 3, 4, 5], '46C06' => [1, 3, 5], '46C07' => [1, 3, 5], '46C08' => [1, 3, 5]])
        ->and(Zone::query()->orderBy('id')->pluck('location_id')->all())->toBe([3681491, 311522, 3681496, 3681497, 3681498])->and(Zone::query()->distinct()->pluck('operacion')->all())->toBe(['sale'])->and(casafariPaid())->toBe(0)
        ->and(PrivateSellers::nextRun(Zone::query()->where('ine', '46C06')->sole())->toDateTimeString())->toBe('2027-01-15 07:30:00');

    // What is inside something already searched is not paid for twice, in either direction.
    $town = ($this->zone)(['ine' => '46078', 'location_id' => 88, 'nombre' => 'Burjassot']);
    $province = ($this->zone)(['ine' => '46', 'location_id' => 46, 'nombre' => 'Provincia']);
    Livewire::test(ZonesPage::class)->mountAction(TestAction::make('buscar')->table($town))->callMountedAction()->callMountedAction();   // nor by hand
    expect(casafariPaid())->toBe(0);
    foreach ([$town, $province] as $zone) {
        Livewire::test(ZonesPage::class)->mountAction(TestAction::make('encender')->table($zone))->callMountedAction()->callMountedAction();
        expect($zone->refresh()->diaria)->toBeFalse();
    }
    expect(Territory::clash($town)->ine)->toBe('46C06')->and(Territory::overlap($town, Zone::query()->where('ine', '46C01')->sole()))->toBeFalse();

    $this->travelTo(Carbon::parse('2027-01-15 07:30', 'Europe/Madrid'));
    PrivateSellers::runDaily();
    expect(casafariPaid())->toBe(5)->and((int) Call::query()->whereNotNull('zone_id')->sum('tokens'))->toBe(50)->and((int) Call::query()->sum('nuevos'))->toBe(2)->and((int) Call::query()->sum('repetidos'))->toBe(8);
    Livewire::test(ZonesPage::class)->assertSee('2 nuevos · 0 repetidos')->callAction('pausar');
    $this->travelTo(Carbon::parse('2027-01-18 07:30', 'Europe/Madrid'));
    PrivateSellers::runDaily();
    expect(casafariPaid())->toBe(5);
});

it('tries a failed search again the next working day, and turns it off after three', function () {
    Http::fake(['*/v1/account' => Http::response(['units' => ['remaining' => 900], 'plan' => ['id' => 'free']]), '*' => Http::response(['code' => 'internal_error'], 500)]);
    $zone = ($this->zone)(['diaria' => true, 'dias' => [2]]);
    foreach (['2027-01-12' => 1, '2027-01-13' => 2, '2027-01-14' => 0] as $day => $failures) {
        $this->travelTo(Carbon::parse($day.' 07:30', 'Europe/Madrid'));
        PrivateSellers::runDaily();
        PrivateSellers::runDaily();
        expect($zone->refresh()->fallos)->toBe($failures);
    }
    expect($zone->diaria)->toBeFalse()->and($zone->buscado_hasta)->toBeNull()->and($this->admin->notifications()->get()->filter(fn ($n): bool => str_contains($n->data['title'], 'deja de buscarse')))->toHaveCount(1);

    // Never two at a time, and no room is not a failure.
    $lock = Cache::lock('casafari.zona.'.$zone->id, 60);
    $lock->get();
    expect(PrivateSellers::run($zone, $this->admin))->toContain('ya está en marcha');
    $lock->release();
    config(['services.casafari.limite_mensual' => 1]);
    Call::query()->create(['operacion' => 'comparables', 'tokens' => 25, 'resultado' => 'ok']);
    PrivateSellers::run($zone, null);
    expect($zone->refresh()->fallos)->toBe(0);
});

it('sorts what it finds: repeated homes, price cuts, signals, area and who carries it', function () {
    fakeCasafari();
    Area::createDefaults($this->team->id);
    Area::query()->where('nombre', 'Camp de Morvedre')->update(['responsable_id' => $this->sales->id]);
    $row = fn (array $a): array => [...['id' => 'psl_a', 'url' => 'https://portal.example/a', 'portal' => 'Portal A', 'first_seen' => '2027-01-10', 'operation' => 'sale', 'property_type' => 'apartment', 'price' => 100000, 'area' => 80, 'bedrooms' => 3,
        'coordinates' => ['lat' => 39.68, 'lon' => -0.27], 'title' => 'Piso para reformar', 'contact' => ['phone' => '600 000 009']], ...$a];
    $store = fn (array $a): ?bool => PrivateSellers::store($this->team->id, $row($a));
    expect($store([]))->toBeTrue()->and($store(['id' => 'psl_b', 'url' => 'https://otro.example/b', 'price' => 98000]))->toBeFalse()   // the same home in another portal
        ->and($store(['id' => 'psl_c', 'url' => 'https://otro.example/c', 'area' => 120]))->toBeTrue()                                    // another home of theirs
        ->and($store(['id' => 'psl_d', 'url' => 'https://otro.example/d', 'property_type' => 'retail', 'title' => 'Se traspasa cafetería', 'contact' => ['phone' => '600 000 008']]))->toBeTrue()
        ->and($store(['price' => 90000]))->toBeFalse();
    PrivateSellers::fillTowns();
    Area::assignLeads();
    [$first, $repeat, $other, $shop] = Lead::query()->orderBy('id')->get()->all();
    expect($repeat->duplicado_de)->toBe($first->id)->and($other->duplicado_de)->toBeNull()->and([$first->precio, $first->precio_antes])->toBe([90000.0, 100000.0])
        ->and([$first->senales, $shop->senales])->toBe([',inversion,', ',traspaso,local,'])->and([$first->ine, $first->cp, $first->asignado_id])->toBe(['46220', '46520', $this->sales->id]);

    $area = Area::query()->where('nombre', 'Camp de Morvedre')->sole();
    Livewire::test(PrivateSellersPage::class)->assertCanSeeTableRecords([$first, $other, $shop])->assertCanNotSeeTableRecords([$repeat])->assertTableColumnStateSet('portal', 'Portal A', $first)->assertSee('Traspaso')->assertSee('antes 100.000 €')
        ->filterTable('senal', ['traspaso'])->assertCanSeeTableRecords([$shop])->assertCountTableRecords(1)->filterTable('senal', ['bajada'])->assertCanSeeTableRecords([$first])->assertCountTableRecords(1)
        ->removeTableFilters()->filterTable('repetidos', false)->assertCanSeeTableRecords([$repeat])->assertCountTableRecords(1)
        ->removeTableFilters()->filterTable('zona_comercial', [$area->id])->assertCountTableRecords(3)->filterTable('zona_comercial', [Area::query()->where('nombre', 'València capital')->value('id')])->assertCountTableRecords(0)
        ->removeTableFilters()->filterTable('comarca', ['46C01'])->assertCountTableRecords(3)->filterTable('cp', ['46520'])->assertCountTableRecords(3)->filterTable('tipo', ['retail'])->assertCountTableRecords(1);
    expect(DailyReport::recipients($this->team->id)->modelKeys())->toContain($this->sales->id)->and(casafariPaid())->toBe(0);

    $first->delete();
    PrivateSellers::purgeExpired();
    expect($repeat->refresh()->duplicado_de)->toBeNull();
});

it('keeps the commercial areas apart from what is paid for, for administrators only', function () {
    fakeCasafari();
    Livewire::test(ZonesPage::class)->assertOk();
    expect(Area::query()->where('activa', false)->pluck('nombre')->all())->toBe(['Camp de Túria', 'Plana Baixa sur']);
    Livewire::test(AreasTable::class)->assertSee('0 de 16 municipios')->callAction(TestAction::make('nueva')->table(), ['nombre' => 'Playas', 'municipios' => ['46220', '46082'], 'responsable_id' => $this->sales->id, 'activa' => true])->assertHasNoFormErrors();
    // A municipality is in one area only: it leaves the one it was in.
    expect(Area::query()->where('nombre', 'Playas')->sole()->municipios)->toBe(['46220', '46082'])->and(Area::query()->where('nombre', 'Camp de Morvedre')->sole()->municipios)->toHaveCount(14)->not->toContain('46220')
        ->and(Area::query()->pluck('municipios')->flatten()->duplicates()->all())->toBe([])->and(Zone::query()->count())->toBe(0)->and(Call::query()->count())->toBe(0);
    $this->actingAs($this->sales);
    Livewire::test(AreasTable::class)->assertForbidden();
    Livewire::test(AlertsTable::class)->assertForbidden();
});

it('works only the municipalities of the areas in use, moves them with their adverts and searches each place once a day', function () {
    fakeCasafari();
    $other = casafariUser($this->team, 'staff');
    $south = Area::query()->create(['team_id' => $this->team->id, 'nombre' => 'Sur', 'municipios' => ['46220', '46082'], 'responsable_id' => $this->sales->id, 'activa' => true]);
    $far = Area::query()->create(['team_id' => $this->team->id, 'nombre' => 'Lejos', 'municipios' => ['12138'], 'activa' => false]);
    $n = 0;
    $advert = function (?string $ine, string $state = 'nuevo') use (&$n): Lead {
        return Lead::query()->create(['team_id' => $this->team->id, 'psl_id' => 'cob_'.++$n, 'operacion' => 'sale', 'titulo' => 'Piso '.$n, 'portal' => 'Portal', 'url' => 'https://portal.example/cob/'.$n, 'visto_en' => now()->toDateString(), 'ine' => $ine, 'estado' => $state, 'borrar_en' => now()->addYear()->toDateString()]);
    };
    [$in, $unknown, $out, $talked] = [$advert('46220'), $advert(null), $advert('12138'), $advert('12138', 'cita')];
    Area::assignLeads();
    expect($in->refresh()->asignado_id)->toBe($this->sales->id);

    // The list of calls: what is outside is not lost, only set apart; whoever was already dealt with goes on.
    Livewire::test(PrivateSellersPage::class)->assertCanSeeTableRecords([$in, $unknown, $talked])->assertCanNotSeeTableRecords([$out])
        ->filterTable('cobertura', false)->assertCanSeeTableRecords([$out])->assertCountTableRecords(1)
        ->filterTable('cobertura', true)->assertCountTableRecords(4)
        ->removeTableFilters()->filterTable('zona_comercial', [$far->id])->assertCountTableRecords(2);
    $daily = DailyReport::make($this->team->id, []);
    expect($daily->nuevos)->toBe(2)->and($daily->zonas)->toBe([['Fuera de nuestras zonas', '1 anuncio nuevo que no se trabaja']])->and($out->refresh()->daily_id)->toBeNull()
        ->and(DailyReport::leads($daily)->modelKeys())->toEqualCanonicalizing([$in->id, $unknown->id]);

    // Moving a town takes it out of its area, with the adverts nobody has called; and one that begins to be worked comes in.
    Livewire::test(AreasTable::class)->callAction(TestAction::make('editar')->table($far), ['nombre' => 'Lejos', 'municipios' => ['12138', '46220'], 'responsable_id' => $other->id, 'activa' => true])->assertHasNoFormErrors();
    expect($south->refresh()->municipios)->toBe(['46082'])->and($far->refresh()->municipios)->toBe(['12138', '46220'])
        ->and([$in->refresh()->asignado_id, $out->refresh()->asignado_id, $talked->refresh()->asignado_id])->toBe([$other->id, $other->id, null]);
    Livewire::test(PrivateSellersPage::class)->assertCanSeeTableRecords([$out]);
    expect(casafariPaid())->toBe(0);

    // By hand too, once a day in each place; the next day it can be.
    $zone = ($this->zone)();
    $byHand = fn () => Livewire::test(ZonesPage::class)->mountAction(TestAction::make('buscar')->table($zone))->callMountedAction()->callMountedAction();
    $byHand();
    $paid = casafariPaid();
    $byHand()->assertNotified('«Sagunto» ya se ha buscado hoy. Cada lugar se busca una vez al día como mucho, para no pagar de más.');
    expect($paid)->toBeGreaterThan(0)->and(casafariPaid())->toBe($paid);
    $this->travel(1)->days();
    $byHand();
    expect(casafariPaid())->toBeGreaterThan($paid);
});

it('creates an alert in two windows, takes only signed notices, counts each one and stops at its limit', function () {
    fakeCasafari();
    ProviderSettings::save('casafari', ['key' => 'cf_sk_ficticia_5678'], 'prueba');   // in the panel, as it is in production
    $zone = ($this->zone)(['ine' => '46220', 'diaria' => true]);
    $form = fn (array $events): array => ['operacion' => 'sale', 'zonas' => [$zone->id], 'eventos' => $events, 'tope' => 0.08];
    $new = TestAction::make('alerta')->table();
    // New adverts come already with the search: refused, and nothing is paid.
    Livewire::test(AlertsTable::class)->mountAction($new)->fillForm([...$form(['new']), 'tope' => 5])->assertMountedActionModalSee('1,00 € (25 tokens) al crearla')->callMountedAction()->assertActionMounted('confirmarGasto')->callMountedAction();
    expect(Call::query()->count())->toBe(0)->and(Feed::query()->count())->toBe(0);

    Livewire::test(AlertsTable::class)->mountAction($new)->fillForm([...$form(['price_down', 'delisted']), 'tope' => 1])->assertMountedActionModalSee('1,00 € al mes como mucho')->callMountedAction()->callMountedAction()->assertNotified('Alerta en marcha')->assertSee('Activa');
    $feed = Feed::query()->sole();
    $sent = Http::recorded(fn (Request $r): bool => str_ends_with($r->url(), '/alerts/feeds'))->sole()[0];
    expect($feed->only(['feed_id', 'tope']))->toBe(['feed_id' => 901, 'tope' => 25])->and($sent['filters'])->toBe(['business_type' => 'sale', 'location_ids' => [77], 'private' => true, 'alert_subtypes' => ['price_down', 'delisted']])
        ->and(Call::query()->sole()->only(['operacion', 'tokens', 'feed_id']))->toBe(['operacion' => 'alerta_crear', 'tokens' => 25, 'feed_id' => $feed->id])
        ->and(Http::recorded(fn (Request $r): bool => str_ends_with($r->url(), '/alerts/webhooks'))->sole()[0]['url'])->toBe(config('app.url').route('casafari.alertas', absolute: false))
        ->and(ProviderSetting::query()->where('key', 'services.casafari.webhook_secret')->sole()->getRawOriginal('value'))->not->toContain('whsec_');

    PrivateSellers::store($this->team->id, ['id' => 'psl_x', 'url' => 'https://portal.example/x', 'price' => 120000, 'operation' => 'sale', 'contact' => ['phone' => '600000007']]);
    $notice = fn (array $a = []): string => json_encode([...['listing_id' => 5, 'alert_subtype' => 'price_down', 'old_value' => 120000, 'url' => 'https://portal.example/x', 'type' => 'apartment', 'is_private_property' => true, 'sale_price' => 110000,
        'contacts_info' => ['phone' => '600000007'], 'matched_feeds' => [['feed_id' => 901, 'feed_name' => 'x']]], ...$a]);
    $post = function (string $body, string $id, ?int $at = null, string $key = 'clave-ficticia') {
        $at ??= now()->getTimestamp();

        return $this->call('POST', route('casafari.alertas'), server: ['CONTENT_TYPE' => 'application/json', 'HTTP_WEBHOOK_ID' => $id, 'HTTP_WEBHOOK_TIMESTAMP' => (string) $at,
            'HTTP_WEBHOOK_SIGNATURE' => 'v1,otra v1,'.base64_encode(hash_hmac('sha256', $id.'.'.$at.'.'.$body, $key, true))], content: $body);
    };
    $post($notice(), 'm1', key: 'otra-clave')->assertStatus(401);
    $post($notice(), 'm1', now()->subMinutes(6)->getTimestamp())->assertStatus(401);
    $this->postJson(route('casafari.alertas'), [])->assertStatus(401);
    expect(Call::query()->where('operacion', 'alerta')->count())->toBe(0);

    $post($notice(), 'm1')->assertOk();
    $post($notice(), 'm1')->assertOk()->assertJson(['resultado' => 'repetida']);
    $lead = Lead::query()->sole();
    expect([$lead->precio, $lead->precio_antes])->toBe([110000.0, 120000.0])->and($feed->refresh()->spentThisMonth())->toBe(1);
    $post($notice(['alert_subtype' => 'delisted']), 'm2')->assertOk();
    $post($notice(['is_private_property' => false, 'url' => 'https://portal.example/agencia']), 'm3')->assertOk();
    $post($notice(['listing_id' => 6, 'url' => 'https://portal.example/nuevo', 'contacts_info' => ['phone' => '600000006']]), 'm4')->assertOk()->assertJson(['resultado' => 'nuevo']);
    expect($lead->refresh()->retirado_en)->not->toBeNull()->and(Lead::query()->count())->toBe(2)->and(Lead::query()->latest('id')->first()->origen)->toBe('alerta')->and($feed->refresh()->recibidas)->toBe(4);

    Alerts::enforceLimits();
    expect($feed->refresh()->feed_id)->toBe(901);
    $feed->update(['tope' => 4]);
    Alerts::enforceLimits();
    expect($feed->refresh()->only(['feed_id', 'parada_por']))->toBe(['feed_id' => null, 'parada_por' => 'tope'])->and(Http::recorded(fn (Request $r): bool => $r->method() === 'DELETE' && str_ends_with($r->url(), '/alerts/feeds/901')))->toHaveCount(1);
    Livewire::test(AlertsTable::class)->assertSee('Ha llegado a su tope del mes')->mountAction(TestAction::make('reanudar')->table($feed))->assertMountedActionModalSee('0,16 € al mes como mucho');
});

it('reads what is left of the free plan, not what may be used in three hours', function () {
    Http::fake(fn () => Http::response(['plan' => ['id' => 'free', 'label' => 'Free'], 'can_call' => true, 'units' => ['remaining' => 790, 'trial' => ['total' => 1000, 'used' => 20], 'prepaid' => ['balance' => 300]]]));
    expect(Spending::balance()['quedan'])->toBe(1280);
});

it('goes on where it stopped: what did not fit or failed comes in the next search, and nothing is paid for twice', function () {
    $this->travelTo(Carbon::parse('2027-01-11 07:30', 'Europe/Madrid'));   // Monday
    $zone = ($this->zone)(['diaria' => true, 'buscado_desde' => '2027-01-01', 'buscado_hasta' => '2027-01-05']);
    $asked = [];
    $fails = false;
    Http::fake(function (Request $request) use (&$asked, &$fails) {
        if (! str_ends_with($request->url(), '/private-sellers/search')) {
            return Http::response(str_ends_with($request->url(), '/v1/account') ? ['units' => ['remaining' => 900], 'plan' => ['id' => 'free']] : []);
        }
        $asked[] = [$request['since'], $request['until'], $request['cursor'] ?? null];
        if ($fails && isset($request['cursor'])) {
            return Http::response(['code' => 'internal_error'], 500);
        }
        $n = count($asked);
        $day = Carbon::parse($request['until'])->subDays(isset($request['cursor']) ? 1 : 0)->toDateString();

        return Http::response(['listings' => [['id' => 'psl_'.$n, 'url' => 'https://portal.example/h/'.$n, 'first_seen' => $day, 'price' => 1000 * $n]], 'next' => $n < 5 ? 'c'.$n : null]);
    });

    PrivateSellers::runDaily();   // four pages, and there was more
    expect($asked)->toHaveCount(4)->and($zone->refresh()->buscado_hasta->toDateString())->toBe('2027-01-10')->and($zone->hueco_desde->toDateString())->toBe('2027-01-06')->and($zone->hueco_hasta->toDateString())->toBe('2027-01-09')
        ->and($zone->ultimo_resultado)->toContain('la próxima búsqueda');

    $asked = [['x'], ['x'], ['x']];
    $fails = true;
    $this->travelTo(Carbon::parse('2027-01-12 07:30', 'Europe/Madrid'));
    PrivateSellers::runDaily();   // the first page of the new day comes, the second fails
    expect(array_slice($asked, 3))->toBe([['2027-01-11', '2027-01-11', null], ['2027-01-11', '2027-01-11', 'c4']])->and($zone->refresh()->fallos)->toBe(1)->and($zone->hueco_desde->toDateString())->toBe('2027-01-06')->and($zone->hueco_hasta->toDateString())->toBe('2027-01-11');

    $asked = array_fill(0, 9, ['x']);
    $fails = false;
    $this->travelTo(Carbon::parse('2027-01-13 07:30', 'Europe/Madrid'));
    PrivateSellers::runDaily();   // the new day first, and then what was left
    expect(array_slice($asked, 9))->toBe([['2027-01-12', '2027-01-12', null], ['2027-01-06', '2027-01-11', null]])->and($zone->refresh()->hueco_desde)->toBeNull()->and($zone->fallos)->toBe(0)->and($zone->buscado_desde->toDateString())->toBe('2027-01-01');
});

it('never brings back who objected, and loses no alert that CASAFARI has', function () {
    fakeCasafari();
    PrivateSellers::store($this->team->id, ['id' => 'psl_z', 'url' => 'https://portal.example/z']);
    PrivateSellers::object(Lead::query()->sole());
    expect(PrivateSellers::store($this->team->id, ['id' => 'alerta_8', 'url' => 'https://portal.example/z']))->toBeNull()->and(Lead::query()->count())->toBe(0);

    // CASAFARI made it but did not answer: it is found by its name, not paid for again.
    config(['services.casafari.webhook_secret' => 'whsec_'.base64_encode('clave-ficticia')]);
    $zone = ($this->zone)(['ine' => '46220']);
    $feed = Feed::query()->create(['team_id' => $this->team->id, 'nombre' => 'Venta · Sagunto', 'operacion' => 'sale', 'zonas' => [$zone->id], 'eventos' => ['price_down'], 'tope' => 50, 'parada_por' => 'sin_respuesta']);
    Alerts::start($feed->fresh(), $this->admin);
    expect($feed->refresh()->feed_id)->toBe(900 + $feed->id)->and(Call::query()->count())->toBe(0);

    // The place it follows cannot be removed meanwhile.
    Livewire::test(ZonesPage::class)->assertActionDisabled(TestAction::make('quitar')->table($zone))->callAction('ciudades', ['ciudades' => [], 'dias_atras' => 7]);
    expect(Zone::query()->whereKey($zone->id)->exists())->toBeTrue();

    // One of ours the panel does not know is deleted there; somebody else's is not touched.
    $body = json_encode(['listing_id' => 1, 'matched_feeds' => [['feed_id' => 777, 'feed_name' => 'CLARTO #99 · Venta'], ['feed_id' => 778, 'feed_name' => 'De otra persona']]]);
    $at = (string) now()->getTimestamp();
    expect(Alerts::receive($body, 'm9', $at, 'v1,'.base64_encode(hash_hmac('sha256', 'm9.'.$at.'.'.$body, 'clave-ficticia', true))))->toBe([200, 'desconocida']);
    Alerts::enforceLimits();
    expect(Http::recorded(fn (Request $r): bool => $r->method() === 'DELETE')->map(fn (array $pair): string => basename($pair[0]->url()))->values()->all())->toBe(['777']);
});
