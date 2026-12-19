<?php

declare(strict_types=1);

namespace App\Intelligence\Analytics\Finance\Residential;

use App\Intelligence\Analytics\Finance\CashFlow\IrrResult;
use App\Intelligence\Analytics\Finance\InvestmentResult;
use App\Intelligence\Analytics\Finance\Loan\AmortizationRow;
use App\Intelligence\Analytics\Finance\Loan\AmortizationSchedule;
use App\Intelligence\Analytics\Finance\Money;
use App\Intelligence\Analytics\Finance\OutputMetric;
use App\Intelligence\Analytics\Finance\Provenance;
use App\Intelligence\Analytics\Finance\Rate;
use App\Intelligence\Analytics\Finance\Tax\TaxAssessment;
use App\Intelligence\Analytics\Finance\Tax\TaxLine;
use App\Intelligence\Analytics\Finance\Traced;

final readonly class ResidentialResult implements InvestmentResult
{
    /**
     * @param  list<YearRow>  $years
     * @param  list<Money>  $equityFlows  Flujos del inversor, del año 0 (compra) al último (con la venta).
     * @param  array<string, array{provenance: Provenance, inputs: list<string>}>  $metricProvenance
     * @param  list<string>  $warnings
     */
    public function __construct(
        public string $methodologyVersion,
        public ResidentialInput $input,
        public TaxAssessment $taxes,
        public Money $purchaseCosts,
        public Money $acquisitionTotal,
        public Money $totalInvestment,
        public Money $loanAmount,
        public Money $loanOpeningFee,
        public ?AmortizationSchedule $schedule,
        public Money $equity,
        public array $years,
        public array $equityFlows,
        public ?Rate $grossYield,
        public ?Rate $netYield,
        public ?Rate $cashOnCash,
        public Money $annualCashFlow,
        public Money $monthlyCashFlow,
        public Money $npv,
        public IrrResult $irr,
        public ?string $paybackYears,
        public ?string $paybackYearsWithSale,
        public Money $netProfit,
        public array $metricProvenance,
        public array $warnings,
    ) {}

    public function metric(OutputMetric $metric): Money|Rate|null
    {
        return match ($metric) {
            OutputMetric::GrossYield => $this->grossYield,
            OutputMetric::NetYield => $this->netYield,
            OutputMetric::CashOnCash => $this->cashOnCash,
            OutputMetric::AnnualCashFlow => $this->annualCashFlow,
            OutputMetric::MonthlyCashFlow => $this->monthlyCashFlow,
            OutputMetric::Npv => $this->npv,
            OutputMetric::Irr => $this->irr->rate(),
            OutputMetric::NetProfit => $this->netProfit,
        };
    }

    public function provenanceOf(string $metricKey): Provenance
    {
        return $this->metricProvenance[$metricKey]['provenance'];
    }

    public function fingerprint(): string
    {
        return hash('sha256', json_encode(
            ['metodologia' => $this->methodologyVersion, 'entrada' => $this->input->canonical()],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        ));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $values = [
            'rentabilidad_bruta' => $this->grossYield?->toString(),
            'rentabilidad_neta' => $this->netYield?->toString(),
            'rentabilidad_capital_aportado' => $this->cashOnCash?->toString(),
            'cash_flow_anual' => $this->annualCashFlow->toString(),
            'cash_flow_mensual' => $this->monthlyCashFlow->toString(),
            'van' => $this->npv->toString(),
            'tir' => $this->irr->rate()?->toString(),
            'plazo_recuperacion_anos' => $this->paybackYears,
            'plazo_recuperacion_con_venta_anos' => $this->paybackYearsWithSale,
            'beneficio_neto' => $this->netProfit->toString(),
        ];

        $metrics = [];

        foreach ($values as $key => $value) {
            $metrics[$key] = [
                'valor' => $value,
                'procedencia' => $this->metricProvenance[$key]['provenance']->value,
                'procedencia_texto' => $this->metricProvenance[$key]['provenance']->label(),
                'entradas' => $this->metricProvenance[$key]['inputs'],
            ];
        }

        return [
            'metodologia' => $this->methodologyVersion,
            'tipologia' => $this->input->assetType()->value,
            'huella' => $this->fingerprint(),
            'entradas' => array_map(fn (Traced $traced): array => $traced->toArray(), $this->input->tracedInputs()),
            'operacion' => $this->input->transactionType->value,
            'vivienda_habitual' => $this->input->habitualResidence,
            'compra' => [
                'precio' => $this->input->purchasePrice->value->toString(),
                'impuestos' => array_map(fn (TaxLine $line): array => $line->toArray(), $this->taxes->lines),
                'total_impuestos' => $this->taxes->total()->toString(),
                'gastos_compra' => $this->purchaseCosts->toString(),
                'total_adquisicion' => $this->acquisitionTotal->toString(),
                'reforma' => $this->input->renovationCost->value->toString(),
                'inversion_total' => $this->totalInvestment->toString(),
            ],
            'financiacion' => [
                'prestamo' => $this->loanAmount->toString(),
                'comision_apertura' => $this->loanOpeningFee->toString(),
                'cuota_mensual' => ($this->schedule === null ? Money::zero() : $this->schedule->payment)->toString(),
                'intereses_totales' => ($this->schedule?->totalInterest() ?? Money::zero())->toString(),
                'cuadro' => $this->schedule === null ? [] : array_map(fn (AmortizationRow $row): array => $row->toArray(), $this->schedule->rows),
            ],
            'capital_aportado' => $this->equity->toString(),
            'anos' => array_map(fn (YearRow $row): array => $row->toArray(), $this->years),
            'flujos_inversor' => array_map(fn (Money $flow): string => $flow->toString(), $this->equityFlows),
            'metricas' => $metrics,
            'tir_detalle' => $this->irr->toArray(),
            'avisos' => $this->warnings,
        ];
    }
}
