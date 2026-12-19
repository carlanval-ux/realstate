<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Processes\EcosystemProcesses;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Liberu\Foundation\Organizations\Models\Team;

/**
 * Loads the area «ECOSISTEMA DEL DESPACHO — ROSABAL / CLARTO» with its 14 processes as drafts (nothing is published).
 * Idempotent: what already exists is left untouched.
 *
 *   php artisan clarto:procesos-ecosistema [--team=ID]
 */
final class ProcessesEcosystem extends Command
{
    protected $signature = 'clarto:procesos-ecosistema {--team= : Empresa (por defecto, la primera que no es personal)}';

    protected $description = 'Procesos y conocimiento: área «ECOSISTEMA DEL DESPACHO — ROSABAL / CLARTO» con sus 14 procesos en borrador (idempotente)';

    public function handle(): int
    {
        $team = $this->option('team') ? Team::query()->find($this->option('team')) : Team::query()->where('personal_team', false)->orderBy('id')->first();
        if ($team === null) {
            $this->error('Empresa no encontrada.');

            return self::FAILURE;
        }
        $result = EcosystemProcesses::load($team);
        $this->line(sprintf('Empresa %s: área %s, %d puestos propuestos y %d entradas del mapa nuevas; procesos en borrador creados: %s.',
            $team->name, $result['area'] ? 'creada' : 'ya existía', $result['positions'], $result['map'], implode(', ', $result['processes']) ?: 'ninguno (ya existían)'));

        if (array_key_exists('clarto:asistente-reindexar', Artisan::all())) {
            $this->call('clarto:asistente-reindexar', ['--team' => $team->getKey()]);
        }

        return self::SUCCESS;
    }
}
