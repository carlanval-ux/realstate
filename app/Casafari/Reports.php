<?php

declare(strict_types=1);

namespace App\Casafari;

use App\Casafari\Models\Report;
use App\Intelligence\Studies\PropertySubject;
use App\Models\User;
use Illuminate\Support\Arr;
use Liberu\RealEstate\Properties\Models\Property;

/**
 * Property reports with CASAFARI's data: a home from its advert's link, one of our own homes against its comparables,
 * or the market of a place. Only the figures CASAFARI gives are kept, never the contacts published in the adverts, and
 * they are asking prices: not an official appraisal.
 */
final class Reports
{
    /** What may be compared with what: one group per search. */
    public const TYPES = [
        'vivienda' => ['apartment', 'studio', 'duplex', 'penthouse'],
        'casa' => ['house', 'townhouse', 'villa', 'chalet', 'country_house', 'bungalow', 'country_estate'],
        'local' => ['retail', 'office', 'other_commercial'],
    ];

    private const STUDY_TYPES = ['piso' => 'vivienda', 'atico' => 'vivienda', 'duplex' => 'vivienda', 'estudio' => 'vivienda', 'bajo' => 'vivienda',
        'casa' => 'casa', 'chalet' => 'casa', 'local' => 'local'];

    public static function fromLink(string $url, bool $valuation, int|string $teamId, User $user): Report
    {
        if (! preg_match('#^https?://[^\s/]+\.[^\s/]+/#i', trim($url))) {
            throw new CasafariException(__('casafari.errores.enlace'), 'enlace');
        }
        $found = Casafari::paid('resolver', ['url' => trim($url), 'country' => 'ES'], $teamId, $user);
        $id = (string) data_get($found, 'results.0.id');
        if ($id === '') {
            throw new CasafariException(__('casafari.errores.anuncio_no_encontrado'), 'anuncio_no_encontrado');
        }
        $home = Casafari::paid('inmueble', ['property_id' => $id, 'expand' => ['listings', 'history']], $teamId, $user);
        $data = ['enlace' => trim($url), 'inmueble' => self::home($home)];
        $title = implode(' · ', array_filter([__('casafari.tipos.'.($home['type'] ?? 'otro')) === 'casafari.tipos.'.($home['type'] ?? 'otro') ? ($home['type'] ?? null) : __('casafari.tipos.'.$home['type']),
            data_get($home, 'address') ?: data_get($home, 'location.name'), is_numeric($m = $home['total_area_sqm'] ?? $home['living_area_sqm'] ?? null) ? round((float) $m).' m²' : null]));
        $tokens = Casafari::cost('resolver', 'inmueble');

        if ($valuation) {
            $group = collect(self::TYPES)->search(fn (array $types): bool => in_array($home['type'] ?? '', $types, true));
            $lat = data_get($home, 'location.coordinates.lat');
            $lng = data_get($home, 'location.coordinates.lon');
            if ($group === false || ! is_numeric($lat) || ! is_numeric($lng)) {
                $data['valoracion_motivo'] = __('casafari.errores.sin_valoracion');
            } else {
                // What was already paid for is not lost if the second step fails: the report says why it has no valuation.
                try {
                    $data['valoracion'] = self::comparables($group, (float) $lat, (float) $lng, ($home['operation'] ?? 'sale') === 'rent' ? 'rent' : 'sale',
                        self::whole($home['total_area_sqm'] ?? $home['living_area_sqm'] ?? null), self::whole($home['bedrooms'] ?? null), self::whole($home['bathrooms'] ?? null), $teamId, $user);
                    $tokens += Casafari::cost('comparables');
                } catch (CasafariException $e) {
                    $data['valoracion_motivo'] = $e->getMessage();
                }
            }
        }

        return self::save('anuncio', $title ?: trim($url), $data, $tokens, $teamId, $user);
    }

    public static function fromProperty(Property $property, User $user): Report
    {
        $study = PropertySubject::definition($property);
        $group = self::STUDY_TYPES[(string) $study['tipologia']] ?? null;
        if ($group === null) {
            throw new CasafariException(__('casafari.errores.tipo_no_comparable'), 'tipo_no_comparable');
        }
        if (! is_numeric($property->latitude) || ! is_numeric($property->longitude)) {
            throw new CasafariException(__('casafari.errores.sin_ubicacion'), 'sin_ubicacion');
        }
        $own = $study['sujeto'];
        $area = self::whole($own['superficie_construida'] ?? $own['superficie_util'] ?? null);
        if ($group === 'local' && $area === null) {
            throw new CasafariException(__('casafari.errores.sin_superficie'), 'sin_superficie');
        }
        $valuation = self::comparables($group, (float) $property->latitude, (float) $property->longitude, $study['operacion'] === 'venta' ? 'sale' : 'rent',
            $area, self::whole($own['dormitorios'] ?? null), self::whole($own['banos'] ?? null), $property->team_id, $user);

        return self::save('cartera', implode(' · ', array_filter([$own['referencia'] ?? null, $property->title])), [
            'property_id' => $property->getKey(),
            'propio' => Arr::only($own, ['referencia', 'precio', 'superficie_construida', 'superficie_util', 'dormitorios', 'banos']) + ['direccion' => $property->address],
            'valoracion' => $valuation,
        ], Casafari::cost('comparables'), $property->team_id, $user);
    }

    /** The market of a place: a year of prices per m², how prices spread and how long homes take to leave the market. */
    public static function fromPlace(int $locationId, string $name, string $operation, string $group, int|string $teamId, User $user): Report
    {
        $filter = ['type_group' => $group === 'casa' ? 'house' : 'apartment', 'business_type' => $operation === 'rent' ? 'rent' : 'sale', 'custom_location_boundary' => ['location_ids' => [$locationId]]];
        $year = ['min' => now()->subYear()->startOfMonth()->toDateString(), 'max' => now()->toDateString()];
        $data = ['zona' => $name, 'operacion' => $filter['business_type'], 'grupo' => $group];
        $tokens = 0;
        foreach ([
            'evolucion' => ['alias' => mb_substr($name, 0, 80), 'data_point' => 'avg_price_psqm', 'date_interval' => 'month', 'date_range' => $year],
            'precios' => [],
            'tiempos' => ['date_range' => $year],
        ] as $operationName => $extra) {
            // What was already paid for is kept if a later step fails.
            try {
                $answer = Casafari::paid($operationName, ['request_data' => $filter + $extra], $teamId, $user);
                $data[$operationName] = $answer['result'] ?? $answer;
                $tokens += Casafari::cost($operationName);
            } catch (CasafariException $e) {
                if ($tokens === 0) {
                    throw $e;
                }
                $data['faltan'][$operationName] = $e->getMessage();
            }
        }

        return self::save('zona', $name.' · '.__('casafari.grupos.'.$group).' · '.__('casafari.operaciones.'.$filter['business_type']), $data, $tokens, $teamId, $user);
    }

    /** @return array<string, mixed> estimated prices, statistics and the comparables behind them */
    private static function comparables(string $group, float $lat, float $lng, string $operation, ?int $area, ?int $bedrooms, ?int $bathrooms, int|string $teamId, User $user): array
    {
        $answer = Casafari::paid('comparables', array_filter([
            'comparables_count' => 10, 'operation' => $operation, 'comparables_types' => self::TYPES[$group],
            'location_boundary' => ['circle' => ['distance' => 1, 'target_point' => ['coordinates' => ['latitude' => $lat, 'longitude' => $lng]]]],
            'total_area' => $area !== null && $area >= 5 ? $area : null, 'bedrooms' => $bedrooms, 'bathrooms' => $bathrooms ?: null,
        ], fn ($v): bool => $v !== null), $teamId, $user);
        $side = $operation === 'rent' ? 'rent' : 'sale';

        return [
            'operacion' => $operation,
            'precios' => (array) ($answer['estimated_prices'] ?? []),
            'estadisticas' => (array) ($answer['statistics'] ?? []),
            'comparables' => collect($answer['results'] ?? [])->map(fn (array $c): array => [
                'direccion' => $c['address'] ?? data_get($c, 'location.name'), 'enlace' => $c['property_url'] ?? null, 'distancia_km' => $c['distance'] ?? null,
                'superficie' => $c['total_area'] ?? null, 'dormitorios' => $c['bedrooms'] ?? null, 'banos' => $c['bathrooms'] ?? null,
                'precio' => $c["{$side}_price"] ?? null, 'precio_m2' => $c["{$side}_price_per_sqm"] ?? null, 'estado' => $c["{$side}_status"] ?? null,
                'dias' => data_get($c, "{$side}_time_on_market.days_on_market"),
            ])->all(),
        ];
    }

    /**
     * The home without the contacts its adverts publish.
     *
     * @param  array<string, mixed>  $home
     * @return array<string, mixed>
     */
    private static function home(array $home): array
    {
        return Arr::only($home, ['id', 'type', 'operation', 'price', 'bedrooms', 'bathrooms', 'living_area_sqm', 'total_area_sqm', 'plot_area_sqm', 'construction_year',
            'energy_rating', 'condition', 'features', 'address', 'location', 'first_seen', 'status', 'market_value', 'days_on_market']) + [
                'anuncios' => collect($home['listings'] ?? $home['sources'] ?? [])->map(fn (array $l): array => ['fuente' => $l['source'] ?? $l['source_name'] ?? $l['name'] ?? null,
                    'agencia' => is_string($l['agency'] ?? null) ? $l['agency'] : null, 'enlace' => $l['url'] ?? null, 'precio' => data_get($l, 'price.amount'), 'estado' => $l['status'] ?? null, 'desde' => $l['first_seen'] ?? null])->all(),
                'historial' => collect($home['history'] ?? [])->map(fn (array $h): array => Arr::only($h, ['date', 'event', 'action', 'old_value', 'new_value', 'source']))->all(),
            ];
    }

    private static function whole(mixed $value): ?int
    {
        return is_numeric($value) && (float) $value >= 0 ? (int) round((float) $value) : null;
    }

    /** @param array<string, mixed> $data */
    private static function save(string $type, string $title, array $data, int $tokens, int|string $teamId, User $user): Report
    {
        return Report::query()->create(['team_id' => $teamId, 'user_id' => $user->getKey(), 'tipo' => $type, 'titulo' => mb_substr($title, 0, 300), 'datos' => $data, 'tokens' => $tokens]);
    }
}
