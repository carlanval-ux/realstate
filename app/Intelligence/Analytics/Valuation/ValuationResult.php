<?php

declare(strict_types=1);

namespace App\Intelligence\Analytics\Valuation;

/**
 * Result of ComparablesValuation: toArray() is in Spanish and meant to be stored as is (clarto_ii_studies.resultado,
 * one clarto_ii_study_items row per entry of «comparables»); fingerprint is the SHA-256 of the canonical input plus
 * the method and adjustment versions, so the same input always gives the same fingerprint.
 */
final readonly class ValuationResult
{
    /** @param  array<string, mixed>  $data */
    public function __construct(private array $data, public string $fingerprint) {}

    public function sufficient(): bool
    {
        return $this->data['estado'] === 'calculado';
    }

    public function value(): ?float
    {
        return $this->data['resultado']['valor_redondeado'] ?? null;
    }

    /** @return list<array<string, mixed>> */
    public function included(): array
    {
        return array_values(array_filter($this->data['comparables'], fn (array $r): bool => $r['incluido']));
    }

    /** @return array<string, mixed>|null */
    public function comparable(string $id): ?array
    {
        foreach ($this->data['comparables'] as $row) {
            if ($row['id'] === $id) {
                return $row;
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [...$this->data, 'huella' => $this->fingerprint];
    }
}
