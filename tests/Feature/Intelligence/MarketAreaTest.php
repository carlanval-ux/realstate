<?php

use App\Intelligence\Data\Contracts\Provenance;
use App\Intelligence\Data\Models\Listing;
use App\Intelligence\Data\Models\Source;
use App\Intelligence\Data\Models\Transaction;
use App\Intelligence\Studies\MarketArea;

/** Block 4 (#191): which stored offers and closings belong to a study's market. Priority zones of the owner. */
function b4Row(array $attributes = []): Listing
{
    return new Listing(['operacion' => 'venta', 'tipologia' => 'piso', 'precio' => 200000, 'superficie_construida' => 90, ...$attributes]);
}

it('matches Russafa by its usual names and keeps other neighbourhoods out', function () {
    $market = ['operacion' => 'venta', 'tipologia' => 'piso', 'ambito' => 'barrio', 'municipio_ine' => '46250', 'barrio' => 'Ruzafa'];

    expect(MarketArea::contains($market, b4Row(['municipio_ine' => '46250', 'barrio' => 'Russafa'])))->toBeTrue()
        ->and(MarketArea::contains($market, b4Row(['municipio_ine' => '46250', 'barrio' => 'RUZAFA'])))->toBeTrue()
        ->and(MarketArea::contains($market, b4Row(['municipio_ine' => '46250', 'barrio' => 'El Pla del Remei'])))->toBeFalse()
        ->and(MarketArea::contains($market, b4Row(['municipio_ine' => '46220', 'barrio' => 'Russafa'])))->toBeFalse()
        ->and(MarketArea::contains($market, b4Row(['municipio_ine' => '46250', 'barrio' => 'Russafa', 'tipologia' => 'local'])))->toBeFalse()
        ->and(MarketArea::contains($market, b4Row(['municipio_ine' => '46250', 'barrio' => 'Russafa', 'operacion' => 'alquiler'])))->toBeFalse();
});

it('takes Puerto de Sagunto and Port de Sagunt as the same district of Sagunt', function () {
    $market = ['operacion' => 'venta', 'ambito' => 'distrito', 'municipio_ine' => '46220', 'distrito' => 'Puerto de Sagunto'];

    expect(MarketArea::contains($market, b4Row(['municipio_ine' => '46220', 'distrito' => 'Port de Sagunt'])))->toBeTrue()
        ->and(MarketArea::contains($market, b4Row(['municipio_ine' => '46220', 'distrito' => 'Sagunt'])))->toBeFalse();
});

it('finds Gandia flats by municipality and postcode, with the filters of the study', function () {
    $town = ['operacion' => 'venta', 'tipologia' => 'piso', 'ambito' => 'municipio', 'municipio_ine' => '46131',
        'filtros' => ['dormitorios_min' => 2, 'superficie_max' => 120, 'precio_max' => 250000, 'ascensor' => 'si']];
    $flat = ['municipio_ine' => '46131', 'codigo_postal' => '46730', 'dormitorios' => 3, 'ascensor' => true];

    expect(MarketArea::contains($town, b4Row($flat)))->toBeTrue()
        ->and(MarketArea::contains($town, b4Row([...$flat, 'dormitorios' => 1])))->toBeFalse()
        ->and(MarketArea::contains($town, b4Row([...$flat, 'superficie_construida' => 150])))->toBeFalse()
        ->and(MarketArea::contains($town, b4Row([...$flat, 'precio' => 300000])))->toBeFalse()
        ->and(MarketArea::contains($town, b4Row([...$flat, 'ascensor' => false])))->toBeFalse()
        // Unknown rooms or lift do not leave a comparable typed by hand out; a known mismatch does.
        ->and(MarketArea::contains($town, b4Row([...$flat, 'dormitorios' => null, 'ascensor' => null])))->toBeTrue()
        ->and(MarketArea::contains(['operacion' => 'venta', 'ambito' => 'codigo_postal', 'codigo_postal' => '46730'], b4Row($flat)))->toBeTrue()
        ->and(MarketArea::contains(['operacion' => 'venta', 'ambito' => 'codigo_postal', 'codigo_postal' => '46701'], b4Row($flat)))->toBeFalse();
});

it('draws a radius and a polygon, closings included', function () {
    $radius = ['operacion' => 'venta', 'ambito' => 'radio', 'zona' => ['lat' => 39.4627, 'lng' => -0.3741, 'radio_m' => 300]];
    $russafa = [[39.4655, -0.3790], [39.4655, -0.3700], [39.4580, -0.3700], [39.4580, -0.3790]];
    $polygon = ['operacion' => 'venta', 'ambito' => 'poligono', 'zona' => ['poligono' => $russafa]];
    $closing = new Transaction(['operacion' => 'venta', 'precio' => 210000, 'superficie_construida' => 85, 'lat' => 39.4600, 'lng' => -0.3750,
        'atributos' => ['dormitorios' => 3]]);

    expect(MarketArea::contains($radius, b4Row(['lat' => 39.4640, 'lng' => -0.3741])))->toBeTrue()      // ~145 m
        ->and(MarketArea::contains($radius, b4Row(['lat' => 39.4680, 'lng' => -0.3741])))->toBeFalse()   // ~590 m
        ->and(MarketArea::contains($radius, b4Row()))->toBeFalse()                                       // no coordinates
        ->and(MarketArea::contains($polygon, $closing))->toBeTrue()
        ->and(MarketArea::contains($polygon, b4Row(['lat' => 39.4700, 'lng' => -0.3750])))->toBeFalse()
        ->and(MarketArea::inPolygon(39.4600, -0.3750, $russafa))->toBeTrue()
        ->and(round(MarketArea::distance(39.4627, -0.3741, 39.4680, -0.3741)))->toBeGreaterThan(580.0)->toBeLessThan(600.0);
});

it('says what is missing before calculating', function () {
    expect(MarketArea::problem(['ambito' => 'municipio']))->toContain('municipio')
        ->and(MarketArea::problem(['ambito' => 'codigo_postal', 'codigo_postal' => '467']))->toContain('5 cifras')
        ->and(MarketArea::problem(['ambito' => 'radio', 'zona' => []]))->toContain('punto central')
        ->and(MarketArea::problem(['ambito' => 'poligono', 'zona' => ['poligono' => [[1, 1], [2, 2]]]]))->toContain('3 puntos')
        ->and(MarketArea::problem(['ambito' => 'barrio', 'municipio_ine' => '46250']))->toContain('barrio')
        ->and(MarketArea::problem(['ambito' => 'barrio', 'municipio_ine' => '46250', 'barrio' => 'Russafa']))->toBeNull()
        ->and(MarketArea::problem([]))->toContain('ámbito');
});

it('narrows the stored data in SQL by the bounding box of the radius', function () {
    $source = Source::key('clarto')->id;
    $make = fn (float $lat): Listing => Listing::query()->create(['source_id' => $source, 'procedencia' => Provenance::Observado, 'obtenido_en' => now(),
        'operacion' => 'venta', 'precio' => 200000, 'lat' => $lat, 'lng' => -0.3741]);
    $in = $make(39.4630);
    $make(39.5000);

    $ids = MarketArea::prefilter(Listing::query(), ['operacion' => 'venta', 'ambito' => 'radio', 'zona' => ['lat' => 39.4627, 'lng' => -0.3741, 'radio_m' => 500]])->pluck('id')->all();
    expect($ids)->toBe([$in->id]);
});
