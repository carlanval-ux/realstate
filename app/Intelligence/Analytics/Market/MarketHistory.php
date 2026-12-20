<?php

declare(strict_types=1);

namespace App\Intelligence\Analytics\Market;

use App\Intelligence\Data\Contracts\Provenance;
use DateTimeImmutable;

/**
 * The market history sheets of a study (#206), from the samples MarketIndicators already filtered and deduplicated:
 *
 * - new listings, withdrawals, price cuts and rises of the last HISTORY_MONTHS months, and month by month with the
 *   active offer at the end of each month (only offers with a known publication date count);
 * - time on market: days from publication to the closing of the same home (own closings, or an offer joined to its
 *   closing); days to withdrawal (not a sale) and age of the active offer;
 * - months of inventory and sales per new listing (estimated, reliability at most «baja»);
 * - asking vs closing price of the same home (pairs only: never two different homes).
 *
 * Minimum sample MarketIndicators::MIN_CENTRAL; below it, «no calculable» with what is missing.
 */
final class MarketHistory
{
    /**
     * @param  list<MarketSample>  $history  every offer of the area once (active or withdrawn, sold or not)
     * @param  list<MarketSample>  $active  the active offer, deduplicated against closings (MarketIndicators)
     * @param  list<MarketSample>  $closings
     * @param  list<string>  $notes
     * @return list<IndicatorSheet>
     */
    public function sheets(array $history, array $active, array $closings, DateTimeImmutable $date, array $notes): array
    {
        $min = MarketIndicators::MIN_CENTRAL;
        $from = $date->modify('-'.MarketIndicators::HISTORY_MONTHS.' months');
        $in = fn (?DateTimeImmutable $d): bool => $d !== null && $d > $from && $d <= $date;
        $period = $from->modify('+1 day')->format('Y-m-d').' a '.$date->format('Y-m-d');
        $withdrawalNote = 'Un anuncio retirado no se cuenta como venta: las ventas son solo los cierres con prueba';

        $dated = array_values(array_filter($history, fn (MarketSample $s): bool => self::start($s) !== null));
        $undated = count($history) - count($dated);
        $datedNotes = $undated > 0 ? [...$notes, "{$undated} anuncios sin fecha de publicación: no entran en el histórico"] : $notes;
        $tracked = array_values(array_filter($dated, fn (MarketSample $s): bool => $s->eventos !== []));
        $changes = [];
        foreach ($tracked as $s) {
            foreach ($s->eventos as $e) {
                if ($e['tipo'] === 'precio' && $e['precio'] !== null && $e['anterior'] !== null && $e['anterior'] > 0 && $in(new DateTimeImmutable($e['fecha']))) {
                    $changes[] = $e['precio'] / $e['anterior'] - 1;
                }
            }
        }
        $cuts = array_values(array_filter($changes, fn (float $c): bool => $c < 0));
        $rises = array_values(array_filter($changes, fn (float $c): bool => $c > 0));
        $newListings = 0;
        $withdrawals = 0;
        foreach ($dated as $s) {
            $newListings += $in(self::start($s)) ? 1 : 0;
            $withdrawals += count(array_filter(self::withdrawals($s), $in));
        }
        $closingsInPeriod = array_values(array_filter($closings, fn (MarketSample $s): bool => $in($s->fecha)));
        $noEvents = 'Ningún anuncio de la zona tiene histórico de precios (hoy solo lo guarda el inventario propio)';
        $out = [];

        $sheet = function (string $key, string $name, string $definition, string $method, array $used, int $n, ?callable $value, ?string $unit,
            ?string $missing, array $sheetNotes, Provenance $type = Provenance::Observado, ?string $cap = null) use ($date, $period): IndicatorSheet {
            $ok = $missing === null && $value !== null;
            $reliability = $ok ? MarketIndicators::reliability($n) : 'insuficiente';
            if ($ok && $cap !== null && array_search($reliability, ['baja', 'media', 'alta'], true) > array_search($cap, ['baja', 'media', 'alta'], true)) {
                $reliability = $cap;
            }
            $sources = array_values(array_unique(array_map(fn (MarketSample $s): string => $s->fuente, $used)));
            sort($sources);

            return new IndicatorSheet(
                clave: $key, nombre: $name, definicion: $definition, metodologia: $method,
                estado: $ok ? IndicatorSheet::CALCULATED : IndicatorSheet::NOT_COMPUTABLE, valor: $ok ? $value() : null, unidad: $unit,
                fecha: $date->format('Y-m-d'), periodo: $period, fuentes: $sources, muestra: $n, fiabilidad: $reliability, tipo: $type,
                motivo: $ok ? null : $missing, simulado: array_filter($used, fn (MarketSample $s): bool => $s->simulado) !== [], notas: $sheetNotes,
            );
        };
        $short = fn (int $n, string $what): ?string => $n >= $min ? null : "Muestra insuficiente: {$n} {$what} de {$min} necesarios";

        // New listings, withdrawals and price changes.
        $out[] = $sheet('altas_12m', 'Altas de anuncios (12 meses)', 'Anuncios nuevos de la zona en los últimos 12 meses.',
            'Recuento de anuncios cuya primera salida al mercado (evento «alta» o fecha de publicación) cae en el periodo; muestra = anuncios con fecha de publicación conocida, mínimo '.$min.'.',
            $dated, count($dated), fn (): int => $newListings, 'anuncios', $short(count($dated), 'anuncios con fecha'), $datedNotes);
        $out[] = $sheet('retiradas_12m', 'Retiradas de anuncios (12 meses)', 'Anuncios de la zona que dejaron de ofrecerse en los últimos 12 meses.',
            'Recuento de retiradas (evento «retirada» o fecha de retirada) en el periodo; muestra = anuncios con fecha de publicación conocida, mínimo '.$min.'.',
            $dated, count($dated), fn (): int => $withdrawals, 'retiradas', $short(count($dated), 'anuncios con fecha'), [...$datedNotes, $withdrawalNote]);
        $out[] = $sheet('bajadas_precio_12m', 'Bajadas de precio (12 meses)', 'Rebajas del precio anunciado en los últimos 12 meses.',
            'Recuento de cambios de precio a la baja en el periodo, entre los anuncios con histórico de precios; mínimo '.$min.' anuncios con histórico.',
            $tracked, count($tracked), fn (): int => count($cuts), 'bajadas', $tracked === [] ? $noEvents : $short(count($tracked), 'anuncios con histórico'), $datedNotes);
        $out[] = $sheet('subidas_precio_12m', 'Subidas de precio (12 meses)', 'Subidas del precio anunciado en los últimos 12 meses.',
            'Recuento de cambios de precio al alza en el periodo, entre los anuncios con histórico de precios; mínimo '.$min.' anuncios con histórico.',
            $tracked, count($tracked), fn (): int => count($rises), 'subidas', $tracked === [] ? $noEvents : $short(count($tracked), 'anuncios con histórico'), $datedNotes);
        $out[] = $sheet('bajada_media_precio', 'Bajada mediana de precio', 'Cuánto se rebaja, en mediana, un anuncio cuando baja de precio.',
            'Mediana de (precio nuevo ÷ precio anterior − 1) de las bajadas del periodo; mínimo '.$min.' bajadas.',
            $tracked, count($cuts), fn (): float => round(Statistics::median($cuts) * 100, 1), '%', $tracked === [] ? $noEvents : $short(count($cuts), 'bajadas'), $datedNotes);
        $out[] = $sheet('historico_oferta', 'Histórico de la oferta (mes a mes)', 'Altas, retiradas y anuncios activos al final de cada uno de los últimos 12 meses.',
            'Por mes: altas y retiradas del mes y anuncios activos el último día (alta o reaparición sin retirada posterior); mínimo '.$min.' anuncios con fecha.',
            $dated, count($dated), fn (): array => ['meses' => self::months($dated, $date)], 'anuncios', $short(count($dated), 'anuncios con fecha'), [...$datedNotes, $withdrawalNote]);

        // Time on market.
        $sold = array_values(array_filter($closings, fn (MarketSample $s): bool => $s->publicadoOferta !== null && $s->publicadoOferta <= $s->fecha));
        $daysToSale = array_map(fn (MarketSample $s): float => (float) $s->publicadoOferta->diff($s->fecha)->days, $sold);
        $out[] = $sheet('tiempo_comercializacion', 'Tiempo de comercialización (días hasta la venta)', 'Días entre la salida al mercado de un inmueble y el cierre de su venta.',
            'Mediana de los días entre la publicación del anuncio y la fecha de cierre del mismo inmueble (cierres propios o un cierre unido a su anuncio); mínimo '.$min.' ventas.',
            $sold, count($sold), fn (): float => round(Statistics::median($daysToSale)), 'días',
            $closings === [] ? 'No hay cierres en la zona' : ($sold === [] ? 'Ningún cierre de la zona tiene la fecha de publicación de su anuncio' : $short(count($sold), 'ventas con fecha de publicación')),
            [...$notes, ...(count($sold) < count($closings) ? [(count($closings) - count($sold)).' cierres sin la fecha de su anuncio: no entran'] : [])]);
        $withdrawn = array_values(array_filter($dated, fn (MarketSample $s): bool => ! $s->activo && ($s->retiradoEn ?? self::lastWithdrawal($s)) !== null));
        $daysToWithdrawal = array_map(fn (MarketSample $s): float => (float) self::start($s)->diff($s->retiradoEn ?? self::lastWithdrawal($s))->days, $withdrawn);
        $out[] = $sheet('dias_hasta_retirada', 'Días hasta la retirada del anuncio', 'Días que pasan anunciados los inmuebles que se retiran (vendidos o no).',
            'Mediana de los días entre la publicación y la retirada de los anuncios retirados; mínimo '.$min.' retiradas.',
            $withdrawn, count($withdrawn), fn (): float => round(Statistics::median($daysToWithdrawal)), 'días', $short(count($withdrawn), 'anuncios retirados con fechas'), [...$datedNotes, $withdrawalNote]);
        $ageing = array_values(array_filter($active, fn (MarketSample $s): bool => self::start($s) !== null));
        $ages = array_map(fn (MarketSample $s): float => (float) self::start($s)->diff($date)->days, $ageing);
        $out[] = $sheet('antiguedad_oferta_activa', 'Antigüedad de la oferta activa', 'Días que llevan anunciados, en mediana, los inmuebles que siguen en venta.',
            'Mediana de los días entre la publicación y la fecha de cálculo de los anuncios activos; mínimo '.$min.' anuncios activos con fecha.',
            $ageing, count($ageing), fn (): float => round(Statistics::median($ages)), 'días', $short(count($ageing), 'anuncios activos con fecha'), $notes);

        // Inventory and sales.
        $partial = 'CLARTO ve solo una parte de los anuncios y de las ventas de la zona: es una estimación, no el dato del mercado completo';
        $monthlySales = count($closingsInPeriod) / MarketIndicators::HISTORY_MONTHS;
        $out[] = $sheet('meses_inventario', 'Meses de inventario', 'Meses que tardaría en venderse la oferta activa al ritmo de ventas de los últimos 12 meses.',
            'Anuncios activos ÷ (cierres de los últimos 12 meses ÷ 12); mínimo '.$min.' cierres en el periodo.',
            [...$active, ...$closingsInPeriod], count($closingsInPeriod), fn (): float => round(count($active) / $monthlySales, 1), 'meses',
            $active === [] ? 'No hay oferta activa en la zona' : $short(count($closingsInPeriod), 'cierres en 12 meses'), [...$notes, $partial, $withdrawalNote], Provenance::Estimado, 'baja');
        $out[] = $sheet('ratio_ventas_altas', 'Ventas por cada alta (12 meses)', 'Cierres de los últimos 12 meses por cada anuncio nuevo del mismo periodo.',
            'Cierres del periodo ÷ altas del periodo; mínimo '.$min.' cierres y '.$min.' altas.',
            [...$dated, ...$closingsInPeriod], min(count($closingsInPeriod), $newListings), fn (): float => round(count($closingsInPeriod) / $newListings, 2), 'ventas por alta',
            $short(count($closingsInPeriod), 'cierres en 12 meses') ?? $short($newListings, 'altas en 12 meses'), [...$datedNotes, $partial, $withdrawalNote], Provenance::Estimado, 'baja');

        // Asking vs closing price of the same home.
        $pairs = array_values(array_filter($closings, fn (MarketSample $s): bool => $s->precioOferta !== null));
        $gaps = array_map(fn (MarketSample $s): float => $s->precio / $s->precioOferta - 1, $pairs);
        $out[] = $sheet('diferencia_oferta_cierre', 'Diferencia entre oferta y cierre', 'Diferencia entre el último precio anunciado y el precio de cierre del mismo inmueble (descuento de negociación).',
            'Mediana de (precio de cierre ÷ último precio anunciado − 1) en pares del mismo inmueble, nunca entre inmuebles distintos; mínimo '.$min.' pares.',
            $pairs, count($pairs), fn (): float => round(Statistics::median($gaps) * 100, 1), '%',
            $closings === [] ? 'No hay cierres en la zona' : ($pairs === [] ? 'Ningún cierre de la zona tiene el precio anunciado del mismo inmueble' : $short(count($pairs), 'pares oferta-cierre')),
            [...$notes, ...(count($pairs) > 0 ? [count($pairs).' pares oferta-cierre del mismo inmueble'] : [])]);

        return $out;
    }

    /** First time on the market: the «alta» event, or the publication date. */
    private static function start(MarketSample $s): ?DateTimeImmutable
    {
        foreach ($s->eventos as $e) {
            if ($e['tipo'] === 'alta') {
                return new DateTimeImmutable($e['fecha']);
            }
        }

        return $s->publicadoEn;
    }

    /** @return list<DateTimeImmutable> */
    private static function withdrawals(MarketSample $s): array
    {
        $dates = [];
        foreach ($s->eventos as $e) {
            if ($e['tipo'] === 'retirada') {
                $dates[] = new DateTimeImmutable($e['fecha']);
            }
        }

        return $dates !== [] || $s->eventos !== [] ? $dates : array_filter([$s->retiradoEn]);
    }

    private static function lastWithdrawal(MarketSample $s): ?DateTimeImmutable
    {
        $dates = self::withdrawals($s);

        return $dates === [] ? null : max($dates);
    }

    /** Whether the offer was on the market at the end of $day. */
    private static function activeOn(MarketSample $s, DateTimeImmutable $day): bool
    {
        $start = self::start($s);
        if ($start === null || $start > $day) {
            return false;
        }
        if ($s->eventos === []) {
            return $s->retiradoEn === null || $s->retiradoEn > $day;
        }
        $on = false;
        foreach ($s->eventos as $e) {
            if (new DateTimeImmutable($e['fecha']) > $day) {
                break;
            }
            $on = match ($e['tipo']) {
                'alta', 'reaparicion' => true, 'retirada' => false, default => $on,
            };
        }

        return $on;
    }

    /**
     * @param  list<MarketSample>  $offers
     * @return list<array{mes: string, altas: int, retiradas: int, activos: int}>
     */
    private static function months(array $offers, DateTimeImmutable $date): array
    {
        $out = [];
        for ($i = MarketIndicators::HISTORY_MONTHS - 1; $i >= 0; $i--) {
            $first = $date->modify('first day of this month')->modify("-{$i} months");
            $last = min($first->modify('last day of this month'), $date);
            $inMonth = fn (?DateTimeImmutable $d): bool => $d !== null && $d >= $first && $d <= $last;
            $out[] = [
                'mes' => $first->format('Y-m'),
                'altas' => count(array_filter($offers, fn (MarketSample $s): bool => $inMonth(self::start($s)))),
                'retiradas' => array_sum(array_map(fn (MarketSample $s): int => count(array_filter(self::withdrawals($s), $inMonth)), $offers)),
                'activos' => count(array_filter($offers, fn (MarketSample $s): bool => self::activeOn($s, $last))),
            ];
        }

        return $out;
    }
}
