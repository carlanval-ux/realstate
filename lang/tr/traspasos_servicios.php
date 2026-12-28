<?php

declare(strict_types=1);

/* «Traspasos»: otros servicios de CLARTO para quien participa en un traspaso (App\Transfers\Leads y su pestaña de la ficha). */
return [
    'servicios' => [
        'gestoria_autonomos' => 'Serbest çalışanlar için muhasebe',
        'gestoria_sociedades' => 'Şirketler için muhasebe',
        'constitucion' => 'Şirket kuruluşu',
        'fiscal' => 'Vergi danışmanlığı',
        'laboral' => 'İş hukuku danışmanlığı',
        'juridico' => 'Hukuki hizmetler',
        'viabilidad' => 'Fizibilite planı',
        'seguros' => 'Sigorta',
        'energia' => 'Enerji',
        'telecomunicaciones' => 'Telekomünikasyon',
        'reformas' => 'Tadilat',
        'otro' => 'Başka bir hizmet',
    ],
    'estados' => [
        'propuesta' => 'Önerilecek',
        'interesado' => 'İlgileniyor',
        'derivada' => 'Yönlendirildi',
        'ganada' => 'Hizmeti aldı',
        'perdida' => 'Devam etmiyor',
    ],
    'formas' => [
        'escrito' => 'Yazılı',
        'llamada' => 'Telefonla',
        'persona' => 'Yüz yüze',
    ],
    'campos' => [
        'party_id' => 'Kimin için',
        'servicio' => 'Hizmet',
        'estado' => 'Durumu',
        'motivo' => 'Neden devam etmiyor',
        'consentimiento' => 'Bilgilerini paylaşma izni',
        'consentimiento_el' => 'İzin verdiği gün',
    ],
    'sin_consentimiento' => 'İzin yok',
    'ayudas' => [
        'consentimiento' => 'Yönlendirmek veya hizmeti aldı olarak işaretlemek için gerekli. Bilgilerini o hizmeti yürüten kişiye verebileceğimizi sana nasıl söylediğini yaz.',
        'nota' => 'Dosyayı açabilen herkes görür. Mali bilgileri veya karşı tarafla ilgili bir şey yazma.',
        'retirar' => 'Artık bilgilerini paylaşmamızı istemiyorsa kullan. Yönlendirilmişse «İlgileniyor» durumuna döner: bilgileri alan kişiye sen haber ver.',
    ],
    'avisos' => [
        'solo_registro' => 'Burası yalnızca bir kayıttır. Kimseye bildirim gitmez, veri gönderilmez ve hiçbir sözleşme yapılmaz: yönlendirdiğinde hizmeti yürüten kişiyle sen konuş.',
    ],
    'acciones' => [
        'anadir' => 'Hizmet ekle',
        'cambiar' => 'Değiştir',
        'guardar' => 'Kaydet',
        'retirar' => 'İzni geri çek',
    ],
    'hecho' => [
        'anadir' => 'Hizmet eklendi',
        'cambiar' => 'Hizmet kaydedildi',
        'retirar' => 'İzin geri çekildi',
    ],
    'historial' => [
        'servicio_anadido' => 'Başka hizmet eklendi',
        'servicio_cambiado' => 'Başka hizmet değiştirildi',
        'servicio_consentimiento' => 'Bilgilerini paylaşma izni',
        'servicio_retirado' => 'İzin geri çekildi',
    ],
    'motivos' => [
        'participante' => 'Bu devre katılan birini seç.',
        'no_participa' => 'Artık bu devre katılmıyor. Yönlendirmek için önce kişiyi «Katılımcılar» sekmesine ekle.',
        'repetida' => '«:cual» zaten listede. Var olanı değiştir.',
        'sin_consentimiento' => 'Yönlendirmek veya hizmeti aldı olarak işaretlemek için izni gerekir: nasıl ve hangi gün verdiğini yaz.',
        'consentimiento_incompleto' => 'İzni nasıl ve hangi gün verdiğini yaz; tarih bugünden sonra olamaz.',
        'retirar_aparte' => 'Bir izni kaldırmak için «İzni geri çek» düğmesini kullan.',
        'sin_motivo' => 'Neden devam etmediğini açıkla.',
        'ha_cambiado' => 'Sen açıkken başka biri değiştirdi. Sayfayı yenile.',
    ],
    'vacio' => 'Henüz başka hizmet yok',
    'vacio_ayuda' => 'Devirdeki biri muhasebe, sigorta, tadilat veya başka bir hizmete ihtiyaç duyuyorsa buraya yaz.',
    'vacio_sin_participantes' => 'Önce «Katılımcılar» bölümüne birini ekle.',
];
