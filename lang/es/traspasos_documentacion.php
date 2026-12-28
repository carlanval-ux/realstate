<?php

declare(strict_types=1);

/* «Traspasos»: la documentación de un negocio. «lista» es la única relación que hay: sus claves se guardan en cada petición y no cambian; en los papeles sale siempre el texto en español. */
return [
    'lista' => [
        'contabilidad' => [
            'nombre' => 'Contabilidad y libros',
            'documentos' => [
                'balance' => 'Balance y cuenta de pérdidas y ganancias de los tres últimos ejercicios',
                'sumas_saldos' => 'Balance de sumas y saldos y ventas mensuales del ejercicio en curso',
                'libros' => 'Libro diario y mayor, o libros de ingresos, gastos y bienes de inversión si es autónomo',
                'cuentas_anuales' => 'Cuentas anuales depositadas, si es sociedad',
            ],
        ],
        'impuestos' => [
            'nombre' => 'Impuestos presentados de los tres últimos ejercicios',
            'documentos' => [
                'sociedades_irpf' => 'Impuesto sobre Sociedades, o IRPF de la actividad si es autónomo',
                'iva' => 'IVA trimestral y resumen anual',
                'retenciones' => 'Retenciones de personal, profesionales y alquiler, y operaciones con terceros',
                'al_corriente' => 'Certificados de estar al corriente con Hacienda y con la Seguridad Social',
            ],
        ],
        'bienes' => [
            'nombre' => 'Mobiliario, maquinaria e inventario',
            'documentos' => [
                'mobiliario_maquinaria' => 'Relación de mobiliario y maquinaria, con antigüedad, estado y facturas',
                'existencias' => 'Inventario de existencias, con su valor de compra',
                'bienes_terceros' => 'Bienes en renting, leasing o propiedad de terceros',
            ],
        ],
        'local' => [
            'nombre' => 'Local',
            'documentos' => [
                'contrato_alquiler' => 'Contrato de alquiler, anexos y últimos recibos',
                'fianza_arrendador' => 'Fianza, garantías y comunicaciones con el arrendador',
            ],
        ],
        'licencias' => [
            'nombre' => 'Licencias y situación administrativa',
            'documentos' => [
                'licencia_actividad' => 'Licencia de actividad y apertura, o declaración responsable',
                'autorizaciones' => 'Autorizaciones propias de la actividad: sanidad, terraza, rótulos, salida de humos',
                'instalaciones' => 'Certificados e inspecciones de las instalaciones: electricidad, gas, incendios',
                'expedientes' => 'Expedientes, sanciones o requerimientos abiertos',
            ],
        ],
        'titularidad' => [
            'nombre' => 'Titularidad, contratos y deudas',
            'documentos' => [
                'identidad_poderes' => 'Documento de identidad o escrituras y poderes, y alta censal',
                'contratos' => 'Contratos con proveedores, suministros, seguros y franquicia',
                'prestamos_deudas' => 'Préstamos, avales, embargos y deudas pendientes',
                'marca_dominio' => 'Marca, dominio, web, teléfono y redes sociales que se transmiten',
            ],
        ],
        'personal' => [
            'nombre' => 'Personal',
            'documentos' => [
                'puestos' => 'Relación de puestos, con antigüedad, jornada y coste, sin datos personales innecesarios',
            ],
        ],
    ],
    'campos' => [
        'documento' => 'Documento',
        'categoria' => 'Categoría',
        'parte' => 'Quién lo aporta',
        'person_id' => 'Participante',
        'estado' => 'Estado',
        'pedido_el' => 'Pedido el',
        'caduca_el' => 'Caduca el',
        'archivos' => 'Archivos',
        'falta' => 'Qué falta o qué está mal',
        'motivo' => 'Motivo',
        'archivo' => 'Archivo',
    ],
    'partes' => [
        'vendedor' => 'Vendedor',
        'comprador' => 'Comprador',
        'interno' => 'Nosotros',
    ],
    'estados' => [
        'pendiente' => 'Pendiente',
        'solicitado' => 'Solicitado',
        'recibido' => 'Recibido',
        'en_revision' => 'En revisión',
        'validado' => 'Validado',
        'incompleto' => 'Incompleto',
        'no_aplicable' => 'No aplicable',
        'caducado' => 'Caducado',
    ],
    'acciones' => [
        'preparar' => 'Preparar lista',
        'anadir' => 'Añadir documento',
        'reservada' => 'Subir documentación reservada',
        'subir' => 'Subir archivos',
        'solicitado' => 'Marcar como pedido',
        'en_revision' => 'Empezar la revisión',
        'validado' => 'Validar',
        'incompleto' => 'Marcar incompleto',
        'no_aplicable' => 'No aplicable',
        'pendiente' => 'Vuelve a hacer falta',
        'quitar' => 'Quitar un archivo',
        'borrar' => 'Borrar del todo',
    ],
    'hecho' => [
        'lista' => 'Lista preparada.',
        'lista_completa' => 'La lista ya estaba preparada: no se ha añadido nada.',
        'anadido' => 'Documento añadido a la lista.',
        'recibido' => 'Archivos guardados.',
        'estado' => 'Estado cambiado.',
        'quitado' => 'Archivo borrado.',
    ],
    'ayudas' => [
        'caduca_el' => 'Si lo que has recibido no caduca, déjalo vacío.',
        'reservada' => 'Contabilidad, impuestos, titularidad y personal. La guardas aquí y la revisa quien tiene permiso: después no podrás abrirla.',
        'caducidad_validar' => 'Comprueba el último día en que vale. Déjalo vacío si no caduca.',
        'quitar' => 'El archivo se borra del todo y no se puede recuperar. Si no queda ninguno, habrá que volver a recibir el documento.',
        'motivo_quitar' => 'No escribas aquí datos personales: el motivo se queda guardado.',
    ],
    'resumen' => [
        'falta' => 'Falta por recibir: :lista.',
        'completo' => 'No falta ningún documento.',
        'reservada' => 'Hay documentación reservada que solo ve quien tiene permiso.',
        'apagado' => 'Ahora no se pueden subir archivos: el módulo de documentos está desactivado.',
    ],
    'vacio' => [
        'titulo' => 'Todavía no hay documentos',
        'ayuda' => 'Prepara la lista de lo que se suele pedir o añade un documento a mano.',
    ],
    'historial' => [
        'lista_preparada' => 'Lista de documentación preparada',
        'documento_anadido' => 'Documento añadido a la lista',
        'documento_solicitado' => 'Documento pedido',
        'documento_recibido' => 'Documento recibido',
        'documento_en_revision' => 'Documento en revisión',
        'documento_validado' => 'Documento validado',
        'documento_incompleto' => 'Documento incompleto',
        'documento_no_aplicable' => 'Documento no aplicable',
        'documento_pendiente' => 'Documento otra vez pendiente',
        'documento_reservado' => 'Cambio en la documentación reservada',
        'documento_quitado' => 'Archivo borrado',
    ],
    'motivos' => [
        'sin_nombre' => 'Escribe qué documento es.',
        'ha_cambiado' => 'Este documento ha cambiado de estado y ya no se puede hacer. Recarga la página para ver cómo está ahora.',
        'caducado' => 'Ese documento ya ha caducado. Corrige la fecha o pide uno nuevo.',
        'sin_archivos' => 'Elige al menos un archivo.',
        'modulo_apagado' => 'No se pueden subir archivos: el módulo de documentos está desactivado.',
        'archivo_no_valido' => 'No se ha guardado nada: «:archivo» no es de un tipo admitido o es demasiado grande.',
    ],
];
