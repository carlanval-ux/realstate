<?php

declare(strict_types=1);

namespace App\Filament\Statistics\Widgets;

use App\Statistics\Kpis;
use Filament\Widgets\ChartWidget;
use Filament\Widgets\Concerns\InteractsWithPageFilters;

/** Month by month, within the chosen dates: the counting KPIs as lines. */
final class MonthlyChart extends ChartWidget
{
    use InteractsWithPageFilters;
    use ReadsKpiFilters;

    protected static bool $isDiscovered = false;

    protected static ?int $sort = 2;

    protected int|string|array $columnSpan = 'full';

    protected ?string $maxHeight = '320px';

    protected ?string $pollingInterval = null;

    public function getHeading(): string
    {
        return __('estadisticas.graficas.por_mes');
    }

    protected function getType(): string
    {
        return 'line';
    }

    /** @return array<string, mixed> */
    protected function getData(): array
    {
        $monthly = Kpis::monthly($this->kpiFilters());

        return [
            'labels' => $monthly['labels'],
            'datasets' => collect($monthly['series'])->map(fn (array $values, string $key): array => [
                'label' => __('estadisticas.kpi.'.$key.'.titulo'),
                'data' => $values,
                'borderColor' => Kpis::CHART_COLORS[$key] ?? '#64748b',
                'backgroundColor' => Kpis::CHART_COLORS[$key] ?? '#64748b',
                'tension' => 0.25,
            ])->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    protected function getOptions(): array
    {
        return ['scales' => ['y' => ['beginAtZero' => true, 'ticks' => ['precision' => 0]]]];
    }
}
