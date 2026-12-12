<?php

declare(strict_types=1);

namespace App\Filament\Statistics\Widgets;

use App\Statistics\Kpis;
use Filament\Widgets\ChartWidget;
use Filament\Widgets\Concerns\InteractsWithPageFilters;

/** «Prefactura → Notas» per responsible person: € expected, converted into an albarán and lost (before VAT). */
final class CollectionsChart extends ChartWidget
{
    use InteractsWithPageFilters;
    use ReadsKpiFilters;

    protected static bool $isDiscovered = false;

    protected static ?int $sort = 6;

    protected ?string $maxHeight = '280px';

    protected ?string $pollingInterval = null;

    public function getHeading(): string
    {
        return __('estadisticas.graficas.cobros_responsible');
    }

    protected function getType(): string
    {
        return 'bar';
    }

    /** @return array<string, mixed> */
    protected function getData(): array
    {
        $rows = array_filter(Kpis::byResponsible($this->kpiFilters()),
            fn (array $row): bool => array_sum(array_map(fn (string $kpi) => abs((float) $row[$kpi]), Kpis::COLLECTIONS)) > 0);

        return [
            'labels' => array_keys($rows),
            'datasets' => array_map(fn (string $kpi) => ['label' => __('estadisticas.kpi.'.$kpi.'.titulo'),
                'data' => array_values(array_map(fn (array $row) => $row[$kpi], $rows)),
                'backgroundColor' => Kpis::CHART_COLORS[$kpi], 'borderColor' => Kpis::CHART_COLORS[$kpi]], Kpis::COLLECTIONS),
        ];
    }

    /** @return array<string, mixed> */
    protected function getOptions(): array
    {
        return ['indexAxis' => 'y', 'scales' => ['x' => ['beginAtZero' => true]]];
    }
}
