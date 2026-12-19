<?php

/*
 * «Inteligencia inmobiliaria» (docs/clarto/inteligencia-inmobiliaria.md §4). What the server sets; «Proveedores de
 * servicios» (app/Support/ProviderSettings.php, tabs lystos, idealista_data, casafari, inteligencia) overrides it.
 *
 * modo: off | simulado | http. limite_mensual: queries per user and month (empty = no limit).
 */
return [
    // Priority by default: Lystos first (owner, 19/12/2026), then the complementary providers, official sources, ours.
    'orden' => array_values(array_filter(explode(',', (string) env('INTELIGENCIA_ORDEN', 'lystos,idealista,casafari,catastro,mivau,ine,notariado,registradores,clarto')))),

    // Retries after a provider failure (growing wait: 1 s, 2 s, 4 s).
    'reintentos' => 3,

    'lystos' => [
        'modo' => env('LYSTOS_MODO', 'off'),
        'url' => env('LYSTOS_URL'),
        'api_key' => env('LYSTOS_API_KEY'),
        'limite_mensual' => env('LYSTOS_LIMITE_MENSUAL'),
    ],
    'idealista' => [
        'modo' => env('IDEALISTA_DATA_MODO', 'off'),
        'url' => env('IDEALISTA_DATA_URL'),
        'api_key' => env('IDEALISTA_DATA_API_KEY'),
        'api_secret' => env('IDEALISTA_DATA_API_SECRET'),
        'limite_mensual' => env('IDEALISTA_DATA_LIMITE_MENSUAL'),
    ],
    'documentos' => [
        // Provenances whose comparables never appear in documents for clients (block 5): matched, ignoring case and
        // accents, against the source key and name and the citation recorded with the comparable. Lystos: its terms
        // forbid extracting data, even by hand, without written permission (owner, 19/12/2026). Internal analysis
        // still counts them. Empty the list (INTELIGENCIA_PROCEDENCIAS_NO_CLIENTE=) once a provider allows it.
        'procedencias_no_cliente' => array_values(array_filter(array_map('trim', explode(',', (string) env('INTELIGENCIA_PROCEDENCIAS_NO_CLIENTE', 'lystos'))))),
    ],
    'casafari' => [
        'modo' => env('CASAFARI_MODO', 'off'),
        'url' => env('CASAFARI_URL'),
        'api_key' => env('CASAFARI_API_KEY'),
        'limite_mensual' => env('CASAFARI_LIMITE_MENSUAL'),
    ],
];
