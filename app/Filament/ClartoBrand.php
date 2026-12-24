<?php

declare(strict_types=1);

namespace App\Filament;

use App\Support\Brand;
use Filament\Contracts\Plugin;
use Filament\Panel;
use Filament\View\PanelsRenderHook;

/**
 * CLARTO identity v2.0 for a Filament panel (/admin, /app, /colaboradores): logo in light and dark mode (header and
 * sign-in), favicon, app icons and manifest, DM Sans, verde #108474 as «primary» and azul #117D9B as «info». The
 * orange stays out of the palette: it is only the logo's needle and small accents. Registered last in each panel's
 * chain, so it wins over whatever the panel set before.
 */
final class ClartoBrand implements Plugin
{
    public static function make(): self
    {
        return new self();
    }

    public function getId(): string
    {
        return 'clarto-brand';
    }

    public function register(Panel $panel): void
    {
        $panel
            ->favicon(fn (): string => asset('favicon.svg'))
            ->brandLogo(fn (): string => asset(Brand::LOGO))
            ->darkModeBrandLogo(fn (): string => asset(Brand::LOGO_NEGATIVE))
            // Larger on the sign-in screens so «SOLUTIONS» stays legible; the header keeps a compact one.
            ->brandLogoHeight(fn (): string => request()->routeIs('filament.*.auth.*') ? '3.75rem' : '2.5rem')
            ->font('DM Sans')
            ->sidebarWidth('16.25rem')
            ->collapsedSidebarWidth('4rem')
            ->colors(['primary' => Brand::GREEN_PALETTE, 'info' => Brand::BLUE_PALETTE])
            ->renderHook(PanelsRenderHook::HEAD_END, fn (): string => Brand::headLinks());
    }

    public function boot(Panel $panel): void {}
}
