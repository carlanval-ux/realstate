<?php

declare(strict_types=1);

/*
 * Datos fijos de CLARTO: el único sitio del que los documentos (contratos de colaboración…) toman la parte CLARTO
 * (rutas «clarto.*» de los formularios). No son secretos: se cambian aquí, con un commit, y no en cada plantilla.
 *
 * Fuente: modelo 036 de CLARTO SOLUTIONS, S.L. presentado el 27/11/2026 (solicitud de NIF; constitución 27/11/2026,
 * sin inscripción registral todavía). null = PENDIENTE de que lo decida el propietario: mientras falte un dato
 * obligatorio, el panel no deja enviar el documento y dice qué falta.
 */
return [
    'empresa' => [
        'razon_social' => 'CLARTO SOLUTIONS, S.L.',
        'cif' => 'B32512428',            // NIF provisional (036 del 27/11/2026)
        'domicilio' => 'Calle Garrigues, 15, piso 5, puerta 9, 46001 Valencia',   // domicilio fiscal y social (036)
        'registro_mercantil' => null,    // aún sin inscribir: «de Valencia al tomo …, hoja V-…» cuando lo esté
        'representante' => 'Carlos Miguel Landaeta Valdivia',   // representante legal (036)
        'representante_nif' => '78851252F',
        'representante_cargo' => null,   // PENDIENTE: el 036 solo da claves (tipo 08, título 11); p. ej. «administrador único»
        'correo' => 'info@clarto.es',
        'telefono' => '960 30 31 31',
        'localidad' => null,             // PENDIENTE: lugar de firma y juzgados competentes (¿Valencia, por el domicilio social?)
    ],
];
