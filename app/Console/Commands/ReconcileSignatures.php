<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Signing\Signing;
use Illuminate\Console\Command;

/**
 * Safety net of the signing follow-up: brings every open DocuSeal request to DocuSeal's state (a webhook lost while the
 * panel was down, an expiry) and so also fires CLARTO's automatic signature. Scheduled every 15 minutes.
 *
 *   php artisan clarto:firma-conciliar
 */
final class ReconcileSignatures extends Command
{
    protected $signature = 'clarto:firma-conciliar';

    protected $description = 'Check every open signature request with DocuSeal (safety net of the webhook)';

    public function handle(): int
    {
        if (config('firma.driver') !== 'docuseal') {
            $this->line('Firma real desactivada: nada que comprobar.');

            return self::SUCCESS;
        }
        ['checked' => $checked, 'failed' => $failed] = Signing::make()->reconcileOpen();
        $this->line("Comprobadas {$checked} solicitudes abiertas; {$failed} con error.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
