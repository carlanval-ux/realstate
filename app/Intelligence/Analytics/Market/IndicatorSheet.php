<?php

declare(strict_types=1);

namespace App\Intelligence\Analytics\Market;

use App\Intelligence\Data\Contracts\Provenance;

/**
 * An indicator with its methodological sheet (§3): definition, method, date, sources, sample size, reliability and
 * provenance mark. When it cannot be computed, `valor` is null and `motivo` says why: «no calculable» (sample too
 * small) or «requiere fuente» (needs a dated history of listings and closings we do not have yet). Never a number
 * without enough data.
 */
final readonly class IndicatorSheet
{
    public const CALCULATED = 'calculado';

    public const NOT_COMPUTABLE = 'no_calculable';

    public const NEEDS_SOURCE = 'requiere_fuente';

    /**
     * @param  float|int|array<string, mixed>|null  $valor
     * @param  list<string>  $fuentes
     * @param  list<string>  $notas
     */
    public function __construct(
        public string $clave,
        public string $nombre,
        public string $definicion,
        public string $metodologia,
        public string $estado,
        public float|int|array|null $valor,
        public ?string $unidad,
        public string $fecha,
        public ?string $periodo,
        public array $fuentes,
        public int $muestra,
        public string $fiabilidad,
        public Provenance $tipo,
        public ?string $motivo = null,
        public bool $simulado = false,
        public array $notas = [],
    ) {}

    public function calculated(): bool
    {
        return $this->estado === self::CALCULATED;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [...get_object_vars($this), 'tipo' => $this->tipo->value];
    }
}
