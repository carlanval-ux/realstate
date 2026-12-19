<?php

declare(strict_types=1);

namespace App\Intelligence\Analytics\Market;

use App\Intelligence\Data\Models\Indicator;

/** One period of an official series (MIVAU €/m², INE IPV…), as stored in clarto_ii_indicators. */
final readonly class OfficialPoint
{
    public function __construct(
        public string $indicador,
        public string $ambito,
        public string $ambitoCodigo,
        public string $periodo,
        public float $valor,
        public string $fuente,
        public ?string $unidad = null,
        public ?int $muestra = null,
        public bool $simulado = false,
    ) {}

    public static function fromIndicator(Indicator $i): self
    {
        return new self(
            indicador: (string) $i->indicador, ambito: (string) $i->ambito, ambitoCodigo: (string) $i->ambito_codigo, periodo: (string) $i->periodo,
            valor: (float) $i->valor, fuente: (string) ($i->getRelationValue('source')?->getAttribute('nombre') ?? $i->getAttribute('source_id')), unidad: $i->unidad,
            muestra: $i->muestra, simulado: (bool) $i->getAttribute('simulado'),
        );
    }

    /** The same period one year earlier: 2026 → 2025, 2026-Q3 → 2025-Q3, 2026-11 → 2025-11. */
    public function previousYear(): string
    {
        return ((int) substr($this->periodo, 0, 4) - 1).substr($this->periodo, 4);
    }
}
