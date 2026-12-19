<?php

declare(strict_types=1);

namespace App\Intelligence\Analytics\Finance\Tax;

use App\Intelligence\Analytics\Finance\InvalidFinanceInput;
use App\Intelligence\Analytics\Finance\Money;
use App\Intelligence\Analytics\Finance\Rate;
use App\Intelligence\Analytics\Finance\Traced;

/**
 * Tipos que indica el usuario: un tipo reducido del ITP, otra comunidad o una
 * operación que las reglas cargadas no cubren. Cada tipo lleva su procedencia.
 */
final readonly class CustomTaxRates implements AcquisitionTaxPolicy
{
    /**
     * Con on_reference_value (por defecto) la base es el mayor entre precio y valor
     * de referencia (ITP, AJD); con false, el precio (IVA).
     *
     * @param  list<array{key: string, label: string, rate: Traced, on_reference_value?: bool}>  $rates
     */
    public function __construct(public array $rates)
    {
        foreach ($rates as $rate) {
            if (! $rate['rate']->value instanceof Rate || $rate['rate']->value->isNegative() || $rate['rate']->value->isGreaterThan('1')) {
                throw new InvalidFinanceInput("El tipo de «{$rate['label']}» debe estar entre el 0 % y el 100 %.");
            }
        }
    }

    public function key(): string
    {
        return 'personalizado:'.implode(',', array_map(
            fn (array $rate): string => $rate['key'].'='.$rate['rate']->value->toString().(($rate['on_reference_value'] ?? true) ? '' : '@precio'),
            $this->rates,
        ));
    }

    public function assess(Money $price, ?Money $referenceValue, TransactionType $type, bool $habitualResidence): TaxAssessment
    {
        $withReference = $referenceValue === null ? $price : Money::max($price, $referenceValue);

        return new TaxAssessment(array_map(
            fn (array $rate): TaxLine => TaxLine::apply(
                $rate['key'],
                $rate['label'],
                ($rate['on_reference_value'] ?? true) ? $withReference : $price,
                $rate['rate'],
            ),
            $this->rates,
        ), ['Tipos de impuestos indicados a mano: compruébalos con la gestoría o la notaría.']);
    }
}
