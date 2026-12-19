<?php

declare(strict_types=1);

namespace App\Intelligence\Analytics\Finance;

/**
 * Una entrada con su procedencia: el valor, quién lo aporta, de qué fuente sale,
 * a qué fecha y una nota libre. Es inmutable.
 *
 * @template T of Money|Rate|int|bool
 */
final readonly class Traced
{
    /**
     * @param  T  $value
     */
    public function __construct(
        public Money|Rate|int|bool $value,
        public Provenance $provenance,
        public ?string $source = null,
        public ?string $asOf = null,
        public ?string $note = null,
    ) {
        if ($provenance === Provenance::Verified && ($source === null || trim($source) === '')) {
            throw new InvalidFinanceInput('Un dato verificado necesita su fuente.');
        }

        if ($asOf !== null && ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $asOf)) {
            throw new InvalidFinanceInput("«{$asOf}» no es una fecha AAAA-MM-DD.");
        }
    }

    /**
     * @template V of Money|Rate|int|bool
     *
     * @param  V  $value
     * @return self<V>
     */
    public static function user(Money|Rate|int|bool $value, ?string $note = null): self
    {
        return new self($value, Provenance::UserAssumption, note: $note);
    }

    /**
     * @template V of Money|Rate|int|bool
     *
     * @param  V  $value
     * @return self<V>
     */
    public static function estimate(Money|Rate|int|bool $value, string $source, ?string $asOf = null, ?string $note = null): self
    {
        return new self($value, Provenance::SystemEstimate, $source, $asOf, $note);
    }

    /**
     * @template V of Money|Rate|int|bool
     *
     * @param  V  $value
     * @return self<V>
     */
    public static function verified(Money|Rate|int|bool $value, string $source, ?string $asOf = null, ?string $note = null): self
    {
        return new self($value, Provenance::Verified, $source, $asOf, $note);
    }

    /**
     * El mismo concepto con otro valor (escenario, sensibilidad, solver). El valor
     * nuevo ya no es el original, así que lleva la procedencia de quien lo cambia.
     *
     * @template V of Money|Rate|int|bool
     *
     * @param  V  $value
     * @return self<V>
     */
    public function derive(Money|Rate|int|bool $value, Provenance $provenance, string $source, ?string $note = null): self
    {
        return new self($value, $provenance, $source, null, $note);
    }

    /**
     * @return array{valor: string|int|bool, procedencia: string, procedencia_texto: string, fuente: ?string, fecha: ?string, nota: ?string}
     */
    public function toArray(): array
    {
        $value = $this->value;

        return [
            'valor' => $value instanceof Money || $value instanceof Rate ? $value->toString() : $value,
            'procedencia' => $this->provenance->value,
            'procedencia_texto' => $this->provenance->label(),
            'fuente' => $this->source,
            'fecha' => $this->asOf,
            'nota' => $this->note,
        ];
    }
}
