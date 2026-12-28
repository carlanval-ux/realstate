<?php

namespace App\Providers;

use App\Livewire\AuthorizeResourceActions;
use App\Tables\PropertiesTable;
use Filament\Schemas\Components\Tabs;
use Filament\Tables\Table;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Liberu\RealEstate\Application\Http\Middleware\ConfigureFilamentNavigationGroups;
use Liberu\RealEstate\PortalsReportingFilament\Resources\PortalReportResource;
use Liberu\RealEstate\PropertiesFilament\Resources\PropertyResource\Pages\ListProperties;
use Livewire\Livewire;

/**
 * Admin panel presentation and action permissions that the published modules do
 * not provide. It lives here because composer install overwrites any edit made
 * inside modules/.
 */
class AdminPanelServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Livewire reads its hooks when it boots, before this provider does.
        Livewire::componentHook(AuthorizeResourceActions::class);

        $this->app->bind(Table::class, fn (Application $app, array $parameters): Table => $parameters['livewire'] instanceof ListProperties
            ? new PropertiesTable($parameters['livewire'])
            : new Table($parameters['livewire']));
    }

    public function boot(): void
    {
        // The module leaves this resource in a hard-coded Russian group. The middleware
        // is resolved after SetLocale, so the label is translated for the visitor.
        $this->app->afterResolving(ConfigureFilamentNavigationGroups::class, function (): void {
            if (class_exists(PortalReportResource::class)) {
                PortalReportResource::navigationGroup(__('filament.nav_groups.marketing_portals'));
                PortalReportResource::navigationSort(30);
            }
        });

        // Tabs that do not fit move to a menu instead of being cut off.
        Tabs::configureUsing(fn (Tabs $tabs): Tabs => $tabs->scrollable(false));
    }
}
