<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Transfers\PrivateSetup;
use App\Transfers\TransferException;
use Illuminate\Console\Command;
use Liberu\Foundation\Organizations\Models\Team;

/**
 * Loads the company's private file of «Traspasos» (fee schedule and Word templates), always as drafts. The same file
 * twice adds nothing.
 *
 *   php artisan clarto:traspasos-cargar traspasos-privado.json [--equipo=ID] [--usuario=correo]
 */
final class ImportTransferSetup extends Command
{
    protected $signature = 'clarto:traspasos-cargar {archivo : JSON file} {--equipo= : Company (default: the first that is not personal)} {--usuario= : E-mail of who loads it (default: the owner of the company)}';

    protected $description = 'Load the private fee schedule and templates of business transfers, as drafts';

    public function handle(): int
    {
        $path = (string) $this->argument('archivo');
        $json = is_file($path) ? file_get_contents($path) : false;
        if ($json === false) {
            return $this->refuse(__('traspasos_documentos.carga.sin_archivo'));
        }
        $team = $this->option('equipo') ? Team::query()->find($this->option('equipo')) : Team::query()->where('personal_team', false)->orderBy('id')->first();
        if ($team === null) {
            return $this->refuse(__('traspasos_documentos.carga.sin_equipo'));
        }
        $user = $this->option('usuario') ? User::query()->where('email', $this->option('usuario'))->first() : User::query()->find($team->user_id);
        if ($user === null || ! $team->allUsers()->contains($user)) {
            return $this->refuse(__('traspasos_documentos.carga.sin_usuario'));
        }
        try {
            $made = PrivateSetup::load((int) $team->getKey(), $json, $user);
        } catch (TransferException $e) {
            return $this->refuse($e->getMessage());
        }
        $this->line($made['tarifa'] === null ? __('traspasos_documentos.carga.tarifa_igual') : __('traspasos_documentos.carga.tarifa', ['id' => $made['tarifa']]));
        $this->line(__('traspasos_documentos.carga.plantillas', ['n' => $made['plantillas']]));

        return self::SUCCESS;
    }

    private function refuse(string $why): int
    {
        $this->error($why);

        return self::FAILURE;
    }
}
