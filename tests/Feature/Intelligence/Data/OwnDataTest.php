<?php

use App\Intelligence\Data\Contracts\ListingSource;
use App\Intelligence\Data\Contracts\MarketQuery;
use App\Intelligence\Data\Contracts\Observation;
use App\Intelligence\Data\Contracts\Provenance;
use App\Intelligence\Data\Models\Listing;
use App\Intelligence\Data\Models\ListingEvent;
use App\Intelligence\Data\Models\Transaction;
use App\Intelligence\Data\ProviderRegistry;
use App\Intelligence\Data\Providers\ClartoInventory;
use App\Intelligence\History\OwnActivity;
use App\Intelligence\History\ValuationLinks;
use App\Models\DealClosing;
use App\Models\User;
use App\Modules\ClartoModules;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\RealEstate\Properties\Models\Property;
use Liberu\RealEstate\Properties\Models\PropertyHistory;

/*
 * Synthetic test properties only («sintético, prueba» in their title): CLARTO's portfolio and imported stock as offer
 * observations (#186), and the own history recorded from the panel's events (#187).
 */

beforeEach(function () {
    $this->ana = User::factory()->create();
    $this->bruno = User::factory()->create();
    $this->team = Team::factory()->create(['user_id' => $this->ana->id]);
    $this->other = Team::factory()->create(['user_id' => $this->bruno->id]);
    $region = DB::table('real_estate_regions')->insertGetId(['name' => 'Región sintética', 'slug' => 'region-sintetica-'.Str::random(6), 'created_at' => now(), 'updated_at' => now()]);
    $this->sagunto = DB::table('real_estate_cities')->insertGetId(['region_id' => $region, 'name' => 'Sagunto (sintético)', 'slug' => 'sagunto-sintetico-'.Str::random(6), 'ine_code' => '46220', 'created_at' => now(), 'updated_at' => now()]);
    $this->property = fn (array $attributes = [], ?int $team = null): Property => Property::query()->create($attributes + [
        'team_id' => $team ?? $this->team->id, 'created_by' => $this->ana->id, 'title' => 'Inmueble sintético, prueba '.Str::random(4), 'address' => 'Calle Sintética 1',
        'property_type' => 'apartment', 'status' => 'available', 'deal_type' => 'sale', 'price' => 180000, 'city_id' => $this->sagunto,
    ]);
    $this->listings = fn (array $filters = [], ?string $ine = '46220'): array => app(ProviderRegistry::class)
        ->query(ListingSource::class, new MarketQuery(municipioIne: $ine, filtros: $filters), $this->team->id)->observations;
});

afterEach(fn () => Carbon::setTestNow());

it('offers each own property and the imported stock with their provenance, without copying them', function () {
    $own = ($this->property)(['area_sqft' => 90, 'bedrooms' => 3, 'postal_code' => '46520', 'published_at' => '2026-09-05',
        'characteristics' => ['tipologia' => 'piso', 'superficie_util' => 75, 'ascensor' => 'si', 'planta' => '2']]);
    DB::table('clarto_property_terms')->insert(['property_id' => $own->id, 'team_id' => $this->team->id, 'cadastral_reference' => '5910612YJ4251S0012RD', 'created_at' => now(), 'updated_at' => now()]);
    $imported = ($this->property)(['status' => 'withdrawn', 'price' => 210000]);
    DB::table('clarto_imported_properties')->insert(['team_id' => $this->team->id, 'collaborator_id' => 1, 'property_id' => $imported->id, 'source' => 'feed', 'external_ref' => 'SINT-1',
        'status' => 'retirado', 'data' => json_encode(['price' => 215000]), 'first_seen_at' => '2026-10-01 08:00:00', 'last_seen_at' => '2026-11-14 08:00:00', 'withdrawn_at' => '2026-11-15 08:00:00', 'created_at' => now(), 'updated_at' => now()]);
    ($this->property)(['status' => 'draft']);                          // never on the market
    ($this->property)([], $this->other->id);                           // another company's
    $listingsBefore = Listing::query()->count();

    $obs = collect(($this->listings)(['team_id' => $this->team->id]));
    $listings = $obs->where('kind', Observation::LISTING)->keyBy(fn (Observation $o) => $o->atributos['property_id']);

    expect($listings->keys()->sort()->values()->all())->toBe([$own->id, $imported->id])
        ->and($listings[$own->id]->source)->toBe('clarto')
        ->and($listings[$own->id]->procedencia)->toBe(Provenance::Observado)
        ->and($listings[$own->id]->licencia)->toBe('propia')
        ->and($listings[$own->id]->idExterno)->toBe('property:'.$own->id)
        ->and($listings[$own->id]->atributos)->toMatchArray([
            'operacion' => 'venta', 'tipologia' => 'piso', 'estado' => 'activo', 'precio' => 180000.0, 'superficie_construida' => 90.0, 'superficie_construida_origen' => 'ficha',
            'superficie_util' => 75.0, 'superficie_util_origen' => 'ficha', 'ascensor' => true, 'planta' => '2', 'dormitorios' => 3, 'referencia_catastral' => '5910612YJ4251S0012RD',
            'municipio_ine' => '46220', 'codigo_postal' => '46520', 'publicado_en' => '2026-09-05', 'origen' => 'propio', 'uso' => 'propio',
        ])
        ->and($listings[$imported->id]->licencia)->toBe(ClartoInventory::LICENCE_IMPORTED)
        ->and($listings[$imported->id]->atributos)->toMatchArray(['estado' => 'retirado', 'origen' => 'importado', 'uso' => 'interno', 'colaborador_id' => 1, 'superficie_construida_origen' => null]);

    // Imported: alta when the source first showed it, retirada when it disappeared — a withdrawal, not a sale.
    $events = $obs->where('kind', Observation::LISTING_EVENT)->where('atributos.property_id', $imported->id)->values();
    expect($events->pluck('atributos.tipo')->all())->toBe(['alta', 'retirada'])
        ->and($events[0]->atributos)->toMatchArray(['fecha' => '2026-10-01', 'precio' => 215000])
        ->and($events[1]->atributos['fecha'])->toBe('2026-11-15')
        ->and($events[1]->licencia)->toBe(ClartoInventory::LICENCE_IMPORTED)
        ->and(Transaction::query()->count())->toBe(0)
        ->and(Listing::query()->count())->toBe($listingsBefore);   // observations, not copies

    // Filters, and no company → nothing (the data is per company).
    expect(collect(($this->listings)(['team_id' => $this->team->id, 'precio_max' => 190000]))->where('kind', Observation::LISTING)->count())->toBe(1)
        ->and(($this->listings)([]))->toBe([])
        ->and(collect(($this->listings)(['team_id' => $this->team->id], '46250'))->where('kind', Observation::LISTING)->count())->toBe(0);
});

it('records the starting price, every price change, the withdrawal and the closing from the panel events, with date and author', function () {
    Carbon::setTestNow('2026-09-01 10:00:00');
    $p = ($this->property)(['status' => 'draft', 'price' => 185000, 'area_sqft' => 90]);
    $history = function (string $at, string $event, array $changes, User $by) use ($p): void {
        Carbon::setTestNow($at);
        PropertyHistory::query()->create(['property_id' => $p->id, 'team_id' => $p->team_id, 'actor_id' => $by->id, 'event' => $event, 'changes' => $changes]);
    };
    $history('2026-09-01 10:00:00', 'created', ['status' => 'draft'], $this->ana);
    $history('2026-09-03 10:00:00', 'updated', ['price' => ['from' => 200000, 'to' => 195000]], $this->ana);   // still a draft: no market event
    $history('2026-09-05 10:00:00', 'status_changed', ['from' => 'draft', 'to' => 'available'], $this->ana);
    $history('2026-10-10 10:00:00', 'updated', ['price' => ['from' => 195000, 'to' => 185000]], $this->bruno);
    $history('2026-11-20 10:00:00', 'status_changed', ['from' => 'available', 'to' => 'under_offer'], $this->bruno); // still on the market
    $closing = DealClosing::query()->create(['team_id' => $p->team_id, 'property_id' => $p->id, 'operation' => 'venta', 'deposit_on' => '2026-11-20', 'listed_price' => 185000, 'created_by' => $this->ana->id]);
    expect(Transaction::query()->count())->toBe(0);                     // arras only: not closed yet
    Carbon::setTestNow('2026-12-15 12:00:00');
    $closing->update(['completion_on' => '2026-12-15', 'final_price' => 178000]);
    $history('2026-12-15 12:00:00', 'status_changed', ['from' => 'under_offer', 'to' => 'sold'], $this->ana);

    $listing = Listing::query()->where('property_id', $p->id)->sole();
    $events = ListingEvent::query()->where('listing_id', $listing->id)->orderBy('fecha')->get();
    expect($events->map(fn (ListingEvent $e) => [$e->tipo, $e->fecha->toDateString(), (float) $e->precio, $e->precio_anterior === null ? null : (float) $e->precio_anterior, $e->user_id])->all())->toBe([
        ['alta', '2026-09-05', 195000.0, null, $this->ana->id],
        ['precio', '2026-10-10', 185000.0, 195000.0, $this->bruno->id],
        ['retirada', '2026-12-15', 185000.0, null, $this->ana->id],
    ])
        ->and($listing->estado)->toBe('retirado')
        ->and($listing->source->clave)->toBe('clarto')
        ->and($listing->publicado_en->toDateString())->toBe('2026-09-05')
        ->and($events[0]->procedencia)->toBe(Provenance::Observado);

    $sale = Transaction::query()->sole();
    expect($sale->only(['origen', 'evidencia', 'operacion', 'property_id', 'deal_closing_id', 'listing_id']))->toBe(['origen' => 'clarto', 'evidencia' => 'cierre_clarto', 'operacion' => 'venta', 'property_id' => $p->id, 'deal_closing_id' => $closing->id, 'listing_id' => $listing->id])
        ->and((float) $sale->precio)->toBe(178000.0)
        ->and($sale->fecha_cierre->toDateString())->toBe('2026-12-15')
        ->and($sale->superficie_construida_origen)->toBe('ficha')
        ->and($sale->atributos)->toEqual(['precio_salida' => 195000.0, 'fecha_salida' => '2026-09-05', 'precio_publicado' => 185000.0, 'fecha_arras' => '2026-11-20',
            'dias_hasta_arras' => 76, 'dias_hasta_venta' => 101, 'diferencia_salida' => -0.0872]);

    // The portfolio adapter now gives these events with the property (sold, as the panel's status action leaves it).
    DB::table('real_estate_properties')->where('id', $p->id)->update(['status' => 'sold']);
    $own = collect(($this->listings)(['team_id' => $this->team->id]))->where('kind', Observation::LISTING_EVENT)->where('atributos.property_id', $p->id);
    expect($own->pluck('atributos.tipo')->all())->toBe(['alta', 'precio', 'retirada']);

    // Forfeited arras: the attempt leaves no transaction.
    $closing->update(['forfeited_on' => '2026-12-20']);
    expect(Transaction::query()->count())->toBe(0);
});

it('rebuilds the same history from the panel, idempotently, and links valuations to measure the deviation', function () {
    $p = ($this->property)(['price' => 185000, 'published_at' => '2026-09-05 10:00:00']);   // published before any status history
    DB::table('clarto_property_terms')->insert(['property_id' => $p->id, 'team_id' => $this->team->id, 'cadastral_reference' => '5910612YJ4251S0012RD', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('real_estate_property_history')->insert(['property_id' => $p->id, 'team_id' => $p->team_id, 'actor_id' => $this->bruno->id, 'event' => 'updated',
        'changes' => json_encode(['price' => ['from' => 195000, 'to' => 185000]]), 'created_at' => '2026-10-10 10:00:00', 'updated_at' => '2026-10-10 10:00:00']);   // no observer: only the reload sees it
    DB::table('clarto_deal_closings')->insert(['team_id' => $p->team_id, 'property_id' => $p->id, 'operation' => 'venta', 'deposit_on' => '2026-11-20', 'completion_on' => '2026-12-15',
        'listed_price' => 185000, 'final_price' => 178000, 'created_at' => now(), 'updated_at' => now()]);
    // Free valuation (its property_id set when the opportunity was won) and manual valuation (found by cadastral reference).
    $request = DB::table('clarto_valuation_requests')->insertGetId(['request_id' => (string) Str::uuid(), 'team_id' => $this->team->id, 'status' => 'estimada', 'operation' => 'venta',
        'property' => json_encode(['direccion' => 'Calle Sintética 1']), 'contact' => json_encode(['nombre' => 'Persona sintética']), 'property_id' => $p->id, 'created_at' => '2026-08-20', 'updated_at' => '2026-08-20']);
    $run = DB::table('clarto_valuation_runs')->insertGetId(['valuation_request_id' => $request, 'number' => 1, 'version' => 'v1', 'status' => 'estimada', 'simulated' => false,
        'result' => json_encode(['precio_central' => 190000, 'intervalo' => ['min' => 175000, 'max' => 205000]]), 'created_at' => '2026-08-20', 'updated_at' => '2026-08-20']);
    DB::table('clarto_valuation_requests')->where('id', $request)->update(['current_run_id' => $run]);
    $manual = DB::table('clarto_market_valuations')->insertGetId(['team_id' => $this->team->id, 'status' => 'cerrada', 'operation' => 'venta',
        'property' => json_encode(['rc' => '5910612YJ4251S0012RD']), 'final' => json_encode(['precio' => 182000, 'minimo' => 176000, 'maximo' => 188000]),
        'closed_at' => '2026-09-01', 'created_at' => '2026-09-01', 'updated_at' => '2026-09-01']);
    $valuationTables = fn (): string => json_encode([DB::table('clarto_valuation_requests')->get(), DB::table('clarto_valuation_runs')->get(), DB::table('clarto_market_valuations')->get()]);
    $before = $valuationTables();

    expect(Artisan::call('clarto:inteligencia-historico'))->toBe(0)
        ->and(Artisan::output())->toContain('1 operaciones cerradas')->toContain('1 gratuitas y 1 manuales');
    $snapshot = fn (): array => [
        ListingEvent::query()->orderBy('id')->get(['tipo', 'fecha', 'precio', 'precio_anterior', 'user_id'])->toArray(),
        Transaction::query()->get(['id', 'precio', 'fecha_cierre', 'atributos'])->toArray(),
        DB::table('clarto_ii_valuation_links')->orderBy('clave')->get(['clave', 'property_id', 'enlace', 'valor', 'fecha'])->toArray(),
        Listing::query()->pluck('id')->all(),
    ];
    $first = $snapshot();
    Artisan::call('clarto:inteligencia-historico');

    expect($snapshot())->toEqual($first)
        ->and(collect($first[0])->pluck('tipo')->all())->toBe(['alta', 'precio'])
        ->and($first[0][0]['fecha'])->toStartWith('2026-09-05')
        ->and((float) $first[0][0]['precio'])->toBe(195000.0)
        ->and((float) $first[1][0]['atributos']['precio_salida'])->toBe(195000.0)
        ->and(collect($first[2])->map(fn ($l) => [$l->clave, $l->enlace, (float) $l->valor])->all())->toBe([
            ["gratuita:{$request}", 'ficha', 190000.0], ["manual:{$manual}", 'referencia_catastral', 182000.0],
        ])
        ->and($valuationTables())->toBe($before);                       // the valuation tables are only read

    $deviations = collect(ValuationLinks::deviations($this->team->id))->keyBy('tipo');
    expect($deviations['gratuita'])->toMatchArray(['valor' => 190000.0, 'precio_final' => 178000.0, 'desviacion' => -0.0632, 'fecha_cierre' => '2026-12-15'])
        ->and($deviations['manual']['desviacion'])->toBe(-0.022)
        ->and(ValuationLinks::deviations($this->other->id))->toBe([]);
});

it('records nothing while the module is switched off, and the reload catches up when it is on again', function () {
    config(['modules.disabled' => [ClartoModules::moduleName('inteligencia')]]);
    $p = ($this->property)(['status' => 'draft']);
    PropertyHistory::query()->create(['property_id' => $p->id, 'team_id' => $p->team_id, 'actor_id' => $this->ana->id, 'event' => 'status_changed', 'changes' => ['from' => 'draft', 'to' => 'available']]);
    expect(ListingEvent::query()->count())->toBe(0)
        ->and(fn () => Artisan::call('clarto:inteligencia-historico'))->toThrow(Exception::class);

    config(['modules.disabled' => []]);
    Artisan::call('clarto:inteligencia-historico');
    expect(ListingEvent::query()->pluck('tipo')->all())->toBe(['alta']);
});

it('lists visits and offers from both places of the panel once', function () {
    $p = ($this->property)();
    $at = fn (string $when) => ['created_at' => $when, 'updated_at' => $when];
    DB::table('real_estate_viewings')->insert(['team_id' => $this->team->id, 'property_id' => $p->id, 'created_by' => $this->ana->id, 'subject' => 'Visita sintética', 'status' => 'completed', 'starts_at' => '2026-10-12 10:00:00'] + $at('2026-10-01'));
    $update = fn (array $values) => DB::table('clarto_property_updates')->insertGetId($values + ['team_id' => $this->team->id, 'property_id' => $p->id, 'visibility' => 'interna', 'status' => 'registrada', 'created_by' => $this->bruno->id]);
    $same = $update(['kind' => 'visita', 'visit_at' => '2026-10-12 17:00:00', 'visit_status' => 'realizada'] + $at('2026-10-12 18:00:00'));
    $update(['kind' => 'visita', 'visit_at' => '2026-10-20 11:00:00', 'visit_status' => 'realizada'] + $at('2026-10-20 12:00:00'));
    DB::table('real_estate_offers')->insert(['team_id' => $this->team->id, 'property_id' => $p->id, 'created_by' => $this->ana->id, 'subject' => 'Oferta sintética', 'amount' => 175000, 'status' => 'submitted', 'offered_at' => '2026-11-18 09:00:00'] + $at('2026-11-18'));
    $update(['kind' => 'oferta', 'price' => 175000] + $at('2026-11-19 09:00:00'));
    $update(['kind' => 'oferta', 'price' => 170000] + $at('2026-11-25 09:00:00'));
    $update(['kind' => 'nota'] + $at('2026-11-25 10:00:00'));

    $activity = OwnActivity::for($this->team->id, $p->id);
    expect($activity['visitas'])->toHaveCount(2)
        ->and($activity['visitas'][0])->toMatchArray(['origen' => 'agenda', 'tambien_en' => [['origen' => 'seguimiento', 'id' => $same]]])
        ->and($activity['visitas'][1]['origen'])->toBe('seguimiento')
        ->and($activity['ofertas'])->toHaveCount(2)
        ->and($activity['ofertas'][0])->toMatchArray(['importe' => 175000.0, 'origen' => 'ofertas'])
        ->and($activity['ofertas'][0]['tambien_en'])->toHaveCount(1)
        ->and($activity['ofertas'][1]['importe'])->toBe(170000.0)
        ->and(OwnActivity::for($this->other->id))->toBe(['visitas' => [], 'ofertas' => []]);
});
