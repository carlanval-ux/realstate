<?php

declare(strict_types=1);

namespace App\Statistics;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * What «Estadísticas» is filtered by. Built from the page's filter form (strings from the URL or the session), so
 * every value is parsed leniently: an unknown or empty value means «all».
 */
final readonly class KpiFilters
{
    public const SALE = 'venta';

    public const RENT = 'alquiler';

    public function __construct(
        public int $teamId,
        public CarbonImmutable $from,
        public CarbonImmutable $to,
        public ?int $responsibleId = null,
        public ?int $collaboratorId = null,
        public ?string $operation = null,
        public ?int $cityId = null,
        public ?string $type = null,
    ) {}

    /** @return array<string, string> */
    public static function operations(): array
    {
        return [self::SALE => __('estadisticas.filtros.venta'), self::RENT => __('estadisticas.filtros.alquiler')];
    }

    /** @param  array<string, mixed>|null  $filters  the page's «filters» (desde, hasta, responsable, colaborador, operacion, municipio, tipo) */
    public static function fromPage(int|string $teamId, ?array $filters): self
    {
        $filters ??= [];
        $date = function (mixed $value, CarbonImmutable $default): CarbonImmutable {
            try {
                return filled($value) ? CarbonImmutable::parse((string) $value) : $default;
            } catch (Throwable) {
                return $default;
            }
        };
        $from = $date($filters['desde'] ?? null, CarbonImmutable::now()->startOfYear())->startOfDay();
        $to = $date($filters['hasta'] ?? null, CarbonImmutable::now())->endOfDay();
        if ($to->lessThan($from)) {
            [$from, $to] = [$to->startOfDay(), $from->endOfDay()];
        }
        $id = fn (mixed $value): ?int => is_numeric($value) && (int) $value > 0 ? (int) $value : null;
        $operation = in_array($filters['operacion'] ?? null, [self::SALE, self::RENT], true) ? $filters['operacion'] : null;
        $type = filled($filters['tipo'] ?? null) && is_string($filters['tipo']) ? $filters['tipo'] : null;

        return new self((int) $teamId, $from, $to, $id($filters['responsable'] ?? null), $id($filters['colaborador'] ?? null), $operation, $id($filters['municipio'] ?? null), $type);
    }

    /** deal_type values of the properties for the operation filter. */
    public function dealTypes(): ?array
    {
        return match ($this->operation) {
            self::SALE => ['sale'],
            self::RENT => ['rent', 'daily'],
            default => null,
        };
    }
}
