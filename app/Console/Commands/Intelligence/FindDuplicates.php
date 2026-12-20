<?php

declare(strict_types=1);

namespace App\Console\Commands\Intelligence;

use App\Intelligence\Data\Dedup\PropertyLinks;
use App\Intelligence\IntelligenceAccess;
use App\Modules\ClartoModules;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * «Inteligencia inmobiliaria» (#205): automatic matching of the same property or sale arriving by several ways, for
 * every team (or one). Joins without deleting and never overrides a person's decision. Idempotent. Also runs every
 * night after the own history.
 */
final class FindDuplicates extends Command
{
    protected $signature = 'clarto:inteligencia-duplicados {--team= : Solo esta empresa (id)}';

    protected $description = 'Busca el mismo inmueble o la misma venta llegados por varias vías y los une sin borrar nada';

    public function handle(): int
    {
        ClartoModules::ensureEnabled(IntelligenceAccess::MODULE);
        $teams = is_numeric($this->option('team')) ? [(int) $this->option('team')] : DB::table('teams')->orderBy('id')->pluck('id')->all();
        $total = ['unidos' => 0, 'posibles' => 0, 'quitados' => 0];
        foreach ($teams as $team) {
            foreach (PropertyLinks::refresh((int) $team) as $k => $n) {
                $total[$k] += $n;
            }
        }
        $this->info(sprintf('Duplicados: %d empresas revisadas; %d pares unidos, %d posibles para revisar y %d pares quitados.',
            count($teams), $total['unidos'], $total['posibles'], $total['quitados']));

        return self::SUCCESS;
    }
}
