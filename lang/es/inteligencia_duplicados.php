<?php

/* «Inteligencia inmobiliaria», fase 2: duplicados entre fuentes (#205) y resumen del histórico de la oferta (#206). */
return [
    'columna' => 'Duplicado',
    'unido' => '= :registro (unido, :puntos puntos)',
    'posible' => '¿= :registro? (posible, :puntos puntos)',
    'separado' => '≠ :registro (no es el mismo)',
    'revisar' => 'Duplicados',
    'ayuda' => 'El mismo inmueble o la misma venta puede llegar por varias vías (comparable a mano, MVI, inventario propio, stock importado, cierres propios). Unidos, cuentan una sola vez en las valoraciones y en los indicadores; no se borra nada y puedes deshacer la unión cuando quieras.',
    'guardar' => 'Guardar',
    'par' => 'Posible duplicado',
    'origenes' => ['automatico' => 'unión automática', 'manual' => 'decidido a mano'],
    'decision' => '¿Es el mismo inmueble?',
    'es_el_mismo' => 'Es el mismo',
    'no_es_el_mismo' => 'No es el mismo',
    'motivo' => 'Motivo (opcional)',
    'unido_ok' => 'Unidos: cuentan como un solo inmueble.',
    'separado_ok' => 'Separados: cuentan como inmuebles distintos y no se volverán a unir solos.',
    'recalcular' => 'Los estudios lo tendrán en cuenta la próxima vez que los calcules.',
    'unir_distinto' => 'Los datos dicen que no son el mismo (:motivo). Si aun así lo son, escribe el motivo.',
    'mismo_registro' => 'No se puede unir un comparable consigo mismo.',
    'no_existe' => 'No encuentro :registro entre los datos de tu empresa.',
    'historico' => ':meses meses · altas :altas · retiradas :retiradas · activos hoy :activos',
];
