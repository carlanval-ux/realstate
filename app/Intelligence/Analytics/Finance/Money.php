<?php

declare(strict_types=1);

namespace App\Intelligence\Analytics\Finance;

use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use JsonSerializable;

/**
 * Importe en euros guardado como número entero de céntimos.
 *
 * Nunca pasa por coma flotante: sumas y restas son enteras y cualquier producto
 * por un porcentaje o un factor se hace en decimal exacto (brick/math) y se
 * redondea al céntimo con «mitad hacia arriba» (HALF_UP, el redondeo comercial).
 */
final readonly class Money implements JsonSerializable
{
    private function __construct(public int $cents) {}

    public static function fromCents(int $cents): self
    {
        return new self($cents);
    }

    public static function zero(): self
    {
        return new self(0);
    }

    /**
     * «150000», «150000.5» o «150000.50». Más de dos decimales es un error: los
     * importes de entrada no se redondean en silencio.
     */
    public static function euros(int|string $amount): self
    {
        try {
            $decimal = BigDecimal::of((string) $amount);
        } catch (MathException) {
            throw new InvalidFinanceInput("«{$amount}» no es un importe válido.");
        }

        if ($decimal->strippedOfTrailingZeros()->getScale() > 2) {
            throw new InvalidFinanceInput("«{$amount}» tiene más de dos decimales: indica el importe en euros y céntimos.");
        }

        return self::fromDecimalEuros($decimal);
    }

    /** Euros en decimal exacto → céntimos, redondeando mitad hacia arriba. */
    public static function fromDecimalEuros(BigDecimal $euros): self
    {
        return new self($euros->withPointMovedRight(2)->toScale(0, RoundingMode::HalfUp)->toInt());
    }

    public function plus(self ...$others): self
    {
        $cents = $this->cents;

        foreach ($others as $other) {
            $cents += $other->cents;
        }

        return new self($cents);
    }

    public function minus(self $other): self
    {
        return new self($this->cents - $other->cents);
    }

    public function negated(): self
    {
        return new self(-$this->cents);
    }

    /** Producto por un factor decimal (porcentaje, crecimiento…), redondeado al céntimo. */
    public function times(Rate|BigDecimal|int|string $factor): self
    {
        $factor = $factor instanceof Rate ? $factor->toDecimal() : BigDecimal::of($factor);

        return new self(BigDecimal::of($this->cents)->multipliedBy($factor)->toScale(0, RoundingMode::HalfUp)->toInt());
    }

    /** Reparto en partes iguales (por ejemplo, de anual a mensual), redondeado al céntimo. */
    public function dividedBy(int $parts): self
    {
        if ($parts <= 0) {
            throw new InvalidFinanceInput('No se puede dividir un importe entre cero partes.');
        }

        return new self(BigDecimal::of($this->cents)->dividedBy($parts, 0, RoundingMode::HalfUp)->toInt());
    }

    public static function max(self $a, self $b): self
    {
        return $a->cents >= $b->cents ? $a : $b;
    }

    public static function min(self $a, self $b): self
    {
        return $a->cents <= $b->cents ? $a : $b;
    }

    public function isZero(): bool
    {
        return $this->cents === 0;
    }

    public function isNegative(): bool
    {
        return $this->cents < 0;
    }

    public function isPositive(): bool
    {
        return $this->cents > 0;
    }

    public function isGreaterThan(self $other): bool
    {
        return $this->cents > $other->cents;
    }

    public function equals(self $other): bool
    {
        return $this->cents === $other->cents;
    }

    public function toDecimal(): BigDecimal
    {
        return BigDecimal::ofUnscaledValue($this->cents, 2);
    }

    /** «1234.56» (punto decimal, sin separador de miles): formato estable para guardar y comparar. */
    public function toString(): string
    {
        return $this->toDecimal()->toString();
    }

    public function jsonSerialize(): string
    {
        return $this->toString();
    }
}
