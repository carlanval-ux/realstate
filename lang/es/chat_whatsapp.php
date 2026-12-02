<?php

declare(strict_types=1);

// Ventana de WhatsApp (chat) en la ficha del cliente y del colaborador: App\Filament\Communications\WhatsAppChat.
return [
    'title' => 'WhatsApp',
    'line' => 'Línea del equipo: :status',
    'line_missing' => 'sin configurar',
    'not_ghl' => 'Los mensajes con colaboradores no pasan a GoHighLevel.',
    'empty' => 'Todavía no hay mensajes de WhatsApp con esta persona. Escribe abajo para empezar.',
    'today' => 'Hoy',
    'yesterday' => 'Ayer',
    'placeholder' => 'Escribe un mensaje…',
    'send' => 'Enviar',
    'hint' => 'Mensaje de servicio por la línea de WhatsApp del equipo. Intro envía; Mayús + Intro hace un salto de línea.',
    'no_phone_client' => 'Esta ficha no tiene teléfono: añádelo para poder escribirle por WhatsApp.',
    'no_phone_collaborator' => 'Este colaborador no tiene WhatsApp en su ficha: añádelo en la pestaña «Datos» para poder escribirle.',
    'no_phone_error' => 'No hay ningún número de WhatsApp al que escribir.',
    'not_sent' => 'No enviado',
    'too_long' => 'El mensaje es demasiado largo (máximo :n caracteres).',
    'sources' => [
        'panel' => 'Panel',
        'colaboradores' => 'Panel',
        'solicitudes' => 'Asistente de solicitudes',
        'informe-semanal' => 'Informe semanal',
        'alquileres' => 'Alquileres',
        'firma' => 'Firmas',
        'valoraciones' => 'Valoraciones',
        'otro' => 'Envío automático',
    ],
];
