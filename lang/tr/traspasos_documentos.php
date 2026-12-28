<?php

declare(strict_types=1);

return [
    'tipos' => [
        'presupuesto' => 'Teklif',
        'encargo-vendedor' => 'Satıcı hizmet sözleşmesi',
        'encargo-comprador' => 'Alıcı hizmet sözleşmesi',
        'anexo-reparto' => 'Ücret paylaşımı eki',
        'anexo-revision' => 'Bağımsız inceleme eki',
        'modificacion' => 'Mali koşullarda değişiklik',
        'confidencialidad' => 'Gizlilik sözleşmesi',
        'solicitud-documentacion' => 'Belge talebi',
        'acta-entrega' => 'Teslim tutanağı',
        'nota-carencias' => 'Eksiklik notu',
        'informe-revision' => 'Bağımsız inceleme raporu',
    ],
    'firma' => 'imza işareti',
    'aviso_borrador' => 'TASLAK · PROFESYONEL İNCELEME BEKLİYOR',
    'partes' => ['vendedor' => 'Satıcı', 'comprador' => 'Alıcı'],
    'modalidades' => [
        'A' => 'Kapsamlı pazarlama ve aracılık',
        'B' => 'Alıcısı belli devir yönetimi',
    ],
    'areas' => [
        'juridica' => 'Hukuk ve şirketler',
        'financiera' => 'Finans ve muhasebe',
        'fiscal' => 'Vergi',
        'laboral' => 'İş hukuku',
        'administrativa' => 'İdari',
        'contractual' => 'Sözleşmeler',
        'licencias' => 'Ruhsatlar',
        'activos' => 'Varlıklar ve envanter',
    ],
    'partidas' => ['fianza' => 'Depozito', 'inmueble' => 'Taşınmaz', 'existencias' => 'Stok', 'otro' => 'Diğer kalemler'],
    'locales' => ['cesion' => 'Kira devri', 'nuevo' => 'Yeni kira', 'propiedad' => 'Mülk sahibi olunan yer', 'otro' => 'Diğer'],
    'formula' => [
        'fijo' => ':fijo sabit tutar',
        'exceso' => ':limite üzerindeki kısmın :porcentaje oranı',
        'total' => 'nihai devir fiyatının :porcentaje oranı',
        'suma' => ':fijo artı :porcentaje',
        'minimo' => ', en az :minimo',
    ],
    'reparto' => [
        'todo' => 'Hizmet ücretinin 100 % oranı',
        'porcentaje' => 'Hizmet ücretinin :porcentaje oranı',
        'importe' => 'Hizmet ücretinin :importe tutarı',
        'fijo' => 'Kararlaştırılan tutar',
    ],
    'hallazgo' => [
        'impacto' => 'Tahmini etki: :importe',
        'recomendacion' => 'Öneri: :texto',
        'resuelto' => 'Çözüldü',
        'otro_documento' => 'Başka bir belge (:categoria)',
    ],
    'datos' => [
        'cliente_nombre' => 'müşterinin adı',
        'cliente_nif' => 'müşterinin vergi numarası',
        'cliente_domicilio' => 'müşterinin adresi',
    ],
    'carga' => [
        'sin_guardar' => '«:nombre» şablonu sunucuya kaydedilemedi.',
        'vacio' => 'tarife ya da şablon içermiyor.',
        'grande' => 'çok büyük.',
        'sin_archivo' => 'Dosya okunamıyor.',
        'sin_equipo' => 'Böyle bir şirket yok.',
        'sin_usuario' => 'Bu kullanıcı şirkette yok.',
        'tarifa' => 'Tarife taslak olarak yüklendi (no. :id). İşletme devirleri → Tarifeler bölümünde incele ve onayla.',
        'tarifa_igual' => 'Tarife değişmiyor: zaten yüklüydü ya da dosyada yok.',
        'plantillas' => 'Yeni taslak şablonlar: :n.',
    ],
];
