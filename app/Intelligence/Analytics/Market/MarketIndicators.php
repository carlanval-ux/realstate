<?php

declare(strict_types=1);

namespace App\Intelligence\Analytics\Market;

use App\Intelligence\Data\Contracts\Provenance;
use DateTimeImmutable;

/**
 * Market indicators of a delimited area, each with its methodological sheet (IndicatorSheet), computed only on the
 * data that exists: active offers and closings already filtered to the area by the caller (block 4 / data engine),
 * plus the official series of clarto_ii_indicators. Deterministic.
 *
 * Before computing: samples that are not market data (estimated, projected), dated after the calculation date or
 * without price are left out, and duplicates are removed (Duplicates; a closing beats an offer of the same property).
 * Offers count only while active; a withdrawn listing is never a sale. Every exclusion is counted in the sheet's notes.
 *
 * Minimum sample: 5 for means and medians, 10 for percentiles and the distribution. Reliability by sample size:
 * alta ≥ 30, media ≥ 10, baja ≥ 5. Indicators that need a dated history of new listings, withdrawals and closings
 * (time on market, months of inventory, asking vs closing gap, sales / new listings ratio) answer «requiere fuente»
 * until that history exists: there are no paid data APIs (owner's decision), so it will come from CLARTO's own
 * history and direct sources.
 */
final class MarketIndicators
{
    public const VERSION = 'mercado-1.0.0';

    public const MIN_CENTRAL = 5;

    public const MIN_SPREAD = 10;

    public const PERCENTILES = [10, 25, 50, 75, 90];

    public const BINS = 8;

    /**
     * @param  list<MarketSample>  $samples
     * @param  list<OfficialPoint>  $official
     * @return array<string, IndicatorSheet>
     */
    public function compute(array $samples, array $official, DateTimeImmutable $date): array
    {
        $date = $date->setTime(0, 0);
        usort($samples, fn (MarketSample $a, MarketSample $b): int => strcmp($a->id, $b->id));
        $notes = [];
        $usable = [];
        $skipped = ['no_mercado' => 0, 'posterior' => 0, 'sin_precio' => 0];
        foreach ($samples as $s) {
            $reason = match (true) {
                ! in_array($s->procedencia, [Provenance::Observado, Provenance::Oficial], true) => 'no_mercado',
                $s->fecha > $date => 'posterior',
                $s->precio <= 0 => 'sin_precio',
                default => null,
            };
            if ($reason === null) {
                $usable[] = $s;
            } else {
                $skipped[$reason]++;
            }
        }
        $texts = [
            'no_mercado' => 'datos estimados o proyectados descartados: no son observaciones de mercado',
            'posterior' => 'muestras posteriores a la fecha de cálculo descartadas',
            'sin_precio' => 'muestras sin precio descartadas',
        ];
        foreach (array_filter($skipped) as $reason => $count) {
            $notes[] = "{$count} {$texts[$reason]}";
        }

        $dups = Duplicates::find(array_map(fn (MarketSample $s): array => [
            'id' => $s->id, 'clave' => Duplicates::key($s->grupoDedup, $s->referenciaCatastral), 'precio' => $s->precio, 'm2' => $s->superficieConstruida,
            'dormitorios' => $s->dormitorios, 'lat' => $s->lat, 'lng' => $s->lng, 'orden' => [$s->tipo === MarketSample::CLOSING ? 0 : 1, -$s->fecha->getTimestamp()],
        ], $usable));
        $usable = array_values(array_filter($usable, fn (MarketSample $s): bool => ! isset($dups[$s->id])));
        if ($dups !== []) {
            $notes[] = count($dups).' duplicados descartados (mismo inmueble contado una sola vez)';
        }

        $offers = array_values(array_filter($usable, fn (MarketSample $s): bool => $s->tipo === MarketSample::OFFER && $s->activo));
        $withdrawn = count(array_filter($usable, fn (MarketSample $s): bool => $s->tipo === MarketSample::OFFER && ! $s->activo));
        $closings = array_values(array_filter($usable, fn (MarketSample $s): bool => $s->tipo === MarketSample::CLOSING));
        $offerNotes = $withdrawn > 0 ? [...$notes, "{$withdrawn} anuncios retirados fuera de la oferta activa; no se cuentan como ventas"] : $notes;

        $out = [];
        foreach ([
            'oferta' => [$offers, 'oferta activa deduplicada', 'precio anunciado', $offerNotes],
            'cierre' => [$closings, 'compraventas cerradas con prueba del cierre (escritura, notarial, registral o cierre propio)', 'precio de cierre', $notes],
        ] as $prefix => [$set, $what, $price, $setNotes]) {
            foreach ($this->sampleSheets($prefix, $set, $what, $price, $date, $setNotes) as $sheet) {
                $out[$sheet->clave] = $sheet;
            }
        }
        foreach ($this->officialSheets($official, $date) as $sheet) {
            $out[$sheet->clave] = $sheet;
        }
        foreach ($this->needSource($date) as $sheet) {
            $out[$sheet->clave] = $sheet;
        }

        return $out;
    }

    public static function reliability(int $n): string
    {
        return match (true) {
            $n >= 30 => 'alta', $n >= 10 => 'media', $n >= self::MIN_CENTRAL => 'baja', default => 'insuficiente',
        };
    }

    /**
     * @param  list<MarketSample>  $set
     * @param  list<string>  $notes
     * @return list<IndicatorSheet>
     */
    private function sampleSheets(string $prefix, array $set, string $what, string $price, DateTimeImmutable $date, array $notes): array
    {
        $prices = array_map(fn (MarketSample $s): float => $s->precio, $set);
        $withM2 = array_values(array_filter($set, fn (MarketSample $s): bool => $s->eurM2() !== null));
        $eurM2 = array_map(fn (MarketSample $s): float => $s->eurM2(), $withM2);
        $m2Notes = count($withM2) < count($set) ? [...$notes, (count($set) - count($withM2)).' muestras sin superficie construida: no entran en el €/m²'] : $notes;

        $sheet = function (string $key, string $name, string $definition, string $method, array $used, int $min, callable $value, ?string $unit, array $sheetNotes) use ($date): IndicatorSheet {
            $n = count($used);
            $ok = $n >= $min;
            $dates = array_map(fn (MarketSample $s): string => $s->fecha->format('Y-m-d'), $used);
            $sources = array_values(array_unique(array_map(fn (MarketSample $s): string => $s->fuente, $used)));
            sort($sources);

            return new IndicatorSheet(
                clave: $key, nombre: $name, definicion: $definition, metodologia: $method,
                estado: $ok ? IndicatorSheet::CALCULATED : IndicatorSheet::NOT_COMPUTABLE, valor: $ok ? $value() : null, unidad: $unit,
                fecha: $date->format('Y-m-d'), periodo: $dates === [] ? null : min($dates).' a '.max($dates), fuentes: $sources, muestra: $n,
                fiabilidad: $ok ? self::reliability($n) : 'insuficiente',
                tipo: $used !== [] && array_filter($used, fn (MarketSample $s): bool => $s->procedencia !== Provenance::Oficial) === [] ? Provenance::Oficial : Provenance::Observado,
                motivo: $ok ? null : "Muestra insuficiente: {$n} de {$min} necesarias",
                simulado: array_filter($used, fn (MarketSample $s): bool => $s->simulado) !== [], notas: $sheetNotes,
            );
        };

        return [
            $sheet("{$prefix}_muestras", 'Número de muestras: '.$what, "Número de inmuebles distintos en la {$what}.", 'Recuento tras quitar duplicados y datos que no son de mercado.', $set, 0, fn (): int => count($set), 'inmuebles', $notes),
            $sheet("{$prefix}_precio_medio", "Precio medio ({$price})", "Media aritmética del {$price} de la {$what}.", 'Suma de precios entre número de muestras, mínimo '.self::MIN_CENTRAL.' muestras.', $set, self::MIN_CENTRAL, fn (): float => round(Statistics::mean($prices)), '€', $notes),
            $sheet("{$prefix}_precio_mediano", "Precio mediano ({$price})", "Valor central del {$price}: la mitad de las muestras está por debajo.", 'Mediana con interpolación lineal (percentil 50), mínimo '.self::MIN_CENTRAL.' muestras.', $set, self::MIN_CENTRAL, fn (): float => round(Statistics::median($prices)), '€', $notes),
            $sheet("{$prefix}_eur_m2_medio", "€/m² construido medio ({$price})", "Media del {$price} dividido entre la superficie construida.", 'Media de los €/m² de cada muestra con superficie construida, mínimo '.self::MIN_CENTRAL.' muestras.', $withM2, self::MIN_CENTRAL, fn (): float => round(Statistics::mean($eurM2), 2), '€/m²', $m2Notes),
            $sheet("{$prefix}_eur_m2_mediano", "€/m² construido mediano ({$price})", "Valor central del {$price} por metro cuadrado construido.", 'Mediana de los €/m² de cada muestra con superficie construida, mínimo '.self::MIN_CENTRAL.' muestras.', $withM2, self::MIN_CENTRAL, fn (): float => round(Statistics::median($eurM2), 2), '€/m²', $m2Notes),
            $sheet("{$prefix}_percentiles_eur_m2", "Percentiles del €/m² construido ({$price})", 'Valores por debajo de los cuales queda el 10, 25, 50, 75 y 90 % de las muestras.', 'Percentiles con interpolación lineal entre valores ordenados (como PERCENTIL.INC), mínimo '.self::MIN_SPREAD.' muestras.', $withM2, self::MIN_SPREAD,
                fn (): array => array_combine(array_map(fn (int $p): string => "p{$p}", self::PERCENTILES), array_map(fn (int $p): float => round(Statistics::percentile($eurM2, $p), 2), self::PERCENTILES)), '€/m²', $m2Notes),
            $sheet("{$prefix}_distribucion_eur_m2", "Distribución del €/m² construido ({$price})", 'Cuántas muestras caen en cada tramo de €/m².', 'Hasta '.self::BINS.' tramos de igual anchura, múltiplo de 100 €/m², desde el mínimo redondeado a la centena; mínimo '.self::MIN_SPREAD.' muestras.', $withM2, self::MIN_SPREAD, fn (): array => self::histogram($eurM2), '€/m²', $m2Notes),
        ];
    }

    /**
     * @param  list<float>  $values
     * @return list<array{desde: float, hasta: float, muestras: int}>
     */
    public static function histogram(array $values): array
    {
        $start = floor(min($values) / 100) * 100;
        $width = max(100.0, ceil((max($values) - $start) / self::BINS / 100) * 100);
        $bins = max(1, (int) ceil((max($values) - $start) / $width));
        $counts = array_fill(0, $bins, 0);
        foreach ($values as $v) {
            $counts[min($bins - 1, (int) floor(($v - $start) / $width))]++;
        }

        return array_map(fn (int $i, int $n): array => ['desde' => $start + $i * $width, 'hasta' => $start + ($i + 1) * $width, 'muestras' => $n], array_keys($counts), $counts);
    }

    /**
     * One sheet per official series (indicator + area + source): last period, and its change against the same period
     * a year before (or, failing that, the previous period). Needs two periods.
     *
     * @param  list<OfficialPoint>  $points
     * @return list<IndicatorSheet>
     */
    private function officialSheets(array $points, DateTimeImmutable $date): array
    {
        $series = [];
        foreach ($points as $p) {
            $series["evolucion_oficial:{$p->indicador}:{$p->ambito}:{$p->ambitoCodigo}:{$p->fuente}"][$p->periodo] = $p;
        }
        ksort($series);
        if ($series === []) {
            return [new IndicatorSheet('evolucion_oficial', 'Evolución oficial', 'Variación de una serie oficial (MIVAU, INE IPV…) en el ámbito.', 'Último periodo frente al mismo periodo del año anterior.',
                IndicatorSheet::NOT_COMPUTABLE, null, null, $date->format('Y-m-d'), null, [], 0, 'insuficiente', Provenance::Oficial, 'No hay series oficiales cargadas para este ámbito')];
        }
        $out = [];
        foreach ($series as $key => $byPeriod) {
            ksort($byPeriod);
            $last = end($byPeriod);
            $previous = $byPeriod[$last->previousYear()] ?? (count($byPeriod) > 1 ? array_values($byPeriod)[count($byPeriod) - 2] : null);
            $yearly = isset($byPeriod[$last->previousYear()]);
            $name = "Evolución oficial: {$last->indicador} ({$last->ambito} {$last->ambitoCodigo})";
            $reliability = $last->muestra === null ? 'media' : ($last->muestra >= 100 ? 'alta' : ($last->muestra >= 30 ? 'media' : 'baja'));
            $out[] = new IndicatorSheet(
                clave: $key, nombre: $name, definicion: "Último valor publicado de la serie {$last->indicador} y su variación.",
                metodologia: 'Serie publicada por el organismo; variación = último periodo ÷ '.($yearly ? 'mismo periodo del año anterior' : 'periodo anterior').' − 1. Sin transformar.',
                estado: $previous === null ? IndicatorSheet::NOT_COMPUTABLE : IndicatorSheet::CALCULATED,
                valor: $previous === null ? null : ['ultimo' => $last->valor, 'periodo' => $last->periodo, 'anterior' => $previous->valor, 'periodo_anterior' => $previous->periodo,
                    'variacion' => $previous->valor == 0.0 ? null : round($last->valor / $previous->valor - 1, 4), 'interanual' => $yearly],
                unidad: $last->unidad, fecha: $date->format('Y-m-d'), periodo: array_key_first($byPeriod).' a '.$last->periodo, fuentes: [$last->fuente],
                muestra: (int) ($last->muestra ?? 0), fiabilidad: $previous === null ? 'insuficiente' : $reliability, tipo: Provenance::Oficial,
                motivo: $previous === null ? 'Solo hay un periodo: no se puede calcular la evolución' : null,
                simulado: array_filter($byPeriod, fn (OfficialPoint $p): bool => $p->simulado) !== [],
                notas: $last->muestra === null ? ['El organismo no publica el tamaño de la muestra'] : [],
            );
        }

        return $out;
    }

    /** @return list<IndicatorSheet> */
    private function needSource(DateTimeImmutable $date): array
    {
        $make = fn (string $key, string $name, string $definition): IndicatorSheet => new IndicatorSheet(
            $key, $name, $definition, 'Necesita un histórico fechado de altas, retiradas y cierres de la zona (propio o de una fuente directa), que hoy no hay.',
            IndicatorSheet::NEEDS_SOURCE, null, null, $date->format('Y-m-d'), null, [], 0, 'insuficiente', Provenance::Observado,
            'Requiere fuente: no hay histórico suficiente de altas, retiradas y cierres; un anuncio retirado no se puede tomar como venta');

        return [
            $make('tiempo_comercializacion', 'Tiempo de comercialización', 'Días entre la publicación de un anuncio y su venta.'),
            $make('meses_inventario', 'Meses de inventario', 'Oferta activa entre ventas mensuales: meses que tardaría en venderse toda la oferta.'),
            $make('diferencia_oferta_cierre', 'Diferencia entre oferta y cierre', 'Diferencia entre el precio anunciado y el de cierre de inmuebles comparables.'),
            $make('ratio_ventas_altas', 'Ventas por nueva incorporación', 'Compraventas del periodo entre anuncios nuevos del mismo periodo.'),
        ];
    }
}
