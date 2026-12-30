<?php

declare(strict_types=1);

// «Formularios»: the text of a form changed from the panel (App\Signing\TemplateEditor).
return [
    'texto' => 'Edit the text',
    'idiomas' => ['es' => 'Spanish', 'en' => 'English translation', 'tr' => 'Turkish translation'],
    'ayuda' => 'Change only what you need. Text between **two asterisks** is bold and a blank line separates paragraphs. Do not touch what is between {{braces}}: the data and signatures go there.',
    'aviso' => 'This contract has clauses approved by management and the legal team: check any change of terms with them. Translations do not change by themselves.',
    'a_version' => 'This version is in use or has already been sent, so the change is saved in a new version, as a draft. It is not used until you activate it.',
    'cabecera' => 'Page header',
    'parrafo' => 'Paragraph :n',
    'titulo' => 'Heading',
    'guardar' => 'Save the text',
    'guardado' => 'Text saved',
    'guardado_version' => 'Text saved in version :v, as a draft. Check it with “Preview” and activate it when it is right.',
    'word' => 'Download Word',
    'vista' => 'Preview',
    'version' => 'New version',
    'activar' => 'Activate this version',
    'activar_ayuda' => 'New documents will be made with this version. The one in use becomes “Withdrawn” and is not deleted; what was already sent does not change.',
    'activada' => 'Version activated',
    'ha_cambiado' => 'The document changed while you were editing it. Close it and open it again.',
    'sin_cambios' => 'You have not changed anything.',
    'no_guardado' => 'The document could not be saved. Try again.',
    'sin_documento' => 'There is no Word document in that language.',
    'firmas_cambiadas' => 'A signature or date field ({{Firma…}} or {{Fecha…}}) is missing or extra. Leave them as they were.',
    'dato_desconocido' => 'The form does not know this data: :datos',
    'llaves' => 'The braces of this paragraph are not closed properly: “:texto”',
];
