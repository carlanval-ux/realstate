<?php

declare(strict_types=1);

namespace App\Intelligence\Analytics\Finance\Residential;

use App\Intelligence\Analytics\Finance\Money;
use App\Intelligence\Analytics\Finance\OutputMetric;
use App\Intelligence\Analytics\Finance\Provenance;
use App\Intelligence\Analytics\Finance\Rate;

/**
 * Precio máximo de compra con el que una métrica alcanza un objetivo (por
 * ejemplo, TIR ≥ 8 % o rentabilidad neta ≥ 5 %), con todo lo demás igual: la
 * renta, la reventa y los gastos fijos no cambian; los impuestos, el préstamo y
 * la comisión de apertura se recalculan con cada precio.
 *
 * Método: bisección sobre euros enteros. Primero se acota (se dobla el precio
 * hasta que deja de cumplir, con techo de {@see MAX_EUROS}); después se parte el
 * intervalo hasta que los dos extremos están a 1 € y se devuelve el extremo que
 * cumple. Siempre termina (unas 30 + 27 iteraciones como máximo), no depende de
 * derivadas y da el mismo precio para la misma entrada.
 *
 * Supone que la métrica empeora al subir el precio, que es lo normal; el salto del
 * ITP del 9 % al 11 % al pasar de 1.000.000 € es un escalón que la bisección
 * respeta. Como comprobación, se confirma que también cumplen diez precios
 * repartidos por debajo del resultado; si alguno falla, se avisa.
 */
final class MaxPurchasePrice
{
    public const int MAX_EUROS = 100_000_000;

    public const string SOURCE = 'Precio máximo calculado por el motor';

    private const int MONOTONICITY_SAMPLES = 10;

    private int $evaluations = 0;

    public function __construct(private readonly ResidentialMethodology $methodology = new ResidentialMethodology()) {}

    public function solve(ResidentialInput $input, OutputMetric $metric, string $target): MaxPriceResult
    {
        $threshold = $metric->threshold($target);
        $this->evaluations = 0;

        if (! $this->meets($input, 1, $metric, $threshold)) {
            return new MaxPriceResult(MaxPriceStatus::Unreachable, null, null, $metric, $threshold, $this->evaluations, [
                'Ni con un precio de 1 € se alcanza el objetivo: revisa la renta, los gastos o el objetivo.',
            ]);
        }

        $low = 1;
        $high = max(2, intdiv($input->purchasePrice->value->cents, 100) * 2);

        while ($this->meets($input, $high, $metric, $threshold)) {
            $low = $high;
            $high *= 2;

            if ($high > self::MAX_EUROS) {
                return new MaxPriceResult(MaxPriceStatus::Unbounded, null, null, $metric, $threshold, $this->evaluations, [
                    'El objetivo se cumple incluso por encima de '.number_format(self::MAX_EUROS, 0, ',', '.').' €: no limita el precio.',
                ]);
            }
        }

        while ($high - $low > 1) {
            $middle = intdiv($low + $high, 2);

            if ($this->meets($input, $middle, $metric, $threshold)) {
                $low = $middle;
            } else {
                $high = $middle;
            }
        }

        $warnings = [];

        for ($sample = 1; $sample <= self::MONOTONICITY_SAMPLES; $sample++) {
            $price = max(1, intdiv($low * $sample, self::MONOTONICITY_SAMPLES + 1));

            if (! $this->meets($input, $price, $metric, $threshold)) {
                $warnings[] = 'La métrica no empeora siempre al subir el precio (falla a '.number_format($price, 0, ',', '.').' €): revisa el resultado.';

                break;
            }
        }

        $result = $this->methodology->analyze($this->at($input, $low));

        return new MaxPriceResult(MaxPriceStatus::Found, Money::euros($low), $result, $metric, $threshold, $this->evaluations, $warnings);
    }

    private function meets(ResidentialInput $input, int $euros, OutputMetric $metric, Money|Rate $threshold): bool
    {
        $this->evaluations++;
        $value = OutputMetric::numeric($this->methodology->analyze($this->at($input, $euros))->metric($metric));

        return $value !== null && $value->isGreaterThanOrEqualTo($threshold->toDecimal());
    }

    private function at(ResidentialInput $input, int $euros): ResidentialInput
    {
        return $input->with([
            'purchasePrice' => $input->purchasePrice->derive(Money::euros($euros), Provenance::SystemEstimate, self::SOURCE),
        ]);
    }
}
