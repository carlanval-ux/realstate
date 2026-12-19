<?php

declare(strict_types=1);

namespace App\Intelligence\Data\Providers;

use App\Intelligence\Data\Contracts\MarketIndicatorSource;
use App\Intelligence\Data\Contracts\MarketQuery;
use App\Intelligence\Data\Contracts\Observation;
use App\Intelligence\Data\Contracts\ProviderMode;
use App\Intelligence\Data\Models\Indicator;
use App\Intelligence\Data\Models\Source;
use App\Valuations\Provinces;
use Illuminate\Database\Eloquent\Builder;

/**
 * Official series already loaded into clarto_ii_indicators by `clarto:inteligencia-oficiales` (#185): one instance per
 * source key — mivau (valor tasado per municipality, by age, and per province), ine (IPV per autonomous community) and
 * registradores (sales per province). For a query's municipality it answers its own series, its province's and its
 * autonomous community's, every period loaded (the evolution), each with its scope, period, sample and licence.
 */
final readonly class OfficialSeries implements MarketIndicatorSource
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
        $rows = $this->rows();

        return $rows->exists()
            ? sprintf('%d series cargadas; último periodo %s.', $rows->count(), $rows->max('periodo'))
            : 'Sin series cargadas: ejecuta «php artisan clarto:inteligencia-oficiales».';
    }

    /** @return list<Observation> */
    public function indicators(MarketQuery $query, ProviderMode $mode): array
    {
        $ine = $query->municipioIne;
        if ($ine === null || ! preg_match('/^\d{5}$/', $ine)) {
            return [];
        }
        $province = substr($ine, 0, 2);
        $scopes = array_filter(['municipio' => $ine, 'provincia' => $province, 'ccaa' => Provinces::ccaa($province)]);

        return $this->rows()
            ->where(fn (Builder $q) => collect($scopes)->each(fn (string $code, string $scope) => $q->orWhere(fn (Builder $q) => $q->where('ambito', $scope)->where('ambito_codigo', $code))))
            ->orderBy('indicador')->orderBy('ambito')->orderBy('periodo')->get()
            ->map(fn (Indicator $i): Observation => new Observation($this->key, Observation::INDICATOR, $i->procedencia, $i->obtenido_en,
                $i->only(['indicador', 'ambito', 'ambito_codigo', 'periodo', 'valor', 'unidad', 'muestra', 'metodologia']), (string) $i->getKey(), $i->licencia))
            ->all();
    }

    /** @return Builder<Indicator> shared (team_id NULL) rows of this source */
    private function rows(): Builder
    {
        return Indicator::query()->whereNull('team_id')->where('source_id', Source::key($this->key)?->id);
    }
}
