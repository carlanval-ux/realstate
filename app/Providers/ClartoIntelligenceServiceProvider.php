<?php

declare(strict_types=1);

namespace App\Providers;

use App\Casafari\Alerts;
use App\Casafari\Casafari;
use App\Casafari\DailyReport;
use App\Casafari\Models\Area;
use App\Casafari\PrivateSellers;
use App\Casafari\Spending;
use App\Console\Commands\CasafariPrivateSellers;
use App\Console\Commands\Intelligence\FindDuplicates;
use App\Filament\Casafari\AlertsTable;
use App\Filament\Casafari\AreasTable;
use App\Filament\Casafari\CallBackTask;
use App\Filament\Casafari\PrivateSellersPage;
use App\Filament\Casafari\PrivateSellersTask;
use App\Filament\Casafari\ReportPage;
use App\Filament\Casafari\ReportsPage;
use App\Filament\Casafari\SpendingPage;
use App\Filament\Casafari\ToolsPage;
use App\Filament\Casafari\TrendChart;
use App\Filament\Casafari\ZonesPage;
use App\Filament\Intelligence\ComparablesPage;
use App\Filament\Intelligence\IntelligenceScreens;
use App\Filament\Intelligence\Prompts\AiInstructionsPage;
use App\Filament\Intelligence\StudyResource;
use App\Filament\Pages\ServiceProviders;
use App\Http\Controllers\CasafariDailyController;
use App\Http\Middleware\IntelligenceOnlyFence;
use App\Intelligence\Data\Models\Retention;
use App\Intelligence\Data\ProviderRegistry;
use App\Intelligence\Data\Providers\Sources;
use App\Intelligence\Documents\StudyDocuments;
use App\Intelligence\IntelligenceAccess;
use App\Modules\ClartoModules;
use Filament\Navigation\NavigationGroup;
use Filament\PanelRegistry;
use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Illuminate\Console\Application as Artisan;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\RealEstate\Application\Filament\Pages\Dashboard;
use Livewire\Finder\Finder;
use Livewire\Livewire;

/**
 * «Inteligencia inmobiliaria» (docs/clarto/inteligencia-inmobiliaria.md), module clarto-inteligencia, separate from
 * «Valoraciones automáticas» (it reads their tables, never writes them). Registered in bootstrap/providers.php;
 * touches no module file.
 *
 * Where the Phase 1 blocks plug in (one line each, so parallel branches only meet in trivial conflicts):
 *  - Filament pages and resources (block 4, also 6): a class name in PAGES or RESOURCES. Panel classes have to be
 *    added in register(), not boot(), or their routes are missing; the «Inteligencia» group appears with them.
 *  - Everything else: one line per block in boot() (adapters in the registry, commands, schedules, gates).
 */
final class ClartoIntelligenceServiceProvider extends ServiceProvider
{
    /** @var list<class-string> panel pages (staff panel), filtered by class_exists */
    public const PAGES = [
        ComparablesPage::class,      // block 4
        AiInstructionsPage::class,   // block 6
        PrivateSellersPage::class,   // «CASAFARI» menu
        ToolsPage::class,
        ReportsPage::class,
        ReportPage::class,
        ZonesPage::class,
        SpendingPage::class,
    ];

    /** @var list<class-string> panel resources, filtered by class_exists */
    public const RESOURCES = [
        StudyResource::class,
    ];

    public function register(): void
    {
        $this->app->singleton(ProviderRegistry::class);

        ClartoModules::implement(IntelligenceAccess::MODULE,
            settingsUrl: fn (): ?string => rescue(fn () => ServiceProviders::tabUrl('inteligencia'), null, false));

        $pages = array_values(array_filter(self::PAGES, 'class_exists'));
        $resources = array_values(array_filter(self::RESOURCES, 'class_exists'));
        if ($pages === [] && $resources === []) {
            return;
        }
        $add = function (PanelRegistry $registry) use ($pages, $resources): void {
            foreach ($registry->all() as $panel) {
                if ($panel->getId() === 'admin' && ! in_array($pages[0] ?? $resources[0], [...$panel->getPages(), ...$panel->getResources()], true)) {
                    $panel->pages($pages)->resources($resources)
                        ->authenticatedTenantRoutes(fn () => Route::get('inteligencia/casafari/particulares/{daily}.pdf', CasafariDailyController::class)->whereNumber('daily')->name('casafari.diario'))
                        ->navigationGroups([NavigationGroup::make(fn (): string => __('inteligencia.menu')), NavigationGroup::make('CASAFARI')])
                        ->middleware([IntelligenceOnlyFence::class], isPersistent: true);
                }
            }
            $components = $pages;
            foreach ($resources as $resource) {
                foreach ($resource::getPages() as $page) {
                    $components[] = $page->getPage();
                }
            }
            foreach ($components as $class) {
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
        IntelligenceAccess::defineGates();
        // A company created later gets the module's roles and a «staff» with its permissions (the base roles are only seeded for the first).
        Team::created(fn (Team $team) => IntelligenceAccess::ensureTeamRoles($team->getKey(), newCompany: true));
        FilamentView::registerRenderHook(PanelsRenderHook::HEAD_END, fn (): string => IntelligenceOnlyFence::navigationCss());

        // Daily purge of what a licence no longer lets us keep (conservar_hasta).
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->call(fn () => Retention::purgeExpired())->name('clarto-inteligencia-purga')->dailyAt('03:30')->onOneServer()->withoutOverlapping();
        });

        // ── Phase 1 blocks: one line each ───────────────────────────────────────────────────────────────────
        Sources::boot($this->app); // Block 2 (sources and history)
        // Block 3 (valuation and market engine):
        // Block 4 (screens and study flow):
        IntelligenceScreens::boot();
        // Block 5 (documents and links):
        StudyDocuments::boot();
        // Block 6 (AI): page in PAGES; flows in App\Intelligence\Ai\AiFlows (another block adds its own with AiFlows::define(...) here).
        // Phase 2 (#205, duplicates across sources): command and nightly matching after the own history.
        Artisan::starting(function (Artisan $artisan): void {
            $artisan->resolveCommands([FindDuplicates::class, CasafariPrivateSellers::class]);
        });
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('clarto:inteligencia-duplicados')->dailyAt('03:55')->when(fn (): bool => ClartoModules::enabled(IntelligenceAccess::MODULE))
                ->onOneServer()->withoutOverlapping();
        });

        // «CASAFARI»: private sellers of the zones turned on, the balance every hour and nothing kept over 12 months.
        View::addNamespace('casafari', app_path('Casafari/views'));
        Livewire::component('clarto-casafari-areas', AreasTable::class);
        Livewire::component('clarto-grafica', TrendChart::class);
        Livewire::component('clarto-casafari-alertas', AlertsTable::class);
        Livewire::component('clarto-casafari-tarea', PrivateSellersTask::class);
        FilamentView::registerRenderHook(PanelsRenderHook::PAGE_HEADER_WIDGETS_BEFORE,
            fn (): string => PrivateSellersTask::canView() ? Blade::render("@livewire('clarto-casafari-tarea', [], key('clarto-casafari-tarea'))") : '', scopes: Dashboard::class);
        Livewire::component('clarto-casafari-volver', CallBackTask::class);
        FilamentView::registerRenderHook(PanelsRenderHook::PAGE_HEADER_WIDGETS_BEFORE,
            fn (): string => CallBackTask::canView() ? Blade::render("@livewire('clarto-casafari-volver', [], key('clarto-casafari-volver'))") : '', scopes: Dashboard::class);
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $on = fn (): bool => Casafari::configured() && ClartoModules::enabled(IntelligenceAccess::MODULE);
            $schedule->command('clarto:casafari-particulares')->dailyAt('07:30')->timezone('Europe/Madrid')->when($on)->runInBackground()->onOneServer()->withoutOverlapping(120);
            $schedule->call(fn () => DailyReport::sendPending())->name('clarto-casafari-avisos')->everyFiveMinutes()->when($on)->onOneServer()->withoutOverlapping();
            $schedule->call(fn () => Spending::watch())->name('clarto-casafari-saldo')->hourly()->when($on)->onOneServer()->withoutOverlapping();
            $schedule->call(fn () => Alerts::enforceLimits())->name('clarto-casafari-alertas')->everyFiveMinutes()->when(fn (): bool => Casafari::configured())->onOneServer()->withoutOverlapping();
            $schedule->call(function (): void {
                PrivateSellers::fillTowns(1);
                Area::assignLeads();
            })->name('clarto-casafari-ciudades')->hourlyAt(20)->when($on)->onOneServer()->withoutOverlapping();
            $schedule->call(fn () => PrivateSellers::purgeExpired())->name('clarto-casafari-purga')->dailyAt('03:35')->onOneServer()->withoutOverlapping();
        });
    }
}
