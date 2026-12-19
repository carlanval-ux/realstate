<?php

declare(strict_types=1);

namespace App\Intelligence\Analytics\Finance\CashFlow;

use App\Intelligence\Analytics\Finance\Decimal;
use App\Intelligence\Analytics\Finance\InvalidFinanceInput;
use App\Intelligence\Analytics\Finance\Money;
use App\Intelligence\Analytics\Finance\Rate;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Valor actual neto: Σ flujo_t / (1 + k)^t, con t = 0 el día de la compra.
 *
 * Se suma en decimal exacto con {@see Decimal::SCALE} decimales y el total se
 * redondea una sola vez al céntimo (mitad hacia arriba).
 */
final class Npv
{
    /**
     * @param  list<Money>  $flows
     */
    public static function of(Rate $discountRate, array $flows): Money
    {
        if (! $discountRate->isGreaterThan('-1')) {
            throw new InvalidFinanceInput('La tasa de descuento debe ser mayor que −100 %.');
        }

        $base = BigDecimal::one()->plus($discountRate->toDecimal());
        $total = BigDecimal::zero();

        foreach ($flows as $period => $flow) {
            $total = $total->plus(
                BigDecimal::of($flow->cents)->dividedBy(Decimal::power($base, $period), Decimal::SCALE, RoundingMode::HalfUp),
            );
        }

        return Money::fromCents($total->toScale(0, RoundingMode::HalfUp)->toInt());
    }
}
