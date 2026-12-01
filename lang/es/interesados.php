<?php

return [
    'action' => 'Avisar de un interesado',
    'action_help' => 'Se enviará al colaborador, por correo y por WhatsApp, que esta persona está interesada en el inmueble, con su nombre, teléfono y correo, para que inicie el proceso según el acuerdo de colaboración. Queda vinculada a su ficha de interesado y en los avisos del colaborador.',
    'lead' => 'Interesado',
    'lead_help' => 'Elige una ficha de «Interesados» o crea una nueva aquí.',
    'new' => 'Crear un interesado nuevo',
    'name' => 'Nombre',
    'phone' => 'Teléfono',
    'email' => 'Correo',
    'note' => 'Nota para el colaborador (opcional)',
    'note_help' => 'Por ejemplo, cuándo puede visitar o qué le interesa. Va en el aviso.',
    'property' => 'Inmueble',
    'sent' => 'Aviso enviado a :name (correo y WhatsApp).',
    'sent_partial' => 'Aviso a :name con incidencias: :status. Se reintenta solo; lo verás en sus avisos.',
    'errors' => [
        'not_assigned' => ':name no colabora en este inmueble (asígnaselo primero).',
        'no_channel' => ':name no tiene correo ni WhatsApp en su ficha.',
        'no_contact' => 'El interesado necesita un teléfono o un correo.',
    ],
    'mail' => [
        'subject' => 'CLARTO · Interesado en tu inmueble :ref',
        'intro' => 'Tenemos una persona interesada en tu inmueble :ref (:place).',
        'your_ref' => 'tu referencia :ref',
        'data' => 'Datos del interesado:',
        'name' => 'Nombre: :v',
        'phone' => 'Teléfono: :v',
        'email' => 'Correo: :v',
        'note' => 'Nota del equipo de CLARTO: :v',
        'next' => 'Ponte en contacto con él para iniciar el proceso, según nuestro acuerdo de colaboración, y cuéntanos cómo va respondiendo a este mensaje.',
    ],
];
