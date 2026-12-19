<?php

declare(strict_types=1);

namespace App\Intelligence\Analytics\Market;

use InvalidArgumentException;

/**
 * Descriptive statistics shared by the market indicators and the comparables valuation. Pure functions, no state.
 * Percentiles use linear interpolation between order statistics (Hyndman–Fan type 7, the same as PERCENTIL.INC in a
 * spreadsheet), so any result can be checked by hand.
 */
final class Statistics
{
    /** @param  list<float>  $values */
    public static function mean(array $values): float
    {
        self::requireValues($values);

        return array_sum($values) / count($values);
    }

    /** @param  list<float>  $values */
    public static function median(array $values): float
    {
        return self::percentile($values, 50);
    }

    /**
     * @param  list<float>  $values
     * @param  float  $p  0–100
     */
    public static function percentile(array $values, float $p): float
    {
        self::requireValues($values);
        sort($values);
        $h = (count($values) - 1) * $p / 100;
        $low = (int) floor($h);
        $high = min($low + 1, count($values) - 1);

        return $values[$low] + ($h - $low) * ($values[$high] - $values[$low]);
    }

    /**
     * Share of the values below $x, counting ties as half (mid-rank), 0–100.
     *
     * @param  list<float>  $values
     */
    public static function percentileRank(array $values, float $x): float
    {
        self::requireValues($values);
        $below = count(array_filter($values, fn (float $v): bool => $v < $x));
        $equal = count(array_filter($values, fn (float $v): bool => $v == $x));

        return ($below + 0.5 * $equal) / count($values) * 100;
    }

    /**
     * @param  list<float>  $values
     * @param  list<float>  $weights
     */
    public static function weightedMean(array $values, array $weights): float
    {
        self::requireValues($values);
        $total = array_sum($weights);
        if ($total <= 0) {
            throw new InvalidArgumentException('Los pesos deben sumar más de cero.');
        }
        $sum = 0.0;
        foreach ($values as $i => $v) {
            $sum += $v * $weights[$i];
        }

        return $sum / $total;
    }

    /**
     * Weighted standard deviation (population form: Σw(x − m)² / Σw).
     *
     * @param  list<float>  $values
     * @param  list<float>  $weights
     */
    public static function weightedStdDev(array $values, array $weights): float
    {
        $m = self::weightedMean($values, $weights);
        $sum = 0.0;
        foreach ($values as $i => $v) {
            $sum += $weights[$i] * ($v - $m) ** 2;
        }

        return sqrt($sum / array_sum($weights));
    }

    /**
     * Tukey fences: [Q1 − k·IQR, Q3 + k·IQR].
     *
     * @param  list<float>  $values
     * @return array{0: float, 1: float}
     */
    public static function tukeyFences(array $values, float $k = 1.5): array
    {
        $q1 = self::percentile($values, 25);
        $q3 = self::percentile($values, 75);

        return [$q1 - $k * ($q3 - $q1), $q3 + $k * ($q3 - $q1)];
    }

    /** Great-circle distance in metres (haversine, Earth radius 6.371 km). */
    public static function distanceMetres(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 2 * 6371000 * asin(min(1.0, sqrt($a)));
    }

    /** @param  list<float>  $values */
    private static function requireValues(array $values): void
    {
        if ($values === []) {
            throw new InvalidArgumentException('No hay valores con los que calcular.');
        }
    }
}
