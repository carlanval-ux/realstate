<?php

declare(strict_types=1);

// What goes inside the documents (partes, modalidades, areas, partidas, locales, formula, reparto, hallazgo, aviso_borrador) is
// always taken from this Spanish file; the other languages only use the names and
// messages of the screen. Why a document cannot be made: traspasos_motivos.
return [
    'tipos' => [
        'presupuesto' => 'Presupuesto',
        'encargo-vendedor' => 'Hoja de encargo del vendedor',
        'encargo-comprador' => 'Hoja de encargo del comprador',
        'anexo-reparto' => 'Anexo de distribución de honorarios',
        'anexo-revision' => 'Anexo de revisión independiente',
        'modificacion' => 'Modificación de condiciones económicas',
        'confidencialidad' => 'Acuerdo de confidencialidad',
        'solicitud-documentacion' => 'Solicitud de documentación',
        'acta-entrega' => 'Acta de entrega',
        'nota-carencias' => 'Nota de carencias',
        'informe-revision' => 'Informe de revisión independiente',
    ],
    'firma' => 'marca de la firma',
    'aviso_borrador' => 'BORRADOR · PENDIENTE DE REVISIÓN PROFESIONAL',
    'aviso_previa' => 'VISTA PREVIA · NO ENTREGADA',
    'partes' => ['vendedor' => 'Vendedor', 'comprador' => 'Comprador'],
    'modalidades' => [
        'A' => 'Comercialización e intermediación integral',
        'B' => 'Gestión del traspaso con comprador identificado',
    ],
    'areas' => [
        'juridica' => 'Jurídica y mercantil',
        'financiera' => 'Financiera y contable',
        'fiscal' => 'Fiscal',
        'laboral' => 'Laboral',
        'administrativa' => 'Administrativa',
        'contractual' => 'Contractual',
        'licencias' => 'Licencias',
        'activos' => 'Activos e inventario',
    ],
    'partidas' => ['fianza' => 'Fianza', 'inmueble' => 'Inmueble', 'existencias' => 'Existencias', 'otro' => 'Otras partidas'],
    'locales' => ['cesion' => 'Cesión del alquiler', 'nuevo' => 'Alquiler nuevo', 'propiedad' => 'Local en propiedad', 'otro' => 'Otro'],
    'formula' => [
        'fijo' => 'importe fijo de :fijo',
        'exceso' => 'el :porcentaje del exceso sobre :limite',
        'total' => 'el :porcentaje del precio final de traspaso',
        'suma' => ':fijo más :porcentaje',
        'minimo' => ', con un mínimo de :minimo',
    ],
    'reparto' => [
        'todo' => '100 % de los honorarios del servicio',
        'porcentaje' => ':porcentaje de los honorarios del servicio',
        'importe' => ':importe de los honorarios del servicio',
        'fijo' => 'Importe pactado',
    ],
    'hallazgo' => [
        'ninguno' => 'No se ha encontrado ningún riesgo en lo revisado.',
        'impacto' => 'Impacto estimado: :importe',
        'recomendacion' => 'Recomendación: :texto',
        'resuelto' => 'Ya está resuelto',
        'otro_documento' => 'Otro documento (:categoria)',
    ],
    'datos' => [
        'cliente_nombre' => 'nombre del cliente',
        'cliente_nif' => 'NIF o NIE del cliente',
        'cliente_domicilio' => 'domicilio del cliente',
    ],
    'carga' => [
        'sin_guardar' => 'no se ha podido guardar la plantilla «:nombre» en el servidor.',
        'vacio' => 'no contiene una tarifa ni plantillas.',
        'grande' => 'pesa demasiado.',
        'sin_archivo' => 'No se puede leer el archivo.',
        'sin_equipo' => 'No existe esa empresa.',
        'sin_usuario' => 'No existe ese usuario en la empresa.',
        'tarifa' => 'Tarifa cargada como borrador (n.º :id). Revísala y apruébala en Traspasos → Tarifas.',
        'tarifa_igual' => 'La tarifa no cambia: ya estaba cargada o el archivo no la trae.',
        'plantillas' => 'Plantillas nuevas en borrador: :n.',
    ],
];
