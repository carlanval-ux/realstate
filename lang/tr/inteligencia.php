<?php

return [
    'modulo' => [
        'nombre' => 'Gayrimenkul zekâsı',
        'descripcion' => 'Mülk kartından piyasa araştırmaları, değerlemeler ve yatırım analizleri; her verinin kaynağını ve lisansını saklayan tek bir veri motoru. Yalnızca doğrudan kaynaklar (resmî, kendi verilerimiz ve elle eklenen emsaller), ücretli API yok. Ekibin iç aracıdır, web sitesindeki ücretsiz değerlemeden ayrıdır.',
    ],
    'menu' => 'Zekâ',
    'procedencia' => [
        'observado' => 'Gözlenen',
        'oficial' => 'Resmî',
        'estimado' => 'Tahmini',
        'proyectado' => 'Öngörülen',
        'simulado' => 'Simülasyon verisi',
    ],
    'tipos' => ['mercado' => 'Piyasa araştırması', 'valoracion' => 'Değerleme', 'inversion' => 'Yatırım analizi'],
    'estados' => [
        'borrador' => 'Taslak', 'calculando' => 'Hesaplanıyor', 'para_revisar' => 'İncelenecek', 'validado' => 'Onaylandı',
        'compartido' => 'Paylaşıldı', 'error' => 'Hata', 'datos_insuficientes' => 'Yetersiz veri',
    ],
    'roles' => ['staff' => 'Satış', 'analista' => 'Analist', 'responsable' => 'Sorumlu', 'admin' => 'Yönetici'],
    'permisos' => [
        'inteligencia.ver' => 'Ekibin araştırmalarını görme',
        'inteligencia.crear' => 'Değerleme, araştırma ve yatırım analizi oluşturma',
        'inteligencia.comparables' => 'Emsalleri dahil etme, hariç tutma ve düzeltme',
        'inteligencia.validar' => 'Bir araştırmayı onaylama',
        'inteligencia.compartir' => 'Üçüncü kişilerle belge veya bağlantı paylaşma',
        'inteligencia.radar' => 'Radar kayıtlı aramaları ve uyarıları',
        'inteligencia.inversores' => 'Yatırımcılar ve portföy eşleştirme',
        'inteligencia.instrucciones' => 'Yapay zekâ talimatlarını ve yöntemleri düzenleme',
        'inteligencia.proveedores' => 'Sağlayıcılar, kimlik bilgileri, sınırlar ve kullanım',
    ],
    'errores' => [
        'sin_procedencia' => 'Verinin kaynağı eksik (gözlenen, resmî, tahmini veya öngörülen).',
        'sin_fecha' => 'Verinin alındığı tarih eksik.',
        'licencia_almacenar' => ':fuente lisansı henüz verilerinin saklanmasına izin vermiyor.',
        'superficie_sin_origen' => ':superficie alanının kaynağı gerekli (Kadastro, kart, beyan, ziyaret, sağlayıcı, ilan veya tapu).',
        'catastral_no_es_util' => 'Kadastro alanı net kullanım alanı değildir: kadastro alanı olarak kaydet.',
        'retirado_no_es_venta' => 'Kaldırılmış bir ilan satış değildir: kapanış kanıtı (tapu, noter veya tapu sicili verisi, sağlayıcının veya CLARTO’nun kapanışı), fiyat ve tarih gerekir.',
        'tipo_evento' => 'Geçersiz ilan değişikliği türü: :tipo.',
        'origen' => 'Geçersiz işlem kaynağı: :origen.',
        'estudio' => 'Geçersiz araştırma türü veya durumu (:tipo, :estado).',
        'item_sin_dato' => 'Her emsal bir ilana veya kapanmış bir işleme bağlı olmalıdır.',
        'limite' => 'Bu ay :fuente için :limite sorgu sınırına ulaştın. Yerine başka ücretli sağlayıcı sorgulanmaz. Sağlayıcıları yöneten kişiden sınırı artırmasını iste veya gelecek ayı bekle.',
        'sin_permiso_proveedores' => 'Kaynak sırasını değiştirmek için «inteligencia.proveedores» izni gerekir.',
        'fuente_desconocida' => 'Bilinmeyen kaynaklar: :fuentes.',
    ],
    'registro' => [
        'fallo' => ':fuente birkaç denemeden sonra yanıt vermedi (:error). Araştırma diğer kaynaklarla devam ediyor.',
        'no_otro_de_pago' => ':fuente sınırına ulaştığı ve izin olmadan başka ücretli sağlayıcıya geçilmediği için sorgulanmadı.',
        'sin_adaptador' => 'Bu sağlayıcının bağdaştırıcısı henüz hazır değil.',
        'apagado' => 'Sağlayıcı kapalı («Kapalı» modu).',
    ],
];
