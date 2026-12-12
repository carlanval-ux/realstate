<?php

declare(strict_types=1);

namespace App\Filament\Statistics\Widgets;

use App\Statistics\Kpis;
use Filament\Widgets\Widget;

/** The KPIs the panel cannot calculate yet: what data is missing and how to record it. */
final class PendingKpis extends Widget
{
    protected static bool $isDiscovered = false;

    protected static ?int $sort = 5;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'estadisticas.pendientes';

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        return ['pending' => Kpis::pending()];
    }
}
