<?php

use App\Intelligence\Data\Contracts\Provenance;
use App\Intelligence\Data\Models\Indicator;
use App\Intelligence\Data\Models\Listing;
use App\Intelligence\Data\Models\ListingEvent;
use App\Intelligence\Data\Models\Retention;
use App\Intelligence\Data\Models\Source;
use App\Intelligence\Data\Models\Study;
use App\Intelligence\Data\Models\StudyItem;
use App\Intelligence\Data\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Liberu\Foundation\Organizations\Models\Team;

function iiListing(array $attributes = []): Listing
{
    return Listing::query()->create([
        'team_id' => null, 'source_id' => Source::key('clarto')->id, 'procedencia' => Provenance::Observado,
        'obtenido_en' => now(), 'licencia' => 'propia', 'precio' => 180000, ...$attributes,
    ]);
}

it('seeds only direct sources: Lystos as a manual app, CASAFARI discarded, providers pending', function () {
    expect(Source::query()->orderBy('clave')->pluck('clave')->all())
        ->toBe(['casafari', 'catastro', 'clarto', 'gva', 'idealista', 'ine', 'lystos', 'manual', 'mivau', 'mvi', 'notariado', 'registradores', 'valencia']);

    foreach (['lystos', 'idealista'] as $pending) {
        $source = Source::key($pending);
        expect($source->usos['almacenar'])->toBe('pendiente')
            ->and($source->allows('almacenar'))->toBeFalse()
            ->and(array_keys($source->usos))->toBe(Source::USES);
    }
    expect(Source::key('lystos')->estado)->toBe('manual')
        ->and(Source::key('lystos')->tipo_dato)->toContain('consulta manual')
        ->and(Source::key('idealista')->estado)->toBe('pendiente')
        ->and(Source::key('casafari')->estado)->toBe('descartada')
        ->and(array_unique(Source::key('casafari')->usos))->toBe(['almacenar' => 'no'])
        ->and(Source::key('mvi')->procedencia)->toBe('oficial')
        ->and(Source::key('mvi')->allows('pdf_terceros'))->toBeTrue()
        ->and(Source::key('manual')->allows('almacenar'))->toBeTrue()
        ->and(Source::key('manual')->allows('entrenamiento'))->toBeFalse()
        ->and(Source::key('notariado')->allows('mostrar_equipo'))->toBeFalse()
        ->and(Source::key('ine')->procedencia)->toBe('oficial')
        ->and(Source::key('gva')->allows('pdf_terceros'))->toBeTrue()          // CC BY 4.0, verified with its importer (#220)
        ->and(Source::key('valencia')->allows('pdf_terceros'))->toBeTrue()
        ->and(Source::key('clarto')->allows('pdf_terceros'))->toBeTrue();
});

it('brings sources seeded before the decision «only direct sources» up to date, idempotently', function () {
    $migration = require database_path('migrations/2027_02_01_000003_update_clarto_ii_sources_direct.php');
    $migration->down();
    DB::table('clarto_ii_sources')->whereIn('clave', ['gva', 'valencia', 'manual'])->delete();
    DB::table('clarto_ii_sources')->where('clave', 'mvi')->update(['notas' => 'creada por la primera importación']);
    $mvi = Source::key('mvi')->id;
    expect(Source::key('lystos')->estado)->toBe('pendiente')->and(Source::key('casafari')->estado)->toBe('pendiente');

    $migration->up();
    $migration->up();

    expect(Source::query()->count())->toBe(13)
        ->and(Source::key('lystos')->estado)->toBe('manual')
        ->and(Source::key('casafari')->estado)->toBe('descartada')
        ->and(Source::key('mvi')->id)->toBe($mvi)
        ->and(Source::key('mvi')->notas)->toBe('creada por la primera importación')
        ->and(Source::key('gva')->nombre)->toBe('Generalitat Valenciana (datos abiertos)')
        ->and(Source::key('manual')->estado)->toBe('activa');
});

it('keeps the provenance of every observation', function () {
    $listing = iiListing(['conservar_hasta' => now()->addDays(30)])->fresh();

    expect($listing->procedencia)->toBe(Provenance::Observado)
        ->and($listing->obtenido_en)->not->toBeNull()
        ->and($listing->licencia)->toBe('propia')
        ->and($listing->simulado)->toBeFalse()
        ->and($listing->conservar_hasta->isFuture())->toBeTrue()
        ->and($listing->source->clave)->toBe('clarto');

    $indicator = Indicator::query()->create(['source_id' => Source::key('mivau')->id, 'indicador' => 'valor_tasado', 'ambito' => 'municipio',
        'ambito_codigo' => '46220', 'periodo' => '2026-Q3', 'valor' => 1543.2, 'procedencia' => Provenance::Oficial, 'obtenido_en' => now()]);
    expect($indicator->fresh()->procedencia)->toBe(Provenance::Oficial);

    expect(fn () => iiListing(['procedencia' => null]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => iiListing(['obtenido_en' => null]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => iiListing(['procedencia' => 'inventado']))->toThrow(ValueError::class);
});

it('stores nothing real from a provider whose licence does not allow it, simulated data yes', function () {
    $lystos = Source::key('lystos')->id;

    expect(fn () => iiListing(['source_id' => $lystos]))->toThrow(InvalidArgumentException::class, 'Lystos');
    expect(iiListing(['source_id' => $lystos, 'simulado' => true])->simulado)->toBeTrue();
});

it('keeps built, useful and cadastral surfaces apart, never the cadastral as useful', function () {
    $listing = iiListing([
        'superficie_construida' => 92, 'superficie_construida_origen' => 'anuncio',
        'superficie_util' => 74, 'superficie_util_origen' => 'visita',
        'superficie_catastral' => 85, 'superficie_catastral_origen' => 'catastro',
    ])->fresh();

    expect((float) $listing->superficie_construida)->toBe(92.0)
        ->and((float) $listing->superficie_util)->toBe(74.0)
        ->and((float) $listing->superficie_catastral)->toBe(85.0)
        ->and($listing->superficie_util_origen)->toBe('visita')
        ->and($listing->surfaceDiscrepancy())->toBe(0.0824);

    expect(fn () => iiListing(['superficie_util' => 85, 'superficie_util_origen' => 'catastro']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => iiListing(['superficie_util' => 74]))->toThrow(InvalidArgumentException::class);
});

it('never turns a withdrawn listing into a sale', function () {
    $listing = iiListing(['estado' => 'retirado', 'retirado_en' => now()]);
    ListingEvent::query()->create(['listing_id' => $listing->id, 'tipo' => 'retirada', 'fecha' => now(), 'procedencia' => Provenance::Observado, 'obtenido_en' => now()]);
    $sale = fn (array $a = []) => Transaction::query()->create([
        'source_id' => Source::key('clarto')->id, 'origen' => 'clarto', 'evidencia' => 'cierre_clarto', 'listing_id' => $listing->id,
        'precio' => 170000, 'fecha_cierre' => now()->toDateString(), 'procedencia' => Provenance::Observado, 'obtenido_en' => now(), ...$a,
    ]);

    expect(fn () => $listing->update(['estado' => 'vendido']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $sale(['evidencia' => 'anuncio_retirado']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $sale(['fecha_cierre' => null]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $sale(['origen' => 'portal']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => ListingEvent::query()->create(['listing_id' => $listing->id, 'tipo' => 'venta', 'fecha' => now(), 'procedencia' => Provenance::Observado, 'obtenido_en' => now()]))->toThrow(InvalidArgumentException::class);

    // With evidence of the closing it is a transaction; the listing stays «retirado».
    expect($sale()->exists)->toBeTrue()->and($listing->fresh()->estado)->toBe('retirado');
});

it('purges what is past conservar_hasta, keeping the studies', function () {
    $team = Team::factory()->create(['user_id' => User::factory()->create()->id]);
    $expired = iiListing(['conservar_hasta' => now()->subDay()]);
    ListingEvent::query()->create(['listing_id' => $expired->id, 'tipo' => 'alta', 'fecha' => now()->subMonth(), 'procedencia' => Provenance::Observado, 'obtenido_en' => now(), 'conservar_hasta' => now()->addYear()]);
    $kept = iiListing(['conservar_hasta' => now()->addDay()]);
    $forever = iiListing();
    $study = Study::query()->create(['team_id' => $team->id, 'tipo' => 'valoracion']);
    $item = StudyItem::query()->create(['study_id' => $study->id, 'listing_id' => $expired->id, 'incluido' => true]);

    $deleted = Retention::purgeExpired();

    expect($deleted['clarto_ii_listings'])->toBe(1)
        ->and(Listing::query()->orderBy('id')->pluck('id')->all())->toBe([$kept->id, $forever->id])
        ->and(ListingEvent::query()->count())->toBe(0)
        ->and($item->fresh()->listing_id)->toBeNull()
        ->and($item->fresh()->team_id)->toBe($team->id)
        ->and(Study::query()->count())->toBe(1);
});

it('links to the valuations only by reference, from its own table', function () {
    expect(Schema::hasColumns('clarto_ii_studies', ['property_id', 'valuation_request_id', 'market_valuation_id']))->toBeTrue();
    foreach (['clarto_valuation_requests', 'clarto_valuation_runs', 'clarto_market_valuations'] as $table) {
        expect(collect(Schema::getColumnListing($table))->filter(fn (string $c): bool => str_contains($c, 'study') || str_contains($c, 'ii_'))->all())->toBe([]);
    }
});
