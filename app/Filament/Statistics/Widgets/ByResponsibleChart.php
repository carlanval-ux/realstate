<?php

declare(strict_types=1);

namespace App\Filament\Statistics\Widgets;

use App\Statistics\Kpis;
use Filament\Widgets\ChartWidget;
use Filament\Widgets\Concerns\InteractsWithPageFilters;

/** The counting KPIs per responsible person (team member), within the filters. */
final class ByResponsibleChart extends ChartWidget
{
    use InteractsWithPageFilters;
    use ReadsKpiFilters;

    protected static bool $isDiscovered = false;

    protected static ?int $sort = 3;

    protected ?string $maxHeight = '320px';

    protected ?string $pollingInterval = null;

    public function getHeading(): string
    {
        return __('estadisticas.graficas.por_responsable');
    }

    protected function getType(): string
    {
        return 'bar';
    }

    /** @return array<string, mixed> */
    protected function getData(): array
    {
        return Kpis::chartData(Kpis::byResponsible($this->kpiFilters()));
    }

    /** @return array<string, mixed> */
    protected function getOptions(): array
    {
        return ['indexAxis' => 'y', 'scales' => ['x' => ['beginAtZero' => true, 'ticks' => ['precision' => 0]]]];
    }
}
