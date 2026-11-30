<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use Filament\Pages\Page;

/** Old address of this setting: it now lives in «Proveedores de servicios» (tab «correo»), kept so links still work. */
final class MailSettings extends Page
{
    protected static ?string $slug = 'correo-saliente';

    protected static bool $shouldRegisterNavigation = false;

    public static function canAccess(): bool
    {
        return ServiceProviders::canAccess();
    }

    public function mount(): void
    {
        $this->redirect(ServiceProviders::tabUrl('correo'));
    }
}
