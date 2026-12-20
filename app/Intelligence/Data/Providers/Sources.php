<?php

declare(strict_types=1);

namespace App\Intelligence\Data\Providers;

use App\Console\Commands\Intelligence\ImportGva;
use App\Console\Commands\Intelligence\ImportIne;
use App\Console\Commands\Intelligence\ImportMivau;
use App\Console\Commands\Intelligence\ImportMvi;
use App\Console\Commands\Intelligence\ImportRegistradores;
use App\Console\Commands\Intelligence\ImportValencia;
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
 * the free adapters (official sources and CLARTO's own portfolio), the live recording of the own history, the commands
 * (own history, MVI import and one importer per direct official source, #220) and their scheduled runs (only while the
 * module is on).
 */
final class Sources
{
    public static function boot(Application $app): void
    {
        $registry = $app->make(ProviderRegistry::class);
        foreach ([new OfficialCatastro(), new OfficialSeries('mivau'), new OfficialSeries('ine'), new OfficialNotariado(), new OfficialSeries('registradores'), new OfficialSeries('gva'), new StoredClosings(MviImport::SOURCE), new ClartoInventory()] as $provider) {
            $registry->register($provider);
        }

        OwnHistory::observe();

        Artisan::starting(fn (Artisan $artisan) => $artisan->resolveCommands([LoadOfficialIndicators::class, RebuildOwnHistory::class, ImportMvi::class, ImportGva::class, ImportValencia::class, ImportMivau::class, ImportIne::class, ImportRegistradores::class]));
        $schedule = function (Schedule $schedule): void {
            $on = fn (): bool => ClartoModules::enabled(IntelligenceAccess::MODULE);
            $schedule->command('clarto:inteligencia-oficiales')->dailyAt('03:40')->when($on)->onOneServer()->withoutOverlapping();
            $schedule->command('clarto:inteligencia-historico')->dailyAt('03:45')->when($on)->onOneServer()->withoutOverlapping();
            // Direct official sources (#220), after they publish: GVA deposits monthly and tourist dwellings daily (weekly here),
            // MIVAU and INE quarterly or yearly (weekly check), València's map and Registradores (often refused) monthly.
            $schedule->command('clarto:inteligencia-gva')->weeklyOn(1, '04:10')->when($on)->onOneServer()->withoutOverlapping();
            $schedule->command('clarto:inteligencia-mivau')->weeklyOn(2, '04:10')->when($on)->onOneServer()->withoutOverlapping();
            $schedule->command('clarto:inteligencia-ine')->weeklyOn(3, '04:10')->when($on)->onOneServer()->withoutOverlapping();
            $schedule->command('clarto:inteligencia-valencia')->monthlyOn(2, '04:20')->when($on)->onOneServer()->withoutOverlapping();
            $schedule->command('clarto:inteligencia-registradores')->monthlyOn(3, '04:20')->when($on)->onOneServer()->withoutOverlapping();
        };
        $app->resolved(Schedule::class) ? $schedule($app->make(Schedule::class)) : $app->afterResolving(Schedule::class, $schedule);
    }
}
