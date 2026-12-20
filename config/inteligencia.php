<?php

/*
 * «Inteligencia inmobiliaria» (docs/clarto/inteligencia-inmobiliaria.md §4). What the server sets; «Proveedores de
 * servicios» (app/Support/ProviderSettings.php, tabs idealista_data and inteligencia) overrides it.
 *
 * modo: off | simulado | http. limite_mensual: queries per user and month (empty = no limit).
 */
return [
    // Only direct sources (owner, 19/12/2026, #221): official first, then ours and the manual ones. A provider registered
    // later (idealista/data, only if it is ever hired) goes after them unless the panel puts it elsewhere.
    'orden' => array_values(array_filter(explode(',', (string) env('INTELIGENCIA_ORDEN', 'catastro,mivau,ine,registradores,mvi,gva,valencia,notariado,clarto,manual')))),

    // Retries after a provider failure (growing wait: 1 s, 2 s, 4 s).
    'reintentos' => 3,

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
        // forbid extracting data, even by hand, without written permission (owner, 19/12/2026). The valuation figure
        // leaves them out too: they stay in the team's table, excluded with the reason (StudyCalculator; owner,
        // 20/12/2026). Empty the list (INTELIGENCIA_PROCEDENCIAS_NO_CLIENTE=) once a provider allows it.
        'procedencias_no_cliente' => array_values(array_filter(array_map('trim', explode(',', (string) env('INTELIGENCIA_PROCEDENCIAS_NO_CLIENTE', 'lystos'))))),
    ],
];
