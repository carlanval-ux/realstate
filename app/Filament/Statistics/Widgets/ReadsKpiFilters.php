<?php

declare(strict_types=1);

namespace App\Filament\Statistics\Widgets;

use App\Statistics\KpiFilters;
use Filament\Facades\Filament;

/** The «Estadísticas» page's filters, as App\Statistics\KpiFilters, for its widgets. */
trait ReadsKpiFilters
{
    protected function kpiFilters(): KpiFilters
    {
        return KpiFilters::fromPage((int) Filament::getTenant()?->getKey(), $this->pageFilters);
    }
}
