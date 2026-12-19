<?php

declare(strict_types=1);

namespace App\Intelligence\Analytics\Finance\Tax;

use App\Intelligence\Analytics\Finance\Money;
use App\Intelligence\Analytics\Finance\Provenance;

/** Impuestos de la compra y los avisos de cómo se han calculado. */
final readonly class TaxAssessment
{
    /**
     * @param  list<TaxLine>  $lines
     * @param  list<string>  $warnings
     */
    public function __construct(
        public array $lines,
        public array $warnings = [],
    ) {}

    public function total(): Money
    {
        return Money::zero()->plus(...array_map(fn (TaxLine $line): Money => $line->amount, $this->lines));
    }

    public function provenance(): Provenance
    {
        return Provenance::weakest(...array_map(fn (TaxLine $line): Provenance => $line->rate->provenance, $this->lines));
    }
}
