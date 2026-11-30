<?php

declare(strict_types=1);

namespace App\Providers;

use App\Filament\Pages\WeeklyReportPage;
use App\Filament\Pages\WeeklyReportSettingsPage;
use App\Filament\Pages\WeeklyUpdateForm;
use App\WeeklyReport\WeeklyReports;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * «Informe semanal de socios» (docs/clarto/informe-semanal.md). Registered from ClartoServiceProvider::register();
 * touches no module file.
 */
final class ClartoWeeklyReportServiceProvider extends ServiceProvider
{
    private const PAGES = [WeeklyUpdateForm::class, WeeklyReportPage::class, WeeklyReportSettingsPage::class];

    public function register(): void
    {
        $add = function (\Filament\PanelRegistry $registry): void {
            foreach ($registry->all() as $panel) {
                if ($panel->getId() === 'admin' && ! in_array(WeeklyReportPage::class, $panel->getPages(), true)) {
                    $panel->pages(self::PAGES);
                }
            }
            foreach (self::PAGES as $class) {
                [, $name] = app(\Livewire\Finder\Finder::class)->parseNamespaceAndName($class);
                \Livewire\Livewire::component($name, $class);
            }
        };
        $this->app->resolved(\Filament\PanelRegistry::class)
            ? $add($this->app->make(\Filament\PanelRegistry::class))
            : $this->app->resolving(\Filament\PanelRegistry::class, $add);
    }

    public function boot(): void
    {
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            // Every five minutes; each company's reminder goes out once, on its day and from its time (off by default).
            $schedule->call(fn () => WeeklyReports::runScheduled())->name('clarto-informe-semanal')->everyFiveMinutes()->onOneServer()->withoutOverlapping(10);
        });

        if ($this->app->runningInConsole()) {
            $this->commands([\App\Console\Commands\TestWeeklyReport::class]);
        }
    }
}
