<?php

declare(strict_types=1);

/* «Traspasos»: who takes part in each transfer (App\Transfers\People and its tab of the file). */
return [
    'roles' => [
        'vendedor' => 'Seller',
        'comprador' => 'Buyer',
        'interesado' => 'Interested in buying',
        'representante' => 'Representative',
        'propietario_local' => 'Owner of the premises',
        'asesor' => 'Adviser',
        'profesional' => 'Other professional',
    ],
    'campos' => [
        'rol' => 'Takes part as',
        'representa_id' => 'Represents',
        'enterado' => 'I know, remove them',
    ],
    'nadie' => 'Nobody: they act for themselves',
    'contacto_borrado' => 'Deleted contact',
    'quitar' => 'Remove :nombre?',
    'ayudas' => [
        'contacto' => 'Look for them by name or email. If they are not there, create a new one.',
        'contacto_sin_alta' => 'Look for them by name or email. If they are not there, ask your administrators to add them.',
        'representa_id' => 'Only if they act for another participant. For them to appear as the representative in quotes, choose “Representative” as well.',
        'nota' => 'Seen by everybody who can open this file.',
        'quitar' => 'They leave this transfer, but stay in your contacts.',
    ],
    'avisos' => [
        'representado' => ':nombre is left without this representative.',
        'representantes' => 'Left with nobody to represent: :nombres.',
    ],
    'acciones' => [
        'anadir' => 'Add participant',
        'contacto_nuevo' => 'Create contact',
        'cambiar' => 'Edit',
        'guardar' => 'Save',
        'quitar' => 'Remove',
    ],
    'hecho' => [
        'anadir' => 'Participant added',
        'cambiar' => 'Participant saved',
        'quitar' => 'Participant removed',
    ],
    'historial' => [
        'participante_anadido' => 'Participant added',
        'participante_cambiado' => 'Participant changed',
        'participante_quitado' => 'Participant removed',
    ],
    'motivos' => [
        'repetido' => ':nombre is already in this transfer.',
        'representa' => 'They cannot represent that person: it has to be another participant of this transfer who does not already represent them.',
        'con_firmas' => ':nombre has documents sent for signature or signed: they cannot be removed.',
        'sin_avisar' => ':aviso Confirm it before removing them.',
        'ya_no_esta' => 'That person is no longer in this transfer. Reload the page.',
    ],
    'vacio' => 'No participants yet',
    'vacio_ayuda' => 'Add the seller, the buyer, whoever is interested and whoever represents or advises them.',
];
