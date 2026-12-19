<?php

declare(strict_types=1);

namespace App\Intelligence\Analytics\Finance\Residential;

use App\Intelligence\Analytics\Finance\InvalidFinanceInput;
use App\Intelligence\Analytics\Finance\Money;
use App\Intelligence\Analytics\Finance\Provenance;
use App\Intelligence\Analytics\Finance\Rate;
use App\Intelligence\Analytics\Finance\Traced;

/**
 * Entradas que se pueden mover en escenarios y en tablas de sensibilidad.
 *
 * Los importes se mueven en porcentaje relativo («-0.1» = un 10 % menos); los
 * tipos, en puntos («0.01» = un punto más). Vacancia y tipo de interés no bajan
 * de 0 (ni la vacancia sube del 100 %); un importe no baja de cero.
 */
enum Variable: string
{
    case PurchasePrice = 'precio_compra';
    case MonthlyRent = 'renta_mensual';
    case VacancyRate = 'vacancia';
    case RenovationCost = 'reforma';
    case ResalePrice = 'precio_reventa';
    case InterestRate = 'tipo_interes';
    case RentGrowth = 'crecimiento_renta';
    case DiscountRate = 'tasa_descuento';

    public function property(): string
    {
        return match ($this) {
            self::PurchasePrice => 'purchasePrice',
            self::MonthlyRent => 'monthlyRent',
            self::VacancyRate => 'vacancyRate',
            self::RenovationCost => 'renovationCost',
            self::ResalePrice => 'resalePrice',
            self::InterestRate => 'loanInterestRate',
            self::RentGrowth => 'rentGrowthRate',
            self::DiscountRate => 'discountRate',
        };
    }

    public function label(): string
    {
        return ResidentialInput::label($this->property());
    }

    /** True si se mueve en porcentaje relativo (importes); false si en puntos (tipos). */
    public function isRelative(): bool
    {
        return in_array($this, [self::PurchasePrice, self::MonthlyRent, self::RenovationCost, self::ResalePrice], true);
    }

    /** Valor de la entrada movido «delta», con la procedencia de quien lo mueve. */
    public function apply(ResidentialInput $input, string $delta, Provenance $provenance, string $source): ResidentialInput
    {
        $change = Rate::fraction($delta);

        if ($change->isZero()) {
            return $input;
        }

        /** @var Traced<Money|Rate> $current */
        $current = $input->{$this->property()};
        $note = 'Original: '.$current->value->toString().' ('.$current->provenance->label().').';

        if ($this->isRelative()) {
            if ($change->isLessThan('-1')) {
                throw new InvalidFinanceInput('Un importe no puede bajar más de un 100 %.');
            }

            $value = $current->value->times($change->toDecimal()->plus(1));
            $value = $value->isNegative() ? Money::zero() : $value;
        } else {
            $value = $current->value->plus($change);

            if (in_array($this, [self::VacancyRate, self::InterestRate], true)) {
                $value = $value->clamp(Rate::zero(), $this === self::VacancyRate ? Rate::fraction('1') : Rate::fraction('0.5'));
            }
        }

        return $input->with([$this->property() => $current->derive($value, $provenance, $source, $note)]);
    }
}
