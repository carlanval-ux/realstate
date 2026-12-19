<?php

use App\Intelligence\Analytics\Finance\InvalidFinanceInput;
use App\Intelligence\Analytics\Finance\Loan\AmortizationRow;
use App\Intelligence\Analytics\Finance\Loan\FrenchLoan;
use App\Intelligence\Analytics\Finance\Money;
use App\Intelligence\Analytics\Finance\Rate;

it('matches the spreadsheet PMT for a classic 30-year mortgage', function () {
    // PAGO(6%/12; 360; 100000) = 599,55 € en Excel y LibreOffice.
    $loan = new FrenchLoan(Money::euros('100000'), Rate::percent('6'), 360);
    $schedule = $loan->schedule();

    expect($loan->payment()->toString())->toBe('599.55')
        ->and($schedule->rows)->toHaveCount(360)
        ->and($schedule->rows[0]->interest->toString())->toBe('500.00')      // 100.000 · 0,5 %
        ->and($schedule->rows[0]->principal->toString())->toBe('99.55')
        ->and($schedule->rows[0]->balance->toString())->toBe('99900.45')
        ->and($schedule->rows[359]->balance->isZero())->toBeTrue()
        ->and($schedule->rows[359]->payment->toString())->toBe('600.00');   // la última cuota absorbe el redondeo
});

it('repays exactly the principal: the capital column adds up to the loan', function () {
    $loan = new FrenchLoan(Money::euros('160000'), Rate::percent('3.5'), 360);
    $schedule = $loan->schedule();
    $principal = Money::zero()->plus(...array_map(fn (AmortizationRow $row): Money => $row->principal, $schedule->rows));

    expect($loan->payment()->toString())->toBe('718.47')     // PAGO(3,5%/12; 360; 160000)
        ->and($principal->toString())->toBe('160000.00')
        ->and($schedule->totalPaid()->equals($principal->plus($schedule->totalInterest())))->toBeTrue()
        ->and($schedule->balanceAfter(0)->toString())->toBe('160000.00')
        ->and($schedule->balanceAfter(999)->isZero())->toBeTrue();

    foreach ($schedule->rows as $row) {
        expect($row->payment->equals($row->interest->plus($row->principal)))->toBeTrue();
    }
});

it('handles a 0 % loan as equal instalments with the remainder in the last one', function () {
    $loan = new FrenchLoan(Money::euros('1000'), Rate::zero(), 3);
    $schedule = $loan->schedule();

    expect($loan->payment()->toString())->toBe('333.33')
        ->and(array_map(fn (AmortizationRow $row): string => $row->payment->toString(), $schedule->rows))->toBe(['333.33', '333.33', '333.34'])
        ->and($schedule->totalInterest()->isZero())->toBeTrue();

    $even = (new FrenchLoan(Money::euros('12000'), Rate::zero(), 12))->schedule();

    expect($even->forYear(1)['principal']->toString())->toBe('12000.00')
        ->and($even->forYear(2)['principal']->isZero())->toBeTrue();
});

it('splits the debt service by year', function () {
    $schedule = (new FrenchLoan(Money::euros('100000'), Rate::percent('6'), 360))->schedule();
    $year = $schedule->forYear(1);

    expect($year['interest']->plus($year['principal'])->toString())->toBe('7194.60')   // 12 · 599,55
        ->and($schedule->balanceAfter(12)->equals(Money::euros('100000')->minus($year['principal'])))->toBeTrue();
});

it('rejects impossible loans', function () {
    expect(fn () => new FrenchLoan(Money::euros('-1'), Rate::zero(), 12))->toThrow(InvalidFinanceInput::class)
        ->and(fn () => new FrenchLoan(Money::euros('1000'), Rate::percent('100'), 12))->toThrow(InvalidFinanceInput::class)
        ->and(fn () => new FrenchLoan(Money::euros('1000'), Rate::percent('-1'), 12))->toThrow(InvalidFinanceInput::class)
        ->and(fn () => new FrenchLoan(Money::euros('1000'), Rate::zero(), 0))->toThrow(InvalidFinanceInput::class)
        ->and(fn () => new FrenchLoan(Money::euros('1000'), Rate::zero(), 601))->toThrow(InvalidFinanceInput::class);

    expect((new FrenchLoan(Money::zero(), Rate::percent('3'), 12))->schedule()->rows)->toBe([]);
});
