<?php

declare(strict_types=1);

/*
 * Datos fijos de CLARTO: el único sitio del que los documentos (contratos de colaboración…) toman la parte CLARTO
 * (rutas «clarto.*» de los formularios). No son secretos: se cambian aquí, con un commit, y no en cada plantilla.
 *
 * Fuente: modelo 036 de CLARTO SOLUTIONS, S.L. presentado el 27/11/2026 (solicitud de NIF; constitución 27/11/2026,
 * sin inscripción registral todavía) y lo confirmado por el propietario. Mientras falte un dato obligatorio (null),
 * el panel no deja enviar el documento y dice qué falta.
 */
return [
    'empresa' => [
        'razon_social' => 'CLARTO SOLUTIONS, S.L.',
        'cif' => 'B32512428',            // NIF provisional (036 del 27/11/2026)
        'domicilio' => 'Calle Garrigues, 15, piso 5, puerta 9, 46001 Valencia',   // domicilio fiscal y social (036)
        'registro_mercantil' => null,    // aún sin inscribir: «de Valencia al tomo …, hoja V-…» cuando lo esté
        'representante' => 'Carlos Miguel Landaeta Valdivia',   // representante legal (036)
        'representante_nif' => '78851252F',
        'representante_cargo' => 'administrador único',   // confirmado por el propietario (30/11/2026)
        'correo' => 'info@clarto.es',
        'telefono' => '960 30 31 31',
        'localidad' => 'Valencia',       // lugar de firma y juzgados competentes (decidido por el propietario, 30/11/2026)
    ],

    /*
     * Firma automática de CLARTO (App\Signing\AutoSign): el firmante con rol «CLARTO» no recibe correo y, cuando han
     * firmado todos los demás, el panel completa su parte en DocuSeal con la firma de Carlos (decidido por el
     * propietario, 30/11/2026). false = CLARTO firma desde su enlace, como un firmante más.
     */
    'firma_automatica' => true,

    /*
     * Pie de correo de empresa (identidad v2.0): el texto que el propietario guardó el 30/11/2026 para el equipo,
     * ordenado como la firma del manual (06-Papeleria/CLARTO-Firma-Correo.html). Lo usa el pie visual del buzón info@
     * (App\InboundMail\MailSignature, genérico de empresa, sin nombre de persona). Actividad como en las redes (16/12/2026).
     */
    'pie_correo' => [
        'marca' => 'CLARTO SOLUTIONS',
        'lema' => 'Lo complejo, claro.',
        'actividad' => 'Inmobiliario · Jurídico · Gestoría',
        'web' => 'clarto.es',
        'oficinas' => "Domicilio social: C/ Garrigues, 15, piso 5, puerta 9, 46001 Valencia · Sedes: Puerto de Sagunto, C/ San Pedro, 46, bajo, 46520 · Bellreguard, Av. d'Alacant, 185, 46713",
        // Avisos legales (16/12/2026, texto del propietario adaptado a CLARTO SOLUTIONS, S.L.): confidencialidad y RGPD/LOPDGDD.
        'avisos' => [
            'Aviso de confidencialidad' => 'Este correo electrónico y, en su caso, sus archivos adjuntos contienen información confidencial dirigida exclusivamente a su destinatario o destinatarios. Queda prohibida su divulgación, copia o distribución a terceros sin la autorización previa, expresa y por escrito de su autor. Si lo has recibido por error, avísanos cuanto antes respondiendo a este correo y bórralo. Gracias.',
            'Protección de datos personales' => 'En cumplimiento del Reglamento (UE) 2016/679 (RGPD) y de la Ley Orgánica 3/2018 (LOPDGDD), te informamos de que el responsable del tratamiento de los datos personales que nos facilites o puedas facilitar a CLARTO SOLUTIONS, S.L., a sus profesionales o a su personal es CLARTO SOLUTIONS, S.L., con CIF B32512428 y domicilio social y fiscal en C/ Garrigues, 15, piso 5, puerta 9, 46001 Valencia. Las finalidades del tratamiento pueden ser, según el caso: gestión de clientes y de encargos de servicios inmobiliarios, de asesoramiento y defensa jurídica y de gestoría; gestión económica, contable y fiscal; gestión de la página web y del blog; gestión de recursos humanos; y atención de los derechos y obligaciones del RGPD. Puedes ejercer tus derechos de acceso, rectificación, supresión, portabilidad, limitación y oposición escribiendo a info@clarto.es, y presentar una reclamación ante la Agencia Española de Protección de Datos (www.aepd.es). Más información:',
        ],
        'privacidad' => 'https://clarto.es/privacidad',
    ],

    // Responsable del departamento de ventas (id o correo de un usuario del panel): recibe por WhatsApp el aviso de cada
    // «alta de propietario para venta» (OwnerIntakes). Su número es el de «Informe semanal → Socios». Vacío: el dueño del equipo.
    'responsable_venta' => env('CLARTO_RESPONSABLE_VENTA', 6),   // 6 = Susel
];
