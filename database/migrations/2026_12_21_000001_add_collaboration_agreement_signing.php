<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Firma del acuerdo de colaboración inmobiliaria: datos del colaborador para el contrato, la solicitud enlazada al
 * colaborador y el formulario en dos versiones, persona física y persona jurídica (v1, en BORRADOR: no se pueden
 * enviar hasta que el propietario las active). El panel elige la versión por el tipo de colaborador de su ficha.
 *
 * Texto: CLARTO_Acuerdo_colaboracion_inmobiliaria_v1 (identidad v2.0, 30/11/2026). La parte CLARTO sale de
 * config/clarto.php (CLARTO SOLUTIONS SL); la del colaborador, de su ficha. El PDF lo genera el panel con las
 * etiquetas de firma de DocuSeal ({{…;type=signature;role=…}}); ver docs/clarto/formularios-firma.md.
 */
return new class extends Migration
{
    private const KEY = 'acuerdo-colaboracion-inmobiliaria-persona-';

    public function up(): void
    {
        Schema::table('clarto_collaborators', function (Blueprint $table): void {
            $table->string('address')->nullable();                    // domicilio (social, si es empresa)
            $table->string('mercantile_registry')->nullable();        // «de Valencia al tomo …, hoja V-…»
            $table->string('agent_registry', 80)->nullable();         // nº en el registro de agentes inmobiliarios
            $table->string('representative_name', 190)->nullable();   // quien firma por la empresa
            $table->string('representative_tax_id', 32)->nullable();
            $table->string('representative_capacity', 190)->nullable();   // «administrador solidario»
        });

        Schema::table('clarto_signature_requests', function (Blueprint $table): void {
            $table->unsignedBigInteger('collaborator_id')->nullable()->index();
        });

        $s = fn (string $role): string => "{{Firma {$role};type=signature;role={$role};width=200;height=45}}";
        $d = fn (string $role): string => "{{Fecha {$role};type=datenow;role={$role};format=DD/MM/YYYY}}";
        $agents = '{{#colaborador_registro_agentes}}, con número de inscripción {{colaborador_registro_agentes}} en el registro de agentes inmobiliarios que corresponda{{/colaborador_registro_agentes}}';

        $versions = [
            'fisica' => [
                'name' => 'Acuerdo de colaboración inmobiliaria · persona física',
                'kind' => 'persona',
                'party' => 'De otra parte, {{colaborador_nombre}}, con NIF/NIE {{colaborador_nif}} y domicilio en {{colaborador_domicilio}}'.$agents
                    .', que actúa en su propio nombre (en adelante, el COLABORADOR).',
                'sign' => 'Fdo.: {{colaborador_nombre}} · NIF/NIE {{colaborador_nif}} · En su propio nombre',
                'fields' => [
                    ['key' => 'colaborador_nombre', 'label' => 'Nombre y apellidos', 'source' => 'colaborador.name', 'required' => true],
                    ['key' => 'colaborador_nif', 'label' => 'NIF / CIF', 'source' => 'colaborador.tax_id', 'required' => true],
                    ['key' => 'colaborador_domicilio', 'label' => 'Domicilio', 'source' => 'colaborador.address', 'required' => true],
                    ['key' => 'colaborador_registro_agentes', 'label' => 'Nº en el registro de agentes inmobiliarios', 'source' => 'colaborador.agent_registry', 'required' => false],
                    ['key' => 'contacto_nombre', 'label' => 'Nombre y apellidos', 'source' => 'colaborador.name', 'required' => true],
                ],
            ],
            'juridica' => [
                'name' => 'Acuerdo de colaboración inmobiliaria · persona jurídica',
                'kind' => 'empresa',
                'party' => 'De otra parte, {{colaborador_razon_social}}, con CIF {{colaborador_cif}}, domicilio social en {{colaborador_domicilio}}'
                    .'{{#colaborador_registro_mercantil}}, inscrita en el Registro Mercantil {{colaborador_registro_mercantil}}{{/colaborador_registro_mercantil}}'.$agents
                    .', y representada por {{representante_nombre}}, con NIF/NIE {{representante_nif}}, en su condición de {{representante_cargo}} (en adelante, el COLABORADOR).',
                'sign' => 'Fdo.: {{representante_nombre}} · NIF/NIE {{representante_nif}} · {{representante_cargo}} de {{colaborador_razon_social}}',
                'fields' => [
                    ['key' => 'colaborador_razon_social', 'label' => 'Razón social', 'source' => 'colaborador.legal_name', 'required' => true],
                    ['key' => 'colaborador_cif', 'label' => 'NIF / CIF', 'source' => 'colaborador.tax_id', 'required' => true],
                    ['key' => 'colaborador_domicilio', 'label' => 'Domicilio social', 'source' => 'colaborador.address', 'required' => true],
                    ['key' => 'colaborador_registro_mercantil', 'label' => 'Datos del Registro Mercantil', 'source' => 'colaborador.mercantile_registry', 'required' => false],
                    ['key' => 'colaborador_registro_agentes', 'label' => 'Nº en el registro de agentes inmobiliarios', 'source' => 'colaborador.agent_registry', 'required' => false],
                    ['key' => 'representante_nombre', 'label' => 'Representante que firma', 'source' => 'colaborador.representative_name', 'required' => true],
                    ['key' => 'representante_nif', 'label' => 'NIF/NIE del representante', 'source' => 'colaborador.representative_tax_id', 'required' => true],
                    ['key' => 'representante_cargo', 'label' => 'Condición en que firma', 'source' => 'colaborador.representative_capacity', 'required' => true],
                    ['key' => 'contacto_nombre', 'label' => 'Persona de contacto', 'source' => 'colaborador.contacts.0.name|colaborador.representative_name', 'required' => true],
                ],
            ],
        ];

        // CLARTO's part (config/clarto.php), the same in both versions.
        $clarto = [
            ['key' => 'clarto_razon_social', 'label' => 'Razón social de CLARTO', 'source' => 'clarto.razon_social', 'required' => true],
            ['key' => 'clarto_cif', 'label' => 'CIF de CLARTO', 'source' => 'clarto.cif', 'required' => true],
            ['key' => 'clarto_domicilio', 'label' => 'Domicilio social de CLARTO', 'source' => 'clarto.domicilio', 'required' => true],
            ['key' => 'clarto_registro_mercantil', 'label' => 'Registro Mercantil de CLARTO', 'source' => 'clarto.registro_mercantil', 'required' => false],
            ['key' => 'clarto_representante', 'label' => 'Representante de CLARTO', 'source' => 'clarto.representante', 'required' => true],
            ['key' => 'clarto_representante_nif', 'label' => 'NIF del representante de CLARTO', 'source' => 'clarto.representante_nif', 'required' => true],
            ['key' => 'clarto_representante_cargo', 'label' => 'Cargo del representante de CLARTO', 'source' => 'clarto.representante_cargo', 'required' => true],
            ['key' => 'clarto_correo', 'label' => 'Correo de CLARTO', 'source' => 'clarto.correo', 'required' => true],
            ['key' => 'clarto_telefono', 'label' => 'Teléfono de CLARTO', 'source' => 'clarto.telefono', 'required' => true],
            ['key' => 'localidad', 'label' => 'Lugar de firma y juzgados (localidad de CLARTO)', 'source' => 'clarto.localidad', 'required' => true],
            ['key' => 'fecha', 'label' => 'Fecha', 'source' => 'hoy', 'required' => true],
            ['key' => 'contacto_correo', 'label' => 'Correo', 'source' => 'colaborador.contacts.0.email|colaborador.email', 'required' => true],
            ['key' => 'contacto_telefono', 'label' => 'Teléfono', 'source' => 'colaborador.contacts.0.phone|colaborador.whatsapp', 'required' => false],
        ];

        foreach ($versions as $suffix => $v) {
            DB::table('clarto_form_templates')->insert([
                'key' => self::KEY.$suffix,
                'version' => 1,
                'name' => $v['name'],
                'status' => 'borrador',
                'signature_level' => 'simple',
                'source' => 'panel',
                'docuseal_template_ids' => json_encode(['sandbox' => null, 'production' => null]),
                'body' => implode("\n", [
                    'Difusión de activos y honorarios compartidos al 50 %',
                    '',
                    '{{localidad}}, a {{fecha}}',
                    '',
                    '# Reunidos',
                    'De una parte, {{clarto_razon_social}}, con CIF {{clarto_cif}}, domicilio social en {{clarto_domicilio}}'
                        .'{{#clarto_registro_mercantil}}, inscrita en el Registro Mercantil {{clarto_registro_mercantil}}{{/clarto_registro_mercantil}}'
                        .', y representada por {{clarto_representante}}, con NIF {{clarto_representante_nif}}, en su condición de {{clarto_representante_cargo}} (en adelante, CLARTO).',
                    $v['party'],
                    'Ambas partes, profesionales independientes del sector inmobiliario y de la inversión con capacidad para contratar, acuerdan colaborar conforme a las siguientes cláusulas.',
                    '',
                    '# 01 Objeto',
                    '1.1. El COLABORADOR podrá poner a disposición de CLARTO inmuebles, oportunidades de inversión y otros activos (los Activos) para que CLARTO los comunique a sus clientes e inversores y los difunda por sus canales de comercialización.',
                    '1.2. La puesta a disposición puede abarcar toda la cartera del COLABORADOR o parte de ella, y hacerse por cualquier medio: listados, enlaces o acceso a su herramienta de gestión. Desde ese momento, CLARTO podrá comunicar y difundir esos Activos sin necesidad de ningún documento adicional.',
                    '1.3. Solo cuando un Activo tenga condiciones distintas de las de este acuerdo, el COLABORADOR remitirá una ficha de condiciones particulares (anexo I), que se aplicará una vez firmada o aceptada por correo electrónico.',
                    '1.4. La colaboración no es exclusiva y no constituye sociedad, agencia ni relación laboral.',
                    '',
                    '# 02 Garantías del COLABORADOR',
                    '2.1. El COLABORADOR garantiza que tiene el encargo o la autorización de la propiedad para comercializar los Activos que pone a disposición de CLARTO, y que la mantendrá vigente mientras lo estén.',
                    '2.2. La información del Activo es la que facilita el COLABORADOR, quien responde de su veracidad. Avisará a CLARTO en un plazo de veinticuatro horas de cualquier cambio de precio, reserva, venta o retirada. CLARTO dejará de difundir el Activo en un plazo de cuarenta y ocho horas desde el aviso.',
                    '',
                    '# 03 Difusión',
                    '3.1. CLARTO difundirá los Activos a través de sus propios medios y canales de difusión y comercialización, con el precio y las condiciones facilitados por el COLABORADOR.',
                    '3.2. Salvo autorización del COLABORADOR, CLARTO no publicará la dirección exacta, la referencia catastral ni los datos de la propiedad, y tratará los Activos que el COLABORADOR indique como confidenciales («off-market») solo con clientes concretos, sin publicidad.',
                    '3.3. Cada parte cumplirá la normativa de publicidad y de información al consumidor aplicable a la comercialización de inmuebles.',
                    '3.4. Como los Activos son del COLABORADOR, CLARTO se adaptará, cuando sea necesario, a su operativa de trabajo en cuanto a visitas, reservas, documentación y comunicaciones con la propiedad, conforme a sus indicaciones.',
                    '',
                    '# 04 Respeto de la cadena',
                    '4.1. Ninguna parte se saltará a la otra. CLARTO no contactará ni negociará directamente con la propiedad del Activo, y el COLABORADOR no contactará ni negociará directamente con el cliente presentado por CLARTO, salvo que la otra parte lo autorice por escrito o intervenga en el contacto.',
                    '4.2. Un cliente se considera presentado por CLARTO desde que esta lo comunica al COLABORADOR conforme al anexo II, siempre que el COLABORADOR no acredite, en las cuarenta y ocho horas siguientes, que ya lo tenía registrado para ese Activo.',
                    '4.3. La obligación del apartado 4.1 rige mientras dure el acuerdo e incluye las operaciones realizadas a través de familiares, sociedades vinculadas o personas interpuestas.',
                    '4.4. Si una parte se salta la cadena, pagará a la otra los honorarios que esta habría percibido en la operación, más los daños acreditados que excedan de esa cantidad (artículos 1152 y 1154 del Código Civil).',
                    '',
                    '# 05 Honorarios',
                    '5.1. Los honorarios de cada operación cerrada con un cliente presentado por CLARTO se repartirán al 50 % entre las partes, salvo que la ficha disponga otra cosa. El reparto incluye tanto los honorarios pactados con la propiedad como, en su caso, los que se cobren al comprador o al inversor.',
                    '5.2. Los honorarios se devengan cuando se cobran efectivamente. Si la operación no se perfecciona, no se devenga nada, salvo pacto en la ficha.',
                    '5.3. La parte que cobre los honorarios lo comunicará a la otra, que le emitirá factura por su mitad con los impuestos aplicables. El pago se hará por transferencia en un plazo de cinco días hábiles desde la recepción de esa factura.',
                    '5.4. Cada parte asume sus propios gastos de comercialización, salvo pacto en la ficha.',
                    '5.5. Servicios jurídicos adicionales. En la medida de lo posible, el COLABORADOR permitirá que el equipo de CLARTO ofrezca servicios jurídicos adicionales a la propiedad y a los clientes de las operaciones. El cliente decidirá libremente si los contrata. Si lo hace, CLARTO pagará al COLABORADOR una comisión del 10 % de los honorarios que facture al cliente por esos servicios, sin impuestos, una vez cobrados y en el plazo de cinco días hábiles desde la recepción de la factura del COLABORADOR.',
                    '',
                    '# 06 Datos personales y confidencialidad',
                    '6.1. Cada parte es responsable independiente del tratamiento de los datos de sus propios clientes. Solo se comunicarán los datos de la propiedad o del cliente que sean necesarios para la operación, y siempre con base jurídica suficiente conforme al RGPD y a la Ley Orgánica 3/2018.',
                    '6.2. Los datos recibidos se usarán solo para la operación correspondiente. No se incorporarán a bases comerciales propias sin el consentimiento del interesado y se suprimirán cuando dejen de ser necesarios.',
                    '6.3. Las partes guardarán reserva sobre los Activos confidenciales, las condiciones económicas y la información de la otra parte durante la vigencia del acuerdo y los dos años siguientes.',
                    '6.4. Cada parte aplicará a sus propios clientes las medidas de diligencia debida de la Ley 10/2010 de prevención del blanqueo de capitales, y colaborará con la otra en lo necesario para ello.',
                    '',
                    '# 07 Duración y disposiciones generales',
                    '7.1. El acuerdo es indefinido. Cualquiera de las partes puede terminarlo con quince días de preaviso escrito. La terminación no afecta a los honorarios de las operaciones en curso ni a lo previsto en la cláusula 6.',
                    '7.2. Cualquiera de las partes podrá subrogar en su posición a una sociedad mercantil de la que forme parte, con un simple aviso escrito a la otra, que presta desde ahora su consentimiento.',
                    '7.3. Las comunicaciones, incluidas las fichas y los avisos, serán válidas por correo electrónico entre los contactos indicados al final de este documento. El acuerdo puede firmarse electrónicamente.',
                    '7.4. El acuerdo se rige por el Derecho español. Antes de acudir a los tribunales, las partes negociarán durante treinta días, a efectos de la Ley Orgánica 1/2025. Se someten a los Juzgados y Tribunales de {{localidad}}.',
                    '',
                    '# Contactos y firmas',
                    'CLARTO: {{clarto_representante}} · {{clarto_correo}} · {{clarto_telefono}}',
                    'COLABORADOR: {{contacto_nombre}} · {{contacto_correo}}{{#contacto_telefono}} · {{contacto_telefono}}{{/contacto_telefono}}',
                    '',
                    '# Por el COLABORADOR',
                    $s('COLABORADOR'), '', '', '',
                    $v['sign'],
                    'Fecha: '.$d('COLABORADOR'),
                    '',
                    '# Por CLARTO',
                    $s('CLARTO'), '', '', '',
                    'Fdo.: {{clarto_representante}} · NIF {{clarto_representante_nif}} · {{clarto_representante_cargo}} de {{clarto_razon_social}}',
                    'Fecha: '.$d('CLARTO'),
                    '',
                    '# Anexo I · Ficha de condiciones particulares',
                    'Solo para Activos con condiciones distintas de las generales del acuerdo. Lo que la ficha no regule se rige por el acuerdo.',
                    'Referencia del Activo: ____________________',
                    'Tipo y zona: ____________________',
                    'Precio: ____________________ €',
                    'Encargo de la propiedad (exclusivo / no exclusivo · fecha · vigencia): ____________________',
                    'Honorarios totales (% o importe) · reparto 50 % / 50 % u otro: ____________________',
                    'Operativa del COLABORADOR (visitas · reservas · contacto con la propiedad): ____________________',
                    'Restricciones de difusión (canales excluidos · sin dirección · sin fotos · off-market · ninguna): ____________________',
                    'Documentación disponible (nota simple · CEE · planos · dossier): ____________________',
                    'Condiciones especiales: ____________________',
                    'Aceptación (firma o correo de ambas partes · fecha): ____________________',
                    '',
                    '# Anexo II · Comunicación de cliente presentado',
                    'CLARTO enviará esta comunicación por correo electrónico o por la herramienta de gestión del COLABORADOR antes de cualquier visita o entrega de información reservada.',
                    'Activo: ____________________',
                    'Cliente presentado (nombre o razón social · NIF o identificador): ____________________',
                    'Fecha y canal (correo / plataforma): ____________________',
                    'Visita prevista: ____________________',
                    'Confirmación del COLABORADOR (fecha · conforme / ya registrado, con prueba): ____________________',
                ]),
                'roles' => json_encode([
                    ['key' => 'colaborador', 'label' => 'Colaborador', 'docuseal_role' => 'COLABORADOR', 'from' => 'collaborator', 'collaborator_kind' => $v['kind']],
                    ['key' => 'clarto', 'label' => 'CLARTO', 'docuseal_role' => 'CLARTO', 'from' => 'staff'],
                ]),
                'fields' => json_encode([...$v['fields'], ...$clarto]),
                'notes' => 'Texto de CLARTO_Acuerdo_colaboracion_inmobiliaria_v1 (identidad v2.0). Datos del colaborador desde su ficha; los de CLARTO, de config/clarto.php. En borrador hasta que el propietario lo revise y lo active.',
                'fictitious' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('clarto_form_templates')->where('key', 'like', self::KEY.'%')->whereNull('used_at')->delete();
        Schema::table('clarto_signature_requests', fn (Blueprint $table) => $table->dropColumn('collaborator_id'));
        Schema::table('clarto_collaborators', fn (Blueprint $table) => $table->dropColumn(['address', 'mercantile_registry', 'agent_registry', 'representative_name', 'representative_tax_id', 'representative_capacity']));
    }
};
