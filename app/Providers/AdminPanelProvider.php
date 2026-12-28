<?php

declare(strict_types=1);

namespace App\Providers;

use App\Filament\Auth\AccountTwoFactor;
use App\Filament\Auth\StaffLogin;
use Filament\Panel;
use Liberu\RealEstate\Application\Providers\Filament\AdminPanelProvider as ModuleAdminPanelProvider;

/** The admin panel of the module with the host's login. */
final class AdminPanelProvider extends ModuleAdminPanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return parent::panel($panel)
            ->login(StaffLogin::class)
            ->multiFactorAuthentication(AccountTwoFactor::make());
    }
}
