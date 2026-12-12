<?php

declare(strict_types=1);

namespace App\Filament\Statistics\Widgets;

use App\Statistics\Kpis;
use Filament\Widgets\ChartWidget;
use Filament\Widgets\Concerns\InteractsWithPageFilters;

/** Fees charged (net of refunds for lost arras), per responsible person or per collaborator: FeesChart::make(['by' => …]). */
final class FeesChart extends ChartWidget
{
    use InteractsWithPageFilters;
    use ReadsKpiFilters;

    protected static bool $isDiscovered = false;

    protected static ?int $sort = 5;

    protected ?string $maxHeight = '280px';

    protected ?string $pollingInterval = null;

    /** responsible | collaborator */
    public string $by = 'responsible';

    public function getHeading(): string
    {
        return __('estadisticas.graficas.honorarios_'.$this->by);
    }

    protected function getType(): string
    {
        return 'bar';
    }

    /** @return array<string, mixed> */
    protected function getData(): array
    {
        $rows = $this->by === 'collaborator' ? Kpis::byCollaborator($this->kpiFilters()) : Kpis::byResponsible($this->kpiFilters());
        $rows = array_filter($rows, fn (array $row): bool => (float) $row['honorarios'] !== 0.0);

        return [
            'labels' => array_keys($rows),
            'datasets' => [['label' => __('estadisticas.kpi.honorarios.titulo'), 'data' => array_values(array_map(fn (array $row) => $row['honorarios'], $rows)),
                'backgroundColor' => Kpis::CHART_COLORS['honorarios'], 'borderColor' => Kpis::CHART_COLORS['honorarios']]],
        ];
    }

    /** @return array<string, mixed> */
    protected function getOptions(): array
    {
        return ['indexAxis' => 'y', 'plugins' => ['legend' => ['display' => false]], 'scales' => ['x' => ['beginAtZero' => true]]];
    }
}
