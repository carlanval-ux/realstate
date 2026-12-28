<?php

declare(strict_types=1);

/* «Traspasos»: la documentación de un negocio. «lista» es la única relación que hay: sus claves se guardan en cada petición y no cambian; en los papeles sale siempre el texto en español. */
return [
    'lista' => [
        'contabilidad' => [
            'nombre' => 'Accounts and books',
            'documentos' => [
                'balance' => 'Balance sheet and profit and loss account of the last three financial years',
                'sumas_saldos' => 'Trial balance and monthly sales of the current financial year',
                'libros' => 'Journal and ledger, or books of income, expenses and capital goods if self-employed',
                'cuentas_anuales' => 'Annual accounts filed, if it is a company',
            ],
        ],
        'impuestos' => [
            'nombre' => 'Tax returns filed in the last three financial years',
            'documentos' => [
                'sociedades_irpf' => 'Corporation tax, or income tax of the activity if self-employed',
                'iva' => 'Quarterly VAT and annual summary',
                'retenciones' => 'Withholdings for staff, professionals and rent, and transactions with third parties',
                'al_corriente' => 'Certificates of being up to date with the tax office and Social Security',
            ],
        ],
        'bienes' => [
            'nombre' => 'Furniture, machinery and inventory',
            'documentos' => [
                'mobiliario_maquinaria' => 'List of furniture and machinery, with age, condition and invoices',
                'existencias' => 'Stock inventory, with its purchase value',
                'bienes_terceros' => 'Goods under hire, leasing or owned by third parties',
            ],
        ],
        'local' => [
            'nombre' => 'Premises',
            'documentos' => [
                'contrato_alquiler' => 'Lease, annexes and latest receipts',
                'fianza_arrendador' => 'Deposit, guarantees and communications with the landlord',
            ],
        ],
        'licencias' => [
            'nombre' => 'Licences and administrative situation',
            'documentos' => [
                'licencia_actividad' => 'Activity and opening licence, or statement of compliance',
                'autorizaciones' => 'Permits specific to the activity: health, terrace, signs, smoke outlet',
                'instalaciones' => 'Certificates and inspections of the installations: electricity, gas, fire',
                'expedientes' => 'Open proceedings, penalties or official requests',
            ],
        ],
        'titularidad' => [
            'nombre' => 'Ownership, contracts and debts',
            'documentos' => [
                'identidad_poderes' => 'Identity document or deeds and powers of attorney, and tax registration',
                'contratos' => 'Contracts with suppliers, utilities, insurance and franchise',
                'prestamos_deudas' => 'Loans, guarantees, seizures and outstanding debts',
                'marca_dominio' => 'Trade mark, domain, website, telephone and social media that are transferred',
            ],
        ],
        'personal' => [
            'nombre' => 'Staff',
            'documentos' => [
                'puestos' => 'List of positions, with length of service, working hours and cost, without unnecessary personal data',
            ],
        ],
    ],
    'campos' => [
        'documento' => 'Document',
        'categoria' => 'Category',
        'parte' => 'Who provides it',
        'person_id' => 'Participant',
        'estado' => 'Status',
        'pedido_el' => 'Requested on',
        'caduca_el' => 'Expires on',
        'archivos' => 'Files',
        'falta' => 'What is missing or wrong',
        'motivo' => 'Reason',
        'archivo' => 'File',
    ],
    'partes' => [
        'vendedor' => 'Seller',
        'comprador' => 'Buyer',
        'interno' => 'Us',
    ],
    'estados' => [
        'pendiente' => 'Pending',
        'solicitado' => 'Requested',
        'recibido' => 'Received',
        'en_revision' => 'Under review',
        'validado' => 'Validated',
        'incompleto' => 'Incomplete',
        'no_aplicable' => 'Not applicable',
        'caducado' => 'Expired',
    ],
    'acciones' => [
        'preparar' => 'Prepare list',
        'anadir' => 'Add document',
        'reservada' => 'Upload restricted documents',
        'subir' => 'Upload files',
        'solicitado' => 'Mark as requested',
        'en_revision' => 'Start review',
        'validado' => 'Validate',
        'incompleto' => 'Mark as incomplete',
        'no_aplicable' => 'Not applicable',
        'pendiente' => 'Needed again',
        'quitar' => 'Remove a file',
        'borrar' => 'Delete permanently',
    ],
    'hecho' => [
        'lista' => 'List prepared.',
        'lista_completa' => 'The list was already prepared: nothing has been added.',
        'anadido' => 'Document added to the list.',
        'recibido' => 'Files saved.',
        'estado' => 'Status changed.',
        'quitado' => 'File deleted.',
    ],
    'ayudas' => [
        'caduca_el' => 'Leave it empty if what you have received does not expire.',
        'reservada' => 'Accounts, taxes, ownership and staff. You save them here and whoever has permission reviews them: you will not be able to open them afterwards.',
        'caducidad_validar' => 'Check the last day it is valid. Leave it empty if it does not expire.',
        'quitar' => 'The file is deleted permanently and cannot be recovered. If none is left, the document will have to be received again.',
        'motivo_quitar' => 'Do not write personal data here: the reason is kept.',
    ],
    'resumen' => [
        'falta' => 'Still to be received: :lista.',
        'completo' => 'No document is missing.',
        'reservada' => 'There are restricted documents that only those with permission can see.',
        'apagado' => 'Files cannot be uploaded now: the documents module is switched off.',
    ],
    'vacio' => [
        'titulo' => 'There are no documents yet',
        'ayuda' => 'Prepare the list of what is usually requested or add a document by hand.',
    ],
    'historial' => [
        'lista_preparada' => 'List of documents prepared',
        'documento_anadido' => 'Document added to the list',
        'documento_solicitado' => 'Document requested',
        'documento_recibido' => 'Document received',
        'documento_en_revision' => 'Document under review',
        'documento_validado' => 'Document validated',
        'documento_incompleto' => 'Document incomplete',
        'documento_no_aplicable' => 'Document not applicable',
        'documento_pendiente' => 'Document pending again',
        'documento_reservado' => 'Change in the restricted documents',
        'documento_quitado' => 'File deleted',
    ],
    'motivos' => [
        'sin_nombre' => 'Write which document it is.',
        'ha_cambiado' => 'The status of this document has changed and this can no longer be done. Reload the page to see how it is now.',
        'caducado' => 'That document has already expired. Correct the date or request a new one.',
        'sin_archivos' => 'Choose at least one file.',
        'modulo_apagado' => 'Files cannot be uploaded: the documents module is switched off.',
        'archivo_no_valido' => 'Nothing has been saved: “:archivo” is not of an accepted type or is too large.',
    ],
];
