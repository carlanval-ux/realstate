<?php

declare(strict_types=1);

use App\Transfers\Fees\Calculator;
use App\Transfers\TransferAccess;
use Tests\Support\TransferTariff;

/* Invented figures only (Tests\Support\TransferTariff): this repository is public. Results worked out by hand, in cents. */

function transferFees(array $entrada): array
{
    return Calculator::calculate(TransferTariff::values(), $entrada);
}

function transferRefusal(array $entrada): ?string
{
    return TransferTariff::refusal(fn () => transferFees($entrada));
}

it('charges A by its bracket, each upper limit within its own', function (string $price, int $bracket, int $fee) {
    $service = transferFees(['modalidad' => 'A', 'precio' => $price])['servicio'];

    expect([$service['tramo'], $service['bruto'], $service['base']])->toBe([$bracket, $fee, $fee]);
})->with([
    ['0.01', 1, 10000],
    ['999.99', 1, 10000], ['1000', 1, 10000], ['1000.01', 2, 10000], ['1000.05', 2, 10001],
    ['1700', 2, 17000],
    ['1999.99', 2, 20000], ['2000', 2, 20000], ['2000.01', 3, 25000],
    // The minimum, until 11 % is worth more.
    ['2272.72', 3, 25000], ['2272.78', 3, 25001], ['2300', 3, 25300],
    ['19999.99', 3, 220000], ['20000', 3, 220000], ['20000.01', 4, 220000], ['20000.08', 4, 220001],
    ['50000', 4, 430000],
    ['89999.99', 4, 710000], ['90000', 4, 710000], ['90000.01', 5, 710000],
    ['100000', 5, 740000],
]);

it('adds the fees before VAT to the price of the transfer to say what it is sold for, and never calculates on it', function () {
    // At the very top of its bracket: what it is sold for is over the limit, and the bracket is still that of the transfer.
    $result = transferFees(['modalidad' => 'A', 'precio' => '90000', 'revision' => ['nivel' => 'focalizada', 'contrata' => 'comprador']]);
    expect($result['servicio']['tramo'])->toBe(4)->and($result['servicio']['base'])->toBe(710000)->and(Calculator::salePrice($result))->toBe(9710000);

    expect(Calculator::salePrice(transferFees(['modalidad' => 'A', 'precio' => '1000.05'])))->toBe(110006)
        // What does not count for the fees is still part of the price.
        ->and(Calculator::salePrice(transferFees(['modalidad' => 'A', 'precio' => '51000', 'exclusiones' => [['concepto' => 'fianza', 'importe' => '1000']]])))->toBe(5530000)
        ->and(Calculator::salePrice(transferFees(['modalidad' => 'B', 'precio' => '50000'])))->toBeNull()
        ->and(Calculator::salePrice(transferFees(['modalidad' => null, 'revision' => ['nivel' => 'focalizada', 'contrata' => 'comprador']])))->toBeNull();
});

it('says the part of the fees that does not depend on the price', function (array $entrada, ?int $fixed) {
    expect(Calculator::fixedPart(transferFees(['modalidad' => 'A', ...$entrada])))->toBe($fixed);
})->with([
    'fixed alone' => [['precio' => '800'], 10000],
    'fixed and the excess' => [['precio' => '50000'], 220000],
    'a percentage with its minimum' => [['precio' => '3000'], 25000],
    'the last bracket' => [['precio' => '100000', 'origen_precio' => 'definitivo'], 710000],
    'with a supplement' => [['precio' => '50000', 'suplementos' => ['urgencia']], 220000],
    'with a discount' => [['precio' => '50000', 'ajustes' => [['sobre' => 'servicio', 'signo' => 'descuento', 'tipo' => 'porcentaje', 'valor' => '10', 'concepto' => 'Motivo inventado']]], 220000],
    'with a price set by hand' => [['precio' => '50000', 'ajustes' => [['sobre' => 'servicio', 'signo' => 'suma', 'tipo' => 'importe', 'valor' => '500', 'concepto' => 'Motivo inventado']]], 220000],
    // 4,300 less 2,500: what is agreed is under the 2,200 of the bracket.
    'agreed for less than the fixed part' => [['precio' => '50000', 'ajustes' => [['sobre' => 'servicio', 'signo' => 'descuento', 'tipo' => 'importe', 'valor' => '2500', 'concepto' => 'Motivo inventado']]], 180000],
    'B, which has no formula' => [['modalidad' => 'B', 'precio' => '50000'], null],
    'the review alone' => [['modalidad' => null, 'revision' => ['nivel' => 'focalizada', 'contrata' => 'comprador']], null],
]);

it('says no fixed part when the bracket has neither one nor a minimum', function () {
    $values = TransferTariff::values();
    $values['A']['tramos'][2]['minimo'] = null;
    expect(Calculator::fixedPart(Calculator::calculate($values, ['modalidad' => 'A', 'precio' => '3000'])))->toBeNull();
});

it('knows whose price it is, the one of the client unless it is said, and nothing else', function () {
    expect(Calculator::clean([])['origen_precio'])->toBe('inicial')->and(Calculator::clean(['origen_precio' => 'definitivo'])['origen_precio'])->toBe('definitivo')
        ->and(transferRefusal(['modalidad' => 'A', 'precio' => '1000', 'origen_precio' => 'otro']))->toBe('origen_no_valido');
});

it('starts B from the price of its bracket', function (string $price, int $bracket, int $fee) {
    $service = transferFees(['modalidad' => 'B', 'precio' => $price])['servicio'];

    expect([$service['tramo'], $service['base'], $service['formula']])->toBe([$bracket, $fee, null]);
})->with([
    ['999.99', 1, 12000], ['1000', 1, 12000], ['1000.01', 2, 31001],
    ['19999.99', 2, 31001], ['20000', 2, 31001], ['20000.01', 3, 77777],
]);

it('gives the formula of the bracket that applies and of no other', function (string $price, array $formula) {
    expect(transferFees(['modalidad' => 'A', 'precio' => $price])['servicio']['formula'])->toBe($formula);
})->with([
    'fixed' => ['1000', ['fijo' => 10000, 'porcentaje' => null, 'sobre' => null, 'limite' => 0, 'minimo' => null]],
    'over the total' => ['2300', ['fijo' => null, 'porcentaje' => '11', 'sobre' => 'total', 'limite' => 0, 'minimo' => 25000]],
    'over the excess' => ['50000', ['fijo' => 220000, 'porcentaje' => '7', 'sobre' => 'exceso', 'limite' => 2000000, 'minimo' => null]],
]);

it('calculates on the price without the excluded items', function () {
    $entry = fn (string $stock): array => ['modalidad' => 'A', 'precio' => '25000', 'exclusiones' => [['concepto' => 'fianza', 'importe' => '3000'], ['concepto' => 'existencias', 'importe' => $stock]]];
    $result = transferFees($entry('2000'));

    expect([$result['precio'], $result['excluido'], $result['base_calculo'], $result['servicio']['tramo'], $result['base']])->toBe([2500000, 500000, 2000000, 3, 220000])
        ->and(transferRefusal($entry('22000')))->toBe('exclusiones_superan')
        ->and(transferRefusal($entry('22000.01')))->toBe('exclusiones_superan');
});

it('adds supplements over the price of the schedule and adjusts what they come to', function (string $vat, int $tax, int $total) {
    // 1,100.00 + 33.33 + 7.5 % (82.50) = 1,215.83; − 10 % (121.58) + 50.00 = 1,144.25
    $result = transferFees([
        'modalidad' => 'A', 'precio' => '10000', 'iva' => $vat, 'suplementos' => ['urgencia', 'idioma'],
        'ajustes' => [
            ['sobre' => 'servicio', 'signo' => 'descuento', 'tipo' => 'porcentaje', 'valor' => '10', 'concepto' => 'Cliente inventado'],
            ['sobre' => 'servicio', 'signo' => 'suma', 'tipo' => 'importe', 'valor' => '50', 'concepto' => 'Trabajo inventado'],
        ],
    ]);

    expect($result['servicio']['suplementos'])->toBe([['clave' => 'urgencia', 'nombre' => 'Urgencia', 'importe' => 3333], ['clave' => 'idioma', 'nombre' => 'Otro idioma', 'importe' => 8250]])
        ->and($result['servicio']['ajustes'])->toBe([['concepto' => 'Cliente inventado', 'importe' => -12158], ['concepto' => 'Trabajo inventado', 'importe' => 5000]])
        ->and([$result['base'], $result['iva_porcentaje'], $result['iva'], $result['total']])->toBe([114425, $vat, $tax, 114425 + $tax])
        ->and($result['total'])->toBe($total)
        ->and($result['permisos'])->toBe([TransferAccess::DISCOUNT, TransferAccess::ADJUST]);
})->with([['0', 0, 114425], ['10', 11443, 125868], ['21', 24029, 138454]]);

it('never goes below zero', function () {
    $discount = fn (string $type, string $value): array => ['modalidad' => 'A', 'precio' => '1000', 'ajustes' => [['sobre' => 'servicio', 'signo' => 'descuento', 'tipo' => $type, 'valor' => $value, 'concepto' => 'x']]];
    $free = transferFees($discount('porcentaje', '100'));

    expect([$free['base'], $free['iva'], $free['total'], $free['pagadores'][0]['total']])->toBe([0, 0, 0, 0])
        ->and(transferFees($discount('importe', '100'))['total'])->toBe(0)
        ->and(transferRefusal($discount('importe', '100.01')))->toBe('descuento_excesivo');
});

it('prices the review by its level, and by hand only the one without a price', function () {
    $review = fn (array $data): array => ['revision' => ['contrata' => 'comprador', ...$data]];
    $set = transferFees($review(['nivel' => 'focalizada', 'precio' => '1']));
    $custom = transferFees($review(['nivel' => 'especializada', 'precio' => '4321.09']));

    expect($set['revision']['base'])->toBe(111100)->and($set['permisos'])->toBe([])
        ->and($custom['revision']['base'])->toBe(432109)->and($custom['permisos'])->toBe([TransferAccess::ADJUST])
        ->and(transferFees($review(['nivel' => 'multidisciplinar', 'suplementos' => ['urgencia']]))['revision']['base'])->toBe(225555)
        ->and(transferFees([...$review(['nivel' => 'focalizada']), 'ajustes' => [['sobre' => 'revision', 'signo' => 'descuento', 'tipo' => 'porcentaje', 'valor' => '10', 'concepto' => 'x']]])['revision']['base'])->toBe(99990)
        ->and(transferRefusal($review(['nivel' => 'especializada'])))->toBe('falta_precio_revision')
        ->and(transferRefusal($review(['nivel' => 'inventada'])))->toBe('nivel_no_valido');
});

it('takes the VAT, milestones, services and validity from the schedule', function () {
    $values = TransferTariff::values();
    $both = transferFees(['modalidad' => 'B', 'precio' => '1700', 'revision' => ['nivel' => 'focalizada', 'contrata' => 'comprador']]);
    $service = transferFees(['modalidad' => 'A', 'precio' => '1700']);

    expect($both['iva_porcentaje'])->toBe('21')->and($both['vigencia_dias'])->toBe(30)
        ->and($both['hitos'])->toBe(['servicio' => $values['hitos']['B'], 'revision' => $values['hitos']['C']])
        ->and($both['servicios'])->toBe([...$values['servicios']['B'], 'revision' => $values['servicios']['C']])
        ->and($both['exclusiones'])->toBe(['servicio' => $values['exclusiones']['B'], 'revision' => $values['exclusiones']['C']])
        ->and($service['revision'])->toBeNull()->and($service['hitos']['revision'])->toBe([])->and($service['servicios']['revision'])->toBe([]);
});

it('never lets complexity change the price', function () {
    $entry = ['modalidad' => 'A', 'precio' => '10000'];

    expect(Calculator::FACTORS)->toHaveCount(16)
        ->and(transferFees([...$entry, 'complejidad' => ['factores' => Calculator::FACTORS, 'notas' => 'Mucho trabajo']]))->toBe(transferFees($entry));
});

it('refuses an amount that is not one', function (mixed $amount, string $reason) {
    expect(transferRefusal(['modalidad' => 'A', 'precio' => $amount]))->toBe($reason)
        ->and(transferRefusal(['modalidad' => 'A', 'precio' => '90000', 'exclusiones' => [['concepto' => 'otro', 'importe' => $amount]]]))->toBe($reason)
        ->and(transferRefusal(['modalidad' => 'A', 'precio' => '90000', 'ajustes' => [['sobre' => 'servicio', 'signo' => 'suma', 'tipo' => 'importe', 'valor' => $amount, 'concepto' => 'x']]]))->toBe($reason);
})->with([
    'negative' => ['-1', 'importe_no_valido'],
    'negative number' => [-1, 'importe_no_valido'],
    'signed' => ['+5', 'importe_no_valido'],
    'text' => ['mil', 'importe_no_valido'],
    'exponent' => ['1e3', 'importe_no_valido'],
    'hexadecimal' => ['0x10', 'importe_no_valido'],
    'decimal comma' => ['1,5', 'importe_no_valido'],
    'line break' => ["5\n", 'importe_no_valido'],
    'huge' => ['1000000000', 'importe_no_valido'],
    'absurd' => [str_repeat('9', 400), 'importe_no_valido'],
    'float' => [12.5, 'importe_no_valido'],
    'boolean' => [true, 'importe_no_valido'],
    'list' => [['1'], 'importe_no_valido'],
    'three decimals' => ['10.001', 'importe_decimales'],
    'thousands separator' => ['80.000', 'importe_decimales'],
]);

it('refuses a percentage that is not one', function (mixed $percent) {
    expect(transferRefusal(['modalidad' => 'A', 'precio' => '1700', 'ajustes' => [['sobre' => 'servicio', 'signo' => 'descuento', 'tipo' => 'porcentaje', 'valor' => $percent, 'concepto' => 'x']]]))->toBe('porcentaje_no_valido');
})->with(['-5', '100.0001', '101', '1e1', '33.33333', 'diez', 5.5]);

it('refuses what it does not know', function (array $entry, string $reason) {
    expect(transferRefusal(['modalidad' => 'A', 'precio' => '1700', ...$entry]))->toBe($reason);
})->with([
    'no service' => [['modalidad' => null], 'sin_servicio'],
    'service C as the main one' => [['modalidad' => 'C'], 'modalidad_no_valida'],
    'no price' => [['precio' => ''], 'falta_precio'],
    'price zero' => [['precio' => '0.00'], 'falta_precio'],
    'unknown supplement' => [['suplementos' => ['gratis']], 'suplemento_no_valido'],
    'supplement of another service' => [['revision' => ['nivel' => 'focalizada', 'contrata' => 'comprador', 'suplementos' => ['idioma']]], 'suplemento_no_valido'],
    'supplement that is not a key' => [['suplementos' => [['urgencia']]], 'datos_no_validos'],
    'unknown exclusion' => [['exclusiones' => [['concepto' => 'todo', 'importe' => '1']]], 'exclusion_no_valida'],
    'adjustment of a service that is not there' => [['ajustes' => [['sobre' => 'revision', 'signo' => 'suma', 'tipo' => 'importe', 'valor' => '1', 'concepto' => 'x']]], 'ajuste_sin_destino'],
    'adjustment without a reason' => [['ajustes' => [['sobre' => 'servicio', 'signo' => 'suma', 'tipo' => 'importe', 'valor' => '1', 'concepto' => ' ']]], 'ajuste_sin_concepto'],
    'adjustment without an amount' => [['ajustes' => [['sobre' => 'servicio', 'signo' => 'suma', 'tipo' => 'importe', 'valor' => null, 'concepto' => 'x']]], 'ajuste_no_valido'],
    'adjustment without a sign' => [['ajustes' => [['sobre' => 'servicio', 'signo' => '-', 'tipo' => 'importe', 'valor' => '1', 'concepto' => 'x']]], 'ajuste_no_valido'],
    'unknown VAT' => [['iva' => '20'], 'iva_no_valido'],
    'too many rows' => [['exclusiones' => array_fill(0, 31, ['concepto' => 'otro', 'importe' => '1'])], 'datos_no_validos'],
    'rows that are not rows' => [['ajustes' => ['x']], 'datos_no_validos'],
    'text without end' => [['complejidad' => ['notas' => str_repeat('a', 2001)]], 'texto_largo'],
]);

it('keeps what it knows, drops the rest and cleans the same thing twice alike', function () {
    $clean = Calculator::clean([
        'modalidad' => 'A', 'precio' => '1700', 'total' => 1, 'base' => 1, 'iva' => 21, 'exclusiones' => ['uuid' => ['concepto' => 'fianza', 'importe' => '', 'extra' => 1]],
        'suplementos' => ['urgencia', 'urgencia'], 'complejidad' => ['factores' => ['urgencia', 'inventado']],
        'revision' => ['nivel' => 'focalizada', 'contrata' => 'comprador', 'areas' => ['fiscal', 'juridica', 'otra'], 'ejercicios' => 3, 'base' => 1],
        'reparto' => ['tipo' => 'mitades', 'pagadores' => [['clave' => 'p1', 'rol' => 'vendedor', 'valor' => '100']]],
    ]);

    expect(array_keys($clean))->toBe(['modalidad', 'precio', 'origen_precio', 'exclusiones', 'suplementos', 'ajustes', 'revision', 'iva', 'complejidad', 'reparto'])
        ->and($clean['iva'])->toBe('21')
        ->and($clean['exclusiones'])->toBe([['concepto' => 'fianza', 'importe' => '0']])
        ->and($clean['suplementos'])->toBe(['urgencia'])
        ->and($clean['complejidad'])->toBe(['factores' => ['urgencia'], 'notas' => null])
        ->and($clean['revision'])->not->toHaveKey('base')
        ->and($clean['revision']['areas'])->toBe(['juridica', 'fiscal'])->and($clean['revision']['ejercicios'])->toBe('3')
        ->and($clean['reparto'])->toBe(['tipo' => 'mitades', 'pagadores' => []])
        ->and(Calculator::clean($clean))->toBe($clean);
});
