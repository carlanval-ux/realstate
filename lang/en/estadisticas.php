<?php

// «Estadísticas».
return [
    'menu' => 'Statistics',
    'titulo' => 'Statistics and KPIs',
    'subtitulo' => 'Portfolio figures calculated from what is recorded in the panel. Change the filters and everything is recalculated.',

    'filtros' => [
        'titulo' => 'Filters',
        'desde' => 'From',
        'hasta' => 'To',
        'responsable' => 'Responsible person',
        'colaborador' => 'Contributing collaborator',
        'operacion' => 'Operation',
        'municipio' => 'Municipality',
        'tipo' => 'Property type',
        'todos' => 'All',
        'venta' => 'Sale',
        'alquiler' => 'Rental',
    ],

    'kpi' => [
        'altas' => ['titulo' => 'Properties registered', 'ayuda' => 'Property cards created in the period'],
        'aportados' => ['titulo' => 'Contributed by collaborators', 'ayuda' => 'Properties a collaborator added to the portfolio'],
        'exclusiva' => ['titulo' => 'Exclusive listings', 'ayuda' => 'With «Sale mandate: exclusive» on the card'],
        'encargos' => ['titulo' => 'Mandates signed', 'ayuda' => 'Owner contracts signed in the panel'],
        'vendidos' => ['titulo' => 'Sold', 'ayuda' => 'Marked «Sold» in the period'],
        'alquilados' => ['titulo' => 'Let', 'ayuda' => 'Marked «Let» or with a contract in Rentals'],
        'tiempo_venta' => ['titulo' => 'Average time to sell', 'ayuda' => 'From the signed mandate (or registration) to «Sold»'],
        'tiempo_alquiler' => ['titulo' => 'Average time to let', 'ayuda' => 'From the signed mandate (or registration) to the contract'],
        'respuesta_correo' => ['titulo' => 'E-mail response time', 'ayuda' => 'Average until the first reply from the panel'],
        'correos_respondidos' => ['titulo' => 'E-mails answered', 'ayuda' => 'Of those received, answered from the panel'],
    ],

    'sin_datos' => [
        'general' => 'No data in the period',
        'tiempo' => 'No deal closed in the period',
        'correo' => 'No e-mail received in the period',
    ],
    'no_aplica_correo' => 'Not applicable: e-mails do not depend on the property',

    'graficas' => [
        'por_mes' => 'Month by month',
        'por_responsable' => 'By responsible person',
        'por_colaborador' => 'By collaborator',
    ],

    'unidad' => [
        'dias' => ':n days',
        'horas' => ':n h',
    ],

    'tipos' => [
        'residential' => 'Residential', 'apartment' => 'Apartment', 'house' => 'House', 'townhouse' => 'Townhouse', 'villa' => 'Villa',
        'commercial' => 'Commercial', 'land' => 'Land', 'parking' => 'Parking space', 'storage' => 'Storage room', 'new_build' => 'New build',
        'condo' => 'Condo', 'cottage' => 'Cottage',
    ],

    'pendientes' => [
        'titulo' => 'KPIs that cannot be calculated yet',
        'ayuda' => 'The panel is missing data. What is missing and how to record it.',
        'falta' => 'Missing:',
        'como' => 'How to record it:',
        'kpi' => [
            'arras' => [
                'titulo' => 'Time to deposit contract (arras) and to deed',
                'falta' => 'The panel stores neither the deposit contract date nor the deed date. Today the time to sell runs until the day the property is marked «Sold».',
                'como' => 'Add a «Deal closing» step to the property card with the deposit date, the deed (or rental contract) date and the final price.',
            ],
            'exclusiva_fecha' => [
                'titulo' => 'Exact date of an exclusive listing',
                'falta' => '«Sale mandate: exclusive» has no date. The mandate signature in the panel is used, else the date the card was created.',
                'como' => 'Always sign the mandate from the panel (Signatures) or record the date of a paper mandate.',
            ],
            'respuesta_whatsapp' => [
                'titulo' => 'WhatsApp response time per person',
                'falta' => 'The whole team shares one WhatsApp line. Messages answered from the phone do not say who replied.',
                'como' => 'Reply from the panel chat (it records who replies) or assign each conversation to a person.',
            ],
            'respuesta_leads' => [
                'titulo' => 'Response time to leads and valuations',
                'falta' => 'Leads are handled in GoHighLevel and the panel does not receive when they were answered.',
                'como' => 'Bring the first-contact date from GoHighLevel, or record the first call or message in the panel.',
            ],
            'cierre_precio' => [
                'titulo' => 'Closing price and fees per deal',
                'falta' => 'Only the listed price is stored, not the final price or the fees charged.',
                'como' => 'Store them in the same «Deal closing» step, or link each delivery note to its property.',
            ],
        ],
    ],
];
