<?php

declare(strict_types=1);

namespace App\Intelligence\Analytics\Finance;

use Brick\Math\BigDecimal;

/** Métricas de resultado que se pueden comparar, tabular en sensibilidad o fijar como objetivo. */
enum OutputMetric: string
{
    case GrossYield = 'rentabilidad_bruta';
    case NetYield = 'rentabilidad_neta';
    case CashOnCash = 'rentabilidad_capital_aportado';
    case AnnualCashFlow = 'cash_flow_anual';
    case MonthlyCashFlow = 'cash_flow_mensual';
    case Npv = 'van';
    case Irr = 'tir';
    case NetProfit = 'beneficio_neto';

    public function label(): string
    {
        return match ($this) {
            self::GrossYield => 'Rentabilidad bruta',
            self::NetYield => 'Rentabilidad neta',
            self::CashOnCash => 'Rentabilidad sobre capital aportado',
            self::AnnualCashFlow => 'Cash flow del primer año',
            self::MonthlyCashFlow => 'Cash flow mensual del primer año',
            self::Npv => 'VAN',
            self::Irr => 'TIR',
            self::NetProfit => 'Beneficio neto total',
        };
    }

    /** True si es un porcentaje; false si es un importe. */
    public function isRatio(): bool
    {
        return match ($this) {
            self::GrossYield, self::NetYield, self::CashOnCash, self::Irr => true,
            default => false,
        };
    }

    /** Valor numérico comparable: tanto por uno para ratios, euros para importes. */
    public static function numeric(Money|Rate|null $value): ?BigDecimal
    {
        return $value?->toDecimal();
    }

    /** Umbral de un objetivo en su unidad: «0.06» para un 6 %, «1200» para 1.200 €. */
    public function threshold(string $value): Money|Rate
    {
        return $this->isRatio() ? Rate::fraction($value) : Money::euros($value);
    }
}
