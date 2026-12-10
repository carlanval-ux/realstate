<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Acquisition\LeadClosing;
use Illuminate\Console\Command;

/**
 * Cierre automático de leads (LeadClosing): the daily run (working days, 9:00) and, with --enviar, the planned closing
 * WhatsApp of the 17:30–18:30 window (every minute). Does nothing while CIERRE_LEADS_ACTIVO is off.
 */
final class CloseLeads extends Command
{
    protected $signature = 'clarto:cierre-leads {--enviar : send the closing WhatsApp due now (every minute)}';

    protected $description = 'Automatic closing of valuation leads: daily run, or the due closing WhatsApp with --enviar';

    public function handle(): int
    {
        if (! LeadClosing::active()) {
            $this->line('Cierre automático desactivado (CIERRE_LEADS_ACTIVO).');

            return self::SUCCESS;
        }
        $this->line(json_encode($this->option('enviar') ? LeadClosing::runDue() : LeadClosing::tick(), JSON_UNESCAPED_UNICODE) ?: '');

        return self::SUCCESS;
    }
}
