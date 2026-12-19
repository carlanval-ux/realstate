<?php

return [
    'modulo' => [
        'nombre' => 'Real estate intelligence',
        'descripcion' => 'Market studies, valuations and investment analysis from the property record, with a single data engine that keeps the provenance and licence of every data point. Only direct sources (official, our own and comparables added by hand), no paid APIs. An internal team tool, separate from the website\'s free valuation.',
    ],
    'menu' => 'Intelligence',
    'procedencia' => [
        'observado' => 'Observed',
        'oficial' => 'Official',
        'estimado' => 'Estimated',
        'proyectado' => 'Projected',
        'simulado' => 'Simulated data',
    ],
    'tipos' => ['mercado' => 'Market study', 'valoracion' => 'Valuation', 'inversion' => 'Investment analysis'],
    'estados' => [
        'borrador' => 'Draft', 'calculando' => 'Calculating', 'para_revisar' => 'To review', 'validado' => 'Validated',
        'compartido' => 'Shared', 'error' => 'Error', 'datos_insuficientes' => 'Insufficient data',
    ],
    'roles' => ['staff' => 'Sales', 'analista' => 'Analyst', 'responsable' => 'Manager', 'admin' => 'Administrator'],
    'permisos' => [
        'inteligencia.ver' => 'See the team\'s studies',
        'inteligencia.crear' => 'Create valuations, studies and investment analyses',
        'inteligencia.comparables' => 'Include, exclude and adjust comparables',
        'inteligencia.validar' => 'Validate a study',
        'inteligencia.compartir' => 'Share documents or links with third parties',
        'inteligencia.radar' => 'Radar saved searches and alerts',
        'inteligencia.inversores' => 'Investors and portfolio matching',
        'inteligencia.instrucciones' => 'Edit AI instructions and methodologies',
        'inteligencia.proveedores' => 'Providers, credentials, limits and usage',
    ],
    'errores' => [
        'sin_procedencia' => 'The data point has no provenance (observed, official, estimated or projected).',
        'sin_fecha' => 'The date the data point was obtained is missing.',
        'licencia_almacenar' => ':fuente\'s licence does not allow storing its data yet.',
        'superficie_sin_origen' => 'The :superficie surface needs its origin (Catastro, record, declared, visit, provider, listing or deed).',
        'catastral_no_es_util' => 'The cadastral surface is not the useful one: store it as cadastral.',
        'retirado_no_es_venta' => 'A withdrawn listing is not a sale: proof of the closing (deed, notarial or registry data, provider\'s or CLARTO\'s closing), the price and the date are needed.',
        'tipo_evento' => 'Invalid listing change type: :tipo.',
        'origen' => 'Invalid transaction origin: :origen.',
        'estudio' => 'Invalid study type or state (:tipo, :estado).',
        'item_sin_dato' => 'Each comparable must point to a listing or a closed transaction.',
        'limite' => 'You have reached your limit of :limite queries this month on :fuente. No other paid provider is queried instead. Ask whoever manages the providers to raise it, or wait until next month.',
        'sin_permiso_proveedores' => 'Changing the source order needs the «inteligencia.proveedores» permission.',
        'fuente_desconocida' => 'Unknown sources: :fuentes.',
    ],
    'registro' => [
        'fallo' => ':fuente did not answer after several attempts (:error). The study goes on with the other sources.',
        'no_otro_de_pago' => 'Not queried because :fuente reached its limit and no other paid provider is used without authorisation.',
        'sin_adaptador' => 'This provider\'s adapter is not available yet.',
        'apagado' => 'The provider is off («Off» mode).',
    ],
];
