<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\InboundMail\InboundMails;
use Filament\Facades\Filament;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/** «Resumen» (dashboard): card with how many e-mails wait for an answer, linking to the inbox. */
final class InboundMailPendingStats extends StatsOverviewWidget
{
    protected ?string $pollingInterval = null;

    public static function canView(): bool
    {
        return InboundMailPendingTable::shows();
    }

    protected function getColumns(): int
    {
        return 3;
    }

    protected function getStats(): array
    {
        $n = InboundMails::pendingFor(auth()->user(), Filament::getTenant()?->getKey())->count();

        return [Stat::make(__('correo.resumen.contador'), $n)->icon('heroicon-o-envelope-open')->color($n > 0 ? 'warning' : 'success')
            ->description(__('correo.resumen.ir'))->url(InboundMailPendingTable::inboxUrl())];
    }
}
