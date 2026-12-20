<?php

/* «Intel·ligència immobiliària», fase 2: duplicats entre fonts (#205) i resum de l'històric de l'oferta (#206). */
return [
    'columna' => 'Duplicat',
    'unido' => '= :registro (unit, :puntos punts)',
    'posible' => '= :registro? (possible, :puntos punts)',
    'separado' => '≠ :registro (no és el mateix)',
    'revisar' => 'Duplicats',
    'ayuda' => 'El mateix immoble o la mateixa venda pot arribar per diverses vies (comparable a mà, MVI, inventari propi, estoc importat, tancaments propis). Units, compten una sola vegada en les valoracions i en els indicadors; no s\'esborra res i pots desfer la unió quan vulgues.',
    'guardar' => 'Guardar',
    'par' => 'Possible duplicat',
    'origenes' => ['automatico' => 'unió automàtica', 'manual' => 'decidit a mà'],
    'decision' => 'És el mateix immoble?',
    'es_el_mismo' => 'És el mateix',
    'no_es_el_mismo' => 'No és el mateix',
    'motivo' => 'Motiu (opcional)',
    'unido_ok' => 'Units: compten com un sol immoble.',
    'separado_ok' => 'Separats: compten com a immobles distints i no es tornaran a unir sols.',
    'recalcular' => 'Els estudis ho tindran en compte la pròxima vegada que els calcules.',
    'unir_distinto' => 'Les dades diuen que no són el mateix (:motivo). Si tot i així ho són, escriu el motiu.',
    'mismo_registro' => 'No es pot unir un comparable amb ell mateix.',
    'no_existe' => 'No trobe :registro entre les dades de la teua empresa.',
    'historico' => ':meses mesos · altes :altas · retirades :retiradas · actius hui :activos',
];
