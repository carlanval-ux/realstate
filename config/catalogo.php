<?php

/*
 * Public property catalog API consumed server-side by the CLARTO website
 * (clarto.es/inmuebles). Read-only; exposes only the public fields of listings
 * whose status authorises publication. See App\Http\Controllers\CatalogoController.
 */
return [
    // Shared secret sent by the website's server in X-Catalogo-Clave. Never shipped to browsers.
    'api_key' => env('CATALOGO_API_KEY'),

    // Previous key, accepted only during a rotation. Empty = revoked.
    'api_key_anterior' => env('CATALOGO_API_KEY_ANTERIOR'),

    // Liberu statuses shown in the catalog and the public label for each.
    'estados_publicos' => [
        'available' => 'disponible',
        'published' => 'disponible',
        'under_offer' => 'reservado',
    ],

    // While the catalog only holds fictitious listings every one is flagged so the
    // website marks it "Inmueble de prueba". Turn off before publishing real stock.
    'modo_pruebas' => (bool) env('CATALOGO_MODO_PRUEBAS', false),

    // Public page of a listing on the website, «{ref}» = its reference (the website redirects it to the page with its
    // slug, web PR #56). Used in the staff notice of an automatic publication; empty = only the panel link.
    'web_ficha' => env('CATALOGO_WEB_FICHA', 'https://clarto.es/inmuebles/{ref}'),

    // Web labels a listing can carry (owner, 02/12/2026), offered as catalog filter; names in lang/*/catalogo.php «etiqueta».
    'etiquetas' => ['especial-inversores', 'con-inquilinos'],

    // Location precision exposed publicly: "zona" (no coordinates), "aproximada"
    // (coordinates rounded to ~1 km) or "exacta".
    'precision_ubicacion' => env('CATALOGO_PRECISION_UBICACION', 'aproximada'),

    // Photo variant widths (px) the website may request.
    'anchos_foto' => [480, 960, 1600],

    // CLARTO's mark on the public photos (owner, 01/12/2026: always): "todas" (default), "importadas" (from collaborators only) or "ninguna".
    // Only the served copy is stamped; stored photos and originals never change.
    'marca_clarto' => env('CATALOGO_MARCA_CLARTO', 'todas'),
];
