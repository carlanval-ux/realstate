<?php

declare(strict_types=1);

namespace App\Intelligence\Analytics\Finance;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Operaciones decimales que brick/math no trae con precisión acotada.
 *
 * Las potencias (factores de descuento, de capitalización y de la cuota del
 * préstamo) se calculan por cuadrados sucesivos con {@see SCALE} decimales en
 * cada paso, mitad hacia arriba. El error relativo queda por debajo de 1e-25,
 * muy lejos del céntimo, y el resultado es idéntico en cualquier máquina porque
 * no depende de la coma flotante ni de la librería matemática del sistema.
 */
final class Decimal
{
    public const int SCALE = 30;

    public static function power(BigDecimal $base, int $exponent): BigDecimal
    {
        if ($exponent < 0) {
            return BigDecimal::one()->dividedBy(self::power($base, -$exponent), self::SCALE, RoundingMode::HalfUp);
        }

        $result = BigDecimal::one();
        $square = $base;

        while ($exponent > 0) {
            if ($exponent & 1) {
                $result = $result->multipliedBy($square)->toScale(self::SCALE, RoundingMode::HalfUp);
            }

            $exponent >>= 1;

            if ($exponent > 0) {
                $square = $square->multipliedBy($square)->toScale(self::SCALE, RoundingMode::HalfUp);
            }
        }

        return $result;
    }

    /** (1 + tipo)^n, el factor de crecimiento compuesto. */
    public static function growth(Rate $rate, int $periods): BigDecimal
    {
        return self::power(BigDecimal::one()->plus($rate->toDecimal()), $periods);
    }
}
