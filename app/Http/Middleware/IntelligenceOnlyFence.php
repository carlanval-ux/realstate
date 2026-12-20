<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Intelligence\IntelligenceAccess;
use App\Models\User;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Someone in /admin only through «analista» / «responsable» (no staff, admin or super_admin) stays in the module's
 * screens: «Inteligencia», the property files it values, the overview, the manual and their own profile. Many /admin
 * screens only ask for panel access (albaranes, site settings…), so entering the panel must not open them.
 * Persistent panel middleware: Livewire updates are checked against the page they come from.
 */
final class IntelligenceOnlyFence
{
    /** Paths under /admin/{company}/ the module's roles use. */
    public const ALLOWED = ['inteligencia/*', 'proveedores', 'properties', 'properties/*', 'manual', 'manual/*', 'profile'];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $path = preg_replace('#^admin/[^/]+/?#', '', $request->path(), 1, $inCompany);
        if ($user === null || ! $inCompany || $path === '' || preg_match('#^('.implode('|', array_map(fn (string $p): string => str_replace('\*', '.*', preg_quote($p, '#')), self::ALLOWED)).')$#', $path)
            || ! IntelligenceAccess::moduleOnly($user)) {
            return $next($request);
        }

        abort(403);
    }

    /** The menu of such a person: only the entries above and the overview (same CSS approach as ClartoNavigation). */
    public static function navigationCss(): string
    {
        $user = auth()->user();
        if (! $user instanceof User || ! IntelligenceAccess::moduleOnly($user)) {
            return '';
        }
        $keep = ':not(:has(a[href$="/admin/'.e((string) Filament::getTenant()?->getKey()).'"])):not(:has(a[href*="/inteligencia/"])):not(:has(a[href$="/proveedores"]))'
            .':not(:has(a[href$="/properties"])):not(:has(a[href*="/properties/"])):not(:has(a[href$="/manual"]))';

        return "<style>\n.fi-sidebar-group{$keep}, .fi-sidebar-item{$keep} { display: none !important; }\n</style>";
    }
}
