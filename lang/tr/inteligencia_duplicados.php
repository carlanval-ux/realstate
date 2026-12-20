<?php

/* «Emlak zekâsı», 2. aşama: kaynaklar arası mükerrer kayıtlar (#205) ve teklif geçmişinin özeti (#206). */
return [
    'columna' => 'Mükerrer',
    'unido' => '= :registro (birleştirildi, :puntos puan)',
    'posible' => '= :registro? (olası, :puntos puan)',
    'separado' => '≠ :registro (aynı değil)',
    'revisar' => 'Mükerrerler',
    'ayuda' => 'Aynı mülk veya satış birkaç yoldan gelebilir (elle girilen emsal, MVI, kendi portföy, içe aktarılan stok, kendi satışlar). Birleştirildiklerinde değerlemelerde ve göstergelerde yalnızca bir kez sayılır; hiçbir şey silinmez ve birleştirmeyi istediğin zaman geri alabilirsin.',
    'guardar' => 'Kaydet',
    'par' => 'Olası mükerrer',
    'origenes' => ['automatico' => 'otomatik birleştirme', 'manual' => 'elle karar verildi'],
    'decision' => 'Aynı mülk mü?',
    'es_el_mismo' => 'Aynı',
    'no_es_el_mismo' => 'Aynı değil',
    'motivo' => 'Gerekçe (isteğe bağlı)',
    'unido_ok' => 'Birleştirildi: tek bir mülk olarak sayılır.',
    'separado_ok' => 'Ayrıldı: farklı mülkler olarak sayılır ve bir daha kendiliğinden birleştirilmez.',
    'recalcular' => 'Çalışmalar bunu bir sonraki hesaplamada dikkate alır.',
    'unir_distinto' => 'Veriler bunların aynı olmadığını söylüyor (:motivo). Yine de aynıysa gerekçeyi yaz.',
    'mismo_registro' => 'Bir emsal kendisiyle birleştirilemez.',
    'no_existe' => ':registro şirketinin verileri arasında bulunamadı.',
    'historico' => ':meses ay · yeni :altas · geri çekilen :retiradas · bugün aktif :activos',
];
