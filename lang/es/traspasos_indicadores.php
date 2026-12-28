<?php

declare(strict_types=1);

/* «Traspasos»: cómo van los traspasos (App\Transfers\Indicators, en la lista de Operaciones). */
return [
    'titulo' => 'Indicadores',
    'periodo' => 'Periodo',
    'periodos' => [
        'mes' => 'Este mes',
        'trimestre' => 'Este trimestre',
        'anio' => 'Este año',
        'todo' => 'Desde el principio',
    ],
    'ahora' => 'Traspasos ahora',
    'en_periodo' => 'Resultados · :periodo',
    'personas' => 'Por comercial',
    'dinero' => 'Honorarios, a día de hoy',
    'datos' => [
        'nombre' => 'Lo lleva',
        'generados' => 'Presupuestos generados',
        'aceptados' => 'Aceptados',
        'sin_respuesta' => 'Sin respuesta',
        'rechazados' => 'Rechazados',
        'aceptacion' => 'Porcentaje de aceptación',
        'cerrados' => 'Traspasos cerrados',
        'dias' => 'Tiempo medio hasta el cierre',
    ],
    'columnas' => [
        'en_curso' => 'En curso',
        'generados' => 'Generados',
        'aceptados' => 'Aceptados',
        'aceptacion' => 'Aceptación',
        'cerrados' => 'Cerrados',
        'dias' => 'Hasta el cierre',
    ],
    'dias' => '{0}Menos de un día|{1}1 día|[2,*]:dias días',
    'nadie' => 'Sin asignar',
    'sin_datos' => 'En este periodo no se ha generado ningún presupuesto ni se ha cerrado ningún traspaso.',
    'ayudas' => [
        'versiones' => 'Las versiones de un mismo presupuesto cuentan como uno, en el periodo en que se generó el primero.',
        'dinero' => 'Con IVA. Es la suma de «Cobros» de cada traspaso y no depende del periodo.',
    ],
];
