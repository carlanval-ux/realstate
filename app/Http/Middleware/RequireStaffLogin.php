<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Staff-only mode, for installations used as an internal tool.
 *
 * When config('app.staff_only') is on, every route of the `web` group requires
 * an authenticated session, except what is needed to log in. Registration and
 * social login answer 404. `/_auth/check` answers 204 or 401, so a reverse proxy
 * can put static files that it serves without Laravel behind the same session.
 */
final class RequireStaffLogin
{
    /** Route names reachable without a session (login and password recovery). */
    private const OPEN_ROUTES = [
        'livewire.*',
        '*-livewire.*',
        'login',
        'login.*',
        'logout',
        'password.*',
        'two-factor.*',
        'sanctum.csrf-cookie',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        if (! config('app.staff_only')) {
            return $next($request);
        }

        if ($request->is('_auth/check')) {
            return response()->noContent($request->user() !== null ? 204 : 401);
        }

        abort_if($request->routeIs('register', 'register.*', 'oauth.*'), 404);

        // The welcome page is not part of the internal tool.
        if ($request->user() !== null && $request->is('/')) {
            return redirect('/dashboard');
        }

        if ($request->user() !== null || $request->routeIs(...self::OPEN_ROUTES)) {
            return $next($request);
        }

        abort_if($request->expectsJson(), 401);

        return redirect()->guest('/login');
    }
}
