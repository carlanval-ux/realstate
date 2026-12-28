<?php

declare(strict_types=1);

use App\Transfers\Fees\Calculator;
use App\Transfers\Fees\TariffRules;
use Illuminate\Support\Arr;
use Tests\Support\TransferTariff;

it('accepts a schedule that holds together', function () {
    expect(TariffRules::problems(TransferTariff::values()))->toBe([]);
});

it('says in words what is wrong, and nothing is calculated with it', function (string $path, mixed $value) {
    $values = TransferTariff::values();
    data_set($values, $path, $value);
    $problems = TariffRules::problems($values);

    expect($problems)->toHaveCount(1)
        ->and($problems[0])->not->toContain('traspasos_motivos')
        ->and(TransferTariff::refusal(fn () => Calculator::calculate($values, ['modalidad' => 'A', 'precio' => '1700'])))->toBe('tarifa_no_valida');
})->with([
    'unknown VAT' => ['iva', '20'],
    'no validity' => ['vigencia_dias', 0],
    'no brackets' => ['A.tramos', []],
    'last bracket closed' => ['A.tramos.4.hasta', '999999'],
    'open bracket in the middle' => ['B.tramos.1.hasta', null],
    'limit not above the previous one' => ['A.tramos.1.hasta', '1000'],
    'negative amount' => ['A.tramos.0.fijo', '-1'],
    'percentage over 100' => ['A.tramos.2.porcentaje', '101'],
    'percentage of nothing in particular' => ['A.tramos.2.sobre', null],
    'bracket without a price' => ['A.tramos.0.fijo', null],
    'no starting price' => ['B.tramos.0.desde', null],
    'a float' => ['B.tramos.0.desde', 120.5],
    'no levels' => ['C.niveles', []],
    'repeated level' => ['C.niveles.1.clave', 'focalizada'],
    'level with a wrong price' => ['C.niveles.0.desde', '1e3'],
    'repeated supplement' => ['suplementos.1.clave', 'urgencia'],
    'unknown kind of supplement' => ['suplementos.0.tipo', 'otro'],
    'supplement for an unknown service' => ['suplementos.0.modalidades', ['D']],
    'milestones under 100' => ['hitos.B.0.porcentaje', '44.99'],
    'no milestones' => ['hitos.A', []],
    'services that are not a list' => ['servicios.A.vendedor', 'texto'],
    'exclusions that are not texts' => ['exclusiones.C', [1]],
]);

it('takes any rubbish without breaking', function (array $values) {
    expect(TariffRules::problems($values))->not->toBe([]);
})->with([
    'nothing' => [[]],
    'texts' => [['iva' => [], 'vigencia_dias' => 'x', 'A' => 'x', 'B' => ['tramos' => 'x'], 'C' => ['niveles' => ['x']], 'suplementos' => 'x', 'hitos' => ['A' => ['x']], 'servicios' => 'x', 'exclusiones' => 'x']],
]);

it('gives every reason in the three languages', function () {
    $keys = fn (string $locale): array => array_keys(Arr::dot(require lang_path($locale.'/traspasos_motivos.php')));

    expect($keys('en'))->toBe($keys('es'))->and($keys('tr'))->toBe($keys('es'));
});
