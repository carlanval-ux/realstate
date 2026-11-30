<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use Filament\Pages\Page;

/** Old address of this setting: it now lives in «Proveedores de servicios» (tab «ia»), kept so links still work. */
final class AiSettings extends Page
{
    protected static ?string $slug = 'inteligencia-artificial';

    protected static bool $shouldRegisterNavigation = false;

    public static function canAccess(): bool
    {
        return ServiceProviders::canAccess();
    }

    public function mount(): void
    {
        $this->redirect(ServiceProviders::tabUrl('ia'));
    }
}
