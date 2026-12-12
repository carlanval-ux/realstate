<?php

// «Estadísticas».
return [
    'menu' => 'İstatistikler',
    'titulo' => 'İstatistikler ve KPI\'lar',
    'subtitulo' => 'Portföy rakamları panelde kayıtlı verilerle hesaplanır. Filtreleri değiştir, her şey yeniden hesaplanır.',

    'filtros' => [
        'titulo' => 'Filtreler',
        'desde' => 'Başlangıç',
        'hasta' => 'Bitiş',
        'responsable' => 'Sorumlu kişi',
        'colaborador' => 'Getiren iş ortağı',
        'operacion' => 'İşlem',
        'municipio' => 'Belediye',
        'tipo' => 'Mülk tipi',
        'todos' => 'Tümü',
        'venta' => 'Satış',
        'alquiler' => 'Kiralama',
    ],

    'kpi' => [
        'altas' => ['titulo' => 'Kaydedilen mülkler', 'ayuda' => 'Dönemde oluşturulan kartlar'],
        'aportados' => ['titulo' => 'İş ortaklarının getirdikleri', 'ayuda' => 'Bir iş ortağının portföye eklediği mülkler'],
        'exclusiva' => ['titulo' => 'Münhasır alınanlar', 'ayuda' => 'Kartında «Satış yetkisi: münhasır» olanlar'],
        'encargos' => ['titulo' => 'İmzalanan yetki sözleşmeleri', 'ayuda' => 'Panelde imzalanan mal sahibi sözleşmeleri'],
        'arras' => ['titulo' => 'İmzalanan kaporalar', 'ayuda' => '«İşlemin kapanışı»na göre, sonradan yanmış olsalar bile'],
        'vendidos' => ['titulo' => 'Satılanlar', 'ayuda' => 'Kapanıştaki tapu ya da yoksa «Satıldı» işaretlenenler'],
        'alquilados' => ['titulo' => 'Kiralananlar', 'ayuda' => 'Kapanıştaki sözleşme, «Kiralandı» ya da Kiralamalar\'daki sözleşme'],
        'arras_perdidas' => ['titulo' => 'Yanan kaporalar', 'ayuda' => 'Alıcı vazgeçti ve mülk yeniden satışa çıktı'],
        'tiempo_arras' => ['titulo' => 'Kaporaya kadar ortalama süre', 'ayuda' => 'İmzalı yetkiden (ya da kayıttan) kaporaya'],
        'tiempo_venta' => ['titulo' => 'Tapuya kadar ortalama süre', 'ayuda' => 'Yetkiden (ya da kayıttan) tapuya ya da «Satıldı»ya'],
        'tiempo_alquiler' => ['titulo' => 'Sözleşmeye kadar ortalama süre', 'ayuda' => 'Yetkiden (ya da kayıttan) kira sözleşmesine'],
        'precio_cierre' => ['titulo' => 'Kapanış fiyatı / ilan fiyatı', 'ayuda' => 'Son fiyat ile ilan fiyatı arasındaki ortalama fark'],
        'honorarios' => ['titulo' => 'Alınan komisyonlar', 'ayuda' => 'Mal sahibi + alıcı ya da kiracı, KDV hariç, iadeler düşülmüş'],
        'respuesta_correo' => ['titulo' => 'E-posta yanıt süresi', 'ayuda' => 'Panelden ilk yanıta kadar ortalama'],
        'correos_respondidos' => ['titulo' => 'Yanıtlanan e-postalar', 'ayuda' => 'Gelenlerden panelden yanıtlananlar'],
        'cobros_previstos' => ['titulo' => 'Beklenen tahsilatlar', 'ayuda' => 'Hâlâ beklenen notlar, KDV hariç (tutarsız olanlar eklenmez)'],
        'cobros_convertidos' => ['titulo' => 'İrsaliyeye dönen tahsilatlar', 'ayuda' => 'Dönemde irsaliyeye dönüştürülen notlar, KDV hariç'],
        'cobros_perdidos' => ['titulo' => 'Kaybedilen tahsilatlar', 'ayuda' => 'Dönemde kayıp işaretlenen notlar, KDV hariç'],
    ],

    'sin_datos' => [
        'general' => 'Dönemde veri yok',
        'cierre' => 'Dönemde kayıtlı kapanış yok',
        'correo' => 'Dönemde gelen e-posta yok',
        'notas' => 'Dönemde tahsilat notu yok',
    ],
    'no_aplica_correo' => 'Uygulanmaz: e-postalar mülke bağlı değil',

    'graficas' => [
        'por_mes' => 'Aylara göre',
        'por_responsable' => 'Sorumlu kişiye göre',
        'por_colaborador' => 'İş ortağına göre',
        'honorarios_responsible' => 'Sorumlu kişiye göre komisyonlar (€)',
        'honorarios_collaborator' => 'İş ortağına göre komisyonlar (€)',
        'cobros_responsible' => 'Sorumlu kişiye göre tahsilatlar (€, KDV hariç)',
    ],

    'cierre' => [
        'titulo' => 'İşlemin kapanışı',
        'ayuda' => 'Kapora, tapu ya da sözleşme, son fiyat ve komisyonlar. Kendi düğmeleriyle kaydedilir ve geçmişte kalır.',
        'modal_ayuda' => 'Elinde olanı doldur; sonra tamamlayabilirsin. Tutarlar KDV hariç.',
        'registrar' => 'Kapanışı kaydet ya da düzenle',
        'arras' => 'Kapora tarihi',
        'arras_ayuda' => 'Komisyonlar kaporada alınır (satış yetkisi, madde 2.3).',
        'escritura' => 'Tapu tarihi',
        'contrato' => 'Sözleşmenin imza tarihi',
        'precio_final' => 'Son fiyat',
        'honorarios_propiedad' => 'Mal sahibinden komisyon',
        'honorarios_comprador' => 'Alıcıdan komisyon',
        'honorarios_inquilino' => 'Kiracıdan komisyon',
        'sin_iva' => 'KDV hariç.',
        'notas' => 'Notlar',
        'guardado' => 'Kapanış kaydedildi',
        'arras_perdidas' => 'Kapora yandı',
        'arras_perdidas_ayuda' => 'Alıcı vazgeçer ve kaporayı kaybeder: CLARTO mal sahibine aldığının %50\'sini iade eder, yetki bu tarihten yeniden başlar ve mülk yeniden satışa çıkar. Bu kapanış geçmişte kalır.',
        'fecha_perdida' => 'Kaporanın yandığı tarih',
        'devolucion' => 'Mal sahibine iade',
        'devolucion_ayuda' => 'Varsayılan: mal sahibinden alınan komisyonun %50\'si. Alıcının komisyonu iade edilmez: henüz olmayan bir alıcı sözleşmesine bağlı olacak.',
        'descuento_reventa' => 'Sonraki satış: komisyon :total − kaybedilen kaporadan zaten tutulan %50 :conservado = mal sahibinden alınacak :cobrar.',
        'perdidas_guardado' => 'Yanan kapora kaydedildi: mülk yeniden müsait',
        'ninguno' => 'Henüz kayıtlı kapanış yok.',
        'estado_en_curso' => 'Devam ediyor',
        'estado_cerrada' => 'Kapandı',
        'estado_perdidas' => 'Kapora :fecha tarihinde yandı (iade :importe)',
        'sugerencia' => 'İşlemin kapanışını doldur',
        'sugerencia_ayuda' => 'Kapora ve tapu ya da sözleşme tarihlerini, son fiyatı ve komisyonları kaydet ki İstatistikler\'de sayılsın. Zorunlu değil.',
    ],

    'unidad' => [
        'dias' => ':n gün',
        'horas' => ':n sa',
    ],

    'tipos' => [
        'residential' => 'Konut', 'apartment' => 'Daire', 'house' => 'Ev', 'townhouse' => 'Sıra ev', 'villa' => 'Villa',
        'commercial' => 'Dükkân', 'land' => 'Arsa', 'parking' => 'Otopark', 'storage' => 'Depo', 'new_build' => 'Yeni yapı',
        'condo' => 'Apartman dairesi', 'cottage' => 'Kır evi',
    ],

    'pendientes' => [
        'titulo' => 'Henüz hesaplanamayan KPI\'lar',
        'ayuda' => 'Panelde eksik veri var. Ne eksik ve nasıl kaydedilir.',
        'falta' => 'Eksik:',
        'como' => 'Nasıl kaydedilir:',
        'kpi' => [
            'exclusiva_fecha' => [
                'titulo' => 'Münhasır alımın kesin tarihi',
                'falta' => '«Satış yetkisi: münhasır» alanının tarihi yok. Paneldeki yetki imzası, yoksa kartın oluşturulma tarihi kullanılıyor.',
                'como' => 'Yetkiyi her zaman panelden (İmzalar) imzalatmak ya da kâğıt yetkinin tarihini kaydetmek.',
            ],
            'respuesta_whatsapp' => [
                'titulo' => 'Kişi başına WhatsApp yanıt süresi',
                'falta' => 'Tüm ekip tek bir WhatsApp hattı kullanıyor. Telefondan verilen yanıtlar kimin yanıtladığını göstermiyor.',
                'como' => 'Panel sohbetinden yanıtlamak (kimin yanıtladığını kaydeder) ya da her konuşmayı bir kişiye atamak.',
            ],
            'respuesta_leads' => [
                'titulo' => 'Müşteri adaylarına ve değerlemelere yanıt süresi',
                'falta' => 'Adaylarla GoHighLevel\'da ilgileniliyor; panel ne zaman yanıtlandığını almıyor.',
                'como' => 'İlk temas tarihini GoHighLevel\'dan almak ya da ilk aramayı veya mesajı panelde kaydetmek.',
            ],
        ],
    ],
];
