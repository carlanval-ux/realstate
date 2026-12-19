<?php

declare(strict_types=1);

namespace App\Intelligence\Analytics\Finance\Tax;

use App\Intelligence\Analytics\Finance\Money;
use App\Intelligence\Analytics\Finance\Rate;
use App\Intelligence\Analytics\Finance\Traced;

/** Un impuesto de la compra: base, tipo (con su fuente) y cuota = base · tipo, redondeada al céntimo. */
final readonly class TaxLine
{
    /**
     * @param  Traced<Rate>  $rate
     */
    public function __construct(
        public string $key,
        public string $label,
        public Money $base,
        public Traced $rate,
        public Money $amount,
    ) {}

    /**
     * @param  Traced<Rate>  $rate
     */
    public static function apply(string $key, string $label, Money $base, Traced $rate): self
    {
        return new self($key, $label, $base, $rate, $base->times($rate->value));
    }

    /**
     * @return array{concepto: string, texto: string, base: string, tipo: array<string, mixed>, cuota: string}
     */
    public function toArray(): array
    {
        return [
            'concepto' => $this->key,
            'texto' => $this->label,
            'base' => $this->base->toString(),
            'tipo' => $this->rate->toArray(),
            'cuota' => $this->amount->toString(),
        ];
    }
}
