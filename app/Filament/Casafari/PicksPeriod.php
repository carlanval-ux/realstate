<?php

declare(strict_types=1);

namespace App\Filament\Casafari;

use App\Casafari\Period;
use Livewire\Attributes\Url;

/** The row «7 días · Un mes · … · Elegir fechas» (casafari::periodo) and what it means, kept in the address. */
trait PicksPeriod
{
    #[Url]
    public string $periodo = 'mes';

    #[Url]
    public ?string $desde = null;

    #[Url]
    public ?string $hasta = null;

    public function elegirPeriodo(string $periodo): void
    {
        if ($periodo === Period::CUSTOM) {   // it starts from the dates that were on screen
            $shown = $this->period();
            $this->desde = $shown->from->toDateString();
            $this->hasta = $shown->to->toDateString();
        }
        $this->periodo = $periodo;
    }

    protected function period(): Period
    {
        return Period::of($this->periodo, $this->desde, $this->hasta);
    }
}
