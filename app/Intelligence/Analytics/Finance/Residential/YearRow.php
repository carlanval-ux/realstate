<?php

declare(strict_types=1);

namespace App\Intelligence\Analytics\Finance\Residential;

use App\Intelligence\Analytics\Finance\Money;

/** Un año de explotación. El flujo del inversor incluye la venta en el último año. */
final readonly class YearRow
{
    public function __construct(
        public int $year,
        public Money $grossRent,
        public Money $vacancyLoss,
        public Money $effectiveRent,
        public Money $managementFee,
        public Money $ibi,
        public Money $communityFees,
        public Money $insurance,
        public Money $maintenance,
        public Money $operatingCosts,
        public Money $netOperatingIncome,
        public Money $interest,
        public Money $principal,
        public Money $debtService,
        public Money $cashFlow,
        public Money $resalePrice,
        public Money $saleCosts,
        public Money $loanPayoff,
        public Money $netSaleProceeds,
        public Money $equityFlow,
        public Money $cumulativeEquityFlow,
    ) {}

    /**
     * @return array<string, int|string>
     */
    public function toArray(): array
    {
        return [
            'ano' => $this->year,
            'renta_bruta' => $this->grossRent->toString(),
            'perdida_vacancia' => $this->vacancyLoss->toString(),
            'renta_cobrada' => $this->effectiveRent->toString(),
            'gestion_alquiler' => $this->managementFee->toString(),
            'ibi' => $this->ibi->toString(),
            'comunidad' => $this->communityFees->toString(),
            'seguro' => $this->insurance->toString(),
            'mantenimiento' => $this->maintenance->toString(),
            'gastos_explotacion' => $this->operatingCosts->toString(),
            'resultado_explotacion' => $this->netOperatingIncome->toString(),
            'intereses' => $this->interest->toString(),
            'amortizacion' => $this->principal->toString(),
            'servicio_deuda' => $this->debtService->toString(),
            'cash_flow' => $this->cashFlow->toString(),
            'precio_reventa' => $this->resalePrice->toString(),
            'gastos_venta' => $this->saleCosts->toString(),
            'cancelacion_prestamo' => $this->loanPayoff->toString(),
            'neto_venta' => $this->netSaleProceeds->toString(),
            'flujo_inversor' => $this->equityFlow->toString(),
            'flujo_acumulado' => $this->cumulativeEquityFlow->toString(),
        ];
    }
}
