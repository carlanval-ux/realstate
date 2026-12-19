<?php

declare(strict_types=1);

namespace App\Intelligence\Analytics\Finance\CashFlow;

use App\Intelligence\Analytics\Finance\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Plazo de recuperación: años hasta que la suma acumulada de los flujos (empezando
 * por el año 0, negativo) deja de ser negativa.
 *
 * Dentro del año en que se cruza el cero se interpola en línea recta, como si el
 * flujo del año llegara repartido por igual: 6 años y medio es «6.5». Se da con
 * dos decimales, redondeados mitad hacia arriba. Sin recuperación dentro del
 * horizonte, null.
 */
final class Payback
{
    /**
     * @param  list<Money>  $flows
     */
    public static function years(array $flows): ?string
    {
        $cumulative = Money::zero();

        foreach ($flows as $year => $flow) {
            $before = $cumulative;
            $cumulative = $cumulative->plus($flow);

            if ($year === 0) {
                if (! $cumulative->isNegative()) {
                    return '0.00';
                }

                continue;
            }

            if (! $cumulative->isNegative()) {
                $fraction = BigDecimal::of(-$before->cents)->dividedBy($flow->cents, 10, RoundingMode::HalfUp);

                return BigDecimal::of($year - 1)->plus($fraction)->toScale(2, RoundingMode::HalfUp)->toString();
            }
        }

        return null;
    }
}
