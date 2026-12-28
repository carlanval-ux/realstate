<?php

declare(strict_types=1);

/* «Traspasos»: cómo van los traspasos (App\Transfers\Indicators, en la lista de Operaciones). */
return [
    'titulo' => 'Göstergeler',
    'periodo' => 'Dönem',
    'periodos' => [
        'mes' => 'Bu ay',
        'trimestre' => 'Bu çeyrek',
        'anio' => 'Bu yıl',
        'todo' => 'Başından beri',
    ],
    'ahora' => 'Şu anki devirler',
    'en_periodo' => 'Sonuçlar · :periodo',
    'personas' => 'Danışmana göre',
    'dinero' => 'Bugün itibarıyla ücretler',
    'datos' => [
        'nombre' => 'Yürüten',
        'generados' => 'Oluşturulan teklifler',
        'aceptados' => 'Kabul edilen',
        'sin_respuesta' => 'Yanıt bekleyen',
        'rechazados' => 'Reddedilen',
        'aceptacion' => 'Kabul oranı',
        'cerrados' => 'Tamamlanan devirler',
        'dias' => 'Kapanışa kadar ortalama süre',
    ],
    'columnas' => [
        'en_curso' => 'Devam eden',
        'generados' => 'Oluşturulan',
        'aceptados' => 'Kabul edilen',
        'aceptacion' => 'Kabul oranı',
        'cerrados' => 'Tamamlanan',
        'dias' => 'Kapanışa kadar',
    ],
    'dias' => '{0}Bir günden az|{1}1 gün|[2,*]:dias gün',
    'nadie' => 'Atanmamış',
    'sin_datos' => 'Bu dönemde teklif oluşturulmadı ve devir tamamlanmadı.',
    'ayudas' => [
        'versiones' => 'Aynı teklifin sürümleri, ilkinin oluşturulduğu dönemde tek teklif sayılır.',
        'dinero' => 'KDV dâhil. Her devrin «Tahsilat» toplamıdır ve döneme bağlı değildir.',
    ],
];
