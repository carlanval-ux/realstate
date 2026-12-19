<?php

declare(strict_types=1);

namespace App\Intelligence\Analytics\Valuation;

use App\Intelligence\Analytics\Market\Statistics;
use DateTimeImmutable;

/**
 * Similarity score 0–100 of a comparable to the subject: Σ weight × closeness, each closeness between 0 and 1.
 * A feature unknown on either side scores a neutral 0,5 and says so: missing data neither rewards nor punishes.
 * `datos` counts the components known on both sides (0–9): with manual comparables (3 to 15, often price, surface,
 * date and address only) it tells how much of the score rests on real data.
 *
 * | Component        | Weight | Closeness                                                                     |
 * |------------------|-------:|-------------------------------------------------------------------------------|
 * | distancia        |     25 | 1 − d / 1.500 m (0 beyond); without coordinates (the usual manual comparable): |
 * |                  |        | same neighbourhood 0,7, same postcode 0,6, same municipality 0,4, other 0,2    |
 * | superficie       |     20 | 1 − (|Δ| / subject) / 0,5 (0 at a 50 % difference), on the surface used       |
 * | dormitorios      |     10 | 1 − |Δ| / 3                                                                   |
 * | banos            |      5 | 1 − |Δ| / 2                                                                   |
 * | planta_ascensor  |     10 | mean of floor (1 − |Δ| / 5) and lift (same 1, different 0)                    |
 * | conservacion     |     10 | 1 − |Δ| / 3 on a_reformar < buen_estado < reformado < obra_nueva               |
 * | antiguedad       |      5 | 1 − |Δ años| / 40                                                             |
 * | extras           |      5 | share of terraza, garaje, trastero, vistas, exterior and ocupación that match  |
 * | fecha            |     10 | 1 up to 3 months old, then linear to 0 at 24 months                           |
 */
final class Similarity
{
    public const WEIGHTS = [
        'distancia' => 25, 'superficie' => 20, 'dormitorios' => 10, 'banos' => 5, 'planta_ascensor' => 10,
        'conservacion' => 10, 'antiguedad' => 5, 'extras' => 5, 'fecha' => 10,
    ];

    public const RADIUS_M = 1500;

    private const NEUTRAL = 0.5;

    /** Every note of a component without data starts like this. */
    public const MISSING = 'sin dato';

    /**
     * @return array{puntuacion: float, datos: int, componentes: array<string, array{cercania: float, puntos: float, nota: string}>}
     */
    public static function score(Features $subject, Comparable $comparable, string $surfaceKind, DateTimeImmutable $date): array
    {
        $c = $comparable->caracteristicas;
        $parts = [
            'distancia' => self::distance($subject, $c),
            'superficie' => self::surface($subject->surface($surfaceKind), $c->surface($surfaceKind)),
            'dormitorios' => self::count($subject->dormitorios, $c->dormitorios, 3, 'dormitorios'),
            'banos' => self::count($subject->banos, $c->banos, 2, 'baños'),
            'planta_ascensor' => self::floorAndLift($subject, $c),
            'conservacion' => self::state($subject->conservacion, $c->conservacion),
            'antiguedad' => self::count($subject->anoConstruccion, $c->anoConstruccion, 40, 'años de construcción'),
            'extras' => self::extras($subject, $c),
            'fecha' => self::age($comparable->fecha, $date),
        ];
        $out = [];
        foreach ($parts as $key => [$closeness, $note]) {
            $closeness = round(max(0.0, min(1.0, $closeness)), 4);
            $out[$key] = ['cercania' => $closeness, 'puntos' => round($closeness * self::WEIGHTS[$key], 2), 'nota' => $note];
        }

        $known = count(array_filter($out, fn (array $p): bool => ! str_starts_with($p['nota'], self::MISSING)));

        return ['puntuacion' => round(array_sum(array_column($out, 'puntos')), 1), 'datos' => $known, 'componentes' => $out];
    }

    /** @return array{0: float, 1: string} */
    private static function distance(Features $s, Features $c): array
    {
        if ($s->lat !== null && $s->lng !== null && $c->lat !== null && $c->lng !== null) {
            $d = Statistics::distanceMetres($s->lat, $s->lng, $c->lat, $c->lng);

            return [1 - $d / self::RADIUS_M, 'a '.Features::n($d).' m'];
        }
        $same = fn (?string $a, ?string $b): ?bool => $a === null || $b === null || trim($a) === '' || trim($b) === '' ? null : mb_strtolower(trim($a)) === mb_strtolower(trim($b));
        $hood = $same($s->barrio, $c->barrio);
        $postcode = $same($s->codigoPostal, $c->codigoPostal);
        $town = $same($s->municipioIne, $c->municipioIne);

        return match (true) {
            $hood === true && $town !== false => [0.7, 'sin coordenadas; mismo barrio'],
            $postcode === true => [0.6, 'sin coordenadas; mismo código postal'],
            $town === true => [0.4, 'sin coordenadas; mismo municipio'],
            $hood === false || $postcode === false || $town === false => [0.2, 'sin coordenadas; otra zona'],
            default => [self::NEUTRAL, self::MISSING.' de ubicación'],
        };
    }

    /** @return array{0: float, 1: string} */
    private static function surface(?float $s, ?float $c): array
    {
        if ($s === null || $c === null) {
            return [self::NEUTRAL, self::MISSING];
        }
        $gap = abs($s - $c) / $s;

        return [1 - $gap / 0.5, Features::n($c).' m² frente a '.Features::n($s).' m² ('.Features::n($gap * 100, 1).' %)'];
    }

    /** @return array{0: float, 1: string} */
    private static function count(?int $s, ?int $c, int $span, string $what): array
    {
        if ($s === null || $c === null) {
            return [self::NEUTRAL, self::MISSING];
        }

        return [1 - abs($s - $c) / $span, $c === $s ? "mismos {$what}" : "{$c} frente a {$s} {$what}"];
    }

    /** @return array{0: float, 1: string} */
    private static function floorAndLift(Features $s, Features $c): array
    {
        $floorKnown = $s->planta !== null && $c->planta !== null;
        $liftKnown = $s->ascensor !== null && $c->ascensor !== null;
        if (! $floorKnown && ! $liftKnown) {
            return [self::NEUTRAL, self::MISSING];
        }
        $floor = $floorKnown ? 1 - abs($s->planta - $c->planta) / 5 : self::NEUTRAL;
        $lift = $liftKnown ? ($s->ascensor === $c->ascensor ? 1.0 : 0.0) : self::NEUTRAL;
        $note = ($c->planta === null ? 'planta sin dato' : "planta {$c->planta}").', '
            .($c->ascensor === null ? 'ascensor sin dato' : ($c->ascensor ? 'con ascensor' : 'sin ascensor'));

        return [($floor + $lift) / 2, $note];
    }

    /** @return array{0: float, 1: string} */
    private static function state(?string $s, ?string $c): array
    {
        $order = array_flip(Features::STATES);
        if ($s === null || $c === null || ! isset($order[$s], $order[$c])) {
            return [self::NEUTRAL, self::MISSING];
        }

        return [1 - abs($order[$s] - $order[$c]) / 3, str_replace('_', ' ', $c)];
    }

    /** @return array{0: float, 1: string} */
    private static function extras(Features $s, Features $c): array
    {
        $pairs = [
            'terraza' => [$s->terrazaM2 === null ? null : $s->terrazaM2 > 0, $c->terrazaM2 === null ? null : $c->terrazaM2 > 0],
            'garaje' => [$s->garaje, $c->garaje], 'trastero' => [$s->trastero, $c->trastero], 'vistas' => [$s->vistas, $c->vistas],
            'exterior' => [$s->exterior, $c->exterior], 'ocupación' => [$s->ocupacion, $c->ocupacion],
        ];
        $known = array_filter($pairs, fn (array $p): bool => $p[0] !== null && $p[1] !== null);
        if ($known === []) {
            return [self::NEUTRAL, self::MISSING];
        }
        $different = array_keys(array_filter($known, fn (array $p): bool => $p[0] !== $p[1]));

        return [1 - count($different) / count($known), $different === [] ? 'coinciden' : 'difieren: '.implode(', ', $different)];
    }

    /** @return array{0: float, 1: string} */
    private static function age(DateTimeImmutable $when, DateTimeImmutable $date): array
    {
        $months = ($date->getTimestamp() - $when->getTimestamp()) / 86400 / 30.4375;

        return [$months <= 3 ? 1.0 : 1 - ($months - 3) / 21, 'de hace '.Features::n(max(0, $months), 1).' meses'];
    }
}
