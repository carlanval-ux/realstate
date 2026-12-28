<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Staff-only mode, global layer (runs for every request, before routing).
 *
 * Some modules register routes without the `web` group, so RequireStaffLogin
 * never sees them. Here, any path outside the areas that enforce their own
 * authentication is sent to the login page of the panel: the panels, the API,
 * the web routes guarded by RequireStaffLogin, password recovery, Livewire
 * endpoints and static assets. `/login` is one of them, so there is one login.
 */
final class StaffOnlyPaths
{
    private const ALLOWED = [
        '/', 'admin', 'admin/*', 'app', 'app/*', 'dashboard',
        'api/*', 'up', '_auth/check', 'sanctum/*', 'oauth/*',
        'livewire/*', 'livewire-*/*', 'filament/*',
        'logout', 'forgot-password', 'reset-password', 'reset-password/*',
        'user/*', 'email/*', 'register', 'register/*',
        'telescope', 'telescope/*', 'pulse', 'pulse/*', 'horizon', 'horizon/*',
        'css/*', 'js/*', 'build/*', 'fonts/*', 'brand/*', 'storage/*', 'favicon*', 'robots.txt',
    ];

    /** API endpoints that need no session. */
    private const CLOSED_API = [
        'api/v1/public/*',
        'api/v1/auth/register',
        'api/v1/real-estate/properties/*/ar-tour/availability',
        'api/v1/real-estate/properties/*/ar-tour/config',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        if (! config('app.staff_only')) {
            return $next($request);
        }

        abort_if($request->is(...self::CLOSED_API), 404);

        // In this mode a token request only issues the token: sessions start on the login page.
        if ($request->isMethod('POST') && $request->is('api/v1/auth/token')) {
            config(['sanctum.stateful' => []]);
        }

        if ($request->is(...self::ALLOWED)) {
            return $next($request);
        }

        abort_if($request->expectsJson(), 401);

        return redirect('/admin/login');
    }
}
