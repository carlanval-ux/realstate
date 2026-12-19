<?php

declare(strict_types=1);

namespace App\Intelligence\Studies;

use App\Intelligence\Data\Contracts\Provenance;
use App\Intelligence\Data\Models\Listing;
use App\Intelligence\Data\Models\Source;
use App\Intelligence\Data\Models\StudyItem;
use App\Intelligence\Data\Models\Transaction;
use App\Intelligence\IntelligenceAccess;
use App\Models\User;
use DomainException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Comparables a salesperson adds by hand while no provider is contracted (#188, owner 19/12/2026): price, surface (built
 * or useful), date, source and link. An offer is a Listing, a closed sale a Transaction with its evidence (a withdrawn
 * ad is never a sale). Both are «observado», source CLARTO, marked `alta = manual`, and belong to the team: reused by
 * all its studies, never seen by another team.
 */
final class ManualComparables
{
    public const KINDS = ['oferta', 'cierre'];

    /** What may prove a closing typed by hand (Transaction::EVIDENCE without the provider's). */
    public const EVIDENCE = ['escritura', 'notarial', 'registral', 'cierre_clarto'];

    /** State of repair, as the valuation engine (block 3) names it. */
    public const CONDITIONS = ['a_reformar', 'buen_estado', 'reformado', 'obra_nueva'];

    /** Two comparables closer than this, with a similar surface and the same floor, may be the same home. */
    private const NEAR_METRES = 30;

    private const SURFACE_GAP = 0.05;

    /** @param array<string, mixed> $data the quick form */
    public static function create(array $data, int|string $teamId, User $user): Model
    {
        StudyFlow::authorize($user, $teamId, IntelligenceAccess::COMPARABLES);
        $source = Source::key('clarto') ?? throw new DomainException(__('inteligencia_pantallas.comparables.sin_fuente'));
        $kind = in_array($data['tipo'] ?? null, self::KINDS, true) ? $data['tipo'] : throw new DomainException(__('inteligencia_pantallas.comparables.tipo'));
        $surface = (float) ($data['superficie'] ?? 0);
        $surfaceType = ($data['superficie_tipo'] ?? 'construida') === 'util' ? 'util' : 'construida';
        if ((float) ($data['precio'] ?? 0) <= 0 || $surface <= 0 || blank($data['fecha'] ?? null) || blank($data['fuente'] ?? null)) {
            throw new DomainException(__('inteligencia_pantallas.comparables.obligatorios'));
        }
        [$lat, $lng] = self::coordinates($data);
        $origin = $kind === 'oferta' ? 'anuncio' : ($data['evidencia'] === 'escritura' ? 'escritura' : 'declarado');
        $common = [
            'team_id' => $teamId, 'source_id' => $source->getKey(), 'operacion' => ($data['operacion'] ?? 'venta') === 'alquiler' ? 'alquiler' : 'venta',
            'tipologia' => $data['tipologia'] ?? null, 'precio' => (float) $data['precio'],
            "superficie_{$surfaceType}" => $surface, "superficie_{$surfaceType}_origen" => $origin,
            'referencia_catastral' => filled($data['referencia_catastral'] ?? null) ? strtoupper(str_replace(' ', '', (string) $data['referencia_catastral'])) : null,
            'codigo_postal' => $data['codigo_postal'] ?? null, 'municipio_ine' => $data['municipio_ine'] ?? null, 'lat' => $lat, 'lng' => $lng,
            'procedencia' => Provenance::Observado, 'obtenido_en' => now(), 'licencia' => $source->licencia, 'simulado' => false,
        ];
        $attributes = array_filter([
            'alta' => 'manual', 'fuente' => (string) $data['fuente'], 'enlace' => $data['enlace'] ?? null, 'nota' => $data['nota'] ?? null, 'user_id' => $user->getKey(),
            // Same keys the valuation engine (block 3) reads from `atributos`.
            'conservacion' => in_array($data['conservacion'] ?? null, self::CONDITIONS, true) ? $data['conservacion'] : null,
            'ano_construccion' => self::int($data['ano_construccion'] ?? null),
        ], fn ($v): bool => $v !== null && $v !== '');
        $features = ['dormitorios' => self::int($data['dormitorios'] ?? null), 'banos' => self::int($data['banos'] ?? null),
            'planta' => filled($data['planta'] ?? null) ? (string) $data['planta'] : null, 'ascensor' => isset($data['ascensor']) && $data['ascensor'] !== '' ? $data['ascensor'] === 'si' : null];

        if ($kind === 'oferta') {
            return Listing::query()->create($common + $features + [
                'estado' => 'activo', 'direccion' => $data['direccion'] ?? null, 'distrito' => $data['distrito'] ?? null, 'barrio' => $data['barrio'] ?? null,
                'publicado_en' => $data['fecha'], 'atributos' => $attributes,
            ]);
        }
        if (! in_array($data['evidencia'] ?? null, self::EVIDENCE, true)) {
            throw new DomainException(__('inteligencia_pantallas.comparables.evidencia'));
        }

        return Transaction::query()->create($common + [
            'origen' => 'clarto', 'evidencia' => $data['evidencia'], 'fecha_cierre' => $data['fecha'],
            'atributos' => $attributes + array_filter($features + ['direccion' => $data['direccion'] ?? null, 'distrito' => $data['distrito'] ?? null, 'barrio' => $data['barrio'] ?? null],
                fn ($v): bool => $v !== null && $v !== ''),
        ]);
    }

    /**
     * Possible duplicates of what is being typed, in the team and the shared data: same cadastral reference, or the same
     * spot (NEAR_METRES) with a similar surface and the same floor.
     *
     * @param  array<string, mixed>  $data
     * @return Collection<int, Model>
     */
    public static function duplicates(array $data, int|string $teamId): Collection
    {
        $reference = strtoupper(str_replace(' ', '', (string) ($data['referencia_catastral'] ?? '')));
        [$lat, $lng] = self::coordinates($data);
        $surface = (float) ($data['superficie'] ?? 0);
        if ($reference === '' && ($lat === null || $surface <= 0)) {
            return collect();
        }
        $found = collect();
        foreach ([Listing::class, Transaction::class] as $model) {
            $query = $model::query()->where(fn ($q) => $q->whereNull('team_id')->orWhere('team_id', $teamId));
            $query->where(function ($q) use ($reference, $lat, $lng): void {
                if ($reference !== '') {
                    $q->orWhere('referencia_catastral', $reference);
                }
                if ($lat !== null && $lng !== null) {
                    $d = 0.0005;   // ≈ 55 m: narrowed in PHP
                    $q->orWhere(fn ($b) => $b->whereBetween('lat', [$lat - $d, $lat + $d])->whereBetween('lng', [$lng - $d, $lng + $d]));
                }
            });
            foreach ($query->limit(50)->get() as $row) {
                $sameReference = $reference !== '' && $row->referencia_catastral === $reference;
                $rowSurface = (float) ($row->superficie_construida ?? $row->superficie_util ?? 0);
                $rowFloor = $row->getAttribute('planta') ?? data_get($row->atributos, 'planta');
                $samePlace = $lat !== null && $row->lat !== null && MarketArea::distance($lat, $lng, (float) $row->lat, (float) $row->lng) <= self::NEAR_METRES
                    && $surface > 0 && $rowSurface > 0 && abs($rowSurface - $surface) / $surface <= self::SURFACE_GAP
                    && (blank($data['planta'] ?? null) || blank($rowFloor) || (string) $rowFloor === (string) $data['planta']);
                if ($sameReference || $samePlace) {
                    $found->push($row);
                }
            }
        }

        return $found;
    }

    /** A manual comparable may be deleted by whoever added it or a validator, and only if no study uses it. */
    public static function canDelete(Model $row, ?User $user): bool
    {
        if ($user === null || data_get($row->atributos, 'alta') !== 'manual') {
            return false;
        }
        $mine = (string) data_get($row->atributos, 'user_id') === (string) $user->getKey();
        $used = StudyItem::query()->where($row instanceof Listing ? 'listing_id' : 'transaction_id', $row->getKey())->exists();

        return ! $used && ($mine || IntelligenceAccess::allows($user, $row->team_id, IntelligenceAccess::VALIDATE));
    }

    /**
     * Coordinates typed as «39.4627, -0.3741» (copied from Google Maps) or chosen on the map.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: ?float, 1: ?float}
     */
    public static function coordinates(array $data): array
    {
        if (is_numeric($data['lat'] ?? null) && is_numeric($data['lng'] ?? null)) {
            return [(float) $data['lat'], (float) $data['lng']];
        }
        if (preg_match('/^\s*(-?\d{1,2}(?:\.\d+)?)\s*[,;\s]\s*(-?\d{1,3}(?:\.\d+)?)\s*$/', (string) ($data['coordenadas'] ?? ''), $m)
            && abs((float) $m[1]) <= 90 && abs((float) $m[2]) <= 180) {
            return [(float) $m[1], (float) $m[2]];
        }

        return [null, null];
    }

    private static function int(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }
}
