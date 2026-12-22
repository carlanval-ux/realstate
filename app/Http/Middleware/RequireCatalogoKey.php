<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The catalog API is called by the website's server, never by browsers: it
 * must present the shared key in X-Catalogo-Clave. Without a configured key the
 * API is closed. While a rotation is under way the previous key (catalogo.api_key_anterior) is accepted too.
 */
final class RequireCatalogoKey
{
    public function handle(Request $request, Closure $next): Response
    {
        $validas = array_filter([(string) config('catalogo.api_key'), (string) config('catalogo.api_key_anterior')]);
        $given = (string) $request->header('X-Catalogo-Clave', '');

        if (! collect($validas)->contains(fn (string $clave): bool => hash_equals($clave, $given))) {
            return response()->json(['message' => 'No autorizado.'], 401);
        }

        $response = $next($request);
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
