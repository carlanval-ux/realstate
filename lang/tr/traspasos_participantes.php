<?php

declare(strict_types=1);

/* «Traspasos»: her devirde kimlerin yer aldığı (App\Transfers\People ve dosyadaki sekmesi). */
return [
    'roles' => [
        'vendedor' => 'Satıcı',
        'comprador' => 'Alıcı',
        'interesado' => 'Satın almakla ilgilenen',
        'representante' => 'Temsilci',
        'propietario_local' => 'İş yerinin sahibi',
        'asesor' => 'Danışman',
        'profesional' => 'Diğer uzman',
    ],
    'campos' => [
        'rol' => 'Katılım rolü',
        'representa_id' => 'Temsil ettiği kişi',
        'enterado' => 'Biliyorum, çıkarmak istiyorum',
    ],
    'nadie' => 'Hiç kimse: kendi adına hareket ediyor',
    'contacto_borrado' => 'Silinmiş kişi',
    'quitar' => ':nombre çıkarılsın mı?',
    'ayudas' => [
        'contacto' => 'Adıyla veya e-postasıyla ara. Listede yoksa yeni bir kişi oluştur.',
        'contacto_sin_alta' => 'Adıyla veya e-postasıyla ara. Listede yoksa yönetimden eklemesini iste.',
        'representa_id' => 'Yalnızca başka bir katılımcı adına hareket ediyorsa. Tekliflerde temsilci olarak görünmesi için rol olarak da «Temsilci» seç.',
        'nota' => 'Dosyayı açabilen herkes görür.',
        'quitar' => 'Bu devirden çıkar, ama kişilerin arasında kalır.',
    ],
    'avisos' => [
        'representado' => ':nombre bu temsilcisiz kalıyor.',
        'representantes' => 'Temsil edecek kimsesi kalmayanlar: :nombres.',
    ],
    'acciones' => [
        'anadir' => 'Katılımcı ekle',
        'contacto_nuevo' => 'Kişi oluştur',
        'cambiar' => 'Değiştir',
        'guardar' => 'Kaydet',
        'quitar' => 'Çıkar',
    ],
    'hecho' => [
        'anadir' => 'Katılımcı eklendi',
        'cambiar' => 'Katılımcı kaydedildi',
        'quitar' => 'Katılımcı çıkarıldı',
    ],
    'historial' => [
        'participante_anadido' => 'Katılımcı eklendi',
        'participante_cambiado' => 'Katılımcı değiştirildi',
        'participante_quitado' => 'Katılımcı çıkarıldı',
    ],
    'motivos' => [
        'repetido' => ':nombre zaten bu devirde.',
        'representa' => 'Bu kişiyi temsil edemez: bu devrin başka bir katılımcısı olmalı ve onu zaten temsil etmiyor olmalı.',
        'con_firmas' => ':nombre için imzaya gönderilmiş veya imzalanmış belgeler var: çıkarılamaz.',
        'sin_avisar' => ':aviso Çıkarmadan önce onayla.',
        'ya_no_esta' => 'Bu kişi artık bu devirde değil. Sayfayı yenile.',
    ],
    'vacio' => 'Henüz katılımcı yok',
    'vacio_ayuda' => 'Satıcıyı, alıcıyı, ilgilenenleri ve onları temsil edenleri veya onlara danışmanlık yapanları ekle.',
];
