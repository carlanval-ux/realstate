<?php

use App\Intelligence\Analytics\Finance\CashFlow\IrrStatus;
use App\Intelligence\Analytics\Finance\InvalidFinanceInput;
use App\Intelligence\Analytics\Finance\Money;
use App\Intelligence\Analytics\Finance\Rate;
use App\Intelligence\Analytics\Finance\Residential\ResidentialMethodology;
use App\Intelligence\Analytics\Finance\Residential\YearRow;
use App\Intelligence\Analytics\Finance\Tax\CustomTaxRates;
use App\Intelligence\Analytics\Finance\Traced;
use Tests\Unit\Intelligence\Finance\Support\FinanceFixtures;

it('handles 100 % vacancy: no rent comes in and the running costs are a loss', function () {
    $result = (new ResidentialMethodology())->analyze(FinanceFixtures::cashOneYear(['vacancyRate' => Rate::percent('100')]));
    $year = $result->years[0];

    expect($year->grossRent->toString())->toBe('8400.00')
        ->and($year->vacancyLoss->toString())->toBe('8400.00')
        ->and($year->effectiveRent->isZero())->toBeTrue()
        ->and($year->netOperatingIncome->toString())->toBe('-1000.00')
        ->and($result->netYield->toString())->toBe('-0.00906618')       // −1.000 / 110.300
        ->and($result->equityFlows[1]->toString())->toBe('105700.00')   // −1.000 + 106.700
        ->and($result->irr->rate()->toString())->toBe('-0.04170444')    // 105.700 / 110.300 − 1
        ->and($result->warnings)->toContain('Vacancia del 100 %: el inmueble no genera ingresos por alquiler.')
        ->and($result->warnings)->toContain('El primer año los gastos de explotación superan la renta cobrada.');
});

it('gives no IRR when the investment never returns anything', function () {
    $result = (new ResidentialMethodology())->analyze(FinanceFixtures::cashOneYear([
        'vacancyRate' => Rate::percent('100'),
        'resalePrice' => Money::zero(),
    ]));

    expect($result->irr->status)->toBe(IrrStatus::None)
        ->and($result->irr->rate())->toBeNull()
        ->and($result->paybackYearsWithSale)->toBeNull()
        ->and($result->warnings)->toContain('Con estos flujos no existe TIR.');
});

it('builds the debt service of a 0 % loan as plain capital repayments', function () {
    $result = (new ResidentialMethodology())->analyze(FinanceFixtures::cashOneYear([
        'holdingYears' => 3,
        'loanToValue' => Rate::percent('60'),
        'loanInterestRate' => Rate::zero(),
        'loanTermYears' => 10,
    ]));

    // Préstamo 60.000 € a 120 meses sin interés: 500 € al mes, 6.000 € al año.
    expect($result->loanAmount->toString())->toBe('60000.00')
        ->and($result->schedule->payment->toString())->toBe('500.00')
        ->and(array_map(fn (YearRow $row): string => $row->interest->toString(), $result->years))->toBe(['0.00', '0.00', '0.00'])
        ->and(array_map(fn (YearRow $row): string => $row->debtService->toString(), $result->years))->toBe(['6000.00', '6000.00', '6000.00'])
        ->and($result->years[2]->loanPayoff->toString())->toBe('42000.00')    // 60.000 − 36 · 500
        ->and($result->equity->toString())->toBe('50300.00')                  // 110.300 − 60.000
        ->and($result->cashOnCash->toString())->toBe('0.027833')              // (7.400 − 6.000) / 50.300 = 0,02783300…
        ->and($result->warnings)->toContain('El préstamo se cancela al vender, sin comisión por amortización anticipada.');
});

it('keeps paying nothing once the loan is repaid before the sale', function () {
    $result = (new ResidentialMethodology())->analyze(FinanceFixtures::cashOneYear([
        'holdingYears' => 3,
        'loanToValue' => Rate::percent('10'),
        'loanInterestRate' => Rate::percent('5'),
        'loanTermYears' => 1,
    ]));

    expect($result->years[1]->debtService->isZero())->toBeTrue()
        ->and($result->years[2]->loanPayoff->isZero())->toBeTrue()
        ->and($result->schedule->rows)->toHaveCount(12);
});

it('does not compute cash-on-cash when no own capital is put in', function () {
    $result = (new ResidentialMethodology())->analyze(FinanceFixtures::cashOneYear([
        'notaryFees' => Money::zero(),
        'registryFees' => Money::zero(),
        'gestoriaFees' => Money::zero(),
        'taxPolicy' => new CustomTaxRates([]),
        'loanToValue' => Rate::percent('100'),
        'loanInterestRate' => Rate::percent('3'),
        'loanTermYears' => 20,
    ]));

    expect($result->equity->isZero())->toBeTrue()
        ->and($result->cashOnCash)->toBeNull()
        ->and($result->warnings)->toContain('El capital aportado es cero o negativo: la rentabilidad sobre capital aportado no tiene sentido y no se calcula.');
});

it('rejects inputs that make no sense, with a message the team can read', function (array $overrides, string $message) {
    expect(fn () => FinanceFixtures::secondHand($overrides))->toThrow(InvalidFinanceInput::class, $message);
})->with([
    'precio cero' => [['purchasePrice' => Money::zero()], 'Precio de compra» debe ser mayor que cero'],
    'precio negativo' => [['purchasePrice' => Money::euros('-1')], 'Precio de compra'],
    'reforma negativa' => [['renovationCost' => Money::euros('-500')], 'Reforma» debe ser cero o positivo'],
    'vacancia del 120 %' => [['vacancyRate' => Rate::percent('120')], 'Vacancia'],
    'vacancia negativa' => [['vacancyRate' => Rate::percent('-1')], 'Vacancia'],
    'financiación del 110 %' => [['loanToValue' => Rate::percent('110')], 'Porcentaje financiado'],
    'interés del 60 %' => [['loanInterestRate' => Rate::percent('60')], 'Tipo de interés'],
    'plazo cero con préstamo' => [['loanTermYears' => 0], 'Plazo del préstamo'],
    'plazo de 41 años' => [['loanTermYears' => 41], 'Plazo del préstamo'],
    'cero años de tenencia' => [['holdingYears' => 0], 'Años hasta la venta'],
    'tenencia de 51 años' => [['holdingYears' => 51], 'Años hasta la venta'],
    'renta como porcentaje' => [['monthlyRent' => Rate::percent('5')], 'Renta mensual» debe ser un importe'],
    'vacancia como importe' => [['vacancyRate' => Money::euros('5')], 'Vacancia (parte del año sin cobrar)» debe ser un porcentaje'],
    'años como importe' => [['holdingYears' => Money::euros('5')], 'número entero de años'],
    'gastos de venta del 60 %' => [['saleCostsRate' => Rate::percent('60')], 'Gastos de venta'],
    'valor de referencia negativo' => [['referenceValue' => Money::euros('-1')], 'Valor de referencia'],
]);

it('refuses to copy an input with an unknown field', function () {
    expect(fn () => FinanceFixtures::secondHand()->with(['precio' => Traced::user(Money::euros('1'))]))
        ->toThrow(InvalidFinanceInput::class, 'Entrada desconocida: precio');
});
