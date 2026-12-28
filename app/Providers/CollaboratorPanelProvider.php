<?php

declare(strict_types=1);

namespace App\Providers;

use App\Collaborators\CollaboratorAccess;
use App\Filament\ClartoBrand;
use App\Support\Brand;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Liberu\Foundation\ApplicationCore\Http\Middleware\SecurityHeaders;
use Liberu\Foundation\Localization\Http\Middleware\SetLocale;

/**
 * Panel de colaboradores (/colaboradores): sin equipos ni tenant, solo para colaboradores habilitados
 * (App\Models\User::canAccessPanel). Cada pantalla consulta a través de CollaboratorAccess. Otros módulos
 * («Solicitudes») añaden recursos y páginas en app/Filament/Colaboradores/{Resources,Pages}.
 */
final class CollaboratorPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id(CollaboratorAccess::PANEL)
            ->path(CollaboratorAccess::PANEL)
            ->login(\App\Filament\Pages\Auth\CollaboratorLogin::class)
            ->multiFactorAuthentication(\App\Auth\AccountTwoFactor::make())
            ->passwordReset(\App\Filament\Pages\Auth\CollaboratorRequestPasswordReset::class, \App\Filament\Pages\Auth\CollaboratorResetPassword::class)
            ->viteTheme('resources/css/filament/theme.css')
            ->brandName('CLARTO · Colaboradores')
            ->plugin(ClartoBrand::make())
            ->renderHook(
                PanelsRenderHook::AUTH_LOGIN_FORM_BEFORE,
                fn (): string => Brand::eyebrow(__('colaboradores.menu')),
            )
            ->globalSearch()
            ->sidebarCollapsibleOnDesktop()
            ->discoverResources(in: app_path('Filament/Colaboradores/Resources'), for: 'App\Filament\Colaboradores\Resources')
            ->discoverPages(in: app_path('Filament/Colaboradores/Pages'), for: 'App\Filament\Colaboradores\Pages')
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
                SetLocale::class,
                SecurityHeaders::class,
            ])
            ->authMiddleware([Authenticate::class]);
    }
}
