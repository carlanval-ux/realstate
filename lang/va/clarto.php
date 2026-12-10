<?php

/*
 * Valencià: només els textos de valoracions que pot llegir el client (motiu de revisió i proveïdor de respatller).
 * La resta del panell no s'usa en valencià; si falta una clau, Laravel cau a l'anglés (fallback_locale).
 */
return [
    'valoraciones' => [
        'revision' => [
            'no_vivienda' => 'L\'estimació automàtica només cobrix vivendes; este immoble el valorarà l\'equip.',
            'sin_superficie' => 'Falta la superfície de la vivenda i no s\'ha pogut obtindre del Cadastre.',
            'superficie_atipica' => 'La superfície (:m2 m²) està fora del rang que el càlcul automàtic pot valorar.',
            'discrepancia' => 'La superfície indicada (:declarada m²) és molt diferent de la del Cadastre (:catastro m²): l\'equip ha de comprovar-la abans d\'estimar.',
            'sin_datos' => 'No hi ha prou dades de preus datades per a :municipio.',
            'sin_datos_autorizados' => 'Per a :municipio només hi ha dades de preus l\'ús automàtic de les quals requerix llicència (Notariat, portals): l\'equip revisarà la valoració.',
            'zona_no_representativa' => 'La mitjana de preus autoritzada del municipi no representa esta zona: :motivo. L\'equip revisarà la valoració.',
            'ajustes_extremos' => 'Les característiques indicades mouen el preu un :pct respecte a la mitjana de la zona: l\'equip ha de revisar-ho.',
            'insuficiente' => 'Les dades disponibles no són suficients per a una estimació automàtica fiable.',
            'sin_datos_zona' => 'No hi ha dades oficials de preus per a :municipio: el Ministeri d\'Habitatge només publica el valor taxat dels municipis de més de 25.000 habitants i la mitjana de la província de :provincia no representa els municipis més xicotets. L\'equip prepararà la valoració.',
            'catastro_foral' => 'A :provincia el cadastre és foral i no es pot comprovar la vivenda de manera automàtica: l\'equip prepararà la valoració amb les dades indicades.',
        ],
        'proveedor' => [
            'limitacion' => 'Valor calculat pel model automàtic de :p, sense visita a l\'immoble.',
            'respaldo' => ':p no ha respost; s\'ha usat :usado.',
        ],
    ],
];
