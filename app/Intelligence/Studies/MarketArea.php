<?php

declare(strict_types=1);

namespace App\Intelligence\Studies;

use App\Intelligence\Data\Contracts\MarketQuery;
use App\Intelligence\Data\Providers\OfficialAreas;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * The market of a study (#191, docs/clarto/inteligencia-inmobiliaria.md §5 area 1, D7): how it is delimited (INE
 * municipality, postcode, district, neighbourhood, address + radius or a polygon drawn on the map) and filtered (type
 * and features). It turns the study's `definicion` into the data engine's MarketQuery and decides, in PHP, whether a
 * stored listing or closed sale belongs to it (D7: no spatial extension in the database).
 *
 * definicion = [operacion, tipologia, ambito, municipio_ine, municipio, codigo_postal, distrito, barrio, direccion,
 *               zona => [lat, lng, radio_m, poligono => list<[lat, lng]>], filtros => [...], sujeto => [...]]
 */
final class MarketArea
{
    public const SCOPES = ['municipio', 'codigo_postal', 'distrito', 'barrio', 'radio', 'poligono'];

    public const TYPES = ['piso', 'atico', 'duplex', 'estudio', 'bajo', 'casa', 'chalet', 'local', 'garaje', 'trastero', 'solar', 'edificio'];

    /** Default radius around an address when none is given (metres). */
    public const DEFAULT_RADIUS = 500;

    public const MAX_RADIUS = 20000;

    /**
     * Local spellings of the same place (Valencian and Castilian), so a comparable typed either way matches.
     * ponytail: a hand list for the priority zones; replace with the official neighbourhood layer when it is loaded.
     */
    private const ALIASES = [
        'ruzafa' => 'russafa',
        'puerto de sagunto' => 'port de sagunt',
        'puerto de sagunt' => 'port de sagunt',
        'sagunto' => 'sagunt',
        'grao de gandia' => 'grau de gandia',
        'playa de gandia' => 'platja de gandia',
        'ensanche' => 'eixample',
        'ciutat vella' => 'ciutat vella',
    ];

    /** @param array<string, mixed> $definition */
    public static function query(array $definition): MarketQuery
    {
        $zone = (array) ($definition['zona'] ?? []);
        $scope = $definition['ambito'] ?? null;
        $polygon = $scope === 'poligono' ? self::geoJson((array) ($zone['poligono'] ?? [])) : null;

        return new MarketQuery(
            operacion: (string) ($definition['operacion'] ?? 'venta'),
            tipologia: self::filled($definition['tipologia'] ?? null),
            municipioIne: self::filled($definition['municipio_ine'] ?? null),
            codigoPostal: self::filled($definition['codigo_postal'] ?? null),
            distrito: self::filled($definition['distrito'] ?? null),
            barrio: self::filled($definition['barrio'] ?? null),
            direccion: self::filled($definition['direccion'] ?? null),
            lat: is_numeric($zone['lat'] ?? null) ? (float) $zone['lat'] : null,
            lng: is_numeric($zone['lng'] ?? null) ? (float) $zone['lng'] : null,
            radioMetros: $scope === 'radio' ? self::radius($definition) : null,
            poligono: $polygon,
            referenciaCatastral: self::filled($definition['sujeto']['referencia_catastral'] ?? null),
            filtros: array_filter((array) ($definition['filtros'] ?? []), fn ($v): bool => $v !== null && $v !== ''),
            sujeto: (array) ($definition['sujeto'] ?? []),
            desde: self::filled($definition['filtros']['desde'] ?? null),
        );
    }

    /**
     * What is missing for the chosen scope to be usable, as a translated message, or null when it is complete.
     *
     * @param  array<string, mixed>  $definition
     */
    public static function problem(array $definition): ?string
    {
        $zone = (array) ($definition['zona'] ?? []);
        $hasPoint = is_numeric($zone['lat'] ?? null) && is_numeric($zone['lng'] ?? null);

        return match ($definition['ambito'] ?? null) {
            'municipio' => blank($definition['municipio_ine'] ?? null) ? __('inteligencia_pantallas.mercado.falta.municipio') : null,
            'codigo_postal' => ! preg_match('/^\d{5}$/', (string) ($definition['codigo_postal'] ?? '')) ? __('inteligencia_pantallas.mercado.falta.codigo_postal') : null,
            'distrito', 'barrio' => blank($definition['municipio_ine'] ?? null) || blank($definition[$definition['ambito']] ?? null)
                ? __('inteligencia_pantallas.mercado.falta.'.$definition['ambito']) : null,
            'radio' => ! $hasPoint ? __('inteligencia_pantallas.mercado.falta.punto') : null,
            'poligono' => count((array) ($zone['poligono'] ?? [])) < 3 ? __('inteligencia_pantallas.mercado.falta.poligono') : null,
            default => __('inteligencia_pantallas.mercado.falta.ambito'),
        };
    }

    /**
     * Does a stored listing or closed sale belong to this market (scope, type and filters)?
     *
     * @param  array<string, mixed>  $definition
     */
    public static function contains(array $definition, Model $row): bool
    {
        if (($row->getAttribute('operacion') ?? 'venta') !== ($definition['operacion'] ?? 'venta')) {
            return false;
        }
        if (filled($definition['tipologia'] ?? null) && self::value($row, 'tipologia') !== $definition['tipologia']) {
            return false;
        }

        return self::inScope($definition, $row) && self::passesFilters((array) ($definition['filtros'] ?? []), $row);
    }

    /**
     * Narrows a query of clarto_ii_listings or clarto_ii_transactions in SQL (municipality, postcode or the bounding box of
     * the radius or polygon); contains() decides the rest in PHP.
     *
     * @param  array<string, mixed>  $definition
     */
    public static function prefilter(Builder $query, array $definition): Builder
    {
        $zone = (array) ($definition['zona'] ?? []);
        $query->where('operacion', (string) ($definition['operacion'] ?? 'venta'));
        $box = function (float $south, float $north, float $west, float $east) use ($query): void {
            $query->whereBetween('lat', [$south, $north])->whereBetween('lng', [$west, $east]);
        };

        switch ($definition['ambito'] ?? null) {
            case 'municipio':
            case 'distrito':
            case 'barrio':
                $query->where('municipio_ine', (string) ($definition['municipio_ine'] ?? ''));
                break;
            case 'codigo_postal':
                $query->where('codigo_postal', (string) ($definition['codigo_postal'] ?? ''));
                break;
            case 'radio':
                if (is_numeric($zone['lat'] ?? null) && is_numeric($zone['lng'] ?? null)) {
                    $dLat = self::radius($definition) / 111320;
                    $dLng = $dLat / max(0.01, cos(deg2rad((float) $zone['lat'])));
                    $box((float) $zone['lat'] - $dLat, (float) $zone['lat'] + $dLat, (float) $zone['lng'] - $dLng, (float) $zone['lng'] + $dLng);
                }
                break;
            case 'poligono':
                $points = array_filter((array) ($zone['poligono'] ?? []), fn ($p): bool => is_array($p) && is_numeric($p[0] ?? null) && is_numeric($p[1] ?? null));
                if (count($points) >= 3) {
                    $lats = array_map(fn (array $p): float => (float) $p[0], $points);
                    $lngs = array_map(fn (array $p): float => (float) $p[1], $points);
                    $box(min($lats), max($lats), min($lngs), max($lngs));
                }
                break;
        }

        return $query;
    }

    /** @param array<string, mixed> $definition */
    private static function inScope(array $definition, Model $row): bool
    {
        $zone = (array) ($definition['zona'] ?? []);
        $lat = self::number($row, 'lat');
        $lng = self::number($row, 'lng');
        $sameTown = fn (): bool => filled($definition['municipio_ine'] ?? null) && self::value($row, 'municipio_ine') === $definition['municipio_ine'];

        return match ($definition['ambito'] ?? null) {
            'municipio' => $sameTown(),
            'codigo_postal' => self::value($row, 'codigo_postal') === (string) ($definition['codigo_postal'] ?? ''),
            // The official polygon decides when there is one for that place and the row has its point (#220); else the names.
            'distrito', 'barrio' => $sameTown() && (($lat !== null && $lng !== null
                ? OfficialAreas::contains((string) $definition['municipio_ine'], $definition['ambito'], (string) ($definition[$definition['ambito']] ?? ''), $lat, $lng) : null)
                ?? self::place((string) self::value($row, $definition['ambito'])) === self::place((string) ($definition[$definition['ambito']] ?? ''))),
            'radio' => $lat !== null && $lng !== null && is_numeric($zone['lat'] ?? null) && is_numeric($zone['lng'] ?? null)
                && self::distance((float) $zone['lat'], (float) $zone['lng'], $lat, $lng) <= self::radius($definition),
            'poligono' => $lat !== null && $lng !== null && self::inPolygon($lat, $lng, (array) ($zone['poligono'] ?? [])),
            default => false,
        };
    }

    /**
     * A filter only rejects what is known not to fit: a comparable typed by hand with price, surface, date and source
     * alone (#188) is not left out because its rooms or lift are unknown. Surface and price are always known.
     *
     * @param  array<string, mixed>  $filters
     */
    private static function passesFilters(array $filters, Model $row): bool
    {
        $surface = self::number($row, 'superficie_construida') ?? self::number($row, 'superficie_util');
        $rooms = self::number($row, 'dormitorios');
        $baths = self::number($row, 'banos');
        $lift = self::value($row, 'ascensor');
        $date = self::value($row, $row->getAttribute('fecha_cierre') !== null ? 'fecha_cierre' : 'publicado_en') ?? $row->getAttribute('obtenido_en');
        $checks = [
            'dormitorios_min' => fn ($v): bool => $rooms === null || $rooms >= (float) $v,
            'dormitorios_max' => fn ($v): bool => $rooms === null || $rooms <= (float) $v,
            'banos_min' => fn ($v): bool => $baths === null || $baths >= (float) $v,
            'superficie_min' => fn ($v): bool => $surface !== null && $surface >= (float) $v,
            'superficie_max' => fn ($v): bool => $surface !== null && $surface <= (float) $v,
            'precio_max' => fn ($v): bool => ($n = self::number($row, 'precio')) !== null && $n <= (float) $v,
            'ascensor' => fn ($v): bool => $lift === null || (bool) $lift === ($v === 'si'),
            'desde' => fn ($v): bool => $date === null || substr((string) ($date instanceof \DateTimeInterface ? $date->format('Y-m-d') : $date), 0, 10) >= (string) $v,
        ];
        foreach ($checks as $key => $check) {
            $wanted = $filters[$key] ?? null;
            if ($wanted !== null && $wanted !== '' && ! $check($wanted)) {
                return false;
            }
        }

        return true;
    }

    /** Distance in metres between two points (haversine, as Property::scopeNearby). */
    public static function distance(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $rad = M_PI / 180;
        $a = sin(($lat2 - $lat1) * $rad / 2) ** 2 + cos($lat1 * $rad) * cos($lat2 * $rad) * sin(($lng2 - $lng1) * $rad / 2) ** 2;

        return 6371000 * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }

    /**
     * Point in polygon (ray casting). A point on an edge may fall either side: fine for a market, not for a boundary.
     *
     * @param  list<array{0: float|string, 1: float|string}>  $polygon  vertices [lat, lng]
     */
    public static function inPolygon(float $lat, float $lng, array $polygon): bool
    {
        $points = array_values(array_filter($polygon, fn ($p): bool => is_array($p) && is_numeric($p[0] ?? null) && is_numeric($p[1] ?? null)));
        if (count($points) < 3) {
            return false;
        }
        $inside = false;
        for ($i = 0, $j = count($points) - 1; $i < count($points); $j = $i++) {
            [$yi, $xi] = [(float) $points[$i][0], (float) $points[$i][1]];
            [$yj, $xj] = [(float) $points[$j][0], (float) $points[$j][1]];
            if (($yi > $lat) !== ($yj > $lat) && $lng < ($xj - $xi) * ($lat - $yi) / (($yj - $yi) ?: 1e-12) + $xi) {
                $inside = ! $inside;
            }
        }

        return $inside;
    }

    /**
     * @param  list<array{0: float|string, 1: float|string}>  $vertices  [lat, lng]
     * @return array{type: string, coordinates: list<list<list<float>>>}|null GeoJSON (lng, lat; closed ring)
     */
    public static function geoJson(array $vertices): ?array
    {
        $ring = array_values(array_map(fn (array $p): array => [(float) $p[1], (float) $p[0]], array_filter($vertices, fn ($p): bool => is_array($p) && is_numeric($p[0] ?? null) && is_numeric($p[1] ?? null))));
        if (count($ring) < 3) {
            return null;
        }
        $ring[] = $ring[0];

        return ['type' => 'Polygon', 'coordinates' => [$ring]];
    }

    /** @param array<string, mixed> $definition */
    public static function radius(array $definition): float
    {
        $radius = $definition['zona']['radio_m'] ?? null;

        return is_numeric($radius) && (float) $radius > 0 ? min((float) $radius, self::MAX_RADIUS) : self::DEFAULT_RADIUS;
    }

    /** «Ruzafa», «RUSSAFA » and «Russafa» are the same place. */
    public static function place(string $name): string
    {
        $key = trim((string) preg_replace('/\s+/', ' ', Str::lower(Str::ascii($name))));

        return self::ALIASES[$key] ?? $key;
    }

    /** A column of the row, else the same key in its `atributos` (closed sales keep district and rooms there). */
    private static function value(Model $row, string $key): mixed
    {
        return $row->getAttribute($key) ?? data_get($row->getAttribute('atributos'), $key);
    }

    private static function number(Model $row, string $key): ?float
    {
        $value = self::value($row, $key);

        return is_numeric($value) ? (float) $value : null;
    }

    private static function filled(mixed $value): ?string
    {
        return filled($value) ? (string) $value : null;
    }
}
