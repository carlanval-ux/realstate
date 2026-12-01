<?php

return [
    'action' => 'İlgilenen kişiyi bildir',
    'action_help' => 'İş birliği yapan kişiye, bu kişinin mülkle ilgilendiği e-posta ve WhatsApp ile adı, telefonu ve e-postasıyla birlikte bildirilir; böylece iş birliği sözleşmesine göre süreci başlatabilir. Kişinin kaydına bağlanır ve iş birliği yapanın bildirimlerinde kalır.',
    'lead' => 'İlgilenen kişi',
    'lead_help' => 'Bir «İlgilenenler» kaydı seçin veya burada yenisini oluşturun.',
    'new' => 'Yeni ilgilenen kişi oluştur',
    'name' => 'Ad',
    'phone' => 'Telefon',
    'email' => 'E-posta',
    'note' => 'İş birliği yapana not (isteğe bağlı)',
    'note_help' => 'Örneğin ne zaman ziyaret edebileceği veya neyle ilgilendiği. Bildirimde yer alır.',
    'property' => 'Mülk',
    'sent' => ':name kişisine bildirim gönderildi (e-posta ve WhatsApp).',
    'sent_partial' => ':name kişisine bildirimde sorun var: :status. Otomatik olarak yeniden denenir; bildirimlerinde görebilirsiniz.',
    'errors' => [
        'not_assigned' => ':name bu mülkte iş birliği yapmıyor (önce atayın).',
        'no_channel' => ':name kaydında e-posta veya WhatsApp yok.',
        'no_contact' => 'İlgilenen kişinin bir telefonu veya e-postası olmalı.',
    ],
    'mail' => [
        'subject' => 'CLARTO · :ref numaralı mülkünüz için ilgilenen bir alıcı',
        'intro' => ':ref numaralı mülkünüzle (:place) ilgilenen biri var.',
        'your_ref' => 'sizin referansınız :ref',
        'data' => 'İlgilenen kişi:',
        'name' => 'Ad: :v',
        'phone' => 'Telefon: :v',
        'email' => 'E-posta: :v',
        'note' => 'CLARTO ekibinin notu: :v',
        'next' => 'Lütfen iş birliği sözleşmemize göre süreci başlatmak için kendisiyle iletişime geçin ve bu mesajı yanıtlayarak bizi bilgilendirin.',
    ],
];
