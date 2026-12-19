<?php

use App\Intelligence\Analytics\Finance\CashFlow\Irr;
use App\Intelligence\Analytics\Finance\CashFlow\IrrStatus;
use App\Intelligence\Analytics\Finance\CashFlow\Npv;
use App\Intelligence\Analytics\Finance\CashFlow\Payback;
use App\Intelligence\Analytics\Finance\InvalidFinanceInput;
use App\Intelligence\Analytics\Finance\Money;
use App\Intelligence\Analytics\Finance\Rate;

function financeFlows(string ...$euros): array
{
    return array_map(fn (string $amount): Money => Money::euros($amount), $euros);
}

it('finds the IRR of simple, textbook cash flows', function (array $flows, string $expected) {
    $irr = Irr::of($flows);

    expect($irr->status)->toBe(IrrStatus::Unique)
        ->and($irr->rate()->toString())->toBe($expected)
        ->and($irr->signChanges)->toBe(1);
})->with([
    'un año al 10 %' => [financeFlows('-100', '110'), '0.1'],
    'bono al 10 %' => [financeFlows('-1000', '100', '100', '1100'), '0.1'],
    'pérdida total salvo 1 €' => [financeFlows('-100', '1'), '-0.99'],
    'multiplicar por diez en un año' => [financeFlows('-100', '1000'), '9'],
    'TIR del 0 %' => [financeFlows('-100', '50', '50'), '0'],
    'ceros intercalados' => [financeFlows('-100', '0', '0', '133.1'), '0.1'],
]);

it('reports every root when the flows change sign several times', function () {
    // −100 + 230/(1+r) − 132/(1+r)² = 0 → r = 10 % y r = 20 %.
    $irr = Irr::of(financeFlows('-100', '230', '-132'));

    expect($irr->status)->toBe(IrrStatus::Multiple)
        ->and($irr->rate())->toBeNull()
        ->and(array_map(fn (Rate $root): string => $root->toString(), $irr->roots))->toBe(['0.1', '0.2'])
        ->and($irr->signChanges)->toBe(2)
        ->and($irr->toArray()['estado_texto'])->toBe('Hay varias TIR: decide con el VAN');
});

it('says there is no IRR when no rate cancels the NPV', function (array $flows, int $signChanges) {
    $irr = Irr::of($flows);

    expect($irr->status)->toBe(IrrStatus::None)
        ->and($irr->rate())->toBeNull()
        ->and($irr->roots)->toBe([])
        ->and($irr->signChanges)->toBe($signChanges);
})->with([
    'todo positivo' => [financeFlows('100', '50'), 0],
    'todo negativo' => [financeFlows('-100', '-50'), 0],
    'todo cero' => [financeFlows('0', '0'), 0],
    // 100 − 300x + 250x² no tiene raíces reales (discriminante negativo), aunque cambia de signo dos veces.
    'dos cambios de signo sin raíz' => [financeFlows('100', '-300', '250'), 2],
]);

it('discounts cash flows into an NPV rounded once to the cent', function () {
    expect(Npv::of(Rate::percent('10'), financeFlows('-1000', '1100'))->toString())->toBe('0.00')
        ->and(Npv::of(Rate::percent('5'), financeFlows('-110300', '114100'))->toString())->toBe('-1633.33')
        ->and(Npv::of(Rate::zero(), financeFlows('-100', '30', '30'))->toString())->toBe('-40.00')
        ->and(Npv::of(Rate::percent('10'), financeFlows('-1000', '100', '100', '1100'))->toString())->toBe('0.00')
        ->and(fn () => Npv::of(Rate::percent('-100'), financeFlows('-1')))->toThrow(InvalidFinanceInput::class);
});

it('measures the payback period with linear interpolation inside the year', function () {
    expect(Payback::years(financeFlows('-1000', '400', '400', '400')))->toBe('2.50')
        ->and(Payback::years(financeFlows('-1000', '500', '500')))->toBe('2.00')
        ->and(Payback::years(financeFlows('-1000', '100', '100')))->toBeNull()
        ->and(Payback::years(financeFlows('0', '100')))->toBe('0.00')
        ->and(Payback::years(financeFlows('-110300', '114100')))->toBe('0.97');
});
