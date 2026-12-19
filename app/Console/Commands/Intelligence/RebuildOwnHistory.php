<?php

declare(strict_types=1);

namespace App\Console\Commands\Intelligence;

use App\Intelligence\History\OwnHistory;
use App\Intelligence\History\ValuationLinks;
use App\Intelligence\IntelligenceAccess;
use App\Modules\ClartoModules;
use Illuminate\Console\Command;

/**
 * «Inteligencia inmobiliaria» (#187): rebuilds CLARTO's own history from what the panel already records — price and
 * status history, closings, free and manual valuations — into clarto_ii_listing_events, clarto_ii_transactions and
 * clarto_ii_valuation_links. Idempotent: running it again gives the same rows. Also runs every night.
 */
final class RebuildOwnHistory extends Command
{
    protected $signature = 'clarto:inteligencia-historico {--team= : Solo esta empresa (id)}';

    protected $description = 'Reconstruye el histórico propio de CLARTO (precios, altas y retiradas, cierres y valoraciones) desde el panel';

    public function handle(): int
    {
        ClartoModules::ensureEnabled(IntelligenceAccess::MODULE);
        $team = is_numeric($this->option('team')) ? (int) $this->option('team') : null;
        $history = OwnHistory::syncAll($team);
        $links = ValuationLinks::sync($team);

        $this->info(sprintf('Histórico propio: %d inmuebles revisados, %d eventos de mercado, %d operaciones cerradas; valoraciones enlazadas: %d gratuitas y %d manuales.',
            $history['inmuebles'], $history['eventos'], $history['operaciones'], $links['gratuitas'], $links['manuales']));

        return self::SUCCESS;
    }
}
