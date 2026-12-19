<?php

declare(strict_types=1);

namespace App\Intelligence\Data\Providers;

use App\Console\Commands\Intelligence\ImportMvi;
use App\Console\Commands\Intelligence\LoadOfficialIndicators;
use App\Console\Commands\Intelligence\RebuildOwnHistory;
use App\Intelligence\Data\ProviderRegistry;
use App\Intelligence\History\OwnHistory;
use App\Intelligence\IntelligenceAccess;
use App\Modules\ClartoModules;
use Illuminate\Console\Application as Artisan;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;

/**
 * Block 2 of «Inteligencia inmobiliaria» plugged in with one line of ClartoIntelligenceServiceProvider::boot():
 * the free adapters (official sources and CLARTO's own portfolio), the live recording of the own history, its two
 * commands and their nightly runs (only while the module is on).
 */
final class Sources
{
    public static function boot(Application $app): void
    {
        $registry = $app->make(ProviderRegistry::class);
        foreach ([new OfficialCatastro(), new OfficialSeries('mivau'), new OfficialSeries('ine'), new OfficialNotariado(), new OfficialSeries('registradores'), new StoredClosings(MviImport::SOURCE), new ClartoInventory()] as $provider) {
            $registry->register($provider);
        }

        OwnHistory::observe();

        Artisan::starting(fn (Artisan $artisan) => $artisan->resolveCommands([LoadOfficialIndicators::class, RebuildOwnHistory::class, ImportMvi::class]));
        $schedule = function (Schedule $schedule): void {
            $on = fn (): bool => ClartoModules::enabled(IntelligenceAccess::MODULE);
            $schedule->command('clarto:inteligencia-oficiales')->dailyAt('03:40')->when($on)->onOneServer()->withoutOverlapping();
            $schedule->command('clarto:inteligencia-historico')->dailyAt('03:45')->when($on)->onOneServer()->withoutOverlapping();
        };
        $app->resolved(Schedule::class) ? $schedule($app->make(Schedule::class)) : $app->afterResolving(Schedule::class, $schedule);
    }
}
