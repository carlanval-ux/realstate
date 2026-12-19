<?php

declare(strict_types=1);

namespace App\Intelligence\Analytics\Finance;

use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use JsonSerializable;

/**
 * Proporción en decimal exacto: 0.09 es un 9 %. Sirve para tipos (impuestos,
 * interés, vacancia, crecimiento) y para ratios de resultado (rentabilidades, TIR).
 */
final readonly class Rate implements JsonSerializable
{
    /** Decimales con que se guardan los ratios calculados (rentabilidades, TIR). */
    public const int RESULT_SCALE = 8;

    private BigDecimal $fraction;

    /** Siempre sin ceros a la derecha, para que el mismo tipo se escriba siempre igual («0.1», no «0.10»). */
    private function __construct(BigDecimal $fraction)
    {
        $this->fraction = $fraction->strippedOfTrailingZeros();
    }

    /** Tanto por uno: «0.09». */
    public static function fraction(int|string|BigDecimal $fraction): self
    {
        if ($fraction instanceof BigDecimal) {
            return new self($fraction->strippedOfTrailingZeros());
        }

        try {
            return new self(BigDecimal::of((string) $fraction)->strippedOfTrailingZeros());
        } catch (MathException) {
            throw new InvalidFinanceInput("«{$fraction}» no es un número válido.");
        }
    }

    /** Tanto por ciento: «9» o «1.4». */
    public static function percent(int|string $percent): self
    {
        try {
            return new self(BigDecimal::of((string) $percent)->withPointMovedLeft(2)->strippedOfTrailingZeros());
        } catch (MathException) {
            throw new InvalidFinanceInput("«{$percent}» no es un porcentaje válido.");
        }
    }

    public static function zero(): self
    {
        return new self(BigDecimal::zero());
    }

    /** Cociente de dos importes, redondeado a {@see RESULT_SCALE} decimales. */
    public static function ratio(Money $numerator, Money $denominator): ?self
    {
        if ($denominator->isZero()) {
            return null;
        }

        return new self(BigDecimal::of($numerator->cents)
            ->dividedBy($denominator->cents, self::RESULT_SCALE, RoundingMode::HalfUp)
            ->strippedOfTrailingZeros());
    }

    /** Resultado de un cálculo en coma flotante (solo la TIR), fijado a {@see RESULT_SCALE} decimales. */
    public static function fromFloat(float $value): self
    {
        return new self(BigDecimal::of(sprintf('%.'.self::RESULT_SCALE.'F', $value))->strippedOfTrailingZeros());
    }

    public function plus(self $other): self
    {
        return new self($this->fraction->plus($other->fraction));
    }

    public function minus(self $other): self
    {
        return new self($this->fraction->minus($other->fraction));
    }

    /** Variación relativa: el 10 % aumentado un 20 % es el 12 %. */
    public function scaledBy(self $relativeChange): self
    {
        return new self($this->fraction->multipliedBy(BigDecimal::one()->plus($relativeChange->fraction))->strippedOfTrailingZeros());
    }

    public function clamp(self $min, self $max): self
    {
        if ($this->isLessThan($min)) {
            return $min;
        }

        return $this->isGreaterThan($max) ? $max : $this;
    }

    public function toDecimal(): BigDecimal
    {
        return $this->fraction;
    }

    public function toFloat(): float
    {
        return $this->fraction->toFloat();
    }

    public function isZero(): bool
    {
        return $this->fraction->isZero();
    }

    public function isNegative(): bool
    {
        return $this->fraction->isNegative();
    }

    public function isLessThan(self|string $other): bool
    {
        return $this->fraction->isLessThan($other instanceof self ? $other->fraction : $other);
    }

    public function isGreaterThan(self|string $other): bool
    {
        return $this->fraction->isGreaterThan($other instanceof self ? $other->fraction : $other);
    }

    public function equals(self $other): bool
    {
        return $this->fraction->isEqualTo($other->fraction);
    }

    /** «0.09». */
    public function toString(): string
    {
        return $this->fraction->toString();
    }

    /** «9 %» con hasta dos decimales, para textos. */
    public function toPercentLabel(): string
    {
        $percent = $this->fraction->withPointMovedRight(2)->toScale(2, RoundingMode::HalfUp)->strippedOfTrailingZeros();

        return str_replace('.', ',', $percent->toString()).' %';
    }

    public function jsonSerialize(): string
    {
        return $this->toString();
    }
}
