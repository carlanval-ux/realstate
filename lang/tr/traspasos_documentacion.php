<?php

declare(strict_types=1);

/* «Traspasos»: la documentación de un negocio. «lista» es la única relación que hay: sus claves se guardan en cada petición y no cambian; en los papeles sale siempre el texto en español. */
return [
    'lista' => [
        'contabilidad' => [
            'nombre' => 'Muhasebe ve defterler',
            'documentos' => [
                'balance' => 'Son üç mali yılın bilançosu ve gelir tablosu',
                'sumas_saldos' => 'İçinde bulunulan yılın mizanı ve aylık satışları',
                'libros' => 'Yevmiye defteri ve defterikebir; serbest çalışansa gelir, gider ve yatırım malları defterleri',
                'cuentas_anuales' => 'Şirketse tescil edilmiş yıllık hesaplar',
            ],
        ],
        'impuestos' => [
            'nombre' => 'Son üç mali yılda verilen vergi beyannameleri',
            'documentos' => [
                'sociedades_irpf' => 'Kurumlar vergisi; serbest çalışansa faaliyetin gelir vergisi (IRPF)',
                'iva' => 'Üç aylık KDV ve yıllık özet',
                'retenciones' => 'Personel, serbest meslek ve kira stopajları ile üçüncü kişilerle işlemler',
                'al_corriente' => 'Vergi dairesine ve sosyal güvenliğe borcu olmadığına dair belgeler',
            ],
        ],
        'bienes' => [
            'nombre' => 'Mobilya, makine ve envanter',
            'documentos' => [
                'mobiliario_maquinaria' => 'Yaşı, durumu ve faturalarıyla mobilya ve makine listesi',
                'existencias' => 'Alış değeriyle stok envanteri',
                'bienes_terceros' => 'Kiralanan, leasingli veya üçüncü kişilere ait mallar',
            ],
        ],
        'local' => [
            'nombre' => 'İşyeri',
            'documentos' => [
                'contrato_alquiler' => 'Kira sözleşmesi, ekleri ve son makbuzlar',
                'fianza_arrendador' => 'Depozito, teminatlar ve mal sahibiyle yazışmalar',
            ],
        ],
        'licencias' => [
            'nombre' => 'Ruhsatlar ve idari durum',
            'documentos' => [
                'licencia_actividad' => 'Faaliyet ve açılış ruhsatı veya sorumluluk beyanı',
                'autorizaciones' => 'Faaliyete özgü izinler: sağlık, teras, tabela, duman çıkışı',
                'instalaciones' => 'Tesisat belgeleri ve denetimleri: elektrik, gaz, yangın',
                'expedientes' => 'Açık dosyalar, cezalar veya resmî talepler',
            ],
        ],
        'titularidad' => [
            'nombre' => 'Mülkiyet, sözleşmeler ve borçlar',
            'documentos' => [
                'identidad_poderes' => 'Kimlik belgesi veya senetler ve vekâletnameler ile vergi kaydı',
                'contratos' => 'Tedarikçi, abonelik, sigorta ve franchise sözleşmeleri',
                'prestamos_deudas' => 'Krediler, kefaletler, hacizler ve ödenmemiş borçlar',
                'marca_dominio' => 'Devredilen marka, alan adı, web sitesi, telefon ve sosyal medya hesapları',
            ],
        ],
        'personal' => [
            'nombre' => 'Personel',
            'documentos' => [
                'puestos' => 'Gereksiz kişisel veri olmadan, kıdemi, çalışma süresi ve maliyetiyle pozisyon listesi',
            ],
        ],
    ],
    'campos' => [
        'documento' => 'Belge',
        'categoria' => 'Kategori',
        'parte' => 'Kim sağlıyor',
        'person_id' => 'Katılımcı',
        'estado' => 'Durum',
        'pedido_el' => 'İstenme tarihi',
        'caduca_el' => 'Son geçerlilik tarihi',
        'archivos' => 'Dosyalar',
        'falta' => 'Eksik veya hatalı olan',
        'motivo' => 'Neden',
        'archivo' => 'Dosya',
    ],
    'partes' => [
        'vendedor' => 'Satıcı',
        'comprador' => 'Alıcı',
        'interno' => 'Biz',
    ],
    'estados' => [
        'pendiente' => 'Bekliyor',
        'solicitado' => 'İstendi',
        'recibido' => 'Alındı',
        'en_revision' => 'İnceleniyor',
        'validado' => 'Onaylandı',
        'incompleto' => 'Eksik',
        'no_aplicable' => 'Uygulanmaz',
        'caducado' => 'Süresi doldu',
    ],
    'acciones' => [
        'preparar' => 'Listeyi hazırla',
        'anadir' => 'Belge ekle',
        'reservada' => 'Kısıtlı belge yükle',
        'subir' => 'Dosya yükle',
        'solicitado' => 'İstendi olarak işaretle',
        'en_revision' => 'İncelemeye başla',
        'validado' => 'Onayla',
        'incompleto' => 'Eksik olarak işaretle',
        'no_aplicable' => 'Uygulanmaz',
        'pendiente' => 'Yeniden gerekli',
        'quitar' => 'Dosya kaldır',
        'borrar' => 'Kalıcı olarak sil',
    ],
    'hecho' => [
        'lista' => 'Liste hazırlandı.',
        'lista_completa' => 'Liste zaten hazırdı: hiçbir şey eklenmedi.',
        'anadido' => 'Belge listeye eklendi.',
        'recibido' => 'Dosyalar kaydedildi.',
        'estado' => 'Durum değiştirildi.',
        'quitado' => 'Dosya silindi.',
    ],
    'ayudas' => [
        'caduca_el' => 'Aldığın belgenin süresi dolmuyorsa boş bırak.',
        'reservada' => 'Muhasebe, vergiler, mülkiyet ve personel. Buraya kaydedersin, yetkisi olan kişi inceler: sonrasında açamazsın.',
        'caducidad_validar' => 'Geçerli olduğu son günü kontrol et. Süresi dolmuyorsa boş bırak.',
        'quitar' => 'Dosya kalıcı olarak silinir ve geri alınamaz. Hiç dosya kalmazsa belgenin yeniden alınması gerekir.',
        'motivo_quitar' => 'Buraya kişisel veri yazma: neden saklanır.',
    ],
    'resumen' => [
        'falta' => 'Henüz alınmayanlar: :lista.',
        'completo' => 'Eksik belge yok.',
        'reservada' => 'Yalnızca yetkisi olanların görebildiği kısıtlı belgeler var.',
        'apagado' => 'Şu anda dosya yüklenemiyor: belgeler modülü kapalı.',
    ],
    'vacio' => [
        'titulo' => 'Henüz belge yok',
        'ayuda' => 'Genellikle istenen belgelerin listesini hazırla veya elle bir belge ekle.',
    ],
    'historial' => [
        'lista_preparada' => 'Belge listesi hazırlandı',
        'documento_anadido' => 'Belge listeye eklendi',
        'documento_solicitado' => 'Belge istendi',
        'documento_recibido' => 'Belge alındı',
        'documento_en_revision' => 'Belge inceleniyor',
        'documento_validado' => 'Belge onaylandı',
        'documento_incompleto' => 'Belge eksik',
        'documento_no_aplicable' => 'Belge uygulanmaz',
        'documento_pendiente' => 'Belge yeniden bekleniyor',
        'documento_reservado' => 'Kısıtlı belgelerde değişiklik',
        'documento_quitado' => 'Dosya silindi',
    ],
    'motivos' => [
        'sin_nombre' => 'Hangi belge olduğunu yaz.',
        'ha_cambiado' => 'Bu belgenin durumu değişti ve bu işlem artık yapılamaz. Şu anki durumu görmek için sayfayı yenile.',
        'caducado' => 'Bu belgenin süresi zaten dolmuş. Tarihi düzelt veya yenisini iste.',
        'sin_archivos' => 'En az bir dosya seç.',
        'modulo_apagado' => 'Dosya yüklenemiyor: belgeler modülü kapalı.',
        'archivo_no_valido' => 'Hiçbir şey kaydedilmedi: “:archivo” kabul edilen bir türde değil veya çok büyük.',
    ],
];
