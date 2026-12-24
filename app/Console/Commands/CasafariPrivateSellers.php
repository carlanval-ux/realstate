<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Casafari\Casafari;
use App\Casafari\PrivateSellers;
use Illuminate\Console\Command;

/** Every morning, the new private sellers of the zones an administrator turned the daily search on for. */
final class CasafariPrivateSellers extends Command
{
    protected $signature = 'clarto:casafari-particulares';

    protected $description = 'CASAFARI: new homes advertised by their owners in the zones searched every day';

    public function handle(): int
    {
        if (! Casafari::configured()) {
            $this->warn(__('casafari.errores.sin_clave'));

            return self::SUCCESS;
        }
        PrivateSellers::runDaily();

        return self::SUCCESS;
    }
}
