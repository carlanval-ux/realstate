<?php

declare(strict_types=1);

namespace App\Filament\Pages\Auth;

use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Support\Components\Attributes\Exposed;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;

/**
 * Filament's login, recognisable by password managers: the inputs carry `name` and the e-mail `autocomplete="username"`
 * (Filament renders them without a name and with autocomplete="on", so Chrome, 1Password, Bitwarden… did not offer
 * to fill or save). Used by /admin (ClartoServiceProvider) and /colaboradores (CollaboratorPanelProvider).
 * Accounts with two-factor authentication get its second step here (App\Auth\AccountTwoFactor).
 */
class ClartoLogin extends Login
{
    /** Staff roles that work only in /app, which has no login page of its own. */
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

    /** User::canAccessPanel() keeps disabled accounts and collaborators out of /app too. */
    protected function isUserAllowedToAccessPanel(Authenticatable $user): bool
    {
        return parent::isUserAllowedToAccessPanel($user)
            || (config('app.staff_only') && Filament::getCurrentOrDefaultPanel()->getId() === 'admin'
                && $user->hasRoleInAnyTeam(self::APP_ROLES) && $user->canAccessPanel(Filament::getPanel('app')));
    }

    /** Starts a rejected code again: it is sent as soon as its last digit is typed. */
    protected function onValidationError(ValidationException $exception): void
    {
        data_forget($this->data, 'multiFactor.app.code');

        parent::onValidationError($exception);
    }

    protected function getEmailFormComponent(): Component
    {
        $field = parent::getEmailFormComponent();
        assert($field instanceof TextInput);

        return $field->autocomplete('username')->extraInputAttributes(['name' => 'email']);
    }

    protected function getPasswordFormComponent(): Component
    {
        $field = parent::getPasswordFormComponent();
        assert($field instanceof TextInput);
        $field->extraInputAttributes(['name' => 'password']);

        // Panels without their own password recovery use the general one.
        return filament()->hasPasswordReset() ? $field : $field->hint(new HtmlString(Blade::render(
            '<x-filament::link :href="route(\'password.request\')">{{ __(\'filament-panels::auth/pages/login.actions.request_password_reset.label\') }}</x-filament::link>',
        )));
    }

    /** The dashboard route opens the panel that each role can use. */
    private function openOwnPanel(): void
    {
        $user = Filament::auth()->user();

        if ($user !== null && ! parent::isUserAllowedToAccessPanel($user)) {
            session()->put('url.intended', url('/dashboard'));
        }
    }
}
