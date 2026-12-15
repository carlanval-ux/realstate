<?php

// «Correo entrante» in Turkish: the keys of the reply / forward / archive / service-provider tools. Any other key falls
// back to the fallback locale, key by key.
return [
    'categoria' => ['servicio' => 'Hizmet sağlayıcı'],
    'metodo' => ['servicio' => 'Bilinen hizmet sağlayıcı'],
    'bandeja' => ['papelera' => 'Çöp kutusu'],
    'accion' => ['responder' => 'Yanıtla', 'reenviar' => 'İlet', 'archivar' => 'Arşivle', 'desarchivar' => 'Arşivden çıkar', 'eliminar' => 'Sil', 'recuperar' => 'Geri yükle'],
    'aviso' => ['reenviado' => 'E-posta iletildi', 'archivado' => 'Arşivlendi: artık bekleyen kutularda görünmüyor', 'desarchivado' => 'Kutusuna geri döndü',
        'eliminado' => 'Çöp kutusuna taşındı', 'recuperado' => 'Geri yüklendi: kutusuna döndü'],
    'error' => [
        'reenvio' => 'İletilemedi: :e', 'no_reenviar' => 'Bu e-postayı iletemezsiniz (okuma izniniz yok).',
        'no_archivar' => 'Bu e-postayı arşivleyemezsiniz.', 'no_eliminar' => 'Bu e-postayı silemezsiniz.',
    ],
    'papelera' => ['eliminado' => 'Çöp kutusuna atıldı', 'se_borra' => ':fecha tarihinde kalıcı olarak silinir',
        'confirmar' => 'Çöp kutusuna gider: :dias gün boyunca oradan geri yükleyebilirsiniz. Sonra ekleriyle birlikte kalıcı olarak silinir.'],
    'respuesta' => [
        'cita_ayuda' => 'İmzanız zaten ekli (değiştirebilirsiniz). Orijinal e-posta aşağıda görünür ve yanıtınızın sonuna alıntı olarak eklenir.',
        'original' => 'Orijinal ileti',
    ],
    'ia' => [
        'boton' => 'Yapay zekâ ile yeniden yaz', 'titulo' => 'Yapay zekâ ile yeniden yaz',
        'ayuda' => 'Yapay zekâ, yazdığınız metnin seçtiğiniz tonda başka bir sürümünü önerir. Hiçbir şey göndermez: öneriyi gözden geçirin, isterseniz değiştirin ve «Bu sürümü kullan»a basın. E-postalar, kimlik numaraları, IBAN ve telefonlar ondan gizlenir.',
        'tono' => 'Ton', 'tonos' => ['comercial' => 'Ticari', 'profesional' => 'Profesyonel', 'cercano' => 'Samimi', 'corto' => 'Kısa', 'largo' => 'Uzun'],
        'propuesta' => 'Öneri', 'propuesta_ayuda' => 'Düzenleyebilirsiniz. Kullanıldığında düzenleyicideki metnin yerini alır; imzanız korunur.',
        'regenerar' => 'Yeniden oluştur', 'usar' => 'Bu sürümü kullan',
        'vacio' => 'Önce yanıtın bir taslağını yazın: yapay zekâ onu yeniden yazar.',
        'sin_ia' => 'Yapay zekâ yapılandırılmamış (Hizmet sağlayıcılar → Yapay zekâ). Metniniz değişmedi. :e',
        'sin_cupo' => 'Yapay zekânın şu anda kotası yok. Birkaç dakika sonra tekrar deneyin; metniniz değişmedi.',
        'error' => 'Yapay zekâ başka bir sürüm öneremedi. Metniniz değişmedi.', 'error_tono' => 'Geçersiz ton.',
    ],
    'reenvio' => [
        'titulo' => '«:asunto» ilet', 'para' => 'Şu adrese ilet (e-posta)', 'nota' => 'İletinin üstüne not (isteğe bağlı)',
        'ayuda' => ':desde adresinden orijinal e-posta ve ekleriyle gönderilir. Bu e-postaya kaydedilir (yanıt sayılmaz).',
        'cabecera' => 'İletilen mesaj', 'etiqueta' => 'İletildi',
    ],
    'filtro' => ['desde' => 'Alındığı tarih (başlangıç)', 'hasta' => 'Alındığı tarih (bitiş)', 'sin_asignar' => 'Atanmamış', 'respondido' => 'Yanıt', 'todos' => 'Tümü',
        'con_respuesta' => 'Yanıtlananlar', 'sin_respuesta' => 'Yanıtlanmayanlar', 'con_adjuntos' => 'Ekli', 'sin_adjuntos' => 'Eksiz'],
    'destinatario' => [
        'ayuda' => 'GHL\'de (müşteriler ve tedarikçiler), paneldeki kişilerde ve iş ortaklarında ve bize daha önce yazanlarda ad veya e-posta ile arayın; ya da tam adresi yazın.',
        'buscar' => 'Bir ad veya e-posta yazın…', 'sin_resultados' => 'Bu ad veya e-postayla kimse yok. Kullanmak için tam adresi yazın.',
        'ghl' => 'GHL', 'contacto' => 'kişi', 'colaborador' => 'iş ortağı', 'escribio' => 'bize yazdı', 'escrita' => 'yazılan adres',
    ],
    'nuevo' => [
        'boton' => 'Yeni e-posta', 'para' => 'Alıcı (e-posta)', 'texto' => 'Mesaj', 'enviar' => 'E-postayı gönder', 'enviado' => 'E-posta gönderildi',
        'ayuda' => ':desde adresinden e-posta alt bilginizle gönderilir. Adres bir kişiye aitse onun zaman çizelgesine kaydedilir. Bir taslak yazıp «Yapay zekâ ile yeniden yaz» düğmesine basabilirsiniz.',
        'sin_permiso' => 'Panelden yalnızca şirket personeli e-posta gönderebilir.',
    ],
    'archivo' => ['filtro' => 'Arşivlenenler', 'ocultos' => 'Arşivlenenler olmadan', 'solo' => 'Yalnızca arşivlenenler', 'todos' => 'Tümü (arşivlenenler dahil)'],
];
