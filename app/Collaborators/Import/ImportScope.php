<?php

declare(strict_types=1);

namespace App\Collaborators\Import;

use App\Support\Places;
use Illuminate\Support\Str;

/**
 * «Ámbito autorizado» of a collaborator's import (clarto_collaborator_imports.scope): what we may import of everything
 * it publishes — a national network may authorize one town only (Grocasa: Sagunto). Second filter of the zone: the
 * source URL / pattern is the first one (the website's own filter), and every listing is checked again here, because
 * a website filter can fail. Empty scope = everything (as before).
 *
 * Zone: municipalities OR postal codes (a shorter code is a prefix: «465» = 465xx); provinces narrow them down (alone =
 * the whole province). A listing without any location is left out when a zone is set: nothing is imported «just in case».
 */
final class ImportScope
{
    public const OPERATIONS = ['sale', 'rent', 'daily'];

    public const TYPES = ['apartment', 'house', 'villa', 'townhouse', 'commercial', 'land', 'hmo', 'parking', 'storage', 'residential'];

    /**
     * Why a listing is outside the scope, or null when it is inside.
     *
     * @param  array<string, mixed>|null  $scope  municipios, codigos_postales, provincias, operaciones, tipos, precio_min, precio_max
     * @param  array<string, mixed>  $listing
     * @return 'sin_ubicacion'|'zona'|'operacion'|'tipo'|'precio'|null
     */
    public static function reason(?array $scope, array $listing): ?string
    {
        $list = fn (string $key): array => array_values(array_filter(array_map(fn ($v) => is_scalar($v) ? trim((string) $v) : '', (array) ($scope[$key] ?? [])), fn (string $v): bool => $v !== ''));
        $towns = array_merge([], ...array_map(self::tokens(...), $list('municipios')));
        $codes = array_map(fn (string $c): string => (string) preg_replace('/\D/', '', $c), $list('codigos_postales'));
        $provinces = array_merge([], ...array_map(self::tokens(...), $list('provincias')));

        if ($towns !== [] || $codes !== [] || $provinces !== []) {
            $cp = preg_match('/\b\d{5}\b/', (string) ($listing['cp'] ?? ''), $m) ? $m[0] : null;
            // the listing's town and its INE municipality («Puerto de Sagunto» is in Sagunt/Sagunto)
            $town = self::tokens($listing['municipio'] ?? null);
            $official = $town !== [] && $towns !== [] ? Places::official((string) $listing['municipio'], null, $cp, is_scalar($listing['provincia'] ?? null) ? (string) $listing['provincia'] : null)[0] : null;
            $town = [...$town, ...self::tokens($official['nombre'] ?? null)];
            $province = self::tokens($listing['provincia'] ?? null);
            if ($towns !== [] || $codes !== []) {
                if ($town === [] && $cp === null) {
                    return 'sin_ubicacion';
                }
                $inTown = array_intersect($towns, $town) !== [];
                $inCode = $cp !== null && collect($codes)->contains(fn (string $c): bool => $c !== '' && str_starts_with($cp, $c));
                if (! $inTown && ! $inCode) {
                    return 'zona';
                }
            }
            if ($provinces !== []) {
                if ($province === [] && $towns === [] && $codes === []) {
                    return 'sin_ubicacion';
                }
                if ($province !== [] && array_intersect($provinces, $province) === []) {
                    return 'zona';
                }
            }
        }

        $operations = array_intersect($list('operaciones'), self::OPERATIONS);
        if ($operations !== [] && ! in_array(CollaboratorImports::operation((string) ($listing['operacion'] ?? '')), $operations, true)) {
            return 'operacion';
        }
        $types = array_intersect($list('tipos'), self::TYPES);
        if ($types !== [] && ! in_array(CollaboratorImports::type((string) ($listing['tipo'] ?? '')), $types, true)) {
            return 'tipo';
        }
        $min = CollaboratorImports::number($scope['precio_min'] ?? null);
        $max = CollaboratorImports::number($scope['precio_max'] ?? null);
        if ($min !== null || $max !== null) {
            $price = CollaboratorImports::number($listing['precio'] ?? null);
            if ($price === null || ($min !== null && $price < $min) || ($max !== null && $price > $max)) {
                return 'precio';
            }
        }

        return null;
    }

    /** True when the scope limits anything. @param array<string, mixed>|null $scope */
    public static function isSet(?array $scope): bool
    {
        return collect($scope ?? [])->contains(fn ($v): bool => filled($v));
    }

    /** «Sagunto/Sagunt», «Sagunto (Valencia)», «València - Valencia» → every name it carries, normalised. @return list<string> */
    private static function tokens(mixed $value): array
    {
        if (! is_scalar($value) || trim((string) $value) === '') {
            return [];
        }
        $whole = self::norm((string) $value);
        $parts = array_map(self::norm(...), preg_split('~\s*[/,()]\s*|\s+-\s+~', (string) $value) ?: []);

        return array_values(array_unique(array_filter([$whole, ...$parts])));
    }

    private static function norm(string $value): string
    {
        return trim((string) preg_replace('/\s+/', ' ', (string) preg_replace("/[^a-z0-9\\/ ]/", ' ', Str::lower(Str::ascii($value)))));
    }
}
