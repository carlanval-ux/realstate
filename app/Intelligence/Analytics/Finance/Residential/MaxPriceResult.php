<?php

declare(strict_types=1);

namespace App\Intelligence\Analytics\Finance\Residential;

use App\Intelligence\Analytics\Finance\Money;
use App\Intelligence\Analytics\Finance\OutputMetric;
use App\Intelligence\Analytics\Finance\Rate;

final readonly class MaxPriceResult
{
    /**
     * @param  list<string>  $warnings
     */
    public function __construct(
        public MaxPriceStatus $status,
        public ?Money $price,
        public ?ResidentialResult $result,
        public OutputMetric $metric,
        public Money|Rate $target,
        public int $evaluations,
        public array $warnings = [],
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'estado' => $this->status->value,
            'metrica' => $this->metric->value,
            'objetivo' => $this->target->toString(),
            'precio_maximo' => $this->price?->toString(),
            'valor_alcanzado' => $this->result?->metric($this->metric)?->toString(),
            'procedencia' => $this->result?->provenanceOf($this->metric->value)->value,
            'evaluaciones' => $this->evaluations,
            'avisos' => $this->warnings,
        ];
    }
}
