<?php

use App\Intelligence\Data\Contracts\MarketIndicatorSource;
use App\Intelligence\Data\Contracts\MarketQuery;
use App\Intelligence\Data\Contracts\Observation;
use App\Intelligence\Data\Contracts\Provenance;
use App\Intelligence\Data\Models\Indicator;
use App\Intelligence\Data\Models\Source;
use App\Intelligence\Data\Models\Study;
use App\Intelligence\Data\ProviderRegistry;
use App\Intelligence\Data\Providers\OfficialAreas;
use App\Intelligence\Studies\StudyCalculator;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Liberu\Foundation\Organizations\Models\Team;

/*
 * Importers of direct official sources (#220). Fixtures in fixtures/oficiales, trimmed from the real downloads of
 * 20/12/2026: GVA deposits and tourist dwellings (no names, addresses or cadastral references), València's barrios and
 * distritos (every place, polygons simplified), INE tables 80270, 59060 and 59061, MIVAU tables 35103500, 35101000 and
 * 35103000 (the same sheets and layout, rewritten as small .xls) and a Registradores CSV with the columns its portal
 * publishes. No test reaches the internet: every request is faked and anything unexpected fails.
 */

const II_FIXTURES = __DIR__.'/fixtures/oficiales/';

/** @param array<string, string|callable(): mixed> $routes  URL fragment => fixture file, or a response (replacing the previous fake) */
function iiServe(array $routes): void
{
    Http::swap(new HttpFactory());
    Http::preventStrayRequests();
    Http::fake(function (HttpRequest $request) use ($routes) {
        foreach ($routes as $fragment => $answer) {
            if (str_contains($request->url(), $fragment)) {
                return is_callable($answer) ? $answer() : Http::response((string) file_get_contents(II_FIXTURES.$answer));
            }
        }

        return Http::response('', 404);
    });
}

function iiGva(): array
{
    return ['id=viv-reg-fia-2025' => 'gva/viv-reg-fia-2025.json', 'id=viv-reg-fia-2026' => 'gva/viv-reg-fia-2026.json', 'id=tur-gestur-vt' => 'gva/tur-gestur-vt.json',
        'prueba/fianzas-2025.csv' => 'gva/fianzas-2025.csv', 'prueba/fianzas-2026.csv' => 'gva/fianzas-2026.csv', 'prueba/viviendas-turisticas.csv' => 'gva/viviendas-turisticas.csv'];
}

function iiRow(string $source, string $indicator, string $scope, string $code, string $period): ?Indicator
{
    return Indicator::query()->whereNull('team_id')->where('source_id', Source::key($source)->id)
        ->where(['indicador' => $indicator, 'ambito' => $scope, 'ambito_codigo' => $code, 'periodo' => $period])->first();
}

/** @return list<float> the deposits of a municipality in a fixture CSV */
function iiDeposits(string $year, string $town): array
{
    $out = [];
    foreach (array_slice(file(II_FIXTURES."gva/fianzas-{$year}.csv", FILE_IGNORE_NEW_LINES), 1) as $line) {
        $c = str_getcsv($line, ';', '"', '');
        if ($town === $c[1].$c[3]) {
            $out[] = (float) $c[6];
        }
    }

    return $out;
}

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 12, 20)->setTime(4, 10));
});

it('loads GVA rents from deposits and tourist dwellings per municipality and postcode, with licence, and only the last two years afterwards', function () {
    iiServe(iiGva());

    expect(Artisan::call('clarto:inteligencia-gva'))->toBe(0)
        ->and(Artisan::output())->toContain('GVA: fianzas 2025, 2026 y viviendas turísticas a 12/2026');

    $all = iiDeposits('2026', '46220');
    $valid = array_values(array_filter($all, fn (float $a): bool => $a >= 100 && $a <= 10000));
    sort($valid);
    $n = count($valid);
    $median = $n % 2 ? $valid[intdiv($n, 2)] : ($valid[$n / 2 - 1] + $valid[$n / 2]) / 2;
    $sagunt = iiRow('gva', 'renta_mediana_fianzas', 'municipio', '46220', '2026');
    expect(count($all))->toBe(42)->and($n)->toBe(40)                       // a 50 € and a 25.000 € deposit are not a month's rent
        ->and(iiRow('gva', 'fianzas_depositadas', 'municipio', '46220', '2026')->valor)->toBe(42.0)
        ->and($sagunt->valor)->toBe(round($median, 2))
        ->and($sagunt->muestra)->toBe(40)
        ->and($sagunt->unidad)->toBe('€/mes')
        ->and($sagunt->procedencia)->toBe(Provenance::Oficial)
        ->and($sagunt->licencia)->toBe(Source::key('gva')->licencia)->toContain('CC BY 4.0')
        ->and($sagunt->metodologia)->toContain('en curso (parcial)')->toContain('LAU art. 36.1')
        ->and(iiRow('gva', 'renta_media_fianzas', 'municipio', '46220', '2026')->valor)->toBe(round(array_sum($valid) / $n, 2))
        ->and(iiRow('gva', 'renta_mediana_fianzas', 'municipio', '46220', '2025')->metodologia)->not->toContain('parcial')
        ->and(iiRow('gva', 'renta_mediana_fianzas', 'cp', '46500', '2026'))->not->toBeNull();

    // A municipality with fewer than 5 deposits: the count, never a mean or median.
    $small = Indicator::query()->where('indicador', 'fianzas_depositadas')->where('periodo', '2026')->where('muestra', '<', 5)->first();
    expect($small)->not->toBeNull()
        ->and(iiRow('gva', 'renta_mediana_fianzas', $small->ambito, $small->ambito_codigo, '2026'))->toBeNull();

    $tourist = array_filter(array_map(fn (string $l): array => str_getcsv($l, ';', '"', ''), array_slice(file(II_FIXTURES.'gva/viviendas-turisticas.csv', FILE_IGNORE_NEW_LINES), 1)),
        fn (array $c): bool => $c[1].$c[0] === '46220');
    expect(iiRow('gva', 'viviendas_turisticas', 'municipio', '46220', '2026-12')->valor)->toBe((float) count($tourist))
        ->and(iiRow('gva', 'plazas_turisticas', 'municipio', '46220', '2026-12')->valor)->toBe((float) array_sum(array_column($tourist, 13)))
        ->and(Indicator::query()->where('indicador', 'like', '%turisticas')->where('ambito', 'cp')->exists())->toBeTrue();

    // No personal data or row-level data is kept: only aggregates.
    expect(Indicator::query()->where('source_id', Source::key('gva')->id)->pluck('indicador')->unique()->sort()->values()->all())
        ->toBe(['fianzas_depositadas', 'plazas_turisticas', 'renta_media_fianzas', 'renta_mediana_fianzas', 'viviendas_turisticas']);

    // Next run: the current and previous year only, nothing changes, nothing is duplicated.
    $count = Indicator::query()->count();
    iiServe(iiGva());
    expect(Artisan::call('clarto:inteligencia-gva'))->toBe(0)
        ->and(Artisan::output())->toContain('0 series nuevas, 0 actualizadas')
        ->and(Indicator::query()->count())->toBe($count);
    Http::assertNotSent(fn (HttpRequest $r): bool => str_contains($r->url(), 'viv-reg-fia-2024'));
    expect(DB::table('clarto_ii_source_runs')->where('estado', 'ok')->count())->toBe(2);
});

it('leaves a source «caída» when a download fails or its format changes: data kept, logged, one panel warning, back to active later', function () {
    $owner = User::factory()->create();
    Team::factory()->create(['user_id' => $owner->id]);   // the company's administrator manages providers
    $nobody = User::factory()->create();
    iiServe(iiGva());
    Artisan::call('clarto:inteligencia-gva');
    $count = Indicator::query()->count();
    $before = iiRow('gva', 'renta_mediana_fianzas', 'municipio', '46220', '2026')->valor;

    // The portal answers a web page instead of the CSV, then an error: twice down, one warning.
    iiServe(['id=viv-reg-fia-2025' => 'gva/viv-reg-fia-2025.json', 'id=viv-reg-fia-2026' => 'gva/viv-reg-fia-2026.json', 'id=tur-gestur-vt' => 'gva/tur-gestur-vt.json',
        'prueba/fianzas-2025.csv' => fn () => Http::response('<!DOCTYPE html><html><body>Mantenimiento</body></html>'), 'prueba/' => fn () => Http::response('', 503)]);
    expect(Artisan::call('clarto:inteligencia-gva'))->toBe(1)
        ->and(Artisan::output())->toContain('Fuente caída')->toContain('página web en lugar de datos')
        ->and(Artisan::call('clarto:inteligencia-gva'))->toBe(1);

    expect(Source::key('gva')->estado)->toBe('caida')
        ->and(Indicator::query()->count())->toBe($count)
        ->and(iiRow('gva', 'renta_mediana_fianzas', 'municipio', '46220', '2026')->valor)->toBe($before)
        ->and(DB::table('clarto_ii_source_runs')->where('estado', 'caida')->count())->toBe(2)
        ->and(DB::table('clarto_ii_source_runs')->where('estado', 'caida')->value('mensaje'))->toContain('fianzas-2025.csv')
        ->and($owner->notifications()->count())->toBe(1)
        ->and($owner->notifications()->first()->data['title'])->toBe('Fuente caída: Generalitat Valenciana (datos abiertos)')
        ->and($nobody->notifications()->count())->toBe(0);

    // Format changed: columns renamed.
    iiServe([...iiGva(), 'prueba/fianzas-2026.csv' => fn () => Http::response("anyo;provincia;municipio;importe\n2026;46;220;700\n")]);
    expect(Artisan::call('clarto:inteligencia-gva'))->toBe(1)
        ->and(Artisan::output())->toContain('Faltan columnas en el CSV: cod_provincia, cod_municipio, cp, importe_fianza');

    iiServe(iiGva());
    expect(Artisan::call('clarto:inteligencia-gva'))->toBe(0)
        ->and(Source::key('gva')->estado)->toBe('activa')
        ->and($owner->notifications()->count())->toBe(1);
});

it('loads València\'s official barrios and distritos and uses them as study scopes, point in polygon', function () {
    iiServe(['MapServer/224/' => 'valencia/barrios.geojson', 'MapServer/225/' => 'valencia/distritos.geojson']);

    expect(Artisan::call('clarto:inteligencia-valencia'))->toBe(0)
        ->and(Artisan::output())->toContain('València: 88 barrios y 19 distritos oficiales; 107 nuevos');

    $north = DB::table('clarto_ii_areas')->where(['tipo' => 'distrito', 'nombre' => 'POBLATS DEL NORD'])->get();
    expect($north)->toHaveCount(1)                                         // four pieces, one district
        ->and(count(json_decode($north[0]->geometria, true)['coordinates']))->toBe(4)
        ->and(OfficialAreas::names('46250', 'distrito'))->toHaveCount(19)
        ->and(OfficialAreas::names('46250', 'distrito')['01'])->toBe('CIUTAT VELLA');

    // Mercat de Russafa and Plaça de la Reina.
    [$russafaLat, $russafaLng] = [39.46276, -0.37386];
    [$reinaLat, $reinaLng] = [39.47455, -0.37543];
    expect(OfficialAreas::contains('46250', 'barrio', 'Ruzafa', $russafaLat, $russafaLng))->toBeTrue()   // Castilian spelling
        ->and(OfficialAreas::contains('46250', 'barrio', 'RUSSAFA', $reinaLat, $reinaLng))->toBeFalse()
        ->and(OfficialAreas::contains('46250', 'barrio', 'Barrio que no existe', $reinaLat, $reinaLng))->toBeNull()
        ->and(OfficialAreas::contains('46220', 'barrio', 'Russafa', $russafaLat, $russafaLng))->toBeNull()  // no polygons for Sagunt
        ->and(OfficialAreas::locate('46250', $reinaLat, $reinaLng)['distrito']->nombre)->toBe('CIUTAT VELLA');

    $russafa = OfficialAreas::find('46250', 'barrio', 'Russafa');
    expect(OfficialAreas::scopes(['municipio_ine' => '46250', 'codigo_postal' => '46006', 'ambito' => 'barrio', 'barrio' => 'Ruzafa']))
        ->toBe(['municipio' => '46250', 'cp' => '46006', 'provincia' => '46', 'ccaa' => '10', 'distrito' => '46250'.$russafa->distrito, 'barrio' => '46250'.$russafa->codigo])
        ->and(OfficialAreas::scopes(['municipio_ine' => '46250', 'ambito' => 'radio', 'zona' => ['lat' => $reinaLat, 'lng' => $reinaLng, 'radio_m' => 300]])['distrito'])->toBe('4625001')
        ->and(OfficialAreas::scopes(['municipio_ine' => '46220', 'ambito' => 'municipio']))->toBe(['municipio' => '46220', 'provincia' => '46', 'ccaa' => '10']);

    // Again: nothing changes. A partial layer writes nothing and deletes nothing.
    expect(Artisan::call('clarto:inteligencia-valencia'))->toBe(0)->and(Artisan::output())->toContain('0 nuevos, 0 actualizados, 107 sin cambios');
    iiServe(['MapServer/224/' => fn () => Http::response(['type' => 'FeatureCollection', 'features' => []]), 'MapServer/225/' => 'valencia/distritos.geojson']);
    expect(Artisan::call('clarto:inteligencia-valencia'))->toBe(1)
        ->and(DB::table('clarto_ii_areas')->count())->toBe(107)
        ->and(Source::key('valencia')->estado)->toBe('caida');
});

it('loads the INE IPV per community and the IPVA per municipality and district, and they reach the studies', function () {
    iiServe(['DATOS_TABLA/80270' => 'ine/80270.json', 'DATOS_TABLA/59060' => 'ine/59060.json', 'DATOS_TABLA/59061' => 'ine/59061.json']);

    expect(Artisan::call('clarto:inteligencia-ine'))->toBe(0)
        ->and(Artisan::output())->toContain('INE: IPV hasta 2026-Q3');

    expect(iiRow('ine', 'ipv', 'ccaa', '10', '2026-Q3')->valor)->toBe(115.152)
        ->and(iiRow('ine', 'ipv_vivienda_nueva', 'ccaa', '10', '2026-Q3')->valor)->toBe(112.828)
        ->and(iiRow('ine', 'ipv_segunda_mano', 'ccaa', '10', '2026-Q3')->valor)->toBe(115.537)
        ->and(Indicator::query()->where('ambito_codigo', '00')->exists())->toBeFalse()          // the national series is not a scope
        ->and(iiRow('ine', 'ipva', 'municipio', '46220', '2024')->valor)->toBe(132.673)
        ->and(iiRow('ine', 'ipva', 'municipio', '46220', '2024')->unidad)->toBe('índice (2015 = 100)')
        ->and(iiRow('ine', 'ipva', 'distrito', '4625010', '2024'))->not->toBeNull()
        ->and(Indicator::query()->where('indicador', 'ipva')->where('valor', '<', 50)->exists())->toBeFalse();   // «variación anual» rows are not indices

    // The registry answers them for a query of Sagunt (municipality, province, community).
    $observations = app(ProviderRegistry::class)->query(MarketIndicatorSource::class, new MarketQuery(municipioIne: '46220'), Team::factory()->create(['user_id' => User::factory()->create()->id])->id)->observations;
    $ine = array_filter($observations, fn (Observation $o): bool => $o->source === 'ine');
    expect(collect($ine)->pluck('atributos.indicador')->unique()->sort()->values()->all())->toBe(['ipv', 'ipv_segunda_mano', 'ipv_vivienda_nueva', 'ipva']);

    // And a study of Sagunt gets the evolution of its rental index among its indicators (block 3).
    iiServe(iiGva());
    Artisan::call('clarto:inteligencia-gva');
    $team = Team::factory()->create(['user_id' => User::factory()->create()->id]);
    $definition = ['operacion' => 'venta', 'ambito' => 'municipio', 'municipio_ine' => '46220'];
    $study = Study::query()->create(['team_id' => $team->id, 'tipo' => 'mercado', 'definicion' => $definition]);
    $sheets = StudyCalculator::indicators($study, $definition, new EloquentCollection());
    $ipva = collect($sheets)->first(fn (array $s): bool => str_starts_with($s['clave'], 'evolucion_oficial:ipva:municipio:46220:'));
    $rent = collect($sheets)->first(fn (array $s): bool => str_starts_with($s['clave'], 'evolucion_oficial:renta_mediana_fianzas:municipio:46220:'));
    expect($ipva['valor']['ultimo'])->toBe(132.673)
        ->and($ipva['valor']['interanual'])->toBeTrue()
        ->and($rent['valor']['periodo'])->toBe('2026')
        ->and($rent['valor']['periodo_anterior'])->toBe('2025');
});

it('loads the MIVAU appraised value of every quarter straight from the ministry, without the snapshot overwriting it', function () {
    iiServe(['35103500.xls' => 'mivau/35103500.xls', '35101000.xls' => 'mivau/35101000.xls', '35103000.xls' => 'mivau/35103000.xls']);

    expect(Artisan::call('clarto:inteligencia-mivau'))->toBe(0);
    $output = Artisan::output();
    expect($output)->toContain('valor tasado municipal hasta 2026-Q2')->toContain('1 nombres sin código INE')
        ->and($output)->toContain('Sin código INE: Municipio inventado (Valencia/València)');

    $sagunt = iiRow('mivau', 'valor_tasado', 'municipio', '46220', '2026-Q2');
    expect($sagunt)->not->toBeNull()
        ->and($sagunt->muestra)->toBeGreaterThan(100)
        ->and($sagunt->unidad)->toBe('€/m²')
        ->and(iiRow('mivau', 'valor_tasado_mas_5_anos', 'municipio', '46220', '2026-Q2'))->not->toBeNull()
        ->and(iiRow('mivau', 'valor_tasado', 'municipio', '46181', '2026-Q2')->valor)->toBe(1503.5)                // Oliva (València)…
        ->and(iiRow('mivau', 'valor_tasado', 'municipio', '35014', '2026-Q2')->valor)->toBe(3299.6)                // …is not «Oliva, La» (Las Palmas)
        ->and(iiRow('mivau', 'valor_tasado', 'municipio', '46250', '2005-Q1'))->not->toBeNull()                 // old layout: total only
        ->and(iiRow('mivau', 'valor_tasado_hasta_5_anos', 'municipio', '46250', '2005-Q1'))->toBeNull()
        ->and(iiRow('mivau', 'valor_tasado', 'provincia', '46', '2026-Q1')->muestra)->toBeGreaterThan(1000)      // with the number of appraisals
        ->and(Indicator::query()->where('source_id', Source::key('mivau')->id)->where('ambito', 'provincia')->distinct()->count('periodo'))->toBeGreaterThanOrEqual(13);

    // Again: nothing changes (one row per municipality, indicator and quarter).
    expect(Artisan::call('clarto:inteligencia-mivau'))->toBe(0)->and(Artisan::output())->toContain(' 0 actualizadas');

    // The free valuation's snapshot copy (clarto:inteligencia-oficiales) leaves a row obtained later as it is.
    $sagunt->forceFill(['valor' => 1234.5])->save();
    Artisan::call('clarto:inteligencia-oficiales');
    expect($sagunt->fresh()->valor)->toBe(1234.5);
});

it('tries Registradores honestly, leaves it «caída» when the portal refuses, and loads the CSV downloaded by hand', function () {
    iiServe(['opendata.registradores.org' => fn () => Http::response('<html><head><title>Request Rejected</title></head><body>The requested URL was rejected.</body></html>')]);

    expect(Artisan::call('clarto:inteligencia-registradores'))->toBe(1)
        ->and(Artisan::output())->toContain('--fichero=')
        ->and(Source::key('registradores')->estado)->toBe('caida');
    Http::assertSent(fn (HttpRequest $r): bool => $r->hasHeader('User-Agent', 'CLARTO-inteligencia/1.0 (datos abiertos)'));

    expect(Artisan::call('clarto:inteligencia-registradores', ['--fichero' => II_FIXTURES.'registradores/compraventas-provincias.csv']))->toBe(0)
        ->and(Artisan::output())->toContain('Registradores: compraventas de 52 provincias hasta 2026-Q2');
    $valencia = iiRow('registradores', 'precio_compraventa', 'provincia', '46', '2026-Q2');
    expect($valencia->valor)->toBe(1670.0)
        ->and($valencia->muestra)->toBe(1046)
        ->and($valencia->licencia)->toBe('ODbL 1.0')
        ->and(Indicator::query()->where('source_id', Source::key('registradores')->id)->whereNotIn('ambito', ['provincia'])->exists())->toBeFalse()
        ->and(Source::key('registradores')->estado)->toBe('activa');
});

it('schedules one importer per source, only while the module is on', function () {
    $events = collect(app(Schedule::class)->events())->map(fn ($e): string => (string) $e->command);
    foreach (['gva', 'mivau', 'ine', 'valencia', 'registradores'] as $source) {
        expect($events->filter(fn (string $c): bool => str_contains($c, "clarto:inteligencia-{$source}"))->count())->toBe(1);
    }
});
