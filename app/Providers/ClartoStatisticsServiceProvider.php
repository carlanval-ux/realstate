<?php

declare(strict_types=1);

namespace App\Providers;

use App\Console\Commands\TestStatistics;
use App\Filament\DealClosingSection;
use App\Filament\Statistics\StatisticsPage;
use App\Filament\Statistics\Widgets\ByCollaboratorChart;
use App\Filament\Statistics\Widgets\ByResponsibleChart;
use App\Filament\Statistics\Widgets\CollectionsChart;
use App\Filament\Statistics\Widgets\FeesChart;
use App\Filament\Statistics\Widgets\KpiOverview;
use App\Filament\Statistics\Widgets\MonthlyChart;
use App\Filament\Statistics\Widgets\PendingKpis;
use Filament\PanelRegistry;
use Illuminate\Support\ServiceProvider;
use Livewire\Finder\Finder;
use Liberu\RealEstate\Properties\Models\Property;
use Livewire\Livewire;

/**
 * «Estadísticas»: KPIs of the portfolio with on-screen filters. Registered from
 * ClartoServiceProvider::register(); touches no module file.
 */
final class ClartoStatisticsServiceProvider extends ServiceProvider
{
    private const LIVEWIRE = [
        StatisticsPage::class, KpiOverview::class, MonthlyChart::class, ByResponsibleChart::class, ByCollaboratorChart::class, FeesChart::class, CollectionsChart::class, PendingKpis::class,
    ];

    public function register(): void
    {
        $add = function (PanelRegistry $registry): void {
            foreach ($registry->all() as $panel) {
                if ($panel->getId() === 'admin' && ! in_array(StatisticsPage::class, $panel->getPages(), true)) {
                    $panel->pages([StatisticsPage::class]);
                }
            }
            foreach (self::LIVEWIRE as $class) {
                [, $name] = app(Finder::class)->parseNamespaceAndName($class);
                Livewire::component($name, $class);
            }
        };
        $this->app->resolved(PanelRegistry::class)
            ? $add($this->app->make(PanelRegistry::class))
            : $this->app->resolving(PanelRegistry::class, $add);
    }

    public function boot(): void
    {
        // «Vendido» / «Alquilado» from the panel: suggest filling in «Cierre de la operación» if it is missing (never required).
        Property::updated(function (Property $property): void {
            if ($property->wasChanged('status')) {
                rescue(fn () => DealClosingSection::suggest($property), report: true);
            }
        });

        if ($this->app->runningInConsole()) {
            $this->commands([TestStatistics::class]);
        }
    }
}
