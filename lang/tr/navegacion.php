<?php

// Side menu: App\Filament\SidebarNavigation (zones, groups, screens whose own label needs its context) and favourites.
return [
    'zonas' => ['trabajo' => 'Çalışma alanı', 'administracion' => 'Yönetim'],

    'grupos' => [
        'inicio' => 'Ana sayfa',
        'inmuebles' => 'Gayrimenkuller',
        'contactos' => 'Kişiler',
        'operaciones' => 'Satış ve kiralama',
        'comunicaciones' => 'İletişim',
        'marketing' => 'Pazarlama ve portallar',
        'valoraciones' => 'Değerleme ve pazar',
        'documentacion' => 'Belgeler',
        'herramientas' => 'Süreçler ve yardım',
        'organizacion' => 'Organizasyon',
        'configuracion' => 'Yapılandırma',
        'tecnica' => 'Teknik yönetim',
    ],

    'pantallas' => [
        'notas-cobro' => 'Tahsilat notları',
        'valoraciones' => 'Otomatik değerlemeler',
        'valoraciones-manuales' => 'Manuel değerlemeler',
        'inteligencia/estudios' => 'Pazar araştırmaları',
        'inteligencia/casafari/particulares' => 'CASAFARI: bireysel satıcılar',
        'inteligencia/casafari/consultas' => 'CASAFARI: sorgular',
        'inteligencia/casafari/informes' => 'CASAFARI: raporlar',
        'inteligencia/casafari/zonas' => 'CASAFARI: bölgeler',
        'inteligencia/casafari/consumo' => 'CASAFARI: tüketim',
        'correo-entrante' => 'Gelen e-posta',
        'ajustes-valoraciones' => 'Değerleme ayarları',
        'inteligencia/instrucciones-ia' => 'Yapay zekâ talimatları',
        'installation-setup' => 'İlk kurulum',
    ],

    'otros' => 'Diğer',
    'favoritos' => 'Favoriler',
    'favorito_poner' => 'Bu ekranı favorilere ekle',
    'favorito_quitar' => 'Bu ekranı favorilerden çıkar',
    'favorito_quitar_de' => ':pantalla ekranını favorilerden çıkar',
];
