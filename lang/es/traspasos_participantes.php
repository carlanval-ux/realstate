<?php

declare(strict_types=1);

/* «Traspasos»: quién participa en cada traspaso (App\Transfers\People y su pestaña de la ficha). */
return [
    'roles' => [
        'vendedor' => 'Vendedor',
        'comprador' => 'Comprador',
        'interesado' => 'Interesado en comprar',
        'representante' => 'Representante',
        'propietario_local' => 'Propietario del local',
        'asesor' => 'Asesor',
        'profesional' => 'Otro profesional',
    ],
    'campos' => [
        'rol' => 'Participa como',
        'representa_id' => 'Representa a',
        'enterado' => 'Lo sé y quiero quitarlo',
    ],
    'nadie' => 'Nadie: actúa en su nombre',
    'contacto_borrado' => 'Contacto borrado',
    'quitar' => '¿Quitar a :nombre?',
    'ayudas' => [
        'contacto' => 'Búscalo por su nombre o su correo. Si no está, crea uno nuevo.',
        'contacto_sin_alta' => 'Búscalo por su nombre o su correo. Si no está, pide a administración que lo dé de alta.',
        'representa_id' => 'Solo si actúa en nombre de otro participante. Para que salga como representante en los presupuestos, elige también «Representante».',
        'nota' => 'La ve todo el que puede abrir la ficha.',
        'quitar' => 'Sale de este traspaso, pero sigue entre tus contactos.',
    ],
    'avisos' => [
        'representado' => ':nombre se queda sin este representante.',
        'representantes' => 'Se quedan sin nadie a quien representar: :nombres.',
    ],
    'acciones' => [
        'anadir' => 'Añadir participante',
        'contacto_nuevo' => 'Crear contacto',
        'cambiar' => 'Cambiar',
        'guardar' => 'Guardar',
        'quitar' => 'Quitar',
    ],
    'hecho' => [
        'anadir' => 'Participante añadido',
        'cambiar' => 'Participante guardado',
        'quitar' => 'Participante quitado',
    ],
    'historial' => [
        'participante_anadido' => 'Participante añadido',
        'participante_cambiado' => 'Participante cambiado',
        'participante_quitado' => 'Participante quitado',
    ],
    'motivos' => [
        'repetido' => ':nombre ya está en este traspaso.',
        'representa' => 'No puede representar a esa persona: tiene que ser otro participante de este traspaso que no le represente ya.',
        'con_firmas' => ':nombre tiene documentos enviados a firma o firmados: no se puede quitar.',
        'sin_avisar' => ':aviso Confírmalo antes de quitarlo.',
        'ya_no_esta' => 'Esa persona ya no está en este traspaso. Recarga la página.',
    ],
    'vacio' => 'Todavía no hay participantes',
    'vacio_ayuda' => 'Añade al vendedor, al comprador, a los interesados y a quien les represente o les asesore.',
];
