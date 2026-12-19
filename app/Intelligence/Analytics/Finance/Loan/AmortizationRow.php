<?php

declare(strict_types=1);

namespace App\Intelligence\Analytics\Finance\Loan;

use App\Intelligence\Analytics\Finance\Money;

/** Una línea del cuadro de amortización: el saldo es el que queda tras pagar ese mes. */
final readonly class AmortizationRow
{
    public function __construct(
        public int $month,
        public Money $payment,
        public Money $interest,
        public Money $principal,
        public Money $balance,
    ) {}

    /**
     * @return array{mes: int, cuota: string, intereses: string, amortizacion: string, pendiente: string}
     */
    public function toArray(): array
    {
        return [
            'mes' => $this->month,
            'cuota' => $this->payment->toString(),
            'intereses' => $this->interest->toString(),
            'amortizacion' => $this->principal->toString(),
            'pendiente' => $this->balance->toString(),
        ];
    }
}
