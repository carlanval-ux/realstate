<?php

declare(strict_types=1);

/* «Traspasos»: cómo van los traspasos (App\Transfers\Indicators, en la lista de Operaciones). */
return [
    'titulo' => 'Figures',
    'periodo' => 'Period',
    'periodos' => [
        'mes' => 'This month',
        'trimestre' => 'This quarter',
        'anio' => 'This year',
        'todo' => 'Since the beginning',
    ],
    'ahora' => 'Transfers now',
    'en_periodo' => 'Results · :periodo',
    'personas' => 'By agent',
    'dinero' => 'Fees, as of today',
    'datos' => [
        'nombre' => 'Handled by',
        'generados' => 'Quotes issued',
        'aceptados' => 'Accepted',
        'sin_respuesta' => 'No answer yet',
        'rechazados' => 'Rejected',
        'aceptacion' => 'Acceptance rate',
        'cerrados' => 'Transfers closed',
        'dias' => 'Average time to close',
    ],
    'columnas' => [
        'en_curso' => 'In progress',
        'generados' => 'Issued',
        'aceptados' => 'Accepted',
        'aceptacion' => 'Acceptance',
        'cerrados' => 'Closed',
        'dias' => 'To close',
    ],
    'dias' => '{0}Less than a day|{1}1 day|[2,*]:dias days',
    'nadie' => 'Not assigned',
    'sin_datos' => 'In this period no quote has been issued and no transfer has been closed.',
    'ayudas' => [
        'versiones' => 'The versions of one quote count as one, in the period when the first was issued.',
        'dinero' => 'VAT included. It is the sum of “Billing” of each transfer and does not depend on the period.',
    ],
];
