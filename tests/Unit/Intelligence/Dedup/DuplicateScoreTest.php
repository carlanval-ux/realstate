<?php

declare(strict_types=1);

use App\Intelligence\Data\Dedup\Address;
use App\Intelligence\Data\Dedup\DuplicateScore;
use App\Intelligence\Data\Dedup\Record;

/* Casos SINTÉTICOS de prueba (#205): ninguna dirección ni referencia es real. */

function dd_record(string $key, array $data = []): Record
{
    return new Record(...['key' => $key, 'tipo' => str_starts_with($key, 'transaction') ? Record::CLOSING : Record::OFFER, 'precio' => 200000.0,
        'superficie' => 90.0, 'fecha' => new DateTimeImmutable('2026-10-01'), 'municipioIne' => '46250', 'via' => 'prueba', ...$data]);
}

const DD_RC = '9999901YJ2799N0001ZZ';

it('normaliza la dirección: tipo de vía, partículas, acentos y lo que va tras el número', function (string $typed, array $expected): void {
    expect(Address::normalize($typed))->toBe($expected);
})->with([
    'abreviada' => ['C/ de Sueca, 12, 3ª', ['calle' => 'sueca', 'numero' => '12']],
    'valenciano en mayúsculas' => ['CARRER SUECA 12', ['calle' => 'sueca', 'numero' => '12']],
    'de Google' => ['Carrer de Sueca, 12, 46006 València', ['calle' => 'sueca', 'numero' => '12']],
    'avenida con acentos' => ['Avda. del Puerto, nº 7', ['calle' => 'puerto', 'numero' => '7']],
    'número con ceros' => ['Plaza Mayor 007', ['calle' => 'mayor', 'numero' => '7']],
    'sin número' => ['Partida Sintética', ['calle' => 'sintetica', 'numero' => null]],
    'vacía' => ['', ['calle' => null, 'numero' => null]],
]);

it('une automáticamente con la misma referencia catastral y la superficie que cuadra', function (): void {
    $s = DuplicateScore::score(dd_record('listing:1', ['referenciaCatastral' => DD_RC]), dd_record('listing:2', ['referenciaCatastral' => DD_RC, 'superficie' => 91.0]));

    expect($s['distinto'])->toBeNull()->and($s['puntuacion'])->toBeGreaterThanOrEqual(DuplicateScore::JOIN)
        ->and(array_column($s['criterios'], 'puntos', 'criterio'))->toMatchArray(['referencia_catastral' => 60, 'superficie' => 20, 'precio' => 10]);
});

it('une con la misma dirección y planta: 25 + 10 + 15 (a menos de 30 m) + 20 (superficie) + 5 (precio de cierre coherente) = 75', function (): void {
    $where = ['calle' => 'sueca', 'numero' => '12', 'planta' => 3, 'lat' => 39.46270, 'lng' => -0.37410];
    $s = DuplicateScore::score(dd_record('listing:1', $where), dd_record('transaction:9', [...$where, 'lng' => -0.37412, 'precio' => 210000.0]));

    expect($s['puntuacion'])->toBe(75)->and($s['distinto'])->toBeNull();
});

it('sin referencia catastral ni planta, la misma dirección, la cercanía y las cifras iguales solo sugieren (tope 69)', function (): void {
    $near = ['calle' => 'sueca', 'numero' => '12', 'lat' => 39.46270, 'lng' => -0.37410, 'dormitorios' => 3];
    $s = DuplicateScore::score(dd_record('listing:1', $near), dd_record('listing:2', [...$near, 'lat' => 39.46271]));

    expect($s['puntuacion'])->toBe(DuplicateScore::JOIN - 1)->and($s['puntuacion'])->toBeGreaterThanOrEqual(DuplicateScore::SUGGEST)
        ->and(array_column($s['criterios'], 'criterio'))->toContain('identificacion');
});

it('una contradicción los hace distintos, diga lo que diga el resto', function (array $a, array $b, string $why): void {
    $s = DuplicateScore::score(dd_record($a[0], $a[1]), dd_record($b[0], $b[1]));

    expect($s['puntuacion'])->toBe(0)->and($s['distinto'])->toContain($why);
})->with([
    'referencias distintas' => [['listing:1', ['referenciaCatastral' => DD_RC]], ['listing:2', ['referenciaCatastral' => '9999901YJ2799N0002ZZ']], 'referencias catastrales'],
    'otra planta' => [['listing:1', ['planta' => 2]], ['listing:2', ['planta' => 3]], 'plantas distintas'],
    'otro municipio' => [['listing:1', []], ['listing:2', ['municipioIne' => '46220']], 'municipios'],
    'venta y alquiler' => [['listing:1', []], ['listing:2', ['operacion' => 'alquiler']], 'alquiler'],
    'superficie muy distinta' => [['listing:1', []], ['listing:2', ['superficie' => 130.0]], '25 %'],
    'dos ventas del mismo piso' => [['transaction:1', ['referenciaCatastral' => DD_RC]], ['transaction:2', ['referenciaCatastral' => DD_RC, 'fecha' => new DateTimeImmutable('2025-01-10')]], 'dos ventas'],
    'cierre anterior al anuncio' => [['listing:1', ['referenciaCatastral' => DD_RC, 'fecha' => new DateTimeImmutable('2026-10-01')]],
        ['transaction:2', ['referenciaCatastral' => DD_RC, 'fecha' => new DateTimeImmutable('2026-05-01')]], 'anterior al anuncio'],
]);

it('un anuncio y el cierre de su venta: mismo inmueble, con el descuento en el detalle', function (): void {
    $s = DuplicateScore::score(dd_record('listing:1', ['referenciaCatastral' => DD_RC, 'fecha' => new DateTimeImmutable('2026-03-01')]),
        dd_record('transaction:4', ['referenciaCatastral' => DD_RC, 'precio' => 188000.0]));

    expect($s['puntuacion'])->toBeGreaterThanOrEqual(DuplicateScore::JOIN)
        ->and(DuplicateScore::explain($s['criterios']))->toContain('misma referencia catastral del inmueble (+60)')->toContain('−6,0 %');
});

it('cercanía y cifras sin dirección: 15 + 20 + 10 + 5 + 5 = 55, posible duplicado', function (): void {
    $near = ['lat' => 39.46270, 'lng' => -0.37410, 'dormitorios' => 3];

    expect(DuplicateScore::score(dd_record('listing:1', $near), dd_record('listing:2', [...$near, 'lat' => 39.46271]))['puntuacion'])->toBe(55);
});

it('es simétrica y reproducible', function (): void {
    $a = dd_record('listing:1', ['calle' => 'sueca', 'numero' => '12', 'planta' => 1, 'dormitorios' => 3]);
    $b = dd_record('transaction:3', ['calle' => 'sueca', 'numero' => '12', 'planta' => 1, 'dormitorios' => 3, 'precio' => 190000.0]);

    expect(DuplicateScore::score($a, $b))->toBe(DuplicateScore::score($b, $a))->toBe(DuplicateScore::score($a, $b));
});
