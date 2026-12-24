<?php

// Side menu: App\Filament\SidebarNavigation (zones, groups, screens whose own label needs its context) and favourites.
return [
    'zonas' => ['trabajo' => 'Espacio de trabajo', 'administracion' => 'Administración'],

    'grupos' => [
        'inicio' => 'Inicio',
        'inmuebles' => 'Inmuebles',
        'contactos' => 'Contactos',
        'operaciones' => 'Operaciones comerciales',
        'comunicaciones' => 'Comunicaciones',
        'marketing' => 'Marketing y portales',
        'valoraciones' => 'Valoraciones e inteligencia',
        'documentacion' => 'Documentación',
        'herramientas' => 'Procesos y ayuda',
        'organizacion' => 'Organización',
        'configuracion' => 'Configuración',
        'tecnica' => 'Administración técnica',
    ],

    'pantallas' => [
        'notas-cobro' => 'Notas de cobro',
        'valoraciones' => 'Valoraciones automáticas',
        'valoraciones-manuales' => 'Valoraciones manuales',
        'inteligencia/estudios' => 'Estudios de mercado',
        'inteligencia/casafari/particulares' => 'CASAFARI: particulares',
        'inteligencia/casafari/consultas' => 'CASAFARI: consultas',
        'inteligencia/casafari/informes' => 'CASAFARI: informes',
        'inteligencia/casafari/zonas' => 'CASAFARI: captación',
        'inteligencia/casafari/consumo' => 'CASAFARI: consumo',
        'correo-entrante' => 'Correo entrante',
        'ajustes-valoraciones' => 'Ajustes de valoraciones',
        'inteligencia/instrucciones-ia' => 'Instrucciones de IA',
        'installation-setup' => 'Instalación inicial',
    ],

    'otros' => 'Otros',
    'favoritos' => 'Favoritos',
    'favorito_poner' => 'Añadir esta pantalla a favoritos',
    'favorito_quitar' => 'Quitar esta pantalla de favoritos',
    'favorito_quitar_de' => 'Quitar :pantalla de favoritos',
];
