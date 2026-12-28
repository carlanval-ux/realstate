<?php

declare(strict_types=1);

/* «Traspasos»: otros servicios de CLARTO para quien participa en un traspaso (App\Transfers\Leads y su pestaña de la ficha). */
return [
    'servicios' => [
        'gestoria_autonomos' => 'Accounting for the self-employed',
        'gestoria_sociedades' => 'Accounting for companies',
        'constitucion' => 'Setting up a company',
        'fiscal' => 'Tax advice',
        'laboral' => 'Employment advice',
        'juridico' => 'Legal services',
        'viabilidad' => 'Viability plan',
        'seguros' => 'Insurance',
        'energia' => 'Energy',
        'telecomunicaciones' => 'Telecoms',
        'reformas' => 'Renovations',
        'otro' => 'Another service',
    ],
    'estados' => [
        'propuesta' => 'To be offered',
        'interesado' => 'Interested',
        'derivada' => 'Passed on',
        'ganada' => 'Taken on',
        'perdida' => 'Not going ahead',
    ],
    'formas' => [
        'escrito' => 'In writing',
        'llamada' => 'By phone',
        'persona' => 'In person',
    ],
    'campos' => [
        'party_id' => 'For whom',
        'servicio' => 'Service',
        'estado' => 'How it stands',
        'motivo' => 'Why it is not going ahead',
        'consentimiento' => 'Permission to pass on their details',
        'consentimiento_el' => 'Day they gave permission',
    ],
    'sin_consentimiento' => 'No permission',
    'ayudas' => [
        'consentimiento' => 'Needed to pass it on or mark it as taken on. Note how they told you that we may give their details to whoever handles that service.',
        'nota' => 'Seen by everybody who can open the file. Do not write financial data or anything about the other party.',
        'retirar' => 'Use it if they no longer want us to pass on their details. If it had been passed on, it goes back to “Interested”: tell whoever already has them.',
    ],
    'avisos' => [
        'solo_registro' => 'This is only a record. Nobody is notified, no data is sent and nothing is taken out: when you pass it on, talk to whoever handles the service.',
    ],
    'acciones' => [
        'anadir' => 'Add service',
        'cambiar' => 'Change',
        'guardar' => 'Save',
        'retirar' => 'Withdraw permission',
    ],
    'hecho' => [
        'anadir' => 'Service added',
        'cambiar' => 'Service saved',
        'retirar' => 'Permission withdrawn',
    ],
    'historial' => [
        'servicio_anadido' => 'Other service added',
        'servicio_cambiado' => 'Other service changed',
        'servicio_consentimiento' => 'Permission to pass on their details',
        'servicio_retirado' => 'Permission withdrawn',
    ],
    'motivos' => [
        'participante' => 'Choose somebody who takes part in this transfer.',
        'no_participa' => 'They no longer take part in this transfer. To pass it on, first add them in “People”.',
        'repetida' => '“:cual” is already in the list. Change that one.',
        'sin_consentimiento' => 'To pass it on or mark it as taken on you need their permission: note how and on which day they gave it.',
        'consentimiento_incompleto' => 'Note how they gave permission and on which day, which cannot be later than today.',
        'retirar_aparte' => 'To remove a permission, use “Withdraw permission”.',
        'sin_motivo' => 'Explain why it is not going ahead.',
        'ha_cambiado' => 'Somebody has changed it while you had it open. Reload the page.',
    ],
    'vacio' => 'There are no other services yet',
    'vacio_ayuda' => 'If somebody in the transfer needs accounting, insurance, a renovation or another service, note it here.',
    'vacio_sin_participantes' => 'First add somebody in “People”.',
];
