# Formularios y firma electrónica

El equipo prepara un documento desde el **propietario** (pestaña **Firmas** de la ficha 360, cuando esté fusionada
la rama de Propietarios), el **inmueble** (pestaña **Firmas** de la ficha), el **encargo** (botón **Preparar
documento para firma**) o el **colaborador** (botón **Preparar contrato para firma** en su ficha): elige un **Formulario** (o adjunta un PDF), ve los campos rellenados con los datos del
expediente y los que faltan, abre la **vista previa** y solo entonces lo **envía a firma** a uno o varios firmantes.
Desde la solicitud (menú **Firmas**) consulta el estado, envía el enlace o un recordatorio por SMS y descarga el PDF
enviado, el PDF firmado y el registro de auditoría.

## Estado

**Envíos reales desactivados.** `FIRMA_DRIVER=simulado` y `FIRMA_SMS_DRIVER=simulado` por defecto: el envío se
registra igual (versión, valores, hash, firmantes) pero nada sale del servidor. Los SMS, aun con el conector real,
solo van a los **números de prueba** (`FIRMA_SMS_TEST_DESTINATIONS`) mientras `FIRMA_SMS_ONLY_TEST_DESTINATIONS`
siga activo. La única plantilla sembrada es **ficticia** (`prueba-hoja-de-encargo`, «PRUEBA · Hoja de encargo
ficticia»); los documentos definitivos en castellano se añadirán cuando estén aprobados.

Prueba de extremo a extremo: `php artisan clarto:firma-prueba` (DocuSeal y SMS simulados con `Http::fake`, webhooks
por la ruta HTTP real, transacción deshecha, ficheros en un disco temporal). 65 comprobaciones, 26 de ellas del
acuerdo de colaboración con un colaborador ficticio de cada tipo (persona física y jurídica).

**Primer documento real: «Acuerdo de colaboración inmobiliaria» v1**, en dos versiones (**persona física** y
**persona jurídica**) que se eligen por el tipo de la ficha del colaborador, sembradas en **borrador**: nadie puede
enviarlas hasta que las actives en *Formularios*. Texto de `CLARTO_Acuerdo_colaboracion_inmobiliaria_v1`
(identidad v2.0); datos del colaborador desde su ficha y de CLARTO desde `config/clarto.php`; firma de
**COLABORADOR** y **CLARTO**. Ver [Acuerdo de colaboración](#acuerdo-de-colaboración-inmobiliaria).

Comprobación del servidor, solo lectura: `php artisan clarto:firma-comprobar` (la lanza `scripts/set-docuseal.sh` de
pwb). Dice si DocuSeal acepta la clave, si está el secreto del webhook y si cada formulario activo apunta a una
plantilla de DocuSeal que existe, no está archivada y tiene sus roles y campos. Nunca muestra la clave ni el secreto.

## Arquitectura

| Pieza | Dónde |
|---|---|
| Catálogo «Formularios» | `App\Signing\FormTemplate` (`clarto_form_templates`), pantalla `App\Filament\Resources\FormTemplateResource` (menú *Documentación → Formularios*) |
| Preparar y enviar | `App\Filament\Pages\SendForSignature` (`/admin/{equipo}/enviar-a-firma?propietario=&inmueble=&encargo=&formulario=`) |
| Solicitudes | `App\Signing\SignatureRequest`, `SignatureSigner`, `SignatureDocument`, `SignatureEvent`, `SmsMessage`; pantalla `SignatureRequestResource` (menú *Documentación → Firmas*) |
| Flujo | `App\Signing\Signing`: datos → valores, faltantes, PDF, envío, conciliación, webhooks, documentos, SMS |
| Proveedor de firma | interfaz `App\Signing\SignatureProvider` → `DocusealProvider` (real) / `SimulatedSignatureProvider` |
| SMS | interfaz `App\Signing\SmsGateway` → `RedTelecomSms` (API del dealer) / `SimulatedSms` |
| Webhook | `POST /api/v1/firma/docuseal` → `App\Http\Controllers\DocusealWebhookController` |
| Configuración | `config/firma.php` (solo variables de entorno del servidor) |
| Enganches en módulos | `AdminPanelProvider` (registro de la página y los dos recursos), `PropertyResource` (pestaña Firmas), `EditInstruction` (botón) |
| Ficha 360 | `ClartoServiceProvider` registra la pestaña en `App\Owners\OwnerProfileSections` si esa clase existe |

### Decisión: la misma cuenta de DocuSeal que Teleco, llamada directamente

Revisado en `red-telecom/teleco-viabilidad` el 27/11/2026 (`docs/DOCUSEAL-CONFIGURACION.md`,
`docs/FIRMA-API-DISENO.md`, `docs/FIRMA-API-CONTRATO.md`, fichas `DOCUSEAL-API-001`, `FIRMA-API-001`,
`FIRMA-DOCUMENTOS-001`):

* Teleco usa **DocuSeal en la nube, no autoalojado**. Pruebas: cuenta en Test Mode en la nube global
  (`api.docuseal.com`), ya probada contra la API real el 23/11. Producción: cuenta en la nube UE
  (`api.docuseal.eu`, la única con firma avanzada). El plan Pro está pagado desde el 25/11.
* La **«Firma API» compartida** (`/firma/v1/…`, un único motor para todas las apps) es un **diseño sin rutas
  montadas**: su contrato v0.1.0 dice «Sin rutas montadas, sin proveedor real, sin envíos. NOT DEPLOYED». Hoy no hay a
  qué llamar.

**Elección: (a)**. Liberu llama directamente a la misma cuenta de DocuSeal del grupo: misma nube y mismas consolas, con
claves y webhook propios en el servidor del panel. Las URL de la API siguen fijas (`api.docuseal.com` /
`api.docuseal.eu`), porque la clave nunca debe viajar a otro sitio. No hace falta `DOCUSEAL_URL`, porque no hay
servidor propio. Los hosts de descarga se pueden ampliar con `DOCUSEAL_DOWNLOAD_HOSTS` si la cuenta real sirve los
PDF desde otro dominio. Por qué es la vía más simple y segura:

* Funciona ya, sin esperar a un servicio que no existe. Lo único que cambia es la configuración del servidor.
* Teleco no tiene que tocar nada.
* El panel sigue hablando con DocuSeal solo a través de `SignatureProvider`. Cuando la Firma API esté desplegada, se
  añade `FirmaApiProvider` y se cambia `FIRMA_DRIVER`. Datos, pantallas y pruebas no cambian. Cada solicitud guarda
  su `driver` y su `environment`, así que lo ya enviado se sigue conciliando con el proveedor con el que salió.

**Consecuencias de compartir la cuenta (ya resueltas en el código):**

* Un webhook de DocuSeal recibe los eventos de **toda la cuenta**: al panel le llegan también los de Teleco, y a Teleco
  los del panel. El panel responde 200 «huérfano» a lo que no es suyo y de eso **solo guarda el tipo y los ids**. De
  sus propios eventos tampoco guarda correos, IP, navegador, valores ni enlaces. Teleco también trata como huérfano lo
  que no es suyo.
* Las plantillas de CLARTO conviven con las de Teleco en la misma cuenta. Para no mezclarlas, créalas en una carpeta
  «CLARTO Inmobiliaria». El panel usa el id de plantilla de cada versión de formulario, nunca un nombre.
* La cuenta de **pruebas** está en la nube global, fuera de la UE. Con `DOCUSEAL_ENVIRONMENT=sandbox`, el panel
  **rechaza** antes de enviar cualquier correo que no sea de un dominio reservado (`example.com/.net/.org`, `.test`,
  `.example`, `.invalid`, `.localhost`) o un alias `+test`, y cualquier móvil que no esté en
  `FIRMA_SMS_TEST_DESTINATIONS`. Es la misma regla que aplica Teleco.
* Si Teleco y CLARTO usan la misma clave de la API, al rotarla hay que cambiarla en los dos servidores.

### Versiones y lo que queda guardado

* Un formulario tiene clave, **versión**, estado (borrador / activo / retirado), roles de firmante, **nivel de firma**
  (simple / avanzada), origen (**plantilla de DocuSeal** con id por entorno, **PDF subido** o **documento generado en el panel** con
  etiquetas de firma de DocuSeal), texto
  y campos con su **dato de origen**.
* Al primer envío la versión queda **bloqueada** (`used_at`): solo cambia su estado; cualquier cambio de contenido es
  una **nueva versión** (botón *Nueva versión*). El modelo lo impide también fuera de la pantalla.
* Cada solicitud guarda: copia exacta de la definición enviada (`template_snapshot`), clave y versión, **valores**,
  el **PDF** en disco privado y su **SHA-256**, nivel de firma, proveedor y entorno, id de la solicitud en DocuSeal,
  estado por solicitud y por firmante (pendiente → enviado → visto → firmado / rechazado).
  - Origen PDF o PDF adjunto: el hash es del PDF exacto enviado a DocuSeal (`/submissions/pdf`).
  - Origen plantilla de DocuSeal: DocuSeal compone el documento con la plantilla (id fijo por versión) y los valores;
    el hash guardado es el de nuestra vista previa con esos mismos valores, y al completarse se guarda además el
    PDF firmado con su propio hash.
* El enlace de firma de cada firmante se guarda **cifrado** (abre el documento).

### Webhooks y conciliación

`X-Docuseal-Signature: <ts>.<hex>` = HMAC-SHA256 de `<ts>.<cuerpo crudo>` con el secreto, ventana de 300 s,
comparación en tiempo constante; 401 uniforme. Cada evento se guarda una vez (`clarto_signature_events.event_key`
único): una entrega repetida responde 200 «duplicado» y no hace nada. Del evento se guarda solo el tipo, la hora, los
ids y las marcas de estado (nunca correos, IP, navegador, valores ni enlaces). De los eventos de otras empresas de la
cuenta compartida, solo el tipo y los ids. El evento es **solo un aviso**: el estado se
actualiza tras `GET /submissions/{id}` autenticado, y nunca retrocede (un evento tardío no reabre nada). Si la
conciliación falla, se borra el evento y se responde 503 para que DocuSeal reintente. Al completarse, se descargan
(sin token, solo de hosts de DocuSeal por https) el PDF firmado (`GET /submissions/{id}/documents`) y el registro de
auditoría (`audit_log_url`) a `firma/firmados/{solicitud}/` en el disco privado, con su SHA-256; un documento ya
guardado no se vuelve a descargar.

### Acceso

Formularios, envío, solicitudes y descargas: solo personal del panel con rol de administrador (`isAdmin()`; el panel
`/admin` ya exige administrador o superadministrador). Los ficheros están en el disco privado (`local`) y solo se
descargan desde la solicitud; no hay URL pública.

### SMS

Mensajes **individuales y profesionales** (sin envíos masivos ni marketing): enlace de firma y **recordatorio
manual**, firmante a firmante, desde la solicitud. Texto en ASCII ≤ 160 caracteres (un solo SMS); en el registro el
enlace se sustituye por «[enlace de firma]». Cada envío queda en `clarto_sms_messages` (aceptado / rechazado /
bloqueado / error, id del proveedor).

**SMS y código de verificación (OTP).** DocuSeal envía el código de `require_phone_2fa` con **su propio** servicio de
SMS; su API no permite usar otro proveedor para ese código, y el dealer (SmsEasySms) no tiene endpoint de OTP. Por eso:

* la casilla *Código por SMS* de un firmante activa `require_phone_2fa` en DocuSeal;
* la verificación del código se registra (`otp_verified_at`) **solo cuando DocuSeal la confirma** en la solicitud
  (`submission_events` con `phone_verified`; nombre del evento **no verificado** con la cuenta real);
* un SMS nuestro nunca cuenta como verificación ni **sube el nivel de firma**: el nivel lo fija el formulario
  (la firma avanzada exige la plantilla con verificación de identidad en DocuSeal UE).

Usar el SMS del dealer para el código exigiría: DocuSeal autoalojado con un proveedor de SMS configurable (hoy solo
admite los suyos) o generar y comprobar el código nosotros (y entonces no sería evidencia de DocuSeal); ninguna de las
dos está decidida.

## Mapa de datos

Los campos leen rutas con puntos del contexto del expediente; `a|b` = la primera con valor. Disponibles:

| Ruta | Dato |
|---|---|
| `propietario.name` · `.email` · `.phone` · `.metadata.*` | Propietario (Party) |
| `propietario.perfil.tax_id` · `.fiscal_address` · `.fiscal_city` · `.representative_name` · … | Ficha 360 (`clarto_owner_profiles`, rama Propietarios); nunca el IBAN |
| `inmueble.referencia` · `.address` · `.postal_code` · `.municipio` · `.area_sqft` · `.bedrooms` · `.bathrooms` · `.price` · `.operacion` (venta/alquiler) | Inmueble |
| `encargo.subject` · `.terms.*` | Encargo (Instruction) |
| `hoy` | Fecha de hoy (dd/mm/aaaa, Madrid) |

Se rellenan solos al elegir el formulario; desde el inmueble se deducen su último encargo y el propietario de ese
encargo. Los números se formatean en español (185.000). El personal puede corregir cualquier valor antes de la vista
previa; si cambia algo después, hay que volver a verla para poder enviar.

| `colaborador.legal_name` · `.name` · `.tax_id` · `.email` · `.whatsapp` · `.address` · `.mercantile_registry` · `.agent_registry` · `.representative_name` · `.contacts.0.name` · `.contacts.0.email` · `.contacts.0.phone` | Colaborador (`/colaboradores`, sección «Datos para el contrato de colaboración»); nunca su nota interna ni su acceso al panel |
| `colaborador.representative_name` · `.representative_tax_id` · `.representative_capacity` | Representante que firma por una empresa |
| `clarto.razon_social` · `.cif` · `.domicilio` · `.registro_mercantil` · `.representante` · `.representante_nif` · `.representante_cargo` · `.correo` · `.telefono` · `.localidad` | Datos fijos de CLARTO (`config/clarto.php`) |

Los campos que leen `colaborador.*` o `clarto.*` no se escriben al enviar: son de solo lectura y el envío los vuelve a
tomar de la ficha o de la configuración.

En el texto, `{{#campo}}…{{/campo}}` solo sale si ese campo tiene valor (partes opcionales de una cláusula, como el
Registro Mercantil o la representación).

Firmantes por defecto según el rol del formulario: `owner` → propietario, `collaborator` → quien firma por el
colaborador: su representante si es empresa, o la propia persona (con el correo y el WhatsApp de la ficha, y código por SMS si hay móvil), `staff` → usuario que envía (el rol
**CLARTO**: su representante en `info@clarto.es`, de `config/clarto.php`), `other` → a mano.

**Los colaboradores nunca van a GoHighLevel**: preparar o enviar su contrato no crea contactos (Party) ni llama a GHL
(lo comprueba la prueba).

Plantilla ficticia sembrada: roles `propietario` (DocuSeal «Propietario») y `agencia` («Agencia»); campos nombre,
DNI/NIE (`propietario.perfil.tax_id|propietario.metadata.documento`), dirección, referencia, superficie, municipio,
operación, precio, encargo y fecha, con los nombres de campo de DocuSeal de la tabla de la plantilla.

## Acuerdo de colaboración inmobiliaria

Es lo primero que CLARTO firma de verdad. Origen de los textos: `D:\dev\clarto-contratos\` (fuera del repo).

| Documento | Qué es | En el panel |
|---|---|---|
| `CLARTO_Acuerdo_colaboracion_inmobiliaria_v1` | Plantilla del acuerdo inmobiliario (identidad v2.0) | **Sí**, en dos versiones: `acuerdo-colaboracion-inmobiliaria-persona-fisica` y `…-persona-juridica` (v1) |
| `CLARTO_Acuerdo_inmobiliario_Proyectos_Inmobiliarios_Sagunt` | Un caso ya rellenado de esa plantilla | Sirve de ejemplo de datos; no se carga |
| `CLARTO_Acuerdo_colaboracion_gestoria_2027` / `CLARTO_Contrato_colaboracion_gestoria_tarifas_2027_v3` | Acuerdos de gestoría (breve y completo, con anexos de datos y tarifas) | Todavía no: siguiente paso, con el mismo mecanismo |
| `CLARTO_Nota_revision_juridica_acuerdo_v3` | Nota interna | No se firma |

### Dos versiones, elegidas por la ficha

El **tipo** del colaborador en su ficha (`Persona` / `Empresa`) decide la versión: el botón **Preparar contrato para
firma** de la ficha y la pantalla de envío (al elegir o cambiar de colaborador) ponen sola la versión activa de su
tipo, y el envío **rechaza** una versión que no sea la de su tipo. Cada versión se activa y se versiona por separado.

Todos los datos se rellenan **solos**: los del colaborador, desde su ficha en `/colaboradores`; los de CLARTO, desde
`config/clarto.php`. En la pantalla de envío esos campos son de **solo lectura** y, al enviar, el panel los vuelve a
leer de la ficha y de la configuración (lo que se escriba a mano no cuenta). Si falta algo, la pantalla lo dice y
**no deja enviar**: «Falta en la ficha del colaborador (complétalo allí): …» o «Pendiente en los datos fijos de
CLARTO (config/clarto.php): …».

| Hueco del contrato | Persona física (ficha) | Persona jurídica (ficha) |
|---|---|---|
| Nombre / razón social | Nombre y apellidos (`name`) | Razón social (`legal_name`) |
| NIF / CIF | NIF / CIF (`tax_id`), como NIF/NIE | NIF / CIF (`tax_id`), como CIF |
| Domicilio | Domicilio (`address`) | Domicilio social (`address`) |
| Registro Mercantil | — | Datos del Registro Mercantil (`mercantile_registry`, opcional) |
| `[Nº]` del registro de agentes | Nº en el registro de agentes (`agent_registry`, opcional) | Igual |
| Representación | «que actúa en su propio nombre» | Representante que firma, su NIF/NIE y la condición en que firma (`representative_*`) |
| `Fdo.: …` del colaborador | Nombre · NIF/NIE · «En su propio nombre» | Representante · NIF/NIE · cargo «de» la razón social |
| Contacto | Nombre, correo (`email`) y WhatsApp | Primera persona de contacto (o el representante), su correo y teléfono |

Los campos nuevos de la ficha están en la sección **«Datos para el contrato de colaboración»**; los del representante
y el Registro Mercantil solo se ven en las fichas de empresa. Ninguno es obligatorio para guardar la ficha: lo son
para enviar el contrato.

**Datos fijos de CLARTO: `config/clarto.php`**, el único sitio. Las dos versiones leen de ahí la razón social
(**CLARTO SOLUTIONS, S.L.**), el CIF, el domicilio social, el Registro Mercantil (opcional), el representante con su NIF y
cargo, el correo, el teléfono y la **localidad** (lugar de firma y juzgados). Cambiar un dato es un commit en ese
fichero, sin tocar las plantillas. Mientras un dato obligatorio esté en `null`, ningún contrato se puede enviar.

Otros datos: la fecha del documento (`hoy`) y la de cada firma (campo `datenow` de DocuSeal). Los anexos I y II van
en blanco: se rellenan después, activo a activo.

**Quién firma**: primero el **COLABORADOR** (el representante, si es empresa, o la propia persona), **con código por
SMS** al móvil de la ficha si lo tiene, y después **CLARTO**: su representante (`clarto.empresa.representante`) en
`info@clarto.es` (`clarto.empresa.correo`), no quien envía. Todo se puede cambiar antes de enviar. El orden se
respeta: CLARTO firma cuando ha firmado el colaborador.

**Al completarse** (decidido por el propietario, 30/11/2026): el colaborador «pendiente» pasa a **«activo»** y, si no
se le había invitado, recibe por correo la **invitación a la plataforma** (la misma que el botón «Invitar» de su
ficha). Si la invitación falla, la solicitud lo dice en «Error»; la firma no se pierde.

### El documento: tu Word, relleno en el panel (versión 2)

Desde la **versión 2**, el formulario tiene origen **«Documento de Word rellenado en el panel»** (`docx`): es **tu
propio documento**, `CLARTO_Acuerdo_colaboracion_inmobiliaria_v1.docx` (identidad v2.0), con el mismo diseño, la
portada, los colores y las tipografías. La versión 1 (texto plano generado por el panel) queda **retirada**.

* `resources/firma/plantillas/generar.php` saca de tu Word las dos plantillas (persona física y jurídica). Solo cambia
  esto:
  - cada `[CAMPO]` pasa a ser `{{campo}}`, con el estilo de texto normal en vez del de «campo pendiente»;
  - la parte CLARTO dice CLARTO SOLUTIONS, S.L. (de `config/clarto.php`) donde el Word decía «Carlos, autónomo»;
  - el párrafo del colaborador y su firma, según sea persona física o jurídica (con la redacción del caso Sagunt);
  - las **etiquetas de firma y fecha de DocuSeal** en el hueco de cada firma (en blanco y a 4 pt: no se ven en papel,
    DocuSeal las convierte en casillas y las borra).

  Los anexos I y II quedan como en tu Word (fichas en blanco). Si cambias el Word, se vuelve a ejecutar
  `php resources/firma/plantillas/generar.php <tu.docx> resources/firma/plantillas` y se crea una versión nueva.
* Al preparar el envío, el panel rellena el Word con la ficha y `config/clarto.php` (`App\Signing\DocxPdf`) y lo
  convierte a PDF con **LibreOffice** (ya está en la imagen) y las tipografías de marca de `resources/fonts/clarto`
  (DM Sans, Manrope y Source Serif 4, licencia libre OFL). Tarda unos 3 s. Ese PDF es el de la vista previa y el que
  se envía a `POST /submissions/pdf`; el panel guarda el enviado con su SHA-256.
* El panel comprueba antes de enviar que **cada firmante tiene su casilla de firma** en el documento.

Por qué no se usa la plantilla de DocuSeal ni su `POST /submissions/docx`: así no hay que mantener nada dentro de
DocuSeal, la vista previa es exactamente lo que se firma, y el diseño es el de tu Word.

**Respuestas de los firmantes**: el panel pide a DocuSeal que el «responder a» de sus correos sea `info@clarto.es`
(`config/clarto.php`). Los correos salen desde DocuSeal: el correo de clarto.es está en Hostinger y la nube de DocuSeal
solo deja enviar desde cuentas de Gmail o Microsoft.

### DocuSeal: cuenta de equipo CLARTO

En la cuenta de DocuSeal UE del grupo (la de Teleco) hay una **cuenta de equipo «CLARTO»** (*Configuración → Equipos*,
plan ampliado a 2) con su usuario `info@clarto.es`. Cada equipo tiene sus usuarios, documentos, textos, clave de API y
webhook; la cuenta principal se queda como estaba para Teleco. **El panel firma con la cuenta CLARTO** desde el
30/11/2026: la clave de API del usuario `info@clarto.es` y el secreto de su webhook están en *Proveedores de
servicios → Firma* (mandan sobre los del servidor). Configurado en la cuenta CLARTO:

* nombre «CLARTO», hora de Madrid, español y logo de la identidad v2.0;
* correo de invitación, recordatorio, SMS del enlace y del código, aviso de firmado y copia firmada, con textos de
  CLARTO de tú;
* sin el pie «Enviado con DocuSeal Pro»;
* al terminar de firmar: «¡Listo, ya está firmado!» y botón «Ir a clarto.es»;
* recordatorios automáticos a los 2 y a los 5 días;
* nombre del PDF descargado «Nombre del documento - Firmado»;
* webhook `https://panel.clarto.es/api/v1/firma/docuseal` con los eventos `form.*` y `submission.completed/expired/archived`;
* certificado digital de la sociedad y firma de Carlos subidos por el propietario.

**Lo que DocuSeal no permite en la nube:** enviar desde `info@clarto.es` (el correo de clarto.es está en Hostinger y
solo conecta Gmail o Microsoft; el panel pone `reply_to = info@clarto.es`), dominio propio (solo con **plan anual**:
dominio en la consola + CNAME en Hostinger) y marca blanca total (solo con DocuSeal instalado en vuestro servidor).

La clave de API **va con el usuario**, no con la cuenta: la de *Equipos → CLARTO → Clave API* es la del usuario
principal y crea los envíos en la cuenta principal. La buena es la del usuario `info@clarto.es` (*Consola → API*
entrando con ese usuario). Se comprueba con `clarto:firma-comprobar`: con la clave de CLARTO, los envíos de la cuenta
principal no se ven.

### Firma automática de CLARTO

Con `firma_automatica => true` en `config/clarto.php` (`App\Signing\AutoSign`), el firmante con rol **CLARTO** no
recibe correo y, **en cuanto han firmado todos los demás**, el panel completa su parte en DocuSeal
(`PUT /submitters/{id}` con `completed: true`). Lo hace al recibir el webhook, o al pulsar «Comprobar estado»: no hace
falta nadie. DocuSeal sella el PDF con el certificado de la cuenta y lo anota en el registro de auditoría. Si falla,
la solicitud lo muestra en «Error» y CLARTO puede firmar desde su enlace.

La firma que se estampa: la imagen subida en *Formularios → Firma automática de CLARTO* (PNG con fondo transparente)
o, sin imagen, el nombre del representante (`clarto.empresa.representante`) como firma escrita. **DocuSeal no usa por
sí solo la firma guardada en su panel** (probado el 30/11/2026: la casilla quedó vacía), por eso el panel se la pasa.

### Seguimiento desde el panel

**Lista *Firmas*** (el menú lleva un contador de las pendientes): cada envío con **con quién** es (colaborador, o
propietario e inmueble), su **estado** (enviada, en curso, completada, rechazada, caducada, anulada, error), **cada
parte** en orden de firma con su estado y hora de firma, **quién falta y desde cuándo** (en rojo pasados 3 días),
fechas de envío y de firma, y el **PDF firmado** para descargar. Filtros: **solo pendientes**, estado, **formulario**
y **colaborador**.

**Detalle de un envío**: estado y fechas de cada firmante (enviado, visto, firmado o rechazado, con el **motivo del
rechazo**), código por SMS, **caducidad**, **recordatorios automáticos** de DocuSeal (a los 2 y 5 días del envío,
`firma.docuseal.reminder_days`; solo se muestran), a qué envío **corrige**, datos enviados, documentos (PDF enviado,
PDF firmado y registro de auditoría), SMS y estos botones. Todo se hace desde aquí, **sin entrar en DocuSeal**:
* **«Comprobar estado»**: lo trae de DocuSeal en el momento;
* **«Firmantes»**, mientras falte alguien:
  - **mandar un recordatorio** (otra vez el correo de firma, con la opción **«Sin el código por SMS»** si no le llega);
  - **corregir el correo o el móvil** y reenviárselo (con móvil nuevo, DocuSeal también le manda el enlace por SMS);
  - **ver el enlace de firma** para copiarlo y mandarlo por WhatsApp (es personal: quien lo abre firma en su nombre);
* **«SMS»**: el enlace o un recordatorio por nuestro SMS;
* **«Firmar ahora por CLARTO»**, cuando solo falta CLARTO: firma desde el panel aunque la firma automática esté apagada
  (con la imagen subida o el nombre del representante);
* **«Fecha de caducidad»**: fijarla, ampliarla o quitarla (DocuSeal la aplica; al pasar, queda «Caducada»);
* **«Corregir y volver a enviar»**: anula este envío y abre uno nuevo con los mismos datos y firmantes para corregir;
  hay que verlo en **vista previa** antes de enviarlo, y el nuevo dice a cuál corrige;
* **«Cancelar el envío»**: DocuSeal archiva la solicitud, los enlaces dejan de funcionar y queda «Anulada»;
* **«Descargar»**: PDF enviado, PDF firmado y registro de auditoría.

**Ficha del colaborador**: pestaña **«Firmas»** con sus envíos, quién falta y el PDF firmado y el registro de
auditoría para descargar (quedan guardados con la solicitud, en el disco privado).

**Avisos al equipo** (campana y correo a los administradores de la empresa, `App\Signing\SignatureNotice`): cuando
firma alguien, rechaza (con el motivo), se completa, caduca, o falla algo (un SMS nuestro, la firma automática de
CLARTO, la invitación al colaborador). Los avisos salen de la conciliación (webhook, «Comprobar estado» o la
comprobación cada 15 minutos), así que no se repiten.

**Inicio («Resumen»)**: tarjeta **«Firmas pendientes»** con cada documento abierto, quién falta y desde cuándo, y el
enlace al seguimiento (solo administradores, como el resto de la firma).

**Lo que el webhook no trae y cómo se cubre.** DocuSeal avisa de visto, empezado, firmado, rechazado, completado,
caducado y archivado, pero **no** de un correo rebotado ni de un SMS que no llega (solo dice que los envió), y si el
panel está caído cuando llega un aviso, sus reintentos tienen un límite. Por eso **`clarto:firma-conciliar` repasa
cada 15 minutos** las solicitudes abiertas con DocuSeal: recupera lo perdido, recoge las caducidades y dispara la
firma automática de CLARTO si se perdió el aviso del colaborador. Para el correo o el SMS que no llega, el remedio es
«Reenviar el correo de firma» (sin código si hace falta).

**Caducidad:** por defecto los envíos no caducan. Se puede poner una fecha al enviar (campo «Caduca») o después desde
el detalle; DocuSeal los marca caducados y el panel lo recoge y avisa.

### Antes de la primera firma real (decisiones tuyas)

1. ~~Datos de CLARTO SOLUTIONS, S.L.~~: **puestos** en `config/clarto.php` (modelo 036 del 27/11/2026, administrador
   único, Valencia). Queda el **Registro Mercantil**, opcional, cuando la sociedad esté inscrita, y el NIF definitivo
   cuando lo dé Hacienda.
2. ~~Registro de agentes y Registro Mercantil del colaborador~~: **decidido**, se quedan opcionales.
3. ~~Presentación~~: **decidido**, tu Word con el diseño de marca (versión 2).
4. ~~Quién firma por CLARTO~~: **decidido**, Carlos, automáticamente cuando firma el colaborador.
5. **Activar** la versión 2 de persona física cuando haga falta (la jurídica ya está activa).
6. ~~DPA de DocuSeal~~: **decidido** (30/11/2026), se aplica la política de protección de datos de DocuSeal tal cual,
   sin contrato aparte.

**Pruebas reales del 30/11/2026** (DocuSeal UE producción, colaborador ficticio, Carlos como firmante):
1. v1 desde la cuenta principal: correo, SMS con el código y su verificación, y firma del colaborador; CLARTO no llegó
   a firmar.
2. v2 (tu Word) desde la cuenta CLARTO: las dos firmas, código verificado, «Completada» y PDF firmado y auditoría
   guardados por el panel.
3. v2 con CLARTO firmando por API: completada y guardada sola; la casilla de firma quedó vacía porque no se pasó la
   firma (de ahí la imagen o el nombre escrito de la firma automática).

## Variables del servidor

| Variable | Por defecto | Uso |
|---|---|---|
| `FIRMA_DRIVER` | `simulado` | `docuseal` para envíos reales |
| `FIRMA_DISK` | `local` | disco privado de PDFs |
| `DOCUSEAL_ENVIRONMENT` | `sandbox` | `sandbox` (api.docuseal.com, solo datos ficticios) / `production` (api.docuseal.eu) |
| `DOCUSEAL_API_KEY_SANDBOX` / `_PROD` | — | cabecera `X-Auth-Token` de la cuenta de ese entorno |
| `DOCUSEAL_WEBHOOK_SECRET_SANDBOX` / `_PROD` | — | secreto HMAC del webhook de ese entorno |
| `DOCUSEAL_SEND_EMAIL` | `false` (`true` en el servidor, por `compose.yaml`) | que DocuSeal envíe además el correo con el enlace |
| `DOCUSEAL_DOWNLOAD_HOSTS` | — | hosts extra (separados por comas, con sus subdominios) desde los que descargar PDFs firmados, solo si la cuenta real los sirve desde otro dominio |
| `FIRMA_SMS_DRIVER` | `simulado` | `redtelecom` para SMS reales |
| `REDTELECOM_SMS_URL` | `https://sms.redtelecom.es/Api/rest/message` | API REST del dealer |
| `REDTELECOM_SMS_USER` / `_PASSWORD` | — | HTTP Basic |
| `REDTELECOM_SMS_SENDER` | `CLARTO` | remitente (≤ 11 alfanuméricos) |
| `FIRMA_SMS_ONLY_TEST_DESTINATIONS` | `true` | solo números de prueba |
| `FIRMA_SMS_TEST_DESTINATIONS` | — | lista separada por comas (`34600000000`, sin «+») |

Con `DOCUSEAL_SEND_EMAIL=false` el enlace llega al firmante **solo** por el SMS que se envía desde la solicitud.
Mientras no haya SMS reales, el servidor deja el correo de DocuSeal activado (`true` en `compose.yaml`).

## Activar la firma real: pasos para el propietario

Usa las mismas cuentas de DocuSeal que Teleco. Hazlo primero en **pruebas** y después en **producción**. En cada
entorno:

1. **Clave de la API.** Entra en la consola de esa cuenta (pruebas: `console.docuseal.com`, en Test Mode; producción:
   `console.docuseal.eu`), ve a **API** y copia el *Access token*. No lo pegues en ningún chat.
2. **Webhook.** En **Webhooks → New Webhook**:
   - URL: `https://panel.clarto.es/api/v1/firma/docuseal`
   - Eventos: `form.viewed`, `form.started`, `form.completed`, `form.declined`, `submission.completed`,
     `submission.expired`, `submission.archived`
   - En **Security → HMAC**, copia el secreto (`whsec_…`).

   El webhook de Teleco se queda como está.
3. **Guardar en el servidor.** Por SSH, en `/srv/clarto-staging/pwb/deploy/clarto-staging`:

   ```
   sudo bash scripts/set-docuseal.sh pruebas      # o: produccion
   ```

   Te pide la clave y el secreto sin mostrarlos, elige ese entorno y comprueba la conexión. Las firmas reales siguen
   **desactivadas**.
4. **Plantillas.** El acuerdo de colaboración (origen «Documento generado en el panel») **no necesita plantilla en
   DocuSeal**: basta con activarlo en *Formularios*. Para un formulario con origen «Plantilla de DocuSeal», crea en
   DocuSeal (carpeta «CLARTO Inmobiliaria») la plantilla de cada documento, con los roles
   «Propietario» y «Agencia» y los nombres de campo del formulario. Después, en el panel, ve a **Formularios →
   Nueva versión** y pon el id de la plantilla en el campo del entorno. Vuelve a comprobar:

   ```
   sudo bash scripts/set-docuseal.sh --test
   ```

5. **Activar.** Ejecuta `sudo bash scripts/set-docuseal.sh --activar`. Para volver a simular, usa `--desactivar`;
   para borrar las claves, `--off`.

En **pruebas**, el panel solo deja enviar a correos ficticios (`…@example.com` o un alias `+test`) y a los móviles de
prueba. Prueba completa: envía, firma, mira que la solicitud pase a «Completada» y que se guarden el PDF firmado y el
registro de auditoría. Así se cierra lo que sigue **sin verificar** con la cuenta real: forma exacta de los eventos,
`phone_verified`, hosts de descarga y si el plan incluye `audit_log_url`. Si la descarga falla por el host, añádelo
con `DOCUSEAL_DOWNLOAD_HOSTS` en `.env`.

Antes de **producción** (decisiones tuyas):
- protección de datos: se aplica la política de DocuSeal tal cual (decidido el 30/11/2026);
- marca y remitente del correo en la consola UE;
- plazo de caducidad de cada documento, copia al firmante al completar y retención en DocuSeal;
- los textos **definitivos y aprobados** de cada documento. Las plantillas de firma **avanzada** llevan «Verify ID» en
  modo AES y solo existen en la nube UE.

Cambiar de entorno con el script desactiva las firmas reales hasta el siguiente `--activar`. Las solicitudes enviadas
en el otro entorno dejan de actualizarse desde el panel, así que termina o anula las de pruebas antes de pasar a
producción.

**SMS del dealer (Red Telecom)**
1. Credenciales API (usuario y contraseña) → `REDTELECOM_SMS_USER` / `REDTELECOM_SMS_PASSWORD` — **no acreditadas**.
2. Alta de la IP del servidor (57.129.192.99) en la lista de IPs permitidas del proveedor — **no hecha**.
3. Remitente alfanumérico autorizado («CLARTO») y saldo de créditos.
4. Números de prueba → `FIRMA_SMS_TEST_DESTINATIONS`; solo cuando el owner lo decida,
   `FIRMA_SMS_ONLY_TEST_DESTINATIONS=false`.
5. Opcional: URL de acuse (DLR, `dlr-url` con `%i`/`%d`/`%s`) — no implementada; hoy se guarda «aceptado» y el id.

**Despliegue (orquestador)**: migraciones `2026_11_21_000008` y `2026_12_21_000001` (datos de contrato del
colaborador, `collaborator_id` en las solicitudes y las dos versiones del acuerdo de colaboración en borrador; sin
módulos tocados), el fichero nuevo `config/clarto.php`, los
tres ficheros de módulos tocados por la primera (parche) y las variables anteriores. Nada de lo anterior cambia el código.
