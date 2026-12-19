<?php

declare(strict_types=1);

namespace App\Intelligence\Analytics\Market;

/**
 * Finds the same property counted more than once, so that no indicator or valuation weighs it twice. Two records are
 * the same property when:
 *  1. they share a deduplication group (block 2 fills `grupo_dedup`) or the full 20-character cadastral reference of
 *     the unit (a 14-character one is the whole building and says nothing); or
 *  2. they have the same price (to the euro), the same surface (±1 m²) and the same bedrooms, less than 50 m apart.
 * Each group keeps one record, the first by the caller's `orden` (for example: a closing before an offer, then the
 * most recent); the others are reported with the record they duplicate and why. Deterministic: ties end in the id.
 */
final class Duplicates
{
    public const MAX_DISTANCE_M = 50;

    public const SURFACE_TOLERANCE_M2 = 1.0;

    /**
     * @param  list<array{id: string, clave: ?string, precio: ?float, m2: ?float, dormitorios: ?int, lat: ?float, lng: ?float, orden: list<int|float|string>}>  $rows
     * @return array<string, array{de: string, motivo: string}> discarded id => kept id and reason
     */
    public static function find(array $rows): array
    {
        usort($rows, fn (array $a, array $b): int => [...$a['orden'], $a['id']] <=> [...$b['orden'], $b['id']]);
        $kept = [];
        $out = [];
        foreach ($rows as $row) {
            foreach ($kept as $k) {
                $reason = self::same($k, $row);
                if ($reason !== null) {
                    $out[$row['id']] = ['de' => $k['id'], 'motivo' => $reason];

                    continue 2;
                }
            }
            $kept[] = $row;
        }

        return $out;
    }

    /** Key of the property for rule 1, or null. */
    public static function key(?string $dedupGroup, ?string $cadastralReference): ?string
    {
        if ($dedupGroup !== null && $dedupGroup !== '') {
            return 'g:'.$dedupGroup;
        }
        $rc = strtoupper(str_replace(' ', '', (string) $cadastralReference));

        return strlen($rc) === 20 ? 'rc:'.$rc : null;
    }

    /**
     * @param  array{id: string, clave: ?string, precio: ?float, m2: ?float, dormitorios: ?int, lat: ?float, lng: ?float}  $a
     * @param  array{id: string, clave: ?string, precio: ?float, m2: ?float, dormitorios: ?int, lat: ?float, lng: ?float}  $b
     */
    private static function same(array $a, array $b): ?string
    {
        if ($a['clave'] !== null && $a['clave'] === $b['clave']) {
            return str_starts_with($a['clave'], 'g:') ? 'mismo grupo de deduplicación' : 'misma referencia catastral';
        }
        if ($a['precio'] === null || $b['precio'] === null || $a['m2'] === null || $b['m2'] === null
            || $a['dormitorios'] === null || $a['dormitorios'] !== $b['dormitorios']
            || $a['lat'] === null || $a['lng'] === null || $b['lat'] === null || $b['lng'] === null) {
            return null;
        }
        if (round($a['precio']) == round($b['precio']) && abs($a['m2'] - $b['m2']) <= self::SURFACE_TOLERANCE_M2
            && Statistics::distanceMetres($a['lat'], $a['lng'], $b['lat'], $b['lng']) <= self::MAX_DISTANCE_M) {
            return 'mismo precio, superficie y dormitorios a menos de '.self::MAX_DISTANCE_M.' m';
        }

        return null;
    }
}
