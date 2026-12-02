<?php

declare(strict_types=1);

// Müşteri ve iş ortağı kartındaki WhatsApp penceresi (sohbet): App\Filament\Communications\WhatsAppChat.
return [
    'title' => 'WhatsApp',
    'line' => 'Ekip hattı: :status',
    'line_missing' => 'ayarlanmamış',
    'not_ghl' => 'İş ortaklarıyla olan mesajlar GoHighLevel\'a hiç gönderilmez.',
    'empty' => 'Bu kişiyle henüz WhatsApp mesajı yok. Başlamak için aşağıya yaz.',
    'today' => 'Bugün',
    'yesterday' => 'Dün',
    'placeholder' => 'Bir mesaj yaz…',
    'send' => 'Gönder',
    'hint' => 'Ekibin WhatsApp hattından hizmet mesajı. Enter gönderir; Shift + Enter yeni satır ekler.',
    'no_phone_client' => 'Bu kartta telefon numarası yok: WhatsApp\'tan yazabilmek için bir numara ekle.',
    'no_phone_collaborator' => 'Bu iş ortağının WhatsApp numarası yok: yazabilmek için «Bilgiler» sekmesinden ekle.',
    'no_phone_error' => 'Yazılacak bir WhatsApp numarası yok.',
    'not_sent' => 'Gönderilmedi',
    'too_long' => 'Mesaj çok uzun (en fazla :n karakter).',
    'sources' => [
        'panel' => 'Panel',
        'colaboradores' => 'Panel',
        'solicitudes' => 'Talep asistanı',
        'informe-semanal' => 'Haftalık rapor',
        'alquileres' => 'Kiralamalar',
        'firma' => 'İmzalar',
        'valoraciones' => 'Değerlemeler',
        'otro' => 'Otomatik mesaj',
    ],
];
