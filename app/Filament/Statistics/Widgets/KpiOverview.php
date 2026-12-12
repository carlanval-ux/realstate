<?php

declare(strict_types=1);

namespace App\Filament\Statistics\Widgets;

use App\Statistics\Kpis;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/** One card per KPI; a KPI without reliable data says so instead of showing a zero. */
final class KpiOverview extends StatsOverviewWidget
{
    use InteractsWithPageFilters;
    use ReadsKpiFilters;

    protected static bool $isDiscovered = false;

    protected static ?int $sort = 1;

    protected ?string $pollingInterval = null;

    protected function getColumns(): int
    {
        return 4;
    }

    /** @return list<Stat> */
    protected function getStats(): array
    {
        $filters = $this->kpiFilters();
        $values = Kpis::summary($filters);

        return collect(Kpis::CARDS)->map(function (array $card, string $key) use ($values, $filters): Stat {
            $value = $values[$key] ?? null;
            $stat = Stat::make(__('estadisticas.kpi.'.$key.'.titulo'), $value === null ? '—' : Kpis::format($value, $card['unit']))
                ->icon($card['icon']);

            return $value === null
                ? $stat->description(Kpis::whyEmpty($key, $filters))->descriptionColor('gray')
                : $stat->description(__('estadisticas.kpi.'.$key.'.ayuda'))->color($card['color']);
        })->values()->all();
    }
}
