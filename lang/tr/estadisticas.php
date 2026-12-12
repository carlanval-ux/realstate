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
        'vendidos' => ['titulo' => 'Satılanlar', 'ayuda' => 'Dönemde «Satıldı» olarak işaretlenenler'],
        'alquilados' => ['titulo' => 'Kiralananlar', 'ayuda' => '«Kiralandı» işaretli ya da Kiralamalar\'da sözleşmesi olanlar'],
        'tiempo_venta' => ['titulo' => 'Ortalama satış süresi', 'ayuda' => 'İmzalı yetkiden (ya da kayıttan) «Satıldı»ya'],
        'tiempo_alquiler' => ['titulo' => 'Ortalama kiralama süresi', 'ayuda' => 'İmzalı yetkiden (ya da kayıttan) sözleşmeye'],
        'respuesta_correo' => ['titulo' => 'E-posta yanıt süresi', 'ayuda' => 'Panelden ilk yanıta kadar ortalama'],
        'correos_respondidos' => ['titulo' => 'Yanıtlanan e-postalar', 'ayuda' => 'Gelenlerden panelden yanıtlananlar'],
    ],

    'sin_datos' => [
        'general' => 'Dönemde veri yok',
        'tiempo' => 'Dönemde kapanan işlem yok',
        'correo' => 'Dönemde gelen e-posta yok',
    ],
    'no_aplica_correo' => 'Uygulanmaz: e-postalar mülke bağlı değil',

    'graficas' => [
        'por_mes' => 'Aylara göre',
        'por_responsable' => 'Sorumlu kişiye göre',
        'por_colaborador' => 'İş ortağına göre',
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
            'arras' => [
                'titulo' => 'Kaporaya (arras) ve tapuya kadar geçen süre',
                'falta' => 'Panel kapora ve tapu tarihlerini saklamıyor. Satış süresi şimdilik «Satıldı» işaretlendiği güne kadar ölçülüyor.',
                'como' => 'Karta kapora tarihi, tapu (ya da kira sözleşmesi) tarihi ve son fiyatla bir «İşlemin kapanışı» adımı eklemek.',
            ],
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
            'cierre_precio' => [
                'titulo' => 'İşlem başına kapanış fiyatı ve komisyon',
                'falta' => 'Yalnızca ilan fiyatı saklanıyor; son fiyat ve alınan komisyon saklanmıyor.',
                'como' => 'Bunları aynı «İşlemin kapanışı» adımında saklamak ya da her irsaliyeyi mülküne bağlamak.',
            ],
        ],
    ],
];
