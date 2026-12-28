<?php

declare(strict_types=1);

namespace App\Filament\Auth;

use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login;
use Filament\Facades\Filament;
use Filament\Support\Components\Attributes\Exposed;
use Illuminate\Contracts\Auth\Authenticatable;

/** The single login page also serves staff who work only in the app panel. */
final class StaffLogin extends Login
{
    /** Staff roles without access to the admin panel. */
    private const APP_ROLES = ['host', 'sales_agent'];

    #[Exposed]
    public function authenticate(): ?LoginResponse
    {
        $response = parent::authenticate();

        // The dashboard route opens the panel that each role can use.
        if ($response !== null && ! parent::isUserAllowedToAccessPanel(Filament::auth()->user())) {
            session()->put('url.intended', url('/dashboard'));
        }

        return $response;
    }

    protected function isUserAllowedToAccessPanel(Authenticatable $user): bool
    {
        return parent::isUserAllowedToAccessPanel($user)
            || (config('app.staff_only') && $user->hasRoleInAnyTeam(self::APP_ROLES));
    }
}
