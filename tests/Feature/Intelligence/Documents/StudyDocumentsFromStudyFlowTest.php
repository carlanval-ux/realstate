<?php

use App\Intelligence\Data\Contracts\Provenance;
use App\Intelligence\Data\Models\Indicator;
use App\Intelligence\Data\Models\Listing;
use App\Intelligence\Data\Models\Source;
use App\Intelligence\Documents\StudyPdf;
use App\Intelligence\Documents\StudyReport;
use App\Intelligence\IntelligenceAccess;
use App\Intelligence\Studies\StudyFlow;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Liberu\Foundation\Organizations\Models\Team;

require_once dirname(__DIR__).'/StudyHelpers.php';

/** Block 5 reads what block 4 stores: a study calculated by StudyCalculator and validated by StudyFlow (synthetic data). */
beforeEach(function () {
    $this->team = Team::factory()->create(['user_id' => User::factory()->create()->id]);
    $this->sales = b4Role(User::factory()->create(['current_team_id' => $this->team->id]), $this->team, 'staff');
    $this->analyst = b4Role(User::factory()->create(['current_team_id' => $this->team->id]), $this->team, IntelligenceAccess::ANALYST);
    (require database_path('migrations/2027_02_01_000002_add_clarto_intelligence_permissions.php'))->up();
    $region = DB::table('real_estate_regions')->insertGetId(['name' => 'Región sintética', 'slug' => 'region-sintetica-'.Str::random(6), 'created_at' => now(), 'updated_at' => now()]);
    $city = DB::table('real_estate_cities')->insertGetId(['region_id' => $region, 'name' => 'València', 'slug' => 'valencia-sintetica-'.Str::random(6), 'ine_code' => '46250', 'created_at' => now(), 'updated_at' => now()]);
    $this->property = b4Property($this->team, $this->sales, ['city_id' => $city]);
    $this->actingAs($this->sales);
    foreach ([b4Listing(), b4Listing(['lat' => 39.4620, 'lng' => -0.3735, 'precio' => 252000]), b4Listing(['lat' => 39.4633, 'lng' => -0.3750, 'precio' => 261000]),
        b4Listing(['lat' => 39.4624, 'lng' => -0.3744, 'precio' => 247000, 'superficie_construida' => 88]), b4Listing(['lat' => 39.4629, 'lng' => -0.3738, 'precio' => 258000, 'superficie_construida' => 94])] as $listing) {
        $listing->update(['direccion' => 'Calle Sintética '.$listing->id]);
    }
    foreach ([['2026-T1', 2350.0], ['2026-T2', 2385.0], ['2026-T3', 2410.0], ['2025-T3', 2272.0]] as [$period, $value]) {
        Indicator::query()->create(['source_id' => Source::key('mivau')->id, 'indicador' => 'valor_tasado', 'ambito' => 'municipio', 'ambito_codigo' => '46250',
            'periodo' => $period, 'valor' => $value, 'unidad' => '€/m²', 'muestra' => 612, 'procedencia' => Provenance::Oficial, 'obtenido_en' => now()]);
    }
});

it('documents a valuation as block 4 calculates and validates it, with the validated value as a number', function () {
    $study = StudyFlow::start('valoracion', $this->team->id, $this->sales, $this->property);
    StudyFlow::calculate($study, $this->sales);
    StudyFlow::validate($study->fresh(), $this->analyst);
    $study->refresh();
    $stored = $study->resultado;
    $valuation = $stored['valoracion']['resultado'];

    expect($study->estado)->toBe('validado')->and($stored['valor'])->toBe($valuation['valor_redondeado']);   // block 2 reads a number
    $report = StudyReport::from($study, 'informe_valoracion', 'es');
    expect($report->r['cifras'])->toMatchArray(['central' => $stored['valor'], 'min' => $valuation['intervalo']['inferior'], 'max' => $valuation['intervalo']['superior'], 'eur_m2' => $valuation['eur_m2']])
        ->and($report->r['cifras']['escenarios']['aspiracional'])->toBe($stored['valoracion']['escenarios']['salida_aspiracional']['precio'])
        ->and($report->r['inmueble'])->toMatchArray(['direccion' => 'Carrer de Sueca, 12', 'municipio' => 'València'])
        ->and($report->r['mercado']['evolucion']['serie'])->toHaveCount(4)
        ->and(count($report->included))->toBe(collect($stored['valoracion']['comparables'])->where('incluido', true)->count())
        ->and($study->fresh()->resultado)->toBe($stored);   // reading never writes back
    foreach (StudyReport::LOCALES as $locale) {
        foreach (['estudio_mercado', 'informe_valoracion', 'dosier_propietario'] as $document) {
            expect(StudyPdf::render(StudyReport::from($study, $document, $locale)))->toStartWith('%PDF-');
        }
    }
});

it('recomputes the indicators of a client document without the comparables a client may not see (Lystos)', function () {
    Listing::query()->orderBy('id')->first()->update(['atributos' => ['alta' => 'manual', 'fuente' => 'Lystos']]);
    $study = StudyFlow::start('mercado', $this->team->id, $this->sales, $this->property);
    StudyFlow::calculate($study, $this->sales);
    StudyFlow::validate($study->fresh(), $this->analyst);
    $offers = fn (StudyReport $r): mixed => collect($r->r['mercado']['indicadores'])->first(fn (array $i): bool => str_contains($i['nombre'], 'oferta activa'))['valor'] ?? null;
    $team = StudyReport::from($study->refresh(), 'estudio_mercado', 'es', StudyReport::TEAM);
    $client = StudyReport::from($study, 'estudio_mercado', 'es');

    expect($client->withheld)->toBe(1)->and($offers($team))->toBe(5)->and($offers($client))->toBe(4)
        ->and($client->r['mercado']['indicadores'])->not->toBe($team->r['mercado']['indicadores'])
        ->and($study->fresh()->resultado)->toBe($study->resultado);   // the stored result keeps every comparable
});

it('documents a market study as block 4 calculates and validates it', function () {
    $study = StudyFlow::start('mercado', $this->team->id, $this->sales, $this->property);
    StudyFlow::calculate($study, $this->sales);
    StudyFlow::validate($study->fresh(), $this->analyst);
    $report = StudyReport::from($study->refresh(), 'estudio_mercado', 'va');

    expect($study->estado)->toBe('validado')->and($report->r['confianza'])->toBeIn(['alta', 'media', 'baja'])
        ->and($report->r['mercado']['indicadores'][0]['unidad'])->toStartWith('€')
        ->and(StudyPdf::render($report))->toStartWith('%PDF-');
});
