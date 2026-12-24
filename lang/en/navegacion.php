<?php

// Side menu: App\Filament\SidebarNavigation (zones, groups, screens whose own label needs its context) and favourites.
return [
    'zonas' => ['trabajo' => 'Workspace', 'administracion' => 'Administration'],

    'grupos' => [
        'inicio' => 'Home',
        'inmuebles' => 'Properties',
        'contactos' => 'Contacts',
        'operaciones' => 'Sales and lettings',
        'comunicaciones' => 'Communications',
        'marketing' => 'Marketing and portals',
        'valoraciones' => 'Valuations and market data',
        'documentacion' => 'Documents',
        'herramientas' => 'Processes and help',
        'organizacion' => 'Organisation',
        'configuracion' => 'Settings',
        'tecnica' => 'Technical admin',
    ],

    'pantallas' => [
        'notas-cobro' => 'Collection notes',
        'valoraciones' => 'Automatic valuations',
        'valoraciones-manuales' => 'Manual valuations',
        'inteligencia/estudios' => 'Market studies',
        'inteligencia/casafari/particulares' => 'CASAFARI: private sellers',
        'inteligencia/casafari/consultas' => 'CASAFARI: queries',
        'inteligencia/casafari/informes' => 'CASAFARI: reports',
        'inteligencia/casafari/zonas' => 'CASAFARI: capture',
        'inteligencia/casafari/consumo' => 'CASAFARI: spending',
        'correo-entrante' => 'Inbound mail',
        'ajustes-valoraciones' => 'Valuation settings',
        'inteligencia/instrucciones-ia' => 'AI instructions',
        'installation-setup' => 'Initial setup',
    ],

    'otros' => 'Other',
    'favoritos' => 'Favourites',
    'favorito_poner' => 'Add this screen to favourites',
    'favorito_quitar' => 'Remove this screen from favourites',
    'favorito_quitar_de' => 'Remove :pantalla from favourites',
];
