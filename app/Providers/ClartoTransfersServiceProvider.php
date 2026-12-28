<?php

declare(strict_types=1);

namespace App\Providers;

use App\Console\Commands\ImportTransferSetup;
use App\Filament\Transfers\QuoteResource;
use App\Filament\Transfers\TariffResource;
use App\Filament\Transfers\TransferResource;
use App\Filament\Transfers\TransfersCluster;
use App\Modules\ClartoModules;
use App\Signing\SignatureRequest;
use App\Transfers\Models\Tariff;
use App\Transfers\SignatureFollowUp;
use App\Transfers\TransferAccess;
use Filament\PanelRegistry;
use Illuminate\Console\Application as Artisan;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Liberu\Foundation\Organizations\Models\Team;
use Livewire\Finder\Finder;
use Livewire\Livewire;

/**
 * «Traspasos», module clarto-traspasos: the file of each business for transfer, internal fee calculator, quotes and
 * engagement letters. It needs no outside account, so it comes on; without an approved fee schedule it quotes nothing.
 */
final class ClartoTransfersServiceProvider extends ServiceProvider
{
    /** @var list<class-string> */
    public const RESOURCES = [QuoteResource::class, TransferResource::class, TariffResource::class];

    public function register(): void
    {
        ClartoModules::implement(TransferAccess::MODULE,
            missingConfiguration: fn (): ?string => Tariff::query()->where('estado', 'aprobada')->exists() ? null : __('traspasos_motivos.sin_tarifa'),
            settingsUrl: fn (): ?string => rescue(fn () => TariffResource::getUrl(), null, false));

        // In register(), not boot(), or their routes are missing (as in ClartoIntelligenceServiceProvider).
        $add = function (PanelRegistry $registry): void {
            foreach ($registry->all() as $panel) {
                if ($panel->getId() === 'admin' && ! in_array(TransfersCluster::class, $panel->getPages(), true)) {
                    $panel->pages([TransfersCluster::class])->resources(self::RESOURCES);
                }
            }
            $components = [TransfersCluster::class];
            foreach (self::RESOURCES as $resource) {
                foreach ($resource::getPages() as $page) {
                    $components[] = $page->getPage();
                }
                array_push($components, ...$resource::getRelations());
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
        View::addNamespace('traspasos', app_path('Transfers/views'));

        SignatureRequest::updated([SignatureFollowUp::class, 'changed']);

        // A company created later: after «Inteligencia inmobiliaria» has made its roles (its provider goes first).
        Team::created(fn (Team $team) => TransferAccess::grantToRoles($team->getKey()));

        Artisan::starting(fn (Artisan $artisan) => $artisan->resolveCommands([ImportTransferSetup::class]));
    }
}
