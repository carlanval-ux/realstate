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
];
