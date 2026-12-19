<?php

use App\Intelligence\Analytics\Finance\Money;
use App\Intelligence\Analytics\Finance\OutputMetric;
use App\Intelligence\Analytics\Finance\Provenance;
use App\Intelligence\Analytics\Finance\Rate;
use App\Intelligence\Analytics\Finance\Residential\MaxPriceStatus;
use App\Intelligence\Analytics\Finance\Residential\MaxPurchasePrice;
use App\Intelligence\Analytics\Finance\Residential\ResidentialInput;
use App\Intelligence\Analytics\Finance\Residential\ResidentialMethodology;
use App\Intelligence\Analytics\Finance\Traced;
use Tests\Unit\Intelligence\Finance\Support\FinanceFixtures;

function financeMetricAt(ResidentialInput $input, int $euros, OutputMetric $metric): Money|Rate|null
{
    $input = $input->with(['purchasePrice' => Traced::user(Money::euros($euros))]);

    return (new ResidentialMethodology())->analyze($input)->metric($metric);
}

it('finds the highest whole-euro price that still reaches the target IRR', function () {
    $input = FinanceFixtures::secondHand();
    $result = (new MaxPurchasePrice())->solve($input, OutputMetric::Irr, '0.06');
    $euros = intdiv($result->price->cents, 100);

    expect($result->status)->toBe(MaxPriceStatus::Found)
        ->and($result->price->cents % 100)->toBe(0)
        ->and(financeMetricAt($input, $euros, OutputMetric::Irr)->isLessThan('0.06'))->toBeFalse()
        ->and(financeMetricAt($input, $euros + 1, OutputMetric::Irr)->isLessThan('0.06'))->toBeTrue()
        ->and($result->evaluations)->toBeLessThan(80)
        ->and($result->warnings)->toBe([]);
});

it('matches the closed form for a gross-yield target', function () {
    // Rentabilidad bruta = 10.800 / precio ≥ 7,2 % ⇔ precio ≤ 150.000 €.
    $result = (new MaxPurchasePrice())->solve(FinanceFixtures::secondHand(), OutputMetric::GrossYield, '0.072');

    expect($result->price->toString())->toBe('150000.00')
        ->and($result->toArray())->toMatchArray(['estado' => 'encontrado', 'valor_alcanzado' => '0.072', 'objetivo' => '0.072']);
});

it('respects the ITP step from 9 % to 11 % above one million euros', function (string $monthlyRent, string $expected) {
    // Sin préstamo ni gastos fijos: rentabilidad neta = renta anual / (precio · (1 + ITP)) ≥ 5 %.
    // 54.000 €/año → precio · 1,09 ≤ 1.080.000 → 990.825 € (tramo del 9 %).
    // 60.000 €/año → con el 9 % saldría 1.100.917 € (> 1 M, no vale); con el 11 %: precio · 1,11 ≤ 1.200.000 → 1.081.081 €.
    $input = FinanceFixtures::cashOneYear([
        'notaryFees' => Money::zero(),
        'registryFees' => Money::zero(),
        'gestoriaFees' => Money::zero(),
        'ibi' => Money::zero(),
        'communityFees' => Money::zero(),
        'insurance' => Money::zero(),
        'monthlyRent' => Money::euros($monthlyRent),
    ]);

    expect((new MaxPurchasePrice())->solve($input, OutputMetric::NetYield, '0.05')->price->toString())->toBe($expected);
})->with([
    'tramo del 9 %' => ['4500', '990825.00'],
    'tramo del 11 %' => ['5000', '1081081.00'],
]);

it('reports when no price reaches the target', function () {
    $input = FinanceFixtures::cashOneYear(['monthlyRent' => Money::zero()]);
    $result = (new MaxPurchasePrice())->solve($input, OutputMetric::NetYield, '0.01');

    expect($result->status)->toBe(MaxPriceStatus::Unreachable)
        ->and($result->price)->toBeNull()
        ->and($result->warnings[0])->toContain('Ni con un precio de 1 €');
});

it('reports when the price does not limit the target', function () {
    // Sin préstamo, el cash flow del primer año no depende del precio.
    $result = (new MaxPurchasePrice())->solve(FinanceFixtures::cashOneYear(), OutputMetric::AnnualCashFlow, '1000');

    expect($result->status)->toBe(MaxPriceStatus::Unbounded)
        ->and($result->price)->toBeNull()
        ->and($result->toArray()['estado'])->toBe('sin_limite');
});

it('marks the maximum price as a system estimate', function () {
    $result = (new MaxPurchasePrice())->solve(FinanceFixtures::secondHand(), OutputMetric::NetYield, '0.04');

    expect($result->result->input->purchasePrice->provenance)->toBe(Provenance::SystemEstimate)
        ->and($result->result->input->purchasePrice->source)->toBe(MaxPurchasePrice::SOURCE)
        ->and($result->toArray()['procedencia'])->toBe('hipotesis_usuario');
});
