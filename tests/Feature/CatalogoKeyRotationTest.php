<?php

use App\Http\Middleware\RequireCatalogoKey;
use Illuminate\Http\Request;

function estadoCatalogo(?string $clave): int
{
    $request = Request::create('/api/v1/catalogo/inmuebles');
    if ($clave !== null) {
        $request->headers->set('X-Catalogo-Clave', $clave);
    }

    return (new RequireCatalogoKey)->handle($request, fn () => response('ok'))->getStatusCode();
}

it('accepts the previous key only while a rotation is under way', function () {
    config(['catalogo.api_key' => 'nueva', 'catalogo.api_key_anterior' => 'vieja']);
    expect(estadoCatalogo('nueva'))->toBe(200)
        ->and(estadoCatalogo('vieja'))->toBe(200)
        ->and(estadoCatalogo('otra'))->toBe(401)
        ->and(estadoCatalogo(null))->toBe(401);

    config(['catalogo.api_key_anterior' => '']);
    expect(estadoCatalogo('nueva'))->toBe(200)
        ->and(estadoCatalogo('vieja'))->toBe(401)
        ->and(estadoCatalogo(''))->toBe(401);
});

it('stays closed without any configured key', function () {
    config(['catalogo.api_key' => null, 'catalogo.api_key_anterior' => null]);
    expect(estadoCatalogo(''))->toBe(401)->and(estadoCatalogo('x'))->toBe(401);
});
