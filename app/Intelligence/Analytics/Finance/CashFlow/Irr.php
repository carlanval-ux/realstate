<?php

declare(strict_types=1);

namespace App\Intelligence\Analytics\Finance\CashFlow;

use App\Intelligence\Analytics\Finance\Money;
use App\Intelligence\Analytics\Finance\Rate;

/**
 * Tasa interna de rentabilidad: las tasas r > −100 % que anulan el VAN.
 *
 * Método, elegido por estable y reproducible frente a Newton-Raphson (que puede
 * no converger o saltar a otra raíz según el punto de partida):
 *
 * 1. Se evalúa el VAN en una rejilla fija de tasas, de −99,99 % a 10.000 %, más
 *    densa donde caen las inversiones inmobiliarias (paso de 0,1 puntos entre
 *    −50 % y 100 %).
 * 2. Cada tramo donde el VAN cambia de signo encierra una raíz, que se afina por
 *    bisección hasta 1e-13.
 * 3. Una raíz es la TIR; varias, «TIR múltiple» (no se da cifra); ninguna, «sin
 *    solución». Cada raíz se fija a 8 decimales.
 *
 * Es el único cálculo en coma flotante del motor: su resultado es un ratio, no
 * un importe, y se redondea a 8 decimales, de modo que el mismo flujo da siempre
 * la misma TIR. Una raíz doble (el VAN toca el cero sin cruzarlo) no se detecta.
 */
final class Irr
{
    private const float BISECTION_TOLERANCE = 1e-13;

    private const int MAX_ITERATIONS = 200;

    /**
     * @param  list<Money>  $flows  Flujo del año 0 (la compra) en adelante.
     */
    public static function of(array $flows): IrrResult
    {
        $cents = array_map(fn (Money $flow): float => (float) $flow->cents, $flows);
        $signChanges = self::signChanges($flows);

        if ($signChanges === 0) {
            return new IrrResult(IrrStatus::None, [], 0);
        }

        $roots = [];
        $grid = self::grid();
        $previousRate = $grid[0];
        $previousValue = self::npv($cents, $previousRate);

        foreach (array_slice($grid, 1) as $rate) {
            $value = self::npv($cents, $rate);

            if ($previousValue === 0.0) {
                $roots[] = $previousRate;
            } elseif ($value !== 0.0 && ($previousValue < 0) !== ($value < 0)) {
                $roots[] = self::bisect($cents, $previousRate, $rate, $previousValue);
            }

            $previousRate = $rate;
            $previousValue = $value;
        }

        if ($previousValue === 0.0) {
            $roots[] = $previousRate;
        }

        $rates = [];

        foreach ($roots as $root) {
            $rate = Rate::fromFloat($root);

            if ($rates === [] || ! end($rates)->equals($rate)) {
                $rates[] = $rate;
            }
        }

        $status = match (count($rates)) {
            0 => IrrStatus::None,
            1 => IrrStatus::Unique,
            default => IrrStatus::Multiple,
        };

        return new IrrResult($status, $rates, $signChanges);
    }

    /**
     * @param  list<Money>  $flows
     */
    public static function signChanges(array $flows): int
    {
        $changes = 0;
        $previousSign = 0;

        foreach ($flows as $flow) {
            $sign = $flow->cents <=> 0;

            if ($sign === 0) {
                continue;
            }

            if ($previousSign !== 0 && $sign !== $previousSign) {
                $changes++;
            }

            $previousSign = $sign;
        }

        return $changes;
    }

    /**
     * @param  list<float>  $flows
     */
    private static function npv(array $flows, float $rate): float
    {
        $total = 0.0;
        $base = 1.0 + $rate;

        foreach ($flows as $period => $flow) {
            $total += $flow / ($base ** $period);
        }

        return $total;
    }

    /**
     * @param  list<float>  $flows
     */
    private static function bisect(array $flows, float $low, float $high, float $lowValue): float
    {
        for ($i = 0; $i < self::MAX_ITERATIONS && ($high - $low) > self::BISECTION_TOLERANCE; $i++) {
            $mid = ($low + $high) / 2;
            $midValue = self::npv($flows, $mid);

            if ($midValue === 0.0) {
                return $mid;
            }

            if (($midValue < 0) === ($lowValue < 0)) {
                $low = $mid;
                $lowValue = $midValue;
            } else {
                $high = $mid;
            }
        }

        return ($low + $high) / 2;
    }

    /**
     * Rejilla fija de tasas. Se construye con índices enteros para que cada
     * punto sea siempre el mismo número, sin arrastrar errores de suma.
     *
     * @return list<float>
     */
    private static function grid(): array
    {
        $rates = [];

        for ($k = 1; $k < 100; $k++) {          // −99,99 % … −99,01 %, paso 0,01 puntos
            $rates[] = -1 + $k / 10000;
        }

        for ($k = 1; $k < 50; $k++) {           // −99 % … −51 %, paso 1 punto
            $rates[] = -1 + $k / 100;
        }

        for ($k = 0; $k < 1500; $k++) {         // −50 % … 99,9 %, paso 0,1 puntos
            $rates[] = -0.5 + $k / 1000;
        }

        for ($k = 0; $k < 900; $k++) {          // 100 % … 999 %, paso 1 punto
            $rates[] = 1 + $k / 100;
        }

        for ($k = 0; $k <= 180; $k++) {         // 1.000 % … 10.000 %, paso 50 puntos
            $rates[] = 10 + $k / 2;
        }

        return $rates;
    }
}
