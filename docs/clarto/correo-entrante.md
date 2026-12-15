# Correo entrante (info@clarto.es)

Módulo CLARTO «Correo entrante» (`clarto-correo`, rama `feat/correo-entrante`). Lee el buzón general por IMAP,
**solo lectura**, guarda una copia de cada correo y lo reparte según lo que sea. Nunca responde solo, nunca reenvía fuera
y nunca marca como leído, mueve ni borra nada en el buzón real. Las respuestas las escribe una persona del equipo
con «Responder» (ver abajo).

## Qué hace con cada correo

1. **Lectura** — `clarto:correo-sondear` (programado cada minuto; respeta el intervalo del panel). Abre la bandeja con
   `EXAMINE` (sesión de solo lectura) y descarga con `BODY.PEEK[]`; el cliente (`App\InboundMail\ImapMailbox`) solo
   puede enviar órdenes de una lista blanca (sin `STORE`, `MOVE`, `EXPUNGE`, `SELECT`…). Cursor UIDVALIDITY + último UID;
   idempotente por Message-ID. **La primera lectura empieza en el correo más reciente**: no importa el histórico.
   Si el servidor cambia UIDVALIDITY, relee desde la última lectura sin duplicar.
2. **Copia** — cabeceras, texto, HTML saneado (sin scripts, eventos ni imágenes remotas) cifrados en la base de datos;
   adjuntos (hasta 20 MB cada uno) en el disco privado. Conservación: 730 días por defecto (24 meses, como la política
   de privacidad), publicidad y automáticos 30 días.
3. **Clasificación determinista primero** (la primera señal que aparezca decide; dos categorías distintas al mismo
   nivel = conflicto → revisión):
   - *hilo*: `In-Reply-To`/`References` apuntan a un correo nuestro (`<clarto-com-{id}@…>` de cualquier comunicación,
     `<clarto-val-VAL-…>` de los informes de valoración — ahora se sellan al enviarse);
   - *referencia*: `SOL-AAAA-NNNNNN` o `VAL-NNNNNN` del equipo en asunto o texto;
   - *regla*: correcciones del equipo convertidas en regla de remitente o de dominio;
   - *remitente*: colaborador (con solicitudes enviadas → solicitud), contacto/propietario de la empresa, solicitante de
     una valoración (contacto GHL que entró por la web);
   - *cabeceras*: `List-Unsubscribe`, `Precedence: bulk`, marca de spam → publicidad.
4. **IA solo para el resto, con modelos gratuitos de OpenRouter** (decisión del propietario: es una tarea sencilla).
   Se envían **solo el asunto y un extracto breve** sin la parte citada y con correos, enlaces, teléfonos, IBAN,
   DNI/NIE/CIF y números largos sustituidos. Nunca adjuntos. Respuesta JSON: categoría, área y confianza; por debajo de
   0,7 → revisión. Si dice «cliente/propietario/solicitud/colaborador» sin que exista el expediente → revisión.
   - Modelo propio del correo (Ajustes → «Modelo de IA (gratuito)», lista de modelos gratuitos); por defecto
     `google/gemma-4-26b-a4b-it:free` (`MAIL_IN_IA_MODELO`). Si el modelo deja de ser gratuito o desaparece, se usa
     `openrouter/free` (el enrutador gratuito). **Nunca** el modelo de pago de respaldo.
   - Límite de uso (429): `AiClient` reintenta con espera (10 s y 25 s); si sigue, la IA descansa 10 minutos
     (`MAIL_IN_IA_PAUSA`) y esos correos quedan en «Pendiente de revisar» con «La IA no respondió». Cada lectura
     reintenta solos hasta 10 de ellos (los de los últimos 3 días); el equipo puede clasificarlos a mano antes.
   - La llamada pasa por la interfaz `App\InboundMail\MailClassifier` (`OpenRouterMailClassifier`). Otro proveedor
     (p. ej. un modelo gratuito de OpenCode) = otra clase en `MAIL_IN_CLASIFICADOR`, sin tocar nada más.
5. **GHL**: este módulo no crea ni actualiza nada en GoHighLevel. Colaboradores y solicitudes de inmuebles viven solo
   en el panel (decisión del propietario); GHL es solo para la captación de propietarios (valoraciones).
6. **Reparto**

| Categoría | Destino |
|---|---|
| Respuesta a solicitud de inmueble | Servicio de Solicitudes (`SearchRequests::inboundMail`, forzado al equipo del buzón): vinculada, o a «Respuestas por vincular» |
| Propietario / valoración, Cliente con expediente | Cronología de comunicaciones del contacto (y de la valoración) |
| Consulta nueva (inmobiliaria, alquiler, gestoría, mercantil, extranjería, fiscal, otros), Colaborador sin solicitud, Proveedor/factura, Administración/notificación oficial, Otros | «Entrada» con tarea TARMIO al responsable del área (solo categoría, área y número; ni remitente ni asunto) |
| Publicidad / spam | Archivo del panel |
| Acuses de lectura/entrega, rebotes, respuestas automáticas (`Auto-Submitted`, `multipart/report`, MAILER-DAEMON, asuntos típicos) | Archivo; nunca cuentan como respuesta (en una solicitud quedan como «acuse») |
| Confianza baja o señales contradictorias | «Pendiente de revisar» con la categoría sugerida |

El endpoint HTTP `POST /api/v1/solicitudes/correo-entrante` sigue funcionando; ambos caminos usan la misma clave de
idempotencia, así que un correo que llegue por los dos se registra una vez.

## Pantallas (Venta y alquiler → Correo entrante)

- **Pendiente de revisar**: «Confirmar» la sugerencia o «Clasificar» (categoría, área, contacto). La corrección puede
  recordarse para el remitente o para todo su dominio (no para dominios públicos como gmail.com).
- **Entrada**: consultas y avisos por área; «Atendido» al terminar; «Reclasificar».
- **Enrutados** y **Archivo**: historial; desde el archivo se puede reclasificar.
- **Asignados a mí**: los correos que alguien te ha asignado, en cualquier estado.
- **Actualizar ahora** (cabecera, cualquiera con acceso a la bandeja): `InboundMails::poll(force: true)` en el momento,
  sin esperar al intervalo; si ya hay una lectura en curso (bloqueo `clarto:correo-sondeo`), lo dice y no lee dos veces.
- **Ajustes** (administradores): leer el buzón sí/no (solo una empresa), intervalo, IA sí/no, responsable de cada área
  (usuario de TARMIO), días de conservación, «Probar conexión», «Leer ahora».

## Resumen (página de inicio)

Tras las tarjetas del Resumen aparecen la tarjeta **Correos pendientes** (lleva a la bandeja) y la lista **Correo
pendiente de responder**: «Entrada» y «Pendiente de revisar» sin respuesta enviada, las asignadas a quien mira y, si ve
toda la bandeja, también las sin asignar. De cada una: remitente, asunto, fecha y a quién está asignada, con «Ver»,
«Responder» y «Asignar» ahí mismo. Solo personal de esa empresa; los colaboradores y otras empresas no lo ven. El
Resumen es del módulo real-estate-application: se añade con un render hook desde `ClartoInboundMailServiceProvider`.

## Responder y asignar

- **Responder** (en cada correo con remitente que no sea automático): editor de texto tipo Word (negrita, cursiva,
  subrayado, títulos, listas, enlaces, citas y tablas) con el **pie de correo** ya puesto al final, que se puede
  cambiar en cada respuesta. Se envía por el
  **Correo saliente** del panel (Ajustes de plataforma → Correo saliente: info@clarto.es por SMTP de Hostinger).
  Asunto «Re: …», el original citado debajo, `In-Reply-To`/`References` al correo recibido y `Message-ID`
  `<clarto-com-{id}@…>`. Queda registrada como comunicación de ese correo (se ve en «Ver», con autor, fecha y estado)
  y, si el remitente es un contacto de la empresa, en su cronología. Si el SMTP falla, se avisa y queda «error».
  El correo sale en HTML (el contenido del editor, saneado) y con su versión en texto plano.
- **Pie de correo** (16/12/2026): **visual**, con el logotipo de CLARTO SOLUTIONS (`public/brand/clarto-solutions-correo.png`,
  enlazado desde el panel), barra naranja y colores v2.0. No va en el editor (su saneado quitaría imagen y estilos):
  se **añade al enviar** respuestas, correos nuevos y reenvíos, en HTML y en texto, y se ve plegado bajo el editor
  («Pie de correo (se añade al enviar)»). Lleva el nombre de la persona, su **línea personal** opcional (cargo, móvil:
  lo único que se guarda por persona, botón «Pie de correo») y el bloque de empresa de `config/clarto.php`
  (`pie_correo`, `empresa.telefono`/`correo`). Los administradores pueden editar la línea de cualquiera del equipo.
  Los pies guardados antes en HTML (solo datos de empresa) cuentan como sin línea. Ver [identidad-v2.md](identidad-v2.md).
- **Imágenes de los correos recibidos** (16/12/2026): las incrustadas («cid:», el logo del pie de muchos remitentes)
  se guardan con su Content-ID y el visor las pone en su sitio; las de la web se conservan y se cargan (sin
  `Referer`), salvo en publicidad y automáticos. Los píxeles de seguimiento de 1×1 se quitan al guardar. Los correos
  recibidos antes de este cambio no recuperan las imágenes que ya se quitaron.
- Cuando el cliente contesta a esa respuesta, el hilo la reconoce: misma categoría y área, y vuelve a quien tenía el
  correo asignado (con aviso).
- **Asignar / Reasignar**: a cualquier persona del **personal de esa empresa** (nunca colaboradores ni otra empresa),
  con una nota opcional. Esa persona recibe un correo y un aviso en la campana del panel (solo número, categoría, área
  y la nota: ni remitente ni asunto), la tarea TARMIO de la «Entrada» pasa a ella, y ve el correo en **Asignados a mí**
  con su texto y adjuntos aunque no tenga `correo.ver` ni `correo.contenido`. Puede responderlo, marcarlo «Atendido»
  o pasarlo a otra persona. Si deja el equipo, pierde el acceso.

## Permisos

Solo personal de la empresa (los colaboradores nunca). Ven la bandeja: super administradores, administradores del
equipo y quien tenga `correo.ver` en ese equipo. Cuerpos y adjuntos: administradores y `correo.contenido`, y quien
tenga ese correo asignado (solo ese). Responder: quien puede leerlo. Asignar: quien ve la bandeja y quien lo tiene asignado. Otra
empresa no ve nada (página, consulta y descarga de adjuntos filtradas por equipo).

## Lo que tiene que hacer el propietario

1. Desplegar (orquestador) Liberu `feat/correo-entrante` y el bundle PWB `feat/correo-entrante` (añade `MAIL_IN_*`).
2. En el servidor, con la contraseña de info@ (se teclea oculta, nunca se muestra):

   ```
   scripts/set-imap.sh info@clarto.es
   ```

   (opcional `imap.hostinger.com 993`; comprobar con `scripts/set-imap.sh --test`).
3. En el panel: Correo entrante → Ajustes → activar «Leer el buzón», indicar los responsables de cada área y guardar.
4. La IA usa la clave de OpenRouter ya configurada en Inteligencia artificial y un modelo gratuito; se puede apagar o
   cambiar de modelo en los ajustes del correo.

## Pruebas

`php artisan clarto:correo-prueba` (buzón IMAP falso en un par de sockets — el cliente real habla con él —, IA falsa,
TARMIO simulado, datos ficticios, todo se deshace): 36 comprobaciones — respuesta a solicitud vinculada, respuesta a
valoración en la cronología, consulta nueva a «Entrada» con tarea TARMIO, publicidad archivada sin IA, ambiguo a
revisión, corrección → regla de dominio, relectura idempotente, buzón nunca modificado, respuesta automática ignorada,
modelo gratuito propio, modelo retirado → enrutador gratuito, 429 → reintentos, pausa sin modelo de pago y
reclasificación posterior, ninguna llamada a GHL con GHL configurado, otra empresa sin acceso, permisos ver/contenido,
pantallas, HTML saneado, conservación.

## Límites conocidos

- No consulta GHL en vivo por cada correo: el «contacto GHL» se reconoce por las valoraciones recibidas de la web.
- Un buzón y una carpeta (`MAIL_IN_FOLDER`, INBOX); 50 correos por lectura (`MAIL_IN_LOTE`).
- Completar en TARMIO la tarea de una entrada no la marca «Atendido» (TARMIO no se lee de vuelta).
