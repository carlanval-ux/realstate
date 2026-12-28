<?php

declare(strict_types=1);

namespace App\Filament\Auth;

use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login;
use Filament\Facades\Filament;
use Filament\Support\Components\Attributes\Exposed;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Validation\ValidationException;

/** The single login page also serves staff who work only in the app panel. */
final class StaffLogin extends Login
{
    /** Staff roles without access to the admin panel. */
    private const APP_ROLES = ['host', 'sales_agent'];

    public function mount(): void
    {
        $this->openOwnPanel();

        parent::mount();
    }

    #[Exposed]
    public function authenticate(): ?LoginResponse
    {
        $response = parent::authenticate();
        $this->openOwnPanel();

        return $response;
    }

    /** Starts a rejected code again: it is sent as soon as its last digit is typed. */
    protected function onValidationError(ValidationException $exception): void
    {
        data_forget($this->data, 'multiFactor.app.code');

        parent::onValidationError($exception);
    }

    /** The dashboard route opens the panel that each role can use. */
    private function openOwnPanel(): void
    {
        $user = Filament::auth()->user();

        if ($user !== null && ! parent::isUserAllowedToAccessPanel($user)) {
            session()->put('url.intended', url('/dashboard'));
        }
    }

    protected function isUserAllowedToAccessPanel(Authenticatable $user): bool
    {
        return parent::isUserAllowedToAccessPanel($user)
            || (config('app.staff_only') && $user->hasRoleInAnyTeam(self::APP_ROLES));
    }
}
