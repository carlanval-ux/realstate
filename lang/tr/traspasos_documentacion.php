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
];
