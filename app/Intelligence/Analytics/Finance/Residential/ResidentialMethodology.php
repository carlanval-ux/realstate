<?php

declare(strict_types=1);

namespace App\Intelligence\Analytics\Finance\Residential;

use App\Intelligence\Analytics\Finance\AssetType;
use App\Intelligence\Analytics\Finance\CashFlow\Irr;
use App\Intelligence\Analytics\Finance\CashFlow\IrrStatus;
use App\Intelligence\Analytics\Finance\CashFlow\Npv;
use App\Intelligence\Analytics\Finance\CashFlow\Payback;
use App\Intelligence\Analytics\Finance\Decimal;
use App\Intelligence\Analytics\Finance\InvalidFinanceInput;
use App\Intelligence\Analytics\Finance\InvestmentInput;
use App\Intelligence\Analytics\Finance\InvestmentMethodology;
use App\Intelligence\Analytics\Finance\Loan\FrenchLoan;
use App\Intelligence\Analytics\Finance\Money;
use App\Intelligence\Analytics\Finance\Provenance;
use App\Intelligence\Analytics\Finance\Rate;
use App\Intelligence\Analytics\Finance\Tax\TaxAssessment;

/**
 * Inversión en vivienda para alquilar y vender (residencial, v1).
 *
 * Año 0 (la compra), flujo del inversor:
 *   −(precio + impuestos + notaría + registro + gestoría + otros gastos + reforma
 *     + comisión de apertura) + préstamo
 * Préstamo = precio · porcentaje financiado. Comisión de apertura = préstamo · comisión.
 *
 * Años 1…N (N = años hasta la venta):
 *   renta bruta_t    = renta mensual · 12 · (1 + crecimiento renta)^(t−1)
 *   vacancia_t       = renta bruta_t · vacancia
 *   renta cobrada_t  = renta bruta_t − vacancia_t
 *   gestión_t        = renta cobrada_t · gestión
 *   IBI, comunidad, seguro y mantenimiento_t = importe del año 1 · (1 + crecimiento gastos)^(t−1)
 *   resultado de explotación_t = renta cobrada_t − gastos de explotación_t
 *   servicio de la deuda_t = intereses + capital de los meses 12(t−1)+1 … 12t
 *   cash flow_t = resultado de explotación_t − servicio de la deuda_t
 * Año N, además: + reventa − gastos de venta − saldo pendiente del préstamo.
 *
 * Métricas:
 *   rentabilidad bruta = renta anual (sin vacancia) / precio
 *   rentabilidad neta = resultado de explotación del año 1 / inversión total (sin financiación)
 *   capital aportado = −flujo del año 0
 *   rentabilidad sobre capital aportado (cash-on-cash) = cash flow del año 1 / capital aportado
 *   cash flow mensual = cash flow del año 1 / 12
 *   VAN = Σ flujo_t / (1 + tasa de descuento)^t; TIR: {@see Irr}
 *   plazo de recuperación: {@see Payback}, sin la venta y con ella
 *   beneficio neto = Σ flujos del inversor
 *
 * Análisis antes de impuestos sobre la renta (IRPF o Impuesto sobre Sociedades)
 * y sin plusvalía municipal en la venta. Cada importe intermedio se redondea al
 * céntimo, mitad hacia arriba, en el momento en que se calcula.
 */
final class ResidentialMethodology implements InvestmentMethodology
{
    public const string VERSION = 'residencial-1.0.0';

    private const array ACQUISITION = ['purchasePrice', 'referenceValue', 'notaryFees', 'registryFees', 'gestoriaFees', 'otherPurchaseCosts', '@impuestos'];

    private const array OPERATIONS = ['monthlyRent', 'vacancyRate', 'ibi', 'communityFees', 'insurance', 'maintenance', 'managementFeeRate'];

    private const array FINANCING = ['loanToValue', 'loanInterestRate', 'loanTermYears', 'loanOpeningFeeRate'];

    private const array PROJECTION = ['rentGrowthRate', 'costGrowthRate', 'holdingYears'];

    private const array EXIT = ['resalePrice', 'saleCostsRate'];

    public function assetType(): AssetType
    {
        return AssetType::Residential;
    }

    public function version(): string
    {
        return self::VERSION;
    }

    public function analyze(InvestmentInput $input): ResidentialResult
    {
        if (! $input instanceof ResidentialInput) {
            throw new InvalidFinanceInput('La metodología residencial necesita una entrada residencial.');
        }

        $price = $input->purchasePrice->value;
        $taxes = $input->taxPolicy->assess($price, $input->referenceValue?->value, $input->transactionType, $input->habitualResidence);
        $purchaseCosts = $taxes->total()->plus(
            $input->notaryFees->value,
            $input->registryFees->value,
            $input->gestoriaFees->value,
            $input->otherPurchaseCosts->value,
        );
        $acquisitionTotal = $price->plus($purchaseCosts);
        $totalInvestment = $acquisitionTotal->plus($input->renovationCost->value);

        $loanAmount = $input->hasLoan() ? $price->times($input->loanToValue->value) : Money::zero();
        $schedule = $loanAmount->isPositive()
            ? (new FrenchLoan($loanAmount, $input->loanInterestRate->value, $input->loanTermYears->value * 12))->schedule()
            : null;
        $openingFee = $loanAmount->times($input->loanOpeningFeeRate->value);
        $equity = $totalInvestment->plus($openingFee)->minus($loanAmount);

        $holdingYears = $input->holdingYears->value;
        $annualRent = $input->monthlyRent->value->times(12);
        $flows = [$equity->negated()];
        $operatingFlows = [$equity->negated()];
        $cumulative = $equity->negated();
        $years = [];

        for ($year = 1; $year <= $holdingYears; $year++) {
            $rentFactor = Decimal::growth($input->rentGrowthRate->value, $year - 1);
            $costFactor = Decimal::growth($input->costGrowthRate->value, $year - 1);

            $grossRent = $annualRent->times($rentFactor);
            $vacancyLoss = $grossRent->times($input->vacancyRate->value);
            $effectiveRent = $grossRent->minus($vacancyLoss);
            $managementFee = $effectiveRent->times($input->managementFeeRate->value);
            $ibi = $input->ibi->value->times($costFactor);
            $community = $input->communityFees->value->times($costFactor);
            $insurance = $input->insurance->value->times($costFactor);
            $maintenance = $input->maintenance->value->times($costFactor);
            $operatingCosts = $managementFee->plus($ibi, $community, $insurance, $maintenance);
            $noi = $effectiveRent->minus($operatingCosts);

            $debt = $schedule?->forYear($year) ?? ['interest' => Money::zero(), 'principal' => Money::zero()];
            $debtService = $debt['interest']->plus($debt['principal']);
            $cashFlow = $noi->minus($debtService);

            $isExit = $year === $holdingYears;
            $resale = $isExit ? $input->resalePrice->value : Money::zero();
            $saleCosts = $resale->times($input->saleCostsRate->value);
            $payoff = $isExit && $schedule !== null ? $schedule->balanceAfter(12 * $holdingYears) : Money::zero();
            $netSale = $resale->minus($saleCosts)->minus($payoff);
            $equityFlow = $cashFlow->plus($netSale);
            $cumulative = $cumulative->plus($equityFlow);

            $flows[] = $equityFlow;
            $operatingFlows[] = $cashFlow;
            $years[] = new YearRow(
                $year, $grossRent, $vacancyLoss, $effectiveRent, $managementFee, $ibi, $community, $insurance,
                $maintenance, $operatingCosts, $noi, $debt['interest'], $debt['principal'], $debtService, $cashFlow,
                $resale, $saleCosts, $payoff, $netSale, $equityFlow, $cumulative,
            );
        }

        $first = $years[0];
        $irr = Irr::of($flows);

        return new ResidentialResult(
            methodologyVersion: self::VERSION,
            input: $input,
            taxes: $taxes,
            purchaseCosts: $purchaseCosts,
            acquisitionTotal: $acquisitionTotal,
            totalInvestment: $totalInvestment,
            loanAmount: $loanAmount,
            loanOpeningFee: $openingFee,
            schedule: $schedule,
            equity: $equity,
            years: $years,
            equityFlows: $flows,
            grossYield: Rate::ratio($annualRent, $price),
            netYield: Rate::ratio($first->netOperatingIncome, $totalInvestment),
            cashOnCash: $equity->isPositive() ? Rate::ratio($first->cashFlow, $equity) : null,
            annualCashFlow: $first->cashFlow,
            monthlyCashFlow: $first->cashFlow->dividedBy(12),
            npv: Npv::of($input->discountRate->value, $flows),
            irr: $irr,
            paybackYears: Payback::years($operatingFlows),
            paybackYearsWithSale: Payback::years($flows),
            netProfit: Money::zero()->plus(...$flows),
            metricProvenance: $this->provenance($input, $taxes),
            warnings: $this->warnings($input, $taxes, $schedule !== null, $equity, $first, $irr->status),
        );
    }

    /**
     * Procedencia de cada métrica: la menos firme de las entradas de las que depende.
     *
     * @return array<string, array{provenance: Provenance, inputs: list<string>}>
     */
    private function provenance(ResidentialInput $input, TaxAssessment $taxes): array
    {
        $operating = [...self::ACQUISITION, 'renovationCost', ...self::OPERATIONS];
        $leveraged = [...$operating, ...self::FINANCING];
        $projected = [...$leveraged, ...self::PROJECTION];
        $withExit = [...$projected, ...self::EXIT];

        $dependencies = [
            'rentabilidad_bruta' => ['purchasePrice', 'monthlyRent'],
            'rentabilidad_neta' => $operating,
            'rentabilidad_capital_aportado' => $leveraged,
            'cash_flow_anual' => $leveraged,
            'cash_flow_mensual' => $leveraged,
            'van' => [...$withExit, 'discountRate'],
            'tir' => $withExit,
            'plazo_recuperacion_anos' => $projected,
            'plazo_recuperacion_con_venta_anos' => $withExit,
            'beneficio_neto' => $withExit,
        ];

        $result = [];

        foreach ($dependencies as $metric => $properties) {
            $keys = [];
            $provenances = [];

            foreach ($properties as $property) {
                if ($property === '@impuestos') {
                    $keys[] = 'impuestos';
                    $provenances[] = $taxes->provenance();

                    continue;
                }

                $traced = $input->{$property};

                if ($traced === null) {
                    continue;
                }

                $keys[] = ResidentialInput::FIELDS[$property][0];
                $provenances[] = $traced->provenance;
            }

            $result[$metric] = ['provenance' => Provenance::weakest(...$provenances), 'inputs' => $keys];
        }

        return $result;
    }

    /**
     * @return list<string>
     */
    private function warnings(ResidentialInput $input, TaxAssessment $taxes, bool $hasLoan, Money $equity, YearRow $first, IrrStatus $irr): array
    {
        $warnings = ['Análisis antes de impuestos sobre la renta (IRPF o Impuesto sobre Sociedades) y sin plusvalía municipal en la venta.'];

        foreach ($taxes->warnings as $warning) {
            $warnings[] = $warning;
        }

        if ($hasLoan) {
            $warnings[] = 'El préstamo se calcula sobre el precio de compra; el banco puede financiar sobre la tasación si es menor.';

            if ($input->loanTermYears->value > $input->holdingYears->value) {
                $warnings[] = 'El préstamo se cancela al vender, sin comisión por amortización anticipada.';
            }
        }

        if ($input->vacancyRate->value->equals(Rate::fraction('1'))) {
            $warnings[] = 'Vacancia del 100 %: el inmueble no genera ingresos por alquiler.';
        }

        if ($first->netOperatingIncome->isNegative()) {
            $warnings[] = 'El primer año los gastos de explotación superan la renta cobrada.';
        }

        if (! $equity->isPositive()) {
            $warnings[] = 'El capital aportado es cero o negativo: la rentabilidad sobre capital aportado no tiene sentido y no se calcula.';
        }

        if ($irr === IrrStatus::Multiple) {
            $warnings[] = 'Los flujos cambian de signo varias veces y hay más de una TIR: decide con el VAN.';
        } elseif ($irr === IrrStatus::None) {
            $warnings[] = 'Con estos flujos no existe TIR.';
        }

        return $warnings;
    }
}
