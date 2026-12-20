<?php

declare(strict_types=1);

namespace App\Intelligence\Data\Dedup;

use App\Intelligence\Analytics\Market\Statistics;

/**
 * Whether two records are the same property (two offers or two closings: the same listing or the same sale seen by
 * two ways in) or an offer and the closing of its sale. Explainable: a score from 0 to 100 made of points per
 * criterion, each with its detail, in the order of the issue (#205): cadastral reference, normalised address and floor,
 * coordinates, surface, price and date, bedrooms. A plain contradiction (different full cadastral references,
 * municipality, operation, floor, a surface more than 25 % apart, two sales months apart…) makes them different,
 * whatever the rest says.
 *
 * - JOIN (70) or more: joined automatically. Only a cadastral reference, or the same address and floor with a matching
 *   surface, reach it: nearness and similar figures alone never join two homes.
 * - SUGGEST (50) to 69: a possible duplicate, which a person joins or marks as different.
 *
 * Deterministic and pure: same records, same result, in both orders.
 */
final class DuplicateScore
{
    public const VERSION = 'duplicados-1.0.0';

    public const JOIN = 70;

    public const SUGGEST = 50;

    /** Two closings of the same home further apart than this are two sales, not one sale seen twice. */
    public const SAME_SALE_DAYS = 90;

    /**
     * @return array{puntuacion: int, distinto: ?string, criterios: list<array{criterio: string, puntos: int, detalle: string}>}
     */
    public static function score(Record $a, Record $b): array
    {
        if (strcmp($a->key, $b->key) > 0) {
            [$a, $b] = [$b, $a];
        }
        $different = self::contradiction($a, $b);
        if ($different !== null) {
            return ['puntuacion' => 0, 'distinto' => $different, 'criterios' => []];
        }
        $criteria = [];
        $add = function (string $criterion, int $points, string $detail) use (&$criteria): void {
            $criteria[] = ['criterio' => $criterion, 'puntos' => $points, 'detalle' => $detail];
        };

        $rcA = $a->referenciaCatastral;
        $rcB = $b->referenciaCatastral;
        if ($rcA !== null && strlen($rcA) === 20 && $rcA === $rcB) {
            $add('referencia_catastral', 60, 'misma referencia catastral del inmueble');
        } elseif ($rcA !== null && $rcB !== null && strlen($rcA) >= 14 && strlen($rcB) >= 14 && substr($rcA, 0, 14) === substr($rcB, 0, 14)) {
            $add('referencia_catastral', 15, 'mismo edificio (misma referencia catastral de la finca)');
        }

        $sameAddress = $a->calle !== null && $a->numero !== null && $a->calle === $b->calle && $a->numero === $b->numero;
        if ($sameAddress) {
            $add('direccion', 25, "misma dirección ({$a->calle}, {$a->numero})");
            if ($a->planta !== null && $a->planta === $b->planta) {
                $add('planta', 10, "misma planta ({$a->planta})");
            }
        }

        if ($a->lat !== null && $a->lng !== null && $b->lat !== null && $b->lng !== null) {
            $metres = Statistics::distanceMetres($a->lat, $a->lng, $b->lat, $b->lng);
            if ($metres <= 30) {
                $add('ubicacion', 15, 'a '.round($metres).' m');
            } elseif ($metres <= 100) {
                $add('ubicacion', 5, 'a '.round($metres).' m');
            } elseif ($metres > 300 && ! $sameAddress) {
                $add('ubicacion', -20, 'a '.round($metres).' m');
            }
        }

        if ($a->superficie !== null && $b->superficie !== null) {
            $gap = abs($a->superficie - $b->superficie) / max($a->superficie, $b->superficie);
            $text = 'superficie '.self::m2($a->superficie).' y '.self::m2($b->superficie).' ('.self::pct($gap).' de diferencia)';
            match (true) {
                $gap <= 0.03 => $add('superficie', 20, $text),
                $gap <= 0.08 => $add('superficie', 10, $text),
                $gap <= 0.15 => $add('superficie', 0, $text),
                default => $add('superficie', -15, $text),
            };
        }

        if ($a->precio !== null && $b->precio !== null) {
            if ($a->tipo === $b->tipo) {
                $gap = abs($a->precio - $b->precio) / max($a->precio, $b->precio);
                $text = 'precio '.self::eur($a->precio).' y '.self::eur($b->precio);
                match (true) {
                    $gap <= 0.02 => $add('precio', 10, $text),
                    $gap <= 0.08 => $add('precio', 5, $text),
                    $gap > 0.25 => $add('precio', -10, $text),
                    default => null,
                };
            } else {
                [$offer, $sale] = $a->tipo === Record::OFFER ? [$a, $b] : [$b, $a];
                $ratio = $sale->precio / $offer->precio;
                $text = 'cierre a '.self::eur($sale->precio).' sobre una oferta de '.self::eur($offer->precio).' ('.self::pct($ratio - 1, true).')';
                $ratio >= 0.70 && $ratio <= 1.05 ? $add('precio', 5, $text) : $add('precio', -10, $text);
            }
        }

        if ($a->fecha !== null && $b->fecha !== null && $a->tipo === $b->tipo) {
            $days = abs((int) $a->fecha->diff($b->fecha)->days);
            if ($a->tipo === Record::CLOSING) {
                $days <= 30 ? $add('fecha', 10, "cierres con {$days} días de diferencia") : $add('fecha', 5, "cierres con {$days} días de diferencia");
            } elseif ($days <= 180) {
                $add('fecha', 5, "anuncios publicados con {$days} días de diferencia");
            }
        }

        if ($a->dormitorios !== null && $b->dormitorios !== null) {
            $a->dormitorios === $b->dormitorios
                ? $add('dormitorios', 5, "{$a->dormitorios} dormitorios")
                : $add('dormitorios', -10, "{$a->dormitorios} y {$b->dormitorios} dormitorios");
        }

        $score = max(0, min(100, array_sum(array_column($criteria, 'puntos'))));
        $identified = ($rcA !== null && strlen($rcA) === 20 && $rcA === $rcB)
            || ($sameAddress && $a->planta !== null && $a->planta === $b->planta && $a->superficie !== null && $b->superficie !== null
                && abs($a->superficie - $b->superficie) / max($a->superficie, $b->superficie) <= 0.08);
        if (! $identified && $score >= self::JOIN) {
            $score = self::JOIN - 1;
            $add('identificacion', 0, 'sin referencia catastral ni dirección y planta comunes: queda como posible duplicado');
        }

        return ['puntuacion' => $score, 'distinto' => null, 'criterios' => $criteria];
    }

    /** The criteria in one line, best first: «misma referencia catastral del inmueble (+60), a 12 m (+15)». */
    public static function explain(array $criteria): string
    {
        usort($criteria, fn (array $x, array $y): int => $y['puntos'] <=> $x['puntos']);

        return implode(', ', array_map(fn (array $c): string => $c['detalle'].' ('.($c['puntos'] >= 0 ? '+' : '−').abs($c['puntos']).')', $criteria));
    }

    private static function contradiction(Record $a, Record $b): ?string
    {
        $fullA = $a->referenciaCatastral !== null && strlen($a->referenciaCatastral) === 20;
        $fullB = $b->referenciaCatastral !== null && strlen($b->referenciaCatastral) === 20;
        if ($fullA && $fullB && $a->referenciaCatastral !== $b->referenciaCatastral) {
            return 'referencias catastrales distintas';
        }
        if ($a->operacion !== $b->operacion) {
            return 'una es venta y la otra alquiler';
        }
        if ($a->municipioIne !== null && $b->municipioIne !== null && $a->municipioIne !== $b->municipioIne) {
            return 'municipios distintos';
        }
        if ($a->planta !== null && $b->planta !== null && $a->planta !== $b->planta) {
            return "plantas distintas ({$a->planta} y {$b->planta})";
        }
        if ($a->calle !== null && $b->calle !== null && $a->numero !== null && $b->numero !== null && ($a->calle !== $b->calle || $a->numero !== $b->numero)
            && ! ($fullA && $a->referenciaCatastral === $b->referenciaCatastral)) {
            return 'direcciones distintas';
        }
        if ($a->superficie !== null && $b->superficie !== null && abs($a->superficie - $b->superficie) / max($a->superficie, $b->superficie) > 0.25) {
            return 'superficies que se diferencian en más de un 25 %';
        }
        if ($a->dormitorios !== null && $b->dormitorios !== null && abs($a->dormitorios - $b->dormitorios) >= 2) {
            return 'dormitorios muy distintos';
        }
        if ($a->tipo === Record::CLOSING && $b->tipo === Record::CLOSING && $a->fecha !== null && $b->fecha !== null
            && abs((int) $a->fecha->diff($b->fecha)->days) > self::SAME_SALE_DAYS) {
            return 'dos ventas distintas (más de '.self::SAME_SALE_DAYS.' días entre cierres)';
        }
        if ($a->tipo !== $b->tipo) {
            [$offer, $sale] = $a->tipo === Record::OFFER ? [$a, $b] : [$b, $a];
            if ($offer->fecha !== null && $sale->fecha !== null && $sale->fecha < $offer->fecha->modify('-30 days')) {
                return 'el cierre es anterior al anuncio';
            }
            if ($offer->fechaFin !== null && $sale->fecha !== null && $sale->fecha > $offer->fechaFin->modify('+365 days')) {
                return 'el cierre es más de un año posterior a la retirada del anuncio';
            }
        }

        return null;
    }

    private static function m2(float $v): string
    {
        return number_format($v, 0, ',', '.').' m²';
    }

    private static function eur(float $v): string
    {
        return number_format($v, 0, ',', '.').' €';
    }

    private static function pct(float $v, bool $signed = false): string
    {
        $text = number_format(abs($v) * 100, 1, ',', '.').' %';

        return $signed ? ($v < 0 ? '−' : '+').$text : $text;
    }
}
