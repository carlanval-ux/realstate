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
        'arras' => ['titulo' => 'Arras firmadas', 'ayuda' => 'Según «Cierre de la operación», aunque luego se perdieran'],
        'vendidos' => ['titulo' => 'Vendidos', 'ayuda' => 'Escritura del cierre o, si no hay, marcados «Vendido»'],
        'alquilados' => ['titulo' => 'Alquilados', 'ayuda' => 'Contrato del cierre, «Alquilado» o contrato en Alquileres'],
        'arras_perdidas' => ['titulo' => 'Arras perdidas', 'ayuda' => 'El comprador desistió y el inmueble volvió a la venta'],
        'tiempo_arras' => ['titulo' => 'Tiempo medio hasta arras', 'ayuda' => 'Del encargo firmado (o el alta) a las arras'],
        'tiempo_venta' => ['titulo' => 'Tiempo medio hasta escritura', 'ayuda' => 'Del encargo (o el alta) a la escritura o a «Vendido»'],
        'tiempo_alquiler' => ['titulo' => 'Tiempo medio hasta contrato', 'ayuda' => 'Del encargo (o el alta) al contrato de alquiler'],
        'precio_cierre' => ['titulo' => 'Precio de cierre vs. publicado', 'ayuda' => 'Media de la diferencia entre precio final y publicado'],
        'honorarios' => ['titulo' => 'Honorarios cobrados', 'ayuda' => 'Propiedad + comprador o inquilino, sin IVA, menos devoluciones'],
        'respuesta_correo' => ['titulo' => 'Respuesta a correos', 'ayuda' => 'Media hasta la primera respuesta desde el panel'],
        'correos_respondidos' => ['titulo' => 'Correos respondidos', 'ayuda' => 'De los recibidos, respondidos desde el panel'],
    ],

    'sin_datos' => [
        'general' => 'Sin datos en el periodo',
        'cierre' => 'Ningún cierre registrado en el periodo',
        'correo' => 'Ningún correo recibido en el periodo',
    ],
    'no_aplica_correo' => 'No aplica: los correos no dependen del inmueble',

    'graficas' => [
        'por_mes' => 'Evolución mes a mes',
        'por_responsable' => 'Por persona responsable',
        'por_colaborador' => 'Por colaborador',
        'honorarios_responsible' => 'Honorarios por persona responsable (€)',
        'honorarios_collaborator' => 'Honorarios por colaborador (€)',
    ],

    'cierre' => [
        'titulo' => 'Cierre de la operación',
        'ayuda' => 'Arras, escritura o contrato, precio final y honorarios. Se guarda con sus propios botones y queda en el histórico.',
        'modal_ayuda' => 'Rellena lo que ya tengas; puedes completarlo más adelante. Importes sin IVA.',
        'registrar' => 'Registrar o editar el cierre',
        'arras' => 'Fecha de arras',
        'arras_ayuda' => 'Los honorarios se cobran en las arras (encargo de venta, cláusula 2.3).',
        'escritura' => 'Fecha de escritura',
        'contrato' => 'Fecha de firma del contrato',
        'precio_final' => 'Precio final',
        'honorarios_propiedad' => 'Honorarios a la propiedad',
        'honorarios_comprador' => 'Honorarios al comprador',
        'honorarios_inquilino' => 'Honorarios al inquilino',
        'sin_iva' => 'Sin IVA.',
        'notas' => 'Notas',
        'guardado' => 'Cierre guardado',
        'arras_perdidas' => 'Arras perdidas',
        'arras_perdidas_ayuda' => 'El comprador desiste y pierde las arras: CLARTO devuelve a la propiedad el 50 % de lo cobrado, el encargo vuelve a contar desde esta fecha y el inmueble vuelve a la venta. Este cierre queda en el histórico.',
        'fecha_perdida' => 'Fecha en que se pierden las arras',
        'devolucion' => 'Devolución a la propiedad',
        'devolucion_ayuda' => 'Por defecto, el 50 % de los honorarios cobrados a la propiedad.',
        'perdidas_guardado' => 'Arras perdidas registradas: el inmueble vuelve a estar disponible',
        'ninguno' => 'Todavía no hay cierre registrado.',
        'estado_en_curso' => 'En curso',
        'estado_cerrada' => 'Cerrada',
        'estado_perdidas' => 'Arras perdidas el :fecha (devuelto :importe)',
        'sugerencia' => 'Rellena el cierre de la operación',
        'sugerencia_ayuda' => 'Apunta la fecha de arras y de escritura o contrato, el precio final y los honorarios: así cuentan en Estadísticas. No es obligatorio.',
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
        ],
    ],
];
