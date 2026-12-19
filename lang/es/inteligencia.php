<?php

return [
    'modulo' => [
        'nombre' => 'Inteligencia inmobiliaria',
        'descripcion' => 'Estudios de mercado, valoraciones y análisis de inversión desde la ficha del inmueble, con un solo motor de datos que guarda la procedencia y la licencia de cada dato. Solo fuentes directas (oficiales, propias y comparables apuntados a mano), sin APIs de pago. Herramienta interna del equipo, separada de la valoración gratuita de la web.',
    ],
    'menu' => 'Inteligencia',
    'procedencia' => [
        'observado' => 'Observado',
        'oficial' => 'Oficial',
        'estimado' => 'Estimado',
        'proyectado' => 'Proyectado',
        'simulado' => 'Dato simulado',
    ],
    'tipos' => ['mercado' => 'Estudio de mercado', 'valoracion' => 'Valoración', 'inversion' => 'Análisis de inversión'],
    'estados' => [
        'borrador' => 'Borrador', 'calculando' => 'Calculando', 'para_revisar' => 'Para revisar', 'validado' => 'Validado',
        'compartido' => 'Compartido', 'error' => 'Error', 'datos_insuficientes' => 'Datos insuficientes',
    ],
    'roles' => ['staff' => 'Comercial', 'analista' => 'Analista', 'responsable' => 'Responsable', 'admin' => 'Administrador'],
    'permisos' => [
        'inteligencia.ver' => 'Ver los estudios del equipo',
        'inteligencia.crear' => 'Crear valoraciones, estudios y análisis de inversión',
        'inteligencia.comparables' => 'Incluir, excluir y ajustar comparables',
        'inteligencia.validar' => 'Validar un estudio',
        'inteligencia.compartir' => 'Compartir documentos o enlaces con terceros',
        'inteligencia.radar' => 'Búsquedas guardadas y alertas del radar',
        'inteligencia.inversores' => 'Inversores y cruce con la cartera',
        'inteligencia.instrucciones' => 'Editar instrucciones de IA y metodologías',
        'inteligencia.proveedores' => 'Proveedores, credenciales, límites y consumo',
    ],
    'errores' => [
        'sin_procedencia' => 'Falta la procedencia del dato (observado, oficial, estimado o proyectado).',
        'sin_fecha' => 'Falta la fecha en que se obtuvo el dato.',
        'licencia_almacenar' => 'La licencia de :fuente no permite guardar sus datos todavía.',
        'superficie_sin_origen' => 'La superficie :superficie necesita su origen (Catastro, ficha, declarada, visita, proveedor, anuncio o escritura).',
        'catastral_no_es_util' => 'La superficie catastral no es la útil: guárdala como catastral.',
        'retirado_no_es_venta' => 'Un anuncio retirado no es una compraventa: hace falta la prueba del cierre (escritura, dato notarial o registral, cierre del proveedor o de CLARTO), el precio y la fecha.',
        'tipo_evento' => 'Tipo de cambio de anuncio no válido: :tipo.',
        'origen' => 'Origen de la operación no válido: :origen.',
        'estudio' => 'Tipo o estado de estudio no válido (:tipo, :estado).',
        'item_sin_dato' => 'Cada comparable tiene que apuntar a un anuncio o a una operación cerrada.',
        'limite' => 'Has llegado a tu límite de :limite consultas este mes en :fuente. No se consulta otro proveedor de pago en su lugar. Pide a quien gestione los proveedores que lo amplíe, o espera al mes que viene.',
        'sin_permiso_proveedores' => 'Para cambiar el orden de las fuentes necesitas el permiso «inteligencia.proveedores».',
        'fuente_desconocida' => 'Fuentes desconocidas: :fuentes.',
    ],
    'registro' => [
        'fallo' => ':fuente no respondió tras varios intentos (:error). El estudio sigue con las demás fuentes.',
        'no_otro_de_pago' => 'No se ha consultado porque :fuente llegó a su límite y no se pasa a otro proveedor de pago sin autorización.',
        'sin_adaptador' => 'El adaptador de este proveedor aún no está disponible.',
        'apagado' => 'El proveedor está apagado (modo «Apagado»).',
    ],
];
