<?php

declare(strict_types=1);

namespace App\Intelligence\Analytics\Finance\Residential;

use App\Intelligence\Analytics\Finance\AssetType;
use App\Intelligence\Analytics\Finance\InvalidFinanceInput;
use App\Intelligence\Analytics\Finance\InvestmentInput;
use App\Intelligence\Analytics\Finance\Money;
use App\Intelligence\Analytics\Finance\Rate;
use App\Intelligence\Analytics\Finance\Tax\AcquisitionTaxPolicy;
use App\Intelligence\Analytics\Finance\Tax\TransactionType;
use App\Intelligence\Analytics\Finance\Traced;

/**
 * Entrada del análisis de una vivienda para alquilar y vender.
 *
 * Ningún importe ni tipo tiene valor por defecto: el motor no se inventa cifras.
 * Lo que el usuario no sepa lo indica como cero, con su procedencia, y queda a la
 * vista en el resultado. Los importes anuales son del primer año; después crecen
 * con su tasa.
 */
final readonly class ResidentialInput implements InvestmentInput
{
    /** Clave pública y texto de cada entrada, en el orden en que se muestran. */
    public const array FIELDS = [
        'purchasePrice' => ['precio_compra', 'Precio de compra'],
        'referenceValue' => ['valor_referencia', 'Valor de referencia del Catastro'],
        'notaryFees' => ['notaria', 'Notaría'],
        'registryFees' => ['registro', 'Registro de la Propiedad'],
        'gestoriaFees' => ['gestoria', 'Gestoría'],
        'otherPurchaseCosts' => ['otros_gastos_compra', 'Otros gastos de compra'],
        'renovationCost' => ['reforma', 'Reforma'],
        'loanToValue' => ['financiacion_porcentaje', 'Porcentaje financiado del precio'],
        'loanInterestRate' => ['tipo_interes', 'Tipo de interés nominal anual (TIN)'],
        'loanTermYears' => ['plazo_prestamo_anos', 'Plazo del préstamo (años)'],
        'loanOpeningFeeRate' => ['comision_apertura', 'Comisión de apertura'],
        'monthlyRent' => ['renta_mensual', 'Renta mensual'],
        'vacancyRate' => ['vacancia', 'Vacancia (parte del año sin cobrar)'],
        'ibi' => ['ibi', 'IBI anual'],
        'communityFees' => ['comunidad', 'Comunidad anual'],
        'insurance' => ['seguro', 'Seguros anuales'],
        'maintenance' => ['mantenimiento', 'Mantenimiento anual'],
        'managementFeeRate' => ['gestion_alquiler', 'Gestión del alquiler (sobre lo cobrado)'],
        'rentGrowthRate' => ['crecimiento_renta', 'Crecimiento anual de la renta'],
        'costGrowthRate' => ['crecimiento_gastos', 'Crecimiento anual de los gastos'],
        'holdingYears' => ['anos_tenencia', 'Años hasta la venta'],
        'resalePrice' => ['precio_reventa', 'Precio de reventa'],
        'saleCostsRate' => ['gastos_venta', 'Gastos de venta (sobre el precio de reventa)'],
        'discountRate' => ['tasa_descuento', 'Tasa de descuento del VAN'],
    ];

    public const int MAX_HOLDING_YEARS = 50;

    public const int MAX_LOAN_YEARS = 40;

    /**
     * @param  Traced<Money>  $purchasePrice
     * @param  Traced<Money>  $notaryFees
     * @param  Traced<Money>  $registryFees
     * @param  Traced<Money>  $gestoriaFees
     * @param  Traced<Money>  $otherPurchaseCosts  Tasación, comisión de compra, etc.
     * @param  Traced<Money>  $renovationCost  Reforma inicial, impuestos incluidos.
     * @param  Traced<Rate>  $loanToValue  Parte del precio que financia el banco (0 sin préstamo).
     * @param  Traced<Rate>  $loanInterestRate
     * @param  Traced<int>  $loanTermYears
     * @param  Traced<Rate>  $loanOpeningFeeRate  Sobre el importe del préstamo.
     * @param  Traced<Money>  $monthlyRent
     * @param  Traced<Rate>  $vacancyRate
     * @param  Traced<Money>  $ibi
     * @param  Traced<Money>  $communityFees
     * @param  Traced<Money>  $insurance
     * @param  Traced<Money>  $maintenance
     * @param  Traced<Rate>  $managementFeeRate
     * @param  Traced<Rate>  $rentGrowthRate
     * @param  Traced<Rate>  $costGrowthRate
     * @param  Traced<int>  $holdingYears
     * @param  Traced<Money>  $resalePrice  Precio de venta al final de la tenencia, en euros de ese año.
     * @param  Traced<Rate>  $saleCostsRate
     * @param  Traced<Rate>  $discountRate
     * @param  Traced<Money>|null  $referenceValue
     */
    public function __construct(
        public Traced $purchasePrice,
        public TransactionType $transactionType,
        public AcquisitionTaxPolicy $taxPolicy,
        public Traced $notaryFees,
        public Traced $registryFees,
        public Traced $gestoriaFees,
        public Traced $otherPurchaseCosts,
        public Traced $renovationCost,
        public Traced $loanToValue,
        public Traced $loanInterestRate,
        public Traced $loanTermYears,
        public Traced $loanOpeningFeeRate,
        public Traced $monthlyRent,
        public Traced $vacancyRate,
        public Traced $ibi,
        public Traced $communityFees,
        public Traced $insurance,
        public Traced $maintenance,
        public Traced $managementFeeRate,
        public Traced $rentGrowthRate,
        public Traced $costGrowthRate,
        public Traced $holdingYears,
        public Traced $resalePrice,
        public Traced $saleCostsRate,
        public Traced $discountRate,
        public bool $habitualResidence = false,
        public ?Traced $referenceValue = null,
    ) {
        self::amount($purchasePrice, 'purchasePrice', positive: true);

        foreach (['notaryFees', 'registryFees', 'gestoriaFees', 'otherPurchaseCosts', 'renovationCost', 'monthlyRent', 'ibi', 'communityFees', 'insurance', 'maintenance', 'resalePrice'] as $field) {
            self::amount($this->{$field}, $field);
        }

        if ($referenceValue !== null) {
            self::amount($referenceValue, 'referenceValue');
        }

        foreach (['loanToValue', 'vacancyRate', 'managementFeeRate'] as $field) {
            self::rate($this->{$field}, $field, '0', '1');
        }

        self::rate($loanOpeningFeeRate, 'loanOpeningFeeRate', '0', '0.2');
        self::rate($saleCostsRate, 'saleCostsRate', '0', '0.5');
        self::rate($loanInterestRate, 'loanInterestRate', '0', '0.5');

        foreach (['rentGrowthRate', 'costGrowthRate'] as $field) {
            self::rate($this->{$field}, $field, '-0.5', '0.5');
        }

        self::rate($discountRate, 'discountRate', '-0.5', '1');
        self::years($holdingYears, 'holdingYears', 1, self::MAX_HOLDING_YEARS);

        if (! $loanToValue->value->isZero()) {
            self::years($loanTermYears, 'loanTermYears', 1, self::MAX_LOAN_YEARS);
        } else {
            self::years($loanTermYears, 'loanTermYears', 0, self::MAX_LOAN_YEARS);
        }
    }

    public function assetType(): AssetType
    {
        return AssetType::Residential;
    }

    /**
     * Copia con algunas entradas cambiadas (escenarios, sensibilidad, precio máximo).
     *
     * @param  array<string, mixed>  $changes  Nombre de la propiedad => valor nuevo.
     */
    public function with(array $changes): self
    {
        $unknown = array_diff(array_keys($changes), array_keys(get_object_vars($this)));

        if ($unknown !== []) {
            throw new InvalidFinanceInput('Entrada desconocida: '.implode(', ', $unknown).'.');
        }

        return new self(...array_replace(get_object_vars($this), $changes));
    }

    public function hasLoan(): bool
    {
        return ! $this->loanToValue->value->isZero();
    }

    /**
     * @return array<string, Traced>
     */
    public function tracedInputs(): array
    {
        $inputs = [];

        foreach (self::FIELDS as $property => [$key]) {
            if ($this->{$property} instanceof Traced) {
                $inputs[$key] = $this->{$property};
            }
        }

        return $inputs;
    }

    /**
     * Todo lo que determina el resultado, en forma canónica, para la huella.
     *
     * @return array<string, mixed>
     */
    public function canonical(): array
    {
        return [
            'tipologia' => $this->assetType()->value,
            'operacion' => $this->transactionType->value,
            'vivienda_habitual' => $this->habitualResidence,
            'impuestos' => $this->taxPolicy->key(),
            'entradas' => array_map(fn (Traced $traced): array => $traced->toArray(), $this->tracedInputs()),
        ];
    }

    public static function label(string $property): string
    {
        return self::FIELDS[$property][1] ?? $property;
    }

    private static function amount(Traced $traced, string $field, bool $positive = false): void
    {
        if (! $traced->value instanceof Money) {
            throw new InvalidFinanceInput('«'.self::label($field).'» debe ser un importe en euros.');
        }

        if ($traced->value->isNegative() || ($positive && $traced->value->isZero())) {
            throw new InvalidFinanceInput('«'.self::label($field).'» debe ser '.($positive ? 'mayor que cero' : 'cero o positivo').'.');
        }
    }

    private static function rate(Traced $traced, string $field, string $min, string $max): void
    {
        if (! $traced->value instanceof Rate) {
            throw new InvalidFinanceInput('«'.self::label($field).'» debe ser un porcentaje.');
        }

        if ($traced->value->isLessThan($min) || $traced->value->isGreaterThan($max)) {
            throw new InvalidFinanceInput('«'.self::label($field).'» debe estar entre el '.Rate::fraction($min)->toPercentLabel().' y el '.Rate::fraction($max)->toPercentLabel().'.');
        }
    }

    private static function years(Traced $traced, string $field, int $min, int $max): void
    {
        if (! is_int($traced->value) || $traced->value < $min || $traced->value > $max) {
            throw new InvalidFinanceInput('«'.self::label($field)."» debe ser un número entero de años entre {$min} y {$max}.");
        }
    }
}
