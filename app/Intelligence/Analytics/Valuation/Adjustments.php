<?php

declare(strict_types=1);

namespace App\Intelligence\Analytics\Valuation;

use App\Valuations\InHouseEstimator;

/**
 * Objective adjustments of a comparable towards the subject, from the coefficients of the free valuation's estimator
 * (InHouseEstimator::ADJUSTMENTS, read, never changed). Each factor is first priced on each side as a fraction of
 * €/m² (e.g. «planta 3 sin ascensor» −10 %); the comparable's €/m² is then adjusted by (subject − comparable) for every
 * factor known on both sides, and the adjustments are added: €/m² ajustado = €/m² × (1 + Σ ajustes). A factor unknown
 * on either side is not adjusted and is listed as such. An offer also carries the asking → closing step
 * (InHouseEstimator::OFFER_TO_CLOSING, −10 %), a stated hypothesis until CLARTO has its own closings to calibrate it.
 *
 * Orientation, views, energy rating and occupancy have no calibrated coefficient yet: they weigh in the similarity
 * score, never in the price.
 */
final class Adjustments
{
    public const VERSION = 'ajustes-1.0.0';

    public const BASE = 'InHouseEstimator '.InHouseEstimator::VERSION;

    /** Above this total (without the asking → closing step) the property is not comparable. */
    public const LIMIT = InHouseEstimator::ADJUSTMENT_LIMIT;

    /**
     * @return array{ajustes: list<array{factor: string, valor: float, motivo: string}>, sin_ajuste: list<string>, total: float, total_sin_negociacion: float}
     */
    public static function between(Features $subject, Comparable $comparable, string $surfaceKind): array
    {
        $s = self::factors($subject, $surfaceKind);
        $c = self::factors($comparable->caracteristicas, $surfaceKind);
        $out = [];
        $missing = [];
        foreach ($s as $factor => $sv) {
            $cv = $c[$factor];
            if ($sv === null || $cv === null) {
                $missing[] = $factor.': sin dato en '.($sv === null ? 'el inmueble' : 'el comparable');

                continue;
            }
            $value = round($sv[0] - $cv[0], 4);
            if ($value != 0.0) {
                $out[] = ['factor' => $factor, 'valor' => $value, 'motivo' => "Inmueble: {$sv[1]} (".self::pct($sv[0])."); comparable: {$cv[1]} (".self::pct($cv[0]).')'];
            }
        }
        $withoutNegotiation = round(array_sum(array_column($out, 'valor')), 4);
        if ($comparable->tipo === Comparable::OFFER) {
            $out[] = ['factor' => 'negociacion', 'valor' => InHouseEstimator::OFFER_TO_CLOSING,
                'motivo' => 'Precio de oferta → precio de cierre (hipótesis '.self::pct(InHouseEstimator::OFFER_TO_CLOSING).', sin cierres propios para calibrarla)'];
        }

        return ['ajustes' => $out, 'sin_ajuste' => $missing, 'total' => round(array_sum(array_column($out, 'valor')), 4), 'total_sin_negociacion' => $withoutNegotiation];
    }

    /**
     * Each factor priced for one property: [fraction, words], or null when it cannot be known.
     *
     * @return array<string, array{0: float, 1: string}|null>
     */
    public static function factors(Features $f, string $surfaceKind): array
    {
        $a = InHouseEstimator::ADJUSTMENTS;
        $renewed = in_array($f->conservacion, ['reformado', 'obra_nueva'], true);
        $m2 = $f->surface($surfaceKind);
        $year = $f->anoConstruccion;

        return [
            'conservacion' => ! in_array($f->conservacion, Features::STATES, true) ? null : [$a['conservacion'][$f->conservacion], 'estado '.str_replace('_', ' ', $f->conservacion)],
            'planta_ascensor' => self::floor($f),
            'atico' => $f->tipologia === null ? null : (mb_strtolower($f->tipologia) !== 'atico' ? [0.0, 'no es ático']
                : ($f->ascensor === null ? null : ($f->ascensor ? [$a['atico_con_ascensor'], 'ático con ascensor'] : [0.0, 'ático sin ascensor']))),
            'interior' => $f->exterior === null ? null : ($f->exterior ? [0.0, 'exterior'] : [$a['interior'], 'interior']),
            'terraza' => $f->terrazaM2 === null ? null : ($f->terrazaM2 > 10 ? [$a['terraza_10'], 'terraza de '.Features::n($f->terrazaM2).' m²'] : [0.0, 'sin terraza de más de 10 m²']),
            'antiguedad' => $renewed ? [0.0, 'reformado u obra nueva: sin ajuste por año'] : ($year === null ? null : [$a['antiguedad'][match (true) {
                $year < 1960 => 'antes_1960', $year <= 1980 => '1960_1980', $year <= 2005 => '1981_2005', default => 'desde_2006',
            }], "construido en {$year}"]),
            'tamano' => $m2 === null ? null : [$m2 < 50 ? $a['tamano']['menos_50'] : ($m2 > 180 ? $a['tamano']['mas_180'] : ($m2 > 120 ? $a['tamano']['mas_120'] : 0.0)), Features::n($m2).' m²'],
            'garaje' => $f->garaje === null ? null : ($f->garaje ? [$a['garaje'], 'con plaza de garaje'] : [0.0, 'sin garaje']),
            'trastero' => $f->trastero === null ? null : ($f->trastero ? [$a['trastero'], 'con trastero'] : [0.0, 'sin trastero']),
        ];
    }

    /** @return array{0: float, 1: string}|null */
    private static function floor(Features $f): ?array
    {
        $a = InHouseEstimator::ADJUSTMENTS;
        if ($f->family() === 'casas') {
            return [0.0, 'vivienda unifamiliar'];
        }
        if ($f->planta === null) {
            return null;
        }
        if ($f->planta <= 0) {
            return [$a['bajo'], 'planta baja'];
        }
        if ($f->ascensor === null) {
            return null;
        }
        if ($f->ascensor) {
            return [0.0, "planta {$f->planta} con ascensor"];
        }

        return [$f->planta <= 2 ? $a['sin_ascensor_1_2'] : $a['sin_ascensor_3'] + ($f->planta - 3) * $a['sin_ascensor_por_planta_extra'], "planta {$f->planta} sin ascensor"];
    }

    public static function pct(float $fraction): string
    {
        return ($fraction > 0 ? '+' : ($fraction < 0 ? '−' : '')).Features::n(abs($fraction) * 100, 1).' %';
    }
}
