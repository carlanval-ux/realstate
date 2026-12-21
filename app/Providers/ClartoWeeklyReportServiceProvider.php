<?php

declare(strict_types=1);

namespace App\Providers;

use App\Console\Commands\TestWeeklyReport;
use App\Filament\Pages\WeeklyReportHistoryPage;
use App\Filament\Pages\WeeklyReportPage;
use App\Filament\Pages\WeeklyReportSettingsPage;
use App\Filament\Pages\WeeklyUpdateForm;
use App\Models\Communication;
use App\WeeklyReport\WeeklyChat;
use App\WeeklyReport\WeeklyReports;
use Filament\PanelRegistry;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;
use Livewire\Finder\Finder;
use Livewire\Livewire;

/**
 * «Informe semanal de socios» (docs/clarto/informe-semanal.md). Registered from ClartoServiceProvider::register();
 * touches no module file.
 */
final class ClartoWeeklyReportServiceProvider extends ServiceProvider
{
    private const PAGES = [WeeklyUpdateForm::class, WeeklyReportPage::class, WeeklyReportSettingsPage::class, WeeklyReportHistoryPage::class];

    public function register(): void
    {
        $add = function (PanelRegistry $registry): void {
            foreach ($registry->all() as $panel) {
                if ($panel->getId() === 'admin' && ! in_array(WeeklyReportPage::class, $panel->getPages(), true)) {
                    $panel->pages(self::PAGES);
                }
            }
            foreach (self::PAGES as $class) {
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
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            // Every five minutes; each company's reminder goes out once, on its day and from its time (off by default).
            $schedule->call(fn () => WeeklyReports::runScheduled())->name('clarto-informe-semanal')->everyFiveMinutes()->onOneServer()->withoutOverlapping(10);
            // Two hours before the deadline, a WhatsApp to the partners with the agent who have not sent (once each).
            $schedule->call(fn () => WeeklyChat::remindBeforeDeadline())->name('clarto-informe-semanal-plazo')->everyFiveMinutes()->onOneServer()->withoutOverlapping(10);
        });

        // A partner's WhatsApp, with «Rellenar por WhatsApp» on → the conversation goes on in the queue. Never breaks the webhook.
        Communication::created(fn (Communication $c) => rescue(fn () => WeeklyChat::received($c), report: true));

        if ($this->app->runningInConsole()) {
            $this->commands([TestWeeklyReport::class]);
        }
    }
}
