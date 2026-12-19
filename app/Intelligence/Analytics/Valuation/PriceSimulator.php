<?php

declare(strict_types=1);

namespace App\Intelligence\Analytics\Valuation;

use App\Intelligence\Analytics\Market\Statistics;
use InvalidArgumentException;

/**
 * Where a price sits against the comparables of a valuation: its €/m² on the surface used, its percentile among the
 * adjusted €/m² (closing equivalents) and among the asking €/m² of the offers (the competition on the portals), the
 * gap to the market price and the scenario band it falls in. Describes a position; it never says how likely or how
 * fast the property would sell (Phase 4).
 */
final class PriceSimulator
{
    /** @return array<string, mixed> */
    public function position(ValuationResult $result, float $price): array
    {
        if ($price <= 0) {
            throw new InvalidArgumentException('El precio debe ser mayor que cero.');
        }
        $data = $result->toArray();
        if (! $result->sufficient()) {
            throw new InvalidArgumentException('Sin valoración calculada no hay con qué comparar el precio.');
        }
        $m2 = (float) $data['inmueble']['superficie_usada']['m2'];
        $eurM2 = $price / $m2;
        $included = $result->included();
        $adjusted = array_map(fn (array $r): float => $r['eur_m2_ajustado'], $included);
        $asking = array_map(fn (array $r): float => $r['eur_m2'], array_filter($included, fn (array $r): bool => $r['tipo'] === Comparable::OFFER));
        $s = $data['escenarios'];
        $interval = $data['resultado']['intervalo'];
        $band = match (true) {
            $price < $interval['inferior'] => ['por_debajo', 'Por debajo del precio de venta rápida'],
            $price < $s['mercado']['precio'] => ['venta_rapida', 'Entre el precio de venta rápida y el de mercado'],
            $price <= $interval['superior'] => ['mercado', 'Entre el precio de mercado y el límite superior del intervalo'],
            $price <= $s['salida_aspiracional']['precio'] => ['aspiracional', 'Por encima del intervalo, hasta el precio de salida aspiracional'],
            default => ['por_encima', 'Por encima del precio de salida aspiracional'],
        };

        return [
            'precio' => $price,
            'eur_m2' => round($eurM2, 2),
            'superficie' => $data['inmueble']['superficie_usada'],
            'percentil_cierre' => round(Statistics::percentileRank($adjusted, $eurM2), 1),
            'percentil_oferta' => $asking === [] ? null : round(Statistics::percentileRank(array_values($asking), $eurM2), 1),
            'diferencia_mercado' => round($price / $s['mercado']['precio'] - 1, 4),
            'comparables_mas_baratos' => count(array_filter($adjusted, fn (float $v): bool => $v < $eurM2)),
            'comparables_mas_caros' => count(array_filter($adjusted, fn (float $v): bool => $v > $eurM2)),
            'zona' => $band[0],
            'zona_texto' => $band[1],
            'huella_valoracion' => $result->fingerprint,
        ];
    }
}
