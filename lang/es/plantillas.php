<?php

declare(strict_types=1);

// «Formularios»: the text of a form changed from the panel (App\Signing\TemplateEditor).
return [
    'texto' => 'Editar el texto',
    'idiomas' => ['es' => 'Castellano', 'en' => 'Traducción al inglés', 'tr' => 'Traducción al turco'],
    'ayuda' => 'Cambia solo lo que necesites. Lo que va entre **dos asteriscos** sale en negrita y una línea en blanco separa párrafos. No toques lo que va entre {{llaves}}: ahí se escriben los datos y van las firmas.',
    'aviso' => 'Este contrato tiene cláusulas aprobadas por dirección y por el equipo jurídico: revisa con ellos los cambios de condiciones. Las traducciones no cambian solas.',
    'a_version' => 'Esta versión está en uso o ya se ha enviado, así que el cambio se guarda en una versión nueva, en borrador. No se usa hasta que la actives.',
    'cabecera' => 'Cabecera de las páginas',
    'parrafo' => 'Párrafo :n',
    'titulo' => 'Título',
    'guardar' => 'Guardar el texto',
    'guardado' => 'Texto guardado',
    'guardado_version' => 'Texto guardado en la versión :v, en borrador. Revísala con «Vista previa» y actívala cuando esté bien.',
    'word' => 'Descargar Word',
    'vista' => 'Vista previa',
    'version' => 'Nueva versión',
    'activar' => 'Activar esta versión',
    'activar_ayuda' => 'Los documentos nuevos se harán con esta versión. La que está en uso pasa a «Retirado» y no se borra; lo ya enviado no cambia.',
    'activada' => 'Versión activada',
    'ha_cambiado' => 'El documento ha cambiado mientras lo editabas. Ciérralo y vuelve a abrirlo.',
    'sin_cambios' => 'No has cambiado nada.',
    'no_guardado' => 'No se ha podido guardar el documento. Prueba otra vez.',
    'sin_documento' => 'No hay documento de Word en ese idioma.',
    'firmas_cambiadas' => 'Falta o sobra un campo de firma o de fecha ({{Firma…}} o {{Fecha…}}). Déjalos como estaban.',
    'dato_desconocido' => 'El formulario no conoce estos datos: :datos',
    'llaves' => 'Las llaves de este párrafo no están bien cerradas: «:texto»',
];
