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
];
