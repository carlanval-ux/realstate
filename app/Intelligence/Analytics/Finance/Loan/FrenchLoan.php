<?php

declare(strict_types=1);

namespace App\Intelligence\Analytics\Finance\Loan;

use App\Intelligence\Analytics\Finance\Decimal;
use App\Intelligence\Analytics\Finance\InvalidFinanceInput;
use App\Intelligence\Analytics\Finance\Money;
use App\Intelligence\Analytics\Finance\Rate;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Préstamo de cuota constante (sistema francés), mensual.
 *
 * - Tipo mensual = TIN anual / 12, la convención de los préstamos hipotecarios en España.
 * - Cuota = P · i · (1+i)^n / ((1+i)^n − 1), redondeada al céntimo (mitad hacia arriba).
 *   Con tipo 0, cuota = P / n.
 * - Interés de cada mes = saldo pendiente · i, redondeado al céntimo.
 * - La última cuota se ajusta para dejar el saldo exactamente a cero: absorbe los
 *   céntimos que deja el redondeo de la cuota, igual que en el cuadro de un banco.
 */
final readonly class FrenchLoan
{
    public const int MAX_MONTHS = 600;

    public function __construct(
        public Money $principal,
        public Rate $annualRate,
        public int $months,
    ) {
        if ($principal->isNegative()) {
            throw new InvalidFinanceInput('El importe del préstamo no puede ser negativo.');
        }

        if ($annualRate->isNegative() || ! $annualRate->isLessThan('1')) {
            throw new InvalidFinanceInput('El tipo de interés del préstamo debe estar entre el 0 % y el 100 %.');
        }

        if ($months < 1 || $months > self::MAX_MONTHS) {
            throw new InvalidFinanceInput('El plazo del préstamo debe estar entre 1 y '.self::MAX_MONTHS.' meses.');
        }
    }

    public function monthlyRate(): BigDecimal
    {
        return $this->annualRate->toDecimal()->dividedBy(12, Decimal::SCALE, RoundingMode::HalfUp);
    }

    public function payment(): Money
    {
        if ($this->principal->isZero()) {
            return Money::zero();
        }

        $rate = $this->monthlyRate();

        if ($rate->isZero()) {
            return $this->principal->dividedBy($this->months);
        }

        $factor = Decimal::power(BigDecimal::one()->plus($rate), $this->months);
        $cents = BigDecimal::of($this->principal->cents)->multipliedBy($rate)->multipliedBy($factor)
            ->dividedBy($factor->minus(BigDecimal::one()), 0, RoundingMode::HalfUp);

        return Money::fromCents($cents->toInt());
    }

    public function schedule(): AmortizationSchedule
    {
        $payment = $this->payment();
        $rate = $this->monthlyRate();
        $balance = $this->principal;
        $rows = [];

        for ($month = 1; $month <= $this->months && $balance->isPositive(); $month++) {
            $interest = $balance->times($rate);
            $principal = $payment->minus($interest);

            if ($month === $this->months || $principal->isGreaterThan($balance)) {
                $principal = $balance;
            }

            if ($principal->isNegative()) {
                $principal = Money::zero();
            }

            $balance = $balance->minus($principal);
            $rows[] = new AmortizationRow($month, $interest->plus($principal), $interest, $principal, $balance);
        }

        return new AmortizationSchedule($this, $payment, $rows);
    }
}
