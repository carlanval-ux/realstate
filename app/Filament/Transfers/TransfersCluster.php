<?php

declare(strict_types=1);

namespace App\Filament\Transfers;

use App\Transfers\TransferAccess;
use BackedEnum;
use Filament\Clusters\Cluster;
use Filament\Pages\Enums\SubNavigationPosition;

/** «Traspasos»: one entry in the menu (SidebarNavigation puts it under «Operaciones»), its screens in the strip on top. */
final class TransfersCluster extends Cluster
{
    use InTransfers;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-building-storefront';

    protected static ?string $slug = 'traspasos';

    protected static ?SubNavigationPosition $subNavigationPosition = SubNavigationPosition::Top;

    public static function getNavigationLabel(): string
    {
        return __('traspasos.modulo.nombre');
    }

    public static function getClusterBreadcrumb(): ?string
    {
        return __('traspasos.modulo.nombre');
    }

    public static function canAccess(): bool
    {
        return self::may(TransferAccess::CALCULATE, TransferAccess::RATES);
    }
}
