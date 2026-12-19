<?php

use App\Intelligence\Analytics\Finance\InvalidFinanceInput;
use App\Intelligence\Analytics\Finance\Money;
use App\Intelligence\Analytics\Finance\OutputMetric;
use App\Intelligence\Analytics\Finance\Provenance;
use App\Intelligence\Analytics\Finance\Rate;
use App\Intelligence\Analytics\Finance\Residential\ResidentialMethodology;
use App\Intelligence\Analytics\Finance\Residential\Scenario;
use App\Intelligence\Analytics\Finance\Residential\ScenarioAnalysis;
use App\Intelligence\Analytics\Finance\Residential\ScenarioSet;
use App\Intelligence\Analytics\Finance\Residential\Sensitivity;
use App\Intelligence\Analytics\Finance\Residential\Variable;
use Tests\Unit\Intelligence\Finance\Support\FinanceFixtures;

it('orders the three scenarios: pessimistic below base below optimistic', function () {
    $input = FinanceFixtures::secondHand();
    $analysis = ScenarioAnalysis::run($input);
    $irr = fn (Scenario $scenario): Rate => $analysis->for($scenario)->irr->rate();
    $npv = fn (Scenario $scenario): Money => $analysis->for($scenario)->npv;

    expect($irr(Scenario::Pessimistic)->isLessThan($irr(Scenario::Base)))->toBeTrue()
        ->and($irr(Scenario::Base)->isLessThan($irr(Scenario::Optimistic)))->toBeTrue()
        ->and($npv(Scenario::Base)->isGreaterThan($npv(Scenario::Pessimistic)))->toBeTrue()
        ->and($npv(Scenario::Optimistic)->isGreaterThan($npv(Scenario::Base)))->toBeTrue()
        // El base es la entrada tal cual.
        ->and($analysis->for(Scenario::Base)->toArray())->toBe((new ResidentialMethodology())->analyze($input)->toArray());
});

it('applies the standard scenario moves to each input', function () {
    $analysis = ScenarioAnalysis::run(FinanceFixtures::secondHand());
    $pessimistic = $analysis->for(Scenario::Pessimistic)->input;
    $optimistic = $analysis->for(Scenario::Optimistic)->input;

    expect($pessimistic->monthlyRent->value->toString())->toBe('810.00')         // 900 − 10 %
        ->and($pessimistic->vacancyRate->value->toString())->toBe('0.1')          // 5 % + 5 puntos
        ->and($pessimistic->renovationCost->value->toString())->toBe('12000.00')  // 10.000 + 20 %
        ->and($pessimistic->resalePrice->value->toString())->toBe('162000.00')    // 180.000 − 10 %
        ->and($pessimistic->loanInterestRate->value->toString())->toBe('0.04')    // 3 % + 1 punto
        ->and($optimistic->monthlyRent->value->toString())->toBe('945.00')
        ->and($optimistic->vacancyRate->value->toString())->toBe('0.03')
        ->and($optimistic->loanInterestRate->value->toString())->toBe('0.025')
        ->and($analysis->toArray()['variaciones']['procedencia'])->toBe('estimacion_sistema');
});

it('never pushes vacancy or interest below zero', function () {
    $input = FinanceFixtures::cashOneYear(['vacancyRate' => Rate::percent('1')]);
    $set = new ScenarioSet([], [Variable::VacancyRate->value => '-0.05', Variable::InterestRate->value => '-0.02'], Provenance::UserAssumption, 'Escenario del comercial');
    $optimistic = $set->apply($input, Scenario::Optimistic);

    expect($optimistic->vacancyRate->value->isZero())->toBeTrue()
        ->and($optimistic->loanInterestRate->value->isZero())->toBeTrue()
        ->and($optimistic->vacancyRate->provenance)->toBe(Provenance::UserAssumption)
        ->and(fn () => new ScenarioSet(['renta' => '0.1'], [], Provenance::UserAssumption, 'x'))->toThrow(InvalidFinanceInput::class);
});

it('builds a one-variable table whose zero row is the base case', function () {
    $input = FinanceFixtures::secondHand();
    $table = (new Sensitivity())->oneWay($input, Variable::MonthlyRent, ['-0.2', '-0.1', '0', '0.1', '0.2'], [OutputMetric::Irr, OutputMetric::NetYield, OutputMetric::MonthlyCashFlow]);
    $base = (new ResidentialMethodology())->analyze($input);
    $irrs = array_map(fn (array $row): string => $row['valores']['tir'], $table['filas']);

    expect($table['filas'])->toHaveCount(5)
        ->and($table['filas'][2]['valores'])->toBe([
            'tir' => $base->irr->rate()->toString(),
            'rentabilidad_neta' => $base->netYield->toString(),
            'cash_flow_mensual' => $base->monthlyCashFlow->toString(),
        ])
        ->and($table['relativa'])->toBeTrue()
        ->and($table['variable_texto'])->toBe('Renta mensual');

    $sorted = $irrs;
    usort($sorted, fn (string $a, string $b): int => Rate::fraction($a)->isLessThan($b) ? -1 : 1);
    expect($irrs)->toBe($sorted);     // más renta, más TIR
});

it('moves rates in points in the one-variable table', function () {
    $table = (new Sensitivity())->oneWay(FinanceFixtures::secondHand(), Variable::InterestRate, ['-0.01', '0', '0.01'], [OutputMetric::AnnualCashFlow]);
    $flows = array_map(fn (array $row): Money => Money::euros($row['valores']['cash_flow_anual']), $table['filas']);

    expect($table['relativa'])->toBeFalse()
        ->and($flows[0]->isGreaterThan($flows[1]))->toBeTrue()
        ->and($flows[1]->isGreaterThan($flows[2]))->toBeTrue();
});

it('builds a two-variable table whose centre is the base case', function () {
    $input = FinanceFixtures::secondHand();
    $table = (new Sensitivity())->twoWay($input, Variable::PurchasePrice, ['-0.1', '0', '0.1'], Variable::ResalePrice, ['-0.1', '0', '0.1'], OutputMetric::Npv);
    $base = (new ResidentialMethodology())->analyze($input);

    expect($table['valores'])->toHaveCount(3)
        ->and($table['valores'][1][1])->toBe($base->npv->toString())
        // Comprar más barato y vender más caro es lo mejor de la tabla.
        ->and(Money::euros($table['valores'][0][2])->isGreaterThan(Money::euros($table['valores'][2][0])))->toBeTrue();
});

it('rejects malformed sensitivity requests', function () {
    $sensitivity = new Sensitivity();
    $input = FinanceFixtures::secondHand();

    expect(fn () => $sensitivity->twoWay($input, Variable::MonthlyRent, ['0'], Variable::MonthlyRent, ['0'], OutputMetric::Irr))->toThrow(InvalidFinanceInput::class, 'dos variables distintas')
        ->and(fn () => $sensitivity->oneWay($input, Variable::MonthlyRent, [], [OutputMetric::Irr]))->toThrow(InvalidFinanceInput::class)
        ->and(fn () => $sensitivity->oneWay($input, Variable::MonthlyRent, array_fill(0, 22, '0'), [OutputMetric::Irr]))->toThrow(InvalidFinanceInput::class)
        ->and(fn () => $sensitivity->oneWay($input, Variable::MonthlyRent, ['-1.5'], [OutputMetric::Irr]))->toThrow(InvalidFinanceInput::class);
});
