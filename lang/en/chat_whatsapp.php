<?php

declare(strict_types=1);

// WhatsApp window (chat) on client and collaborator records: App\Filament\Communications\WhatsAppChat.
return [
    'title' => 'WhatsApp',
    'line' => 'Team line: :status',
    'line_missing' => 'not set up',
    'not_ghl' => 'Messages with collaborators are never sent to GoHighLevel.',
    'empty' => 'No WhatsApp messages with this person yet. Write below to start.',
    'today' => 'Today',
    'yesterday' => 'Yesterday',
    'placeholder' => 'Write a message…',
    'send' => 'Send',
    'hint' => 'Service message through the team\'s WhatsApp line. Enter sends; Shift + Enter adds a new line.',
    'no_phone_client' => 'This record has no phone number: add one to write to them on WhatsApp.',
    'no_phone_collaborator' => 'This collaborator has no WhatsApp number: add it in the «Details» tab to write to them.',
    'no_phone_error' => 'There is no WhatsApp number to write to.',
    'not_sent' => 'Not sent',
    'too_long' => 'The message is too long (at most :n characters).',
    'sources' => [
        'panel' => 'Panel',
        'colaboradores' => 'Panel',
        'solicitudes' => 'Requests assistant',
        'informe-semanal' => 'Weekly report',
        'alquileres' => 'Rentals',
        'firma' => 'Signatures',
        'valoraciones' => 'Valuations',
        'otro' => 'Automatic message',
    ],
];
