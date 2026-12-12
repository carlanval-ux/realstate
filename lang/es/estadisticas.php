<?php

// «Estadísticas». Tono de tú.
return [
    'menu' => 'Estadísticas',
    'titulo' => 'Estadísticas y KPIs',
    'subtitulo' => 'Cifras de la cartera calculadas con lo que hay registrado en el panel. Cambia los filtros y todo se recalcula.',

    'filtros' => [
        'titulo' => 'Filtros',
        'desde' => 'Desde',
        'hasta' => 'Hasta',
        'responsable' => 'Persona responsable',
        'colaborador' => 'Colaborador que aporta',
        'operacion' => 'Operación',
        'municipio' => 'Municipio',
        'tipo' => 'Tipo de inmueble',
        'todos' => 'Todos',
        'venta' => 'Venta',
        'alquiler' => 'Alquiler',
    ],

    'kpi' => [
        'altas' => ['titulo' => 'Inmuebles dados de alta', 'ayuda' => 'Fichas creadas en el periodo'],
        'aportados' => ['titulo' => 'Aportados por colaboradores', 'ayuda' => 'Inmuebles que un colaborador sumó a la cartera'],
        'exclusiva' => ['titulo' => 'Captados en exclusiva', 'ayuda' => 'Con «Encargo de venta: en exclusiva» en la ficha'],
        'encargos' => ['titulo' => 'Encargos firmados', 'ayuda' => 'Contratos de propietario firmados en el panel'],
        'vendidos' => ['titulo' => 'Vendidos', 'ayuda' => 'Marcados como «Vendido» en el periodo'],
        'alquilados' => ['titulo' => 'Alquilados', 'ayuda' => 'Marcados como «Alquilado» o con contrato en Alquileres'],
        'tiempo_venta' => ['titulo' => 'Tiempo medio de venta', 'ayuda' => 'Del encargo firmado (o el alta) a «Vendido»'],
        'tiempo_alquiler' => ['titulo' => 'Tiempo medio de alquiler', 'ayuda' => 'Del encargo firmado (o el alta) al contrato'],
        'respuesta_correo' => ['titulo' => 'Respuesta a correos', 'ayuda' => 'Media hasta la primera respuesta desde el panel'],
        'correos_respondidos' => ['titulo' => 'Correos respondidos', 'ayuda' => 'De los recibidos, respondidos desde el panel'],
    ],

    'sin_datos' => [
        'general' => 'Sin datos en el periodo',
        'tiempo' => 'Ninguna operación cerrada en el periodo',
        'correo' => 'Ningún correo recibido en el periodo',
    ],
    'no_aplica_correo' => 'No aplica: los correos no dependen del inmueble',

    'graficas' => [
        'por_mes' => 'Evolución mes a mes',
        'por_responsable' => 'Por persona responsable',
        'por_colaborador' => 'Por colaborador',
    ],

    'unidad' => [
        'dias' => ':n días',
        'horas' => ':n h',
    ],

    'tipos' => [
        'residential' => 'Residencial',
        'apartment' => 'Piso',
        'house' => 'Casa',
        'townhouse' => 'Adosado',
        'villa' => 'Chalet',
        'commercial' => 'Local comercial',
        'land' => 'Terreno',
        'parking' => 'Garaje',
        'storage' => 'Trastero',
        'new_build' => 'Obra nueva',
        'condo' => 'Apartamento',
        'cottage' => 'Casa de campo',
    ],

    'pendientes' => [
        'titulo' => 'KPIs que aún no se pueden calcular',
        'ayuda' => 'Faltan datos en el panel. Qué falta y cómo registrarlo.',
        'falta' => 'Qué falta:',
        'como' => 'Cómo registrarlo:',
        'kpi' => [
            'arras' => [
                'titulo' => 'Tiempo hasta arras y hasta escritura',
                'falta' => 'El panel no guarda la fecha de arras ni la de escritura. Hoy el tiempo de venta llega hasta el día en que se marca «Vendido».',
                'como' => 'Añadir en la ficha un paso «Cierre de la operación» con fecha de arras, fecha de escritura (o de contrato de alquiler) y precio final.',
            ],
            'exclusiva_fecha' => [
                'titulo' => 'Fecha exacta de captación en exclusiva',
                'falta' => '«Encargo de venta: en exclusiva» no tiene fecha. Se usa la firma del encargo en el panel y, si no la hay, el alta de la ficha.',
                'como' => 'Firmar siempre el encargo desde el panel (Firmas) o guardar la fecha de firma del encargo en papel.',
            ],
            'respuesta_whatsapp' => [
                'titulo' => 'Tiempo de respuesta a WhatsApp por persona',
                'falta' => 'Hay una sola línea de WhatsApp para todo el equipo. Los mensajes que se contestan desde el móvil no dicen quién respondió.',
                'como' => 'Contestar desde el chat del panel (guarda quién responde) o asignar cada conversación a una persona.',
            ],
            'respuesta_leads' => [
                'titulo' => 'Tiempo de respuesta a leads y valoraciones',
                'falta' => 'Los leads se atienden en GoHighLevel y el panel no recibe cuándo se contestó.',
                'como' => 'Traer de GoHighLevel la fecha del primer contacto con el lead, o registrar en el panel la primera llamada o mensaje.',
            ],
            'cierre_precio' => [
                'titulo' => 'Precio de cierre y honorarios por operación',
                'falta' => 'Solo se guarda el precio publicado, no el precio final ni los honorarios cobrados.',
                'como' => 'Guardarlos en el mismo paso «Cierre de la operación», o enlazar cada albarán con su inmueble.',
            ],
        ],
    ],
];
