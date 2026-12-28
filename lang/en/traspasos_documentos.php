<?php

declare(strict_types=1);

return [
    'tipos' => [
        'presupuesto' => 'Quote',
        'encargo-vendedor' => 'Seller engagement letter',
        'encargo-comprador' => 'Buyer engagement letter',
        'anexo-reparto' => 'Fee sharing annex',
        'anexo-revision' => 'Independent review annex',
        'modificacion' => 'Change of financial terms',
        'confidencialidad' => 'Confidentiality agreement',
        'solicitud-documentacion' => 'Request for documents',
        'acta-entrega' => 'Handover record',
        'nota-carencias' => 'Note of missing items',
        'informe-revision' => 'Independent review report',
    ],
    'firma' => 'signature mark',
    'aviso_borrador' => 'DRAFT · PENDING PROFESSIONAL REVIEW',
    'partes' => ['vendedor' => 'Seller', 'comprador' => 'Buyer'],
    'modalidades' => [
        'A' => 'Full marketing and brokerage',
        'B' => 'Transfer management with an identified buyer',
    ],
    'areas' => [
        'juridica' => 'Legal and corporate',
        'financiera' => 'Financial and accounting',
        'fiscal' => 'Tax',
        'laboral' => 'Employment',
        'administrativa' => 'Administrative',
        'contractual' => 'Contracts',
        'licencias' => 'Licences',
        'activos' => 'Assets and inventory',
    ],
    'partidas' => ['fianza' => 'Deposit', 'inmueble' => 'Property', 'existencias' => 'Stock', 'otro' => 'Other items'],
    'locales' => ['cesion' => 'Lease assignment', 'nuevo' => 'New lease', 'propiedad' => 'Owned premises', 'otro' => 'Other'],
    'formula' => [
        'fijo' => 'fixed amount of :fijo',
        'exceso' => ':porcentaje of the excess over :limite',
        'total' => ':porcentaje of the final transfer price',
        'suma' => ':fijo plus :porcentaje',
        'minimo' => ', with a minimum of :minimo',
    ],
    'reparto' => [
        'todo' => '100 % of the service fee',
        'porcentaje' => ':porcentaje of the service fee',
        'importe' => ':importe of the service fee',
        'fijo' => 'Agreed amount',
    ],
    'hallazgo' => [
        'impacto' => 'Estimated impact: :importe',
        'recomendacion' => 'Recommendation: :texto',
        'resuelto' => 'Already resolved',
        'otro_documento' => 'Another document (:categoria)',
    ],
    'datos' => [
        'cliente_nombre' => 'client name',
        'cliente_nif' => 'client tax ID',
        'cliente_domicilio' => 'client address',
    ],
    'carga' => [
        'sin_guardar' => 'the template “:nombre” could not be stored on the server.',
        'vacio' => 'it has no rates and no templates.',
        'grande' => 'it is too large.',
        'sin_archivo' => 'The file cannot be read.',
        'sin_equipo' => 'That company does not exist.',
        'sin_usuario' => 'That user does not exist in the company.',
        'tarifa' => 'Rates loaded as a draft (no. :id). Review and approve them in Business transfers → Fee schedules.',
        'tarifa_igual' => 'The rates do not change: they were already loaded or the file has none.',
        'plantillas' => 'New draft templates: :n.',
    ],
];
