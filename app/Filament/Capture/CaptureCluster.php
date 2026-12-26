<?php

declare(strict_types=1);

namespace App\Filament\Capture;

use App\Capture\CaptureAccess;
use BackedEnum;
use Filament\Clusters\Cluster;
use Filament\Pages\Enums\SubNavigationPosition;

/**
 * «Captación automatizada»: one entry in the menu, its screens in the strip on top. The address hangs from inteligencia/
 * so that the module's roles reach it (IntelligenceOnlyFence).
 */
final class CaptureCluster extends Cluster
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-funnel';

    protected static ?string $slug = 'inteligencia/captacion';

    protected static ?int $navigationSort = 40;

    protected static ?SubNavigationPosition $subNavigationPosition = SubNavigationPosition::Top;

    public static function getNavigationLabel(): string
    {
        return __('captacion.modulo.nombre');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('inteligencia.menu');
    }

    public static function getClusterBreadcrumb(): ?string
    {
        return __('captacion.modulo.nombre');
    }

    public static function canAccess(): bool
    {
        return CaptureAccess::allows(auth()->user(), filament()->getTenant()?->getKey(), ...CaptureAccess::PERMISSIONS);
    }
}
