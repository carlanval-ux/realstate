<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Acquisition\LeadClosing;
use Illuminate\Console\Command;

/**
 * D5 (cierre-automatico-leads.md §7.4.7): the open valuation opportunities that already exist get their closing date,
 * and the overdue ones are spread over 4 weeks, oldest first, at most CIERRE_LEADS_MAX_DIA a day. --simular only lists
 * what it would do (it reads GHL, writes nothing).
 */
final class StartLeadClosings extends Command
{
    protected $signature = 'clarto:cierre-puesta-en-marcha {--simular : only list what would be done}';

    protected $description = 'D5: closing dates for the existing open valuation opportunities, overdue ones spread over 4 weeks';

    public function handle(): int
    {
        $simulate = (bool) $this->option('simular');
        if (! $simulate && ! LeadClosing::active()) {
            $this->error('Activa antes el cierre automático (CIERRE_LEADS_ACTIVO=true) o usa --simular.');

            return self::FAILURE;
        }
        $rows = LeadClosing::backfill($simulate);
        $this->table(['Oportunidad', 'Referencia', 'Solicitud', 'Plazo', 'Fecha calculada', 'Fecha asignada', 'Acción'], array_map('array_values', $rows));
        $overdue = array_filter($rows, fn (array $r): bool => $r['accion'] === 'vencida');
        $days = array_count_values(array_column($overdue, 'asignada'));
        $this->line(sprintf('%s: %d oportunidades abiertas, %d vencidas repartidas en %d días laborables (máx. %d al día)%s.',
            $simulate ? 'SIMULACIÓN' : 'HECHO', count($rows), count($overdue), count($days), $days === [] ? 0 : max($days),
            $simulate ? '; no se ha escrito nada' : ''));

        return self::SUCCESS;
    }
}
