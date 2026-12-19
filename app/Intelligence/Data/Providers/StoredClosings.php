<?php

declare(strict_types=1);

namespace App\Intelligence\Data\Providers;

use App\Intelligence\Data\Contracts\ClosedTransactionSource;
use App\Intelligence\Data\Contracts\MarketQuery;
use App\Intelligence\Data\Contracts\Observation;
use App\Intelligence\Data\Contracts\ProviderMode;
use App\Intelligence\Data\Models\Source;
use App\Intelligence\Data\Models\Transaction;

/**
 * The closings already stored in clarto_ii_transactions for one source, as a ClosedTransactionSource: the MVI witnesses
 * a team imported (#219) and, through ClartoInventory, CLARTO's own closings (#187). They reach comparables and studies
 * as kind transaction, each with its provenance, licence and citation.
 *
 * Per company like ClartoInventory: the query must carry filtros['team_id']; it sees its team's rows and shared ones
 * (team_id NULL). Filters: operacion, tipologia, municipioIne, codigoPostal, desde/hasta (closing date), lat/lng/radio
 * and filtros superficie_min/max, precio_min/max.
 *
 * ponytail: the radius is filtered in PHP and a row without coordinates is left out of a radius search; a spatial
 * index if the table grows.
 */
final readonly class StoredClosings implements ClosedTransactionSource
{
    public function __construct(private string $key) {}

    public function key(): string
    {
        return $this->key;
    }

    public function isPaid(): bool
    {
        return false;
    }

    public function cost(string $capability): float
    {
        return 0.0;
    }

    public function ping(ProviderMode $mode): string
    {
        $source = Source::key($this->key);
        $count = $source === null ? 0 : Transaction::query()->where('source_id', $source->getKey())->count();

        return $count === 0
            ? ($this->key === MviImport::SOURCE ? 'Sin testigos del MVI: importa el fichero de una consulta con «php artisan clarto:inteligencia-mvi-importar».' : 'Sin cierres guardados.')
            : sprintf('%d cierres guardados; el último, del %s.', $count, Transaction::query()->where('source_id', $source?->getKey())->max('fecha_cierre'));
    }

    /** @return list<Observation> */
    public function closedTransactions(MarketQuery $query, ProviderMode $mode): array
    {
        $team = $query->filtros['team_id'] ?? null;
        $source = Source::key($this->key);
        if (! is_numeric($team) || $source === null) {
            return [];
        }
        $f = $query->filtros;
        $rows = Transaction::query()->where('source_id', $source->getKey())
            ->where(fn ($q) => $q->where('team_id', $team)->orWhereNull('team_id'))
            ->where('operacion', $query->operacion)
            ->when($query->tipologia !== null, fn ($q) => $q->where('tipologia', $query->tipologia))
            ->when($query->municipioIne !== null, fn ($q) => $q->where('municipio_ine', $query->municipioIne))
            ->when($query->codigoPostal !== null, fn ($q) => $q->where('codigo_postal', $query->codigoPostal))
            ->when($query->desde !== null, fn ($q) => $q->whereDate('fecha_cierre', '>=', $query->desde))
            ->when($query->hasta !== null, fn ($q) => $q->whereDate('fecha_cierre', '<=', $query->hasta))
            ->when(is_numeric($f['superficie_min'] ?? null), fn ($q) => $q->where('superficie_construida', '>=', $f['superficie_min']))
            ->when(is_numeric($f['superficie_max'] ?? null), fn ($q) => $q->where('superficie_construida', '<=', $f['superficie_max']))
            ->when(is_numeric($f['precio_min'] ?? null), fn ($q) => $q->where('precio', '>=', $f['precio_min']))
            ->when(is_numeric($f['precio_max'] ?? null), fn ($q) => $q->where('precio', '<=', $f['precio_max']))
            ->orderBy('fecha_cierre')->orderBy('id')->get();

        $out = [];
        foreach ($rows as $t) {
            if ($query->lat !== null && $query->lng !== null && $query->radioMetros !== null
                && ($t->lat === null || self::metres($query->lat, $query->lng, (float) $t->lat, (float) $t->lng) > $query->radioMetros)) {
                continue;
            }
            $out[] = new Observation($this->key, Observation::TRANSACTION, $t->procedencia, $t->obtenido_en, [
                ...(array) $t->atributos,
                ...$t->only(['team_id', 'origen', 'evidencia', 'property_id', 'deal_closing_id', 'operacion', 'tipologia', 'superficie_construida_origen',
                    'superficie_util_origen', 'superficie_catastral_origen', 'referencia_catastral', 'codigo_postal', 'municipio_ine']),
                'transaction_id' => $t->getKey(),
                'precio' => (float) $t->precio,
                'fecha_cierre' => $t->fecha_cierre?->toDateString(),
                'superficie_construida' => $t->superficie_construida === null ? null : (float) $t->superficie_construida,
                'superficie_util' => $t->superficie_util === null ? null : (float) $t->superficie_util,
                'superficie_catastral' => $t->superficie_catastral === null ? null : (float) $t->superficie_catastral,
                'lat' => $t->lat === null ? null : (float) $t->lat,
                'lng' => $t->lng === null ? null : (float) $t->lng,
            ], $t->id_externo ?? (string) $t->getKey(), $t->licencia, (bool) $t->simulado, $t->conservar_hasta);
        }

        return $out;
    }

    private static function metres(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $a = sin(deg2rad($lat2 - $lat1) / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin(deg2rad($lng2 - $lng1) / 2) ** 2;

        return 12742000 * asin(min(1.0, sqrt($a)));
    }
}
