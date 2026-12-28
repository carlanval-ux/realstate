<?php

declare(strict_types=1);

/* «Traspasos»: otros servicios de CLARTO para quien participa en un traspaso (App\Transfers\Leads y su pestaña de la ficha). */
return [
    'servicios' => [
        'gestoria_autonomos' => 'Gestoría de autónomos',
        'gestoria_sociedades' => 'Gestoría de sociedades',
        'constitucion' => 'Constitución de empresa',
        'fiscal' => 'Asesoramiento fiscal',
        'laboral' => 'Asesoramiento laboral',
        'juridico' => 'Servicios jurídicos',
        'viabilidad' => 'Plan de viabilidad',
        'seguros' => 'Seguros',
        'energia' => 'Energía',
        'telecomunicaciones' => 'Telecomunicaciones',
        'reformas' => 'Reformas',
        'otro' => 'Otro servicio',
    ],
    'estados' => [
        'propuesta' => 'Para proponer',
        'interesado' => 'Le interesa',
        'derivada' => 'Derivada',
        'ganada' => 'Contratada',
        'perdida' => 'No sigue',
    ],
    'formas' => [
        'escrito' => 'Por escrito',
        'llamada' => 'Por teléfono',
        'persona' => 'En persona',
    ],
    'campos' => [
        'party_id' => 'Para quién',
        'servicio' => 'Servicio',
        'estado' => 'Cómo va',
        'motivo' => 'Por qué no sigue',
        'consentimiento' => 'Permiso para pasar sus datos',
        'consentimiento_el' => 'Qué día dio el permiso',
    ],
    'sin_consentimiento' => 'Sin permiso',
    'ayudas' => [
        'consentimiento' => 'Hace falta para derivarla o darla por contratada. Apunta cómo te dijo que podemos pasar sus datos a quien lleva ese servicio.',
        'nota' => 'La ve todo el que puede abrir la ficha. No escribas datos económicos ni de la otra parte.',
        'retirar' => 'Úsalo si ya no quiere que pasemos sus datos. Si estaba derivada, vuelve a «Le interesa»: avisa tú a quien ya los tenga.',
    ],
    'avisos' => [
        'solo_registro' => 'Aquí solo se apunta. No se avisa a nadie, no se envía ningún dato y no se contrata nada: al derivarla, habla tú con quien lleva el servicio.',
    ],
    'acciones' => [
        'anadir' => 'Añadir servicio',
        'cambiar' => 'Cambiar',
        'guardar' => 'Guardar',
        'retirar' => 'Retirar permiso',
    ],
    'hecho' => [
        'anadir' => 'Servicio añadido',
        'cambiar' => 'Servicio guardado',
        'retirar' => 'Permiso retirado',
    ],
    'historial' => [
        'servicio_anadido' => 'Otro servicio añadido',
        'servicio_cambiado' => 'Otro servicio cambiado',
        'servicio_consentimiento' => 'Permiso para pasar sus datos',
        'servicio_retirado' => 'Permiso retirado',
    ],
    'motivos' => [
        'participante' => 'Elige a alguien que participe en este traspaso.',
        'no_participa' => 'Ya no participa en este traspaso. Para derivarla, añade antes a la persona en «Participantes».',
        'repetida' => '«:cual» ya está en la lista. Cambia la que hay.',
        'sin_consentimiento' => 'Para derivarla o darla por contratada hace falta su permiso: apunta cómo y qué día lo dio.',
        'consentimiento_incompleto' => 'Apunta cómo dio su permiso y qué día, que no puede ser posterior a hoy.',
        'retirar_aparte' => 'Para quitar un permiso, usa «Retirar permiso».',
        'sin_motivo' => 'Explica por qué no sigue.',
        'ha_cambiado' => 'Alguien lo ha cambiado mientras lo tenías abierto. Recarga la página.',
    ],
    'vacio' => 'Todavía no hay otros servicios',
    'vacio_ayuda' => 'Si alguien del traspaso necesita gestoría, seguros, una reforma u otro servicio, apúntalo aquí.',
    'vacio_sin_participantes' => 'Añade primero a alguien en «Participantes».',
];
