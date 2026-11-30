<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\InboundMail\InboundMails;
use App\InboundMail\MailSignature;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * Brings the «pies de correo» people already saved to the identity v2.0 default (MailSignature::defaultHtml: their
 * name first, «T. · E. · web»). Never runs by itself: without --aplicar it only lists who would change; with it, each
 * listed footer is replaced. A footer someone wrote by hand is replaced too, so the owner decides first.
 *
 *   php artisan clarto:pie-correo-v2 [--equipo=1]            (simulacro)
 *   php artisan clarto:pie-correo-v2 [--equipo=1] --aplicar
 */
final class UpdateMailSignatures extends Command
{
    protected $signature = 'clarto:pie-correo-v2 {--equipo= : Solo este equipo (id)} {--aplicar : Sustituye los pies guardados; sin esta opción solo los lista}';

    protected $description = 'Replace saved mail footers with the CLARTO identity v2.0 default (dry run unless --aplicar)';

    public function handle(): int
    {
        $apply = (bool) $this->option('aplicar');
        $changed = 0;
        MailSignature::query()->when($this->option('equipo'), fn ($q, $team) => $q->where('team_id', (int) $team))->orderBy('id')
            ->each(function (MailSignature $signature) use ($apply, &$changed): void {
                $user = User::query()->find($signature->user_id);
                if ($user === null) {
                    return;
                }
                $new = MailSignature::defaultHtml($user);
                if (trim((string) $signature->html) === trim(InboundMails::sanitize($new))) {
                    return;
                }
                $changed++;
                $this->line("Equipo {$signature->team_id} · {$user->name}".($apply ? ': actualizado' : ': se actualizaría'));
                if ($apply) {
                    MailSignature::store($user, $signature->team_id, $new);
                }
            });
        $this->line($changed === 0 ? 'Todos los pies guardados ya son los de la identidad v2.0.' : ($apply ? "{$changed} pies actualizados." : "{$changed} pies cambiarían. Simulacro: no se ha cambiado nada (añade --aplicar)."));

        return self::SUCCESS;
    }
}
