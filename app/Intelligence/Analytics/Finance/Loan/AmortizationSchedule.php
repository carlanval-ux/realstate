<?php

declare(strict_types=1);

namespace App\Intelligence\Analytics\Finance\Loan;

use App\Intelligence\Analytics\Finance\Money;

final readonly class AmortizationSchedule
{
    /**
     * @param  list<AmortizationRow>  $rows
     */
    public function __construct(
        public FrenchLoan $loan,
        public Money $payment,
        public array $rows,
    ) {}

    public function totalInterest(): Money
    {
        return Money::zero()->plus(...array_map(fn (AmortizationRow $row): Money => $row->interest, $this->rows));
    }

    public function totalPaid(): Money
    {
        return Money::zero()->plus(...array_map(fn (AmortizationRow $row): Money => $row->payment, $this->rows));
    }

    /** Saldo pendiente al terminar el mes indicado (0 = el día de la firma). */
    public function balanceAfter(int $month): Money
    {
        if ($month <= 0) {
            return $this->loan->principal;
        }

        if ($this->rows === []) {
            return Money::zero();
        }

        return $this->rows[min($month, count($this->rows)) - 1]->balance;
    }

    /**
     * Intereses y capital pagados en el año indicado (meses 12·(año−1)+1 a 12·año).
     *
     * @return array{interest: Money, principal: Money}
     */
    public function forYear(int $year): array
    {
        $interest = Money::zero();
        $principal = Money::zero();

        foreach (array_slice($this->rows, 12 * ($year - 1), 12) as $row) {
            $interest = $interest->plus($row->interest);
            $principal = $principal->plus($row->principal);
        }

        return ['interest' => $interest, 'principal' => $principal];
    }
}
