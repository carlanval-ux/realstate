<?php

return [
    'modulo' => [
        'nombre' => 'Intel·ligència immobiliària',
        'descripcion' => 'Estudis de mercat, valoracions i anàlisis d’inversió des de la fitxa de l’immoble, amb un sol motor de dades que guarda la procedència i la llicència de cada dada. Només fonts directes (oficials, pròpies i comparables apuntats a mà), sense API de pagament. Eina interna de l’equip, separada de la valoració gratuïta de la web.',
    ],
    'menu' => 'Intel·ligència',
    'procedencia' => [
        'observado' => 'Observat',
        'oficial' => 'Oficial',
        'estimado' => 'Estimat',
        'proyectado' => 'Projectat',
        'simulado' => 'Dada simulada',
    ],
    'tipos' => ['mercado' => 'Estudi de mercat', 'valoracion' => 'Valoració', 'inversion' => 'Anàlisi d’inversió'],
    'estados' => [
        'borrador' => 'Esborrany', 'calculando' => 'Calculant', 'para_revisar' => 'Per revisar', 'validado' => 'Validat',
        'compartido' => 'Compartit', 'error' => 'Error', 'datos_insuficientes' => 'Dades insuficients',
    ],
    'roles' => ['staff' => 'Comercial', 'analista' => 'Analista', 'responsable' => 'Responsable', 'admin' => 'Administrador'],
    'permisos' => [
        'inteligencia.ver' => 'Veure els estudis de l’equip',
        'inteligencia.crear' => 'Crear valoracions, estudis i anàlisis d’inversió',
        'inteligencia.comparables' => 'Incloure, excloure i ajustar comparables',
        'inteligencia.validar' => 'Validar un estudi',
        'inteligencia.compartir' => 'Compartir documents o enllaços amb tercers',
        'inteligencia.radar' => 'Cerques guardades i alertes del radar',
        'inteligencia.inversores' => 'Inversors i encreuament amb la cartera',
        'inteligencia.instrucciones' => 'Editar instruccions d’IA i metodologies',
        'inteligencia.proveedores' => 'Proveïdors, credencials, límits i consum',
    ],
    'errores' => [
        'sin_procedencia' => 'Falta la procedència de la dada (observada, oficial, estimada o projectada).',
        'sin_fecha' => 'Falta la data en què es va obtindre la dada.',
        'licencia_almacenar' => 'La llicència de :fuente encara no permet guardar les seues dades.',
        'superficie_sin_origen' => 'La superfície :superficie necessita el seu origen (Cadastre, fitxa, declarada, visita, proveïdor, anunci o escriptura).',
        'catastral_no_es_util' => 'La superfície cadastral no és la útil: guarda-la com a cadastral.',
        'retirado_no_es_venta' => 'Un anunci retirat no és una compravenda: cal la prova del tancament (escriptura, dada notarial o registral, tancament del proveïdor o de CLARTO), el preu i la data.',
        'tipo_evento' => 'Tipus de canvi d’anunci no vàlid: :tipo.',
        'origen' => 'Origen de l’operació no vàlid: :origen.',
        'estudio' => 'Tipus o estat d’estudi no vàlid (:tipo, :estado).',
        'item_sin_dato' => 'Cada comparable ha d’apuntar a un anunci o a una operació tancada.',
        'limite' => 'Has arribat al teu límit de :limite consultes este mes a :fuente. No es consulta un altre proveïdor de pagament en el seu lloc. Demana a qui gestione els proveïdors que l’amplie, o espera al mes que ve.',
        'sin_permiso_proveedores' => 'Per a canviar l’ordre de les fonts necessites el permís «inteligencia.proveedores».',
        'fuente_desconocida' => 'Fonts desconegudes: :fuentes.',
    ],
    'registro' => [
        'fallo' => ':fuente no ha respost després de diversos intents (:error). L’estudi continua amb les altres fonts.',
        'no_otro_de_pago' => 'No s’ha consultat perquè :fuente ha arribat al seu límit i no es passa a un altre proveïdor de pagament sense autorització.',
        'sin_adaptador' => 'L’adaptador d’este proveïdor encara no està disponible.',
        'apagado' => 'El proveïdor està apagat (mode «Apagat»).',
    ],
];
