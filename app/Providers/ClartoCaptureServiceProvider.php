<?php

declare(strict_types=1);

namespace App\Providers;

use App\Capture\CaptureAccess;
use App\Capture\Engine;
use App\Filament\Capture\AgentPage;
use App\Filament\Capture\AreasPage;
use App\Filament\Capture\CampaignsPage;
use App\Filament\Capture\CaptureCluster;
use App\Filament\Capture\CaptureTask;
use App\Filament\Capture\FunnelPage;
use App\Filament\Capture\IntegrationsPage;
use App\Filament\Capture\OpportunityPage;
use App\Filament\Capture\ProfilesPage;
use App\Filament\Capture\ServicesTable;
use App\Filament\Capture\SettingsPage;
use App\Filament\Capture\StatsPage;
use App\Filament\Capture\SummaryPage;
use App\Filament\Capture\TeamPage;
use App\Filament\Capture\TextsPage;
use App\Modules\ClartoModules;
use Filament\PanelRegistry;
use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\RealEstate\Application\Filament\Pages\Dashboard;
use Livewire\Finder\Finder;
use Livewire\Livewire;

/**
 * «Captación automatizada» (docs/clarto/captacion-automatizada.md), module clarto-captacion-automatizada, off from the
 * start. It reads what CASAFARI's searches brought and never asks for more: turning it off leaves them as they were.
 */
final class ClartoCaptureServiceProvider extends ServiceProvider
{
    public const PAGES = [CaptureCluster::class, SummaryPage::class, FunnelPage::class, OpportunityPage::class, StatsPage::class, CampaignsPage::class, TextsPage::class, ProfilesPage::class, AreasPage::class, TeamPage::class, AgentPage::class, IntegrationsPage::class, SettingsPage::class];

    public function register(): void
    {
        ClartoModules::implement(CaptureAccess::MODULE, settingsUrl: fn (): ?string => rescue(fn () => SettingsPage::getUrl(), null, false));

        // In register(), not boot(), or their routes are missing (as in ClartoIntelligenceServiceProvider).
        $add = function (PanelRegistry $registry): void {
            foreach ($registry->all() as $panel) {
                if ($panel->getId() === 'admin' && ! in_array(CaptureCluster::class, $panel->getPages(), true)) {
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
        View::addNamespace('captacion', app_path('Capture/views'));
        Livewire::component('clarto-captacion-servicios', ServicesTable::class);
        Livewire::component('clarto-captacion-tarea', CaptureTask::class);
        FilamentView::registerRenderHook(PanelsRenderHook::PAGE_HEADER_WIDGETS_BEFORE,
            fn (): string => CaptureTask::canView() ? Blade::render("@livewire('clarto-captacion-tarea', [], key('clarto-captacion-tarea'))") : '', scopes: Dashboard::class);

        // A company created later: after «Inteligencia inmobiliaria» has made its roles (its provider goes first).
        Team::created(fn (Team $team) => CaptureAccess::grantToRoles($team->getKey()));

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->call(fn () => Engine::tick())->name('clarto-captacion-motor')->everyFiveMinutes()->onOneServer()->withoutOverlapping(30);
        });
    }
}
