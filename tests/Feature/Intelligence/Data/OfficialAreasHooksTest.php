<?php

use App\Intelligence\Data\Models\Indicator;
use App\Intelligence\Data\Models\Listing;
use App\Intelligence\Data\Models\Source;
use App\Intelligence\Data\Models\Study;
use App\Intelligence\Studies\MarketArea;
use App\Intelligence\Studies\StudyCalculator;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Liberu\Foundation\Organizations\Models\Team;

/* #220 in the studies: the official polygons decide district and barrio, and community and district series reach the indicators. SYNTHETIC square. */

beforeEach(function () {
    $square = fn (float $lat, float $lng, float $d): array => ['type' => 'MultiPolygon', 'coordinates' => [[[[$lng - $d, $lat - $d], [$lng + $d, $lat - $d], [$lng + $d, $lat + $d], [$lng - $d, $lat + $d], [$lng - $d, $lat - $d]]]]];
    foreach ([['distrito', '09', 'L\'EIXAMPLE', null, 0.006], ['barrio', '093', 'RUSSAFA', '09', 0.003]] as [$type, $code, $name, $district, $d]) {
        DB::table('clarto_ii_areas')->insert(['source_id' => Source::key('valencia')->id, 'municipio_ine' => '46250', 'tipo' => $type, 'codigo' => $code, 'nombre' => $name,
            'distrito' => $district, 'geometria' => json_encode($square(39.4628, -0.3739, $d)), 'lat_min' => 39.4628 - $d, 'lat_max' => 39.4628 + $d,
            'lng_min' => -0.3739 - $d, 'lng_max' => -0.3739 + $d, 'obtenido_en' => now()->toDateString(), 'created_at' => now(), 'updated_at' => now()]);
    }
});

it('decides a barrio study by the official polygon when there is one, and by the name when there is not', function () {
    $row = fn (string $ine, ?string $barrio, ?float $lat, ?float $lng): Listing => (new Listing())->forceFill(['municipio_ine' => $ine, 'barrio' => $barrio, 'lat' => $lat, 'lng' => $lng]);
    $russafa = ['operacion' => 'venta', 'ambito' => 'barrio', 'municipio_ine' => '46250', 'barrio' => 'Ruzafa'];

    expect(MarketArea::contains($russafa, $row('46250', 'Gran Via', 39.4630, -0.3740)))->toBeTrue()      // inside, though the ad names another barrio
        ->and(MarketArea::contains($russafa, $row('46250', 'Russafa', 39.4750, -0.3754)))->toBeFalse()    // named Russafa, but its point is outside
        ->and(MarketArea::contains($russafa, $row('46250', 'Russafa', null, null)))->toBeTrue()   // no point: the name
        ->and(MarketArea::contains(['ambito' => 'barrio', 'municipio_ine' => '46220', 'barrio' => 'Centre'], $row('46220', 'Centre', 39.68, -0.27)))->toBeTrue();   // no polygons for Sagunt
});

it('brings the community IPV and the district IPVA into a barrio study of València', function () {
    $ine = Source::key('ine') ?? Source::query()->firstOrFail();
    foreach ([['ipv', 'ccaa', '10', '2026-Q3', 115.2], ['ipv', 'ccaa', '10', '2025-Q3', 108.0], ['ipva', 'distrito', '4625009', '2024', 131.0], ['ipva', 'distrito', '4625010', '2024', 99.0]] as [$name, $scope, $code, $period, $value]) {
        Indicator::query()->create(['source_id' => $ine->id, 'indicador' => $name, 'ambito' => $scope, 'ambito_codigo' => $code, 'periodo' => $period, 'valor' => $value,
            'procedencia' => 'oficial', 'obtenido_en' => now()]);
    }
    $team = Team::factory()->create(['user_id' => User::factory()->create()->id]);
    $definition = ['operacion' => 'venta', 'ambito' => 'barrio', 'municipio_ine' => '46250', 'barrio' => 'Russafa'];
    $study = Study::query()->create(['team_id' => $team->id, 'tipo' => 'mercado', 'definicion' => $definition]);

    $keys = collect(StudyCalculator::indicators($study, $definition, new Collection()))->pluck('clave');

    expect($keys->first(fn (string $k): bool => str_starts_with($k, 'evolucion_oficial:ipv:ccaa:10:')))->not->toBeNull()
        ->and($keys->first(fn (string $k): bool => str_starts_with($k, 'evolucion_oficial:ipva:distrito:4625009:')))->not->toBeNull()
        ->and($keys->first(fn (string $k): bool => str_contains($k, ':4625010:')))->toBeNull();   // another district does not
});
