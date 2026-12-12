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
        'arras' => ['titulo' => 'Deposit contracts (arras)', 'ayuda' => 'From «Deal closing», even if later forfeited'],
        'vendidos' => ['titulo' => 'Sold', 'ayuda' => 'Deed of the closing or, without one, marked «Sold»'],
        'alquilados' => ['titulo' => 'Let', 'ayuda' => 'Contract of the closing, «Let» or a contract in Rentals'],
        'arras_perdidas' => ['titulo' => 'Forfeited deposits', 'ayuda' => 'The buyer withdrew and the property went back on sale'],
        'tiempo_arras' => ['titulo' => 'Average time to deposit', 'ayuda' => 'From the signed mandate (or registration) to the arras'],
        'tiempo_venta' => ['titulo' => 'Average time to deed', 'ayuda' => 'From the mandate (or registration) to the deed or «Sold»'],
        'tiempo_alquiler' => ['titulo' => 'Average time to contract', 'ayuda' => 'From the mandate (or registration) to the rental contract'],
        'precio_cierre' => ['titulo' => 'Closing vs. listed price', 'ayuda' => 'Average difference between final and listed price'],
        'honorarios' => ['titulo' => 'Fees charged', 'ayuda' => 'Owner + buyer or tenant, before VAT, minus refunds'],
        'respuesta_correo' => ['titulo' => 'E-mail response time', 'ayuda' => 'Average until the first reply from the panel'],
        'correos_respondidos' => ['titulo' => 'E-mails answered', 'ayuda' => 'Of those received, answered from the panel'],
        'cobros_previstos' => ['titulo' => 'Expected charges', 'ayuda' => 'Notes still expected, before VAT (those without amount add nothing)'],
        'cobros_convertidos' => ['titulo' => 'Charges turned into albaranes', 'ayuda' => 'Notes converted into an albarán in the period, before VAT'],
        'cobros_perdidos' => ['titulo' => 'Lost charges', 'ayuda' => 'Notes marked as lost in the period, before VAT'],
    ],

    'sin_datos' => [
        'general' => 'No data in the period',
        'cierre' => 'No closing recorded in the period',
        'correo' => 'No e-mail received in the period',
        'notas' => 'No collection note in the period',
    ],
    'no_aplica_correo' => 'Not applicable: e-mails do not depend on the property',

    'graficas' => [
        'por_mes' => 'Month by month',
        'por_responsable' => 'By responsible person',
        'por_colaborador' => 'By collaborator',
        'honorarios_responsible' => 'Fees by responsible person (€)',
        'honorarios_collaborator' => 'Fees by collaborator (€)',
        'cobros_responsible' => 'Charges by responsible person (€, before VAT)',
    ],

    'cierre' => [
        'titulo' => 'Deal closing',
        'ayuda' => 'Deposit (arras), deed or contract, final price and fees. Saved with its own buttons and kept in the history.',
        'modal_ayuda' => 'Fill in what you already have; you can complete it later. Amounts before VAT.',
        'registrar' => 'Record or edit the closing',
        'arras' => 'Deposit (arras) date',
        'arras_ayuda' => 'Fees are charged at the arras (sale mandate, clause 2.3).',
        'escritura' => 'Deed date',
        'contrato' => 'Contract signing date',
        'precio_final' => 'Final price',
        'honorarios_propiedad' => 'Fees charged to the owner',
        'honorarios_comprador' => 'Fees charged to the buyer',
        'honorarios_inquilino' => 'Fees charged to the tenant',
        'sin_iva' => 'Before VAT.',
        'notas' => 'Notes',
        'guardado' => 'Closing saved',
        'arras_perdidas' => 'Deposit forfeited',
        'arras_perdidas_ayuda' => 'The buyer withdraws and forfeits the deposit: CLARTO refunds the owner 50 % of what it charged, the mandate counts again from this date and the property goes back on sale. This closing stays in the history.',
        'fecha_perdida' => 'Date the deposit was forfeited',
        'devolucion' => 'Refund to the owner',
        'devolucion_ayuda' => 'By default, 50 % of the fees charged to the owner. The buyer\'s fees are not refunded: they will depend on a contract with the buyer that does not exist yet.',
        'descuento_reventa' => 'Next sale: fees :total − 50 % already kept from the forfeited deposit :conservado = :cobrar still due from the owner.',
        'perdidas_guardado' => 'Forfeited deposit recorded: the property is available again',
        'ninguno' => 'No closing recorded yet.',
        'estado_en_curso' => 'In progress',
        'estado_cerrada' => 'Closed',
        'estado_perdidas' => 'Deposit forfeited on :fecha (refunded :importe)',
        'sugerencia' => 'Fill in the deal closing',
        'sugerencia_ayuda' => 'Record the deposit and deed or contract dates, the final price and the fees so they count in Statistics. Not required.',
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
        ],
    ],
];
