# Informe semanal de socios

Circuito semanal entre socios (rama `feat/informe-semanal`):

| Día | Qué pasa | Dónde |
|---|---|---|
| Lunes | Sale el recordatorio a cada socio, **por correo y por WhatsApp a la vez**, con el enlace directo a su formulario de esa semana. Límite de entrega: 14:00. | Automático (programador de Laravel) |
| Lunes | Cada socio rellena «Mis novedades de la semana»: seis pasos guiados (del 0 al 5) y vista previa. | Organización → Mis novedades de la semana |
| Martes | En un panel común que ven todos los socios: quién ha enviado y quién no, reenviar el recordatorio, pedir aclaraciones, generar el informe, editarlo, descargarlo en PDF y enviarlo a los socios. Lo prepara cualquier socio (no hay coordinador fijo). | Organización → Informe semanal de socios |
| Jueves | Se apuntan los acuerdos de la reunión (qué, quién, para cuándo). Aparecen solos en el informe de la semana siguiente. | Informe semanal de socios → 3. Acuerdos del jueves |

## Antes de usarlo: ajustes

**Nadie es socio hasta que lo decides tú.** Como administrador: *Informe semanal de socios → Ajustes del informe
semanal*:

1. **Socios**: elige cada persona, su área (Comercial, Alquileres, Gestoría…), su WhatsApp y su **idioma**
   (castellano, English o Türkçe; vacío = el de su perfil). Sin WhatsApp, solo le llega el correo. Ver «Idiomas».
2. **Quién coordina** (opcional): de momento no hay coordinador fijo, así que se deja vacío y el panel del
   informe lo ven y lo usan todos los socios (y los administradores). Si algún día se elige a alguien que no es
   socio, también tendrá acceso y recibirá el informe.
3. **Recordatorio del lunes**: día (lunes por defecto), hora (09:00) y hora límite (14:00).
4. **Enviar el recordatorio automáticamente**: viene **apagado**. Mientras esté apagado no sale nada solo; el
   cualquier socio puede enviarlo a mano desde «1. Envíos».
5. **Rellenar por WhatsApp** (opcional, los dos vienen **apagados**): *Rellenar las novedades por WhatsApp* y, una vez
   encendido, *Pulir y ordenar con la IA gratuita*, y *Probar solo con* (opcional): si eliges socios, el WhatsApp y la IA
   solo funcionan para ellos; los demás reciben el recordatorio de siempre y siguen con el formulario. Ver «Por
   WhatsApp» más abajo.

## Lunes: el recordatorio

- El programador lo comprueba cada cinco minutos y lo envía **una sola vez por semana**, el día y desde la hora
  configurados (si el servidor estaba parado a esa hora, sale al arrancar, si sigue siendo ese día).
- Solo se envía a los socios que aún no han enviado sus novedades.
- El correo sale por el buzón del panel y el WhatsApp por la **línea de la empresa (WAHA)**, la misma que
  usa el panel. Los dos quedan en el registro de Comunicaciones con origen `informe-semanal` (sin contacto de
  cliente).
- **Si un socio contesta por WhatsApp**, su mensaje no va a GoHighLevel (el conector
  pregunta a Liberu y los socios cuentan como excluidos, igual que los colaboradores). Se guarda en Comunicaciones con
  origen `informe-semanal`, en sus novedades de esa semana, y el panel común lo enseña: columna «WhatsApp recibidos» y
  botón *Ver*. Con *Rellenar por WhatsApp* encendido, además, el panel le contesta y le pregunta los seis pasos
  (ver «Por WhatsApp»).
- Si un canal falla, el otro sale igual y la pantalla dice qué pasó con cada uno (sin correo, sin número, módulo
  WhatsApp desactivado, línea desconectada…). Con el módulo WhatsApp desactivado solo sale el correo.

## El formulario del socio

Pasos, cada uno en un **desplegable numerado** con una ayuda breve y un ejemplo (antes era un asistente con una barra de
pasos que se desplazaba de lado). Se abre el primero y los que ya tienen algo; los demás se abren con un clic:

0. **Pendientes de la semana anterior**: cómo va lo que quedó abierto. Encima se ve lo que tenía (sus tareas en curso
   del último envío y sus acuerdos del jueves abiertos).
1. **Trabajos previstos esta semana**: lo que va a hacer esta semana (una cosa por línea). Los informes anteriores al
   1/12/2026 tenían aquí «Hecho esta semana» y lo siguen enseñando.
2. **En curso**, con fecha prevista.
3. **Bloqueos o necesidades**: qué y de quién.
4. **Decisiones para el jueves**, con propuesta.
5. **Datos clave** (opcional).
6. **Vista previa** y «Enviar mis novedades».

Se puede **guardar como borrador** en cualquier momento. Lo enviado después de la hora límite sale marcado «fuera de
plazo». Después de enviar se puede corregir y volver a enviar. Si otro socio pide una aclaración, aparece encima
del formulario para responderla.

## Por WhatsApp (opcional)

Con *Rellenar las novedades por WhatsApp* encendido, el recordatorio del lunes invita a contestar «sí» por WhatsApp y
el panel conversa con cada socio desde la línea de la empresa. Solo contesta a los números de los socios; a nadie
más. Para probarlo con una persona, elígela en *Probar solo con*: el resto ni recibe la invitación ni respuestas.

1. Pregunta los seis pasos uno a uno (del 0 al 5); cada respuesta se guarda al momento como **borrador del mismo formulario**
   (se puede seguir en el panel).
2. Al acabar, ordena lo escrito en listas. Con *Pulir y ordenar con la IA gratuita* encendido, lo hace el modelo de
   redacción de «Ajustes de IA» (una sola petición por ronda, como mucho 30 s, **nunca un modelo de pago**, sin el
   nombre del socio). Sin IA, o si falla, tarda o no hay cuota, lo hace con reglas: una cosa por línea o «;», fechas
   como «12/12», «el viernes», «el lunes que viene», «mañana», «fin de mes», y «propongo…» como propuesta.
3. Pregunta lo que falte. Primero, los pendientes que no cuadran con nada de lo que tenía: «¿Es algo nuevo de esta
   semana?» («esta semana» lo pasa a Trabajos previstos, «en curso» a En curso, «no» lo deja). Si no tenía nada
   abierto, no hay con qué comparar y no pregunta. Después, la fecha de lo que está en curso, de quién depende un
   bloqueo y la propuesta de una decisión.
4. Enseña el resumen (el mismo texto que el panel) y **solo lo envía con su «sí»**.

Palabras que entiende: «atrás», «cambiar N» (rehacer un paso), «borrador», «original» (su texto sin pulir), «sin ia»,
«parar» (lo deja para el formulario; «empezar» vuelve), «ayuda». Si ya las envió, se lo dice y «cambiar» empieza
de nuevo. Si las envía desde el panel a mitad de conversación, el WhatsApp no las pisa.

Además, por WhatsApp y en cualquier momento (sin perder el paso en el que iba):

- **Aviso del plazo:** dos horas antes de la hora límite, un WhatsApp a quien aún no ha enviado («Te quedan menos de 2
  horas…», o «ibas por el paso N»). Una vez por socio y semana, solo con el recordatorio automático encendido y nunca
  a quien escribió «parar».
- **Aclaraciones del martes:** el WhatsApp de la aclaración le pide contestar ahí mismo. Su respuesta se guarda en la
  aclaración (como si la escribiera en el formulario) y, si tiene otra pendiente, se la recuerda.
- **«informe»:** el resumen del informe de la semana ya enviado y el enlace al panel. Si aún no se ha enviado, dice
  cuántos socios han enviado y quién falta (lo mismo que ve cualquier socio en el panel) y pasa el último enviado.
- **«mis acuerdos»:** sus acuerdos del jueves sin terminar, con fecha y estado.
- **«acuerdo: qué, quién, para cuándo»:** apunta un acuerdo del jueves, como en «3. Acuerdos del jueves». Si falta
  quién, da la lista numerada de personas; si falta la fecha, la pregunta («sin fecha» vale). Solo se guarda con su
  «sí»; «cancelar» lo deja.

Todo queda en Comunicaciones (origen `informe-semanal`) y en sus novedades de la semana. Funciona en la cola de
Laravel (el worker), nunca dentro del webhook de WAHA. Más de 30 mensajes de un socio en una hora no se contestan.

**Privacidad de la IA gratuita:** los modelos `:free` de OpenRouter pueden guardar lo que se les manda. Por eso va
aparte y apagada, el socio recibe un aviso al empezar y puede escribir «sin ia». Más detalle en
`informe-semanal-whatsapp-agente.md`.

## Idiomas

Cada socio recibe en **su idioma** (castellano, inglés o turco) todo lo que le llega: el aviso del lunes y el de las
dos horas antes, las aclaraciones y el aviso del informe, por WhatsApp y por correo, y la conversación del agente. El
idioma se elige en *Ajustes → Socios → Idioma*; si se deja vacío, es el de su perfil del panel, y si no, castellano.

- **El agente** entiende también las palabras clave en inglés y en turco («yes» / «evet», «nothing» / «yok», «back» /
  «geri», «change 2» / «değiştir 2», «report» / «rapor», «agreement:» / «anlaşma:»…) y las fechas («by Friday», «next
  Monday», «December 31», «cumaya kadar», «yarın», «12 Aralık», «gelecek pazartesi», «ay sonu»…).
- **El informe común va en castellano.** Con la IA gratuita encendida, lo que un socio en inglés o turco confirma
  con su «sí» se guarda traducido al castellano (una petición más, con el mismo límite de 30 s). Su versión queda
  guardada con la conversación y sus mensajes originales, en Comunicaciones; en el panel, *Ver* avisa de que está
  traducido. Sin IA, o si la traducción falla, se guarda tal cual lo escribió.
- **El panel** (formulario, panel común y ajustes) sale en el idioma del perfil de quien lo usa. El informe que se
  genera y se envía sigue en castellano aunque quien lo prepare tenga el panel en otro idioma.
- Los textos en inglés y turco están en `lang/en/informe.php` y `lang/tr/informe.php`. Conviene que una persona que
  hable turco los revise.

## Martes: consolidación

Pantalla *Informe semanal de socios*: un panel común que ven todos los socios (no hay coordinador fijo; quien
lo prepare esa semana usa estas acciones y su nombre figura en las aclaraciones que pide). La cabecera cabe en una
línea (unos 1024 px) sin barra de desplazamiento lateral: un desplegable con las tres vistas, otro *Cambiar de semana*
(anterior, siguiente, esta semana y *Elegir una semana…* con calendario), *Descargar PDF* y un menú «⋮» con *Mis
novedades* (si eres socio) y *Ajustes* (administradores).

- **1. Envíos**: socio (con su área debajo), estado (sin empezar, borrador, enviado, fuera de plazo), fecha de envío y
  aclaraciones. «Último recordatorio» y «WhatsApp recibidos» siguen ahí, ocultas por defecto (se muestran con el botón
  de columnas de la tabla). Acciones de cada fila: *Ver* (icono) y, en *Más acciones*, *Recordar* (a una persona) y
  *Pedir aclaración* (eliges el punto concreto y escribes la pregunta; le llega por correo y WhatsApp con el enlace).
  Encima, *Reenviar el recordatorio a quien falta*.
- **2. Informe**: dos apartados, los dos editables, que se guardan en el informe:
  1. **Resumen: pendientes, dependencias y lo que se va a hacer**, en viñetas y socio por socio («- Área — Nombre:
     …»): quién ha enviado y quién falta, cuántos acuerdos de la semana anterior están hechos y tres listas:
     *Pendientes* (lo que sigue abierto, lo en curso y los acuerdos del jueves sin terminar), *Dependencias y
     bloqueos (qué y de quién)* y *Lo que se va a hacer*.
  2. **Desarrollo de cada punto**: un apartado por socio con lo que ha contado, las aclaraciones respondidas y sus
     acuerdos del jueves; después quién no ha enviado, la lista de decisiones para el jueves con su propuesta y el
     seguimiento de los acuerdos de la semana anterior (qué, quién, para cuándo, estado), más los más antiguos que
     sigan abiertos.

  *Generar informe con IA* lo redacta con la IA (ver «IA»); *Generar sin IA* lo arma con reglas, a partir de las
  propias novedades. Antes de generarlo, actualiza el estado de los acuerdos en el apartado 3. Generar de nuevo y
  enviar piden confirmación. *Enviar a los socios* (por correo, con los dos apartados en el propio correo, a todos los
  socios y, si se ha elegido, a quien coordina; aviso por WhatsApp).
- **Descargar PDF** (cabecera, las tres vistas): con los dos apartados. **Por defecto en castellano**, sea cual sea el
  idioma del perfil. El selector ofrece también English y Türkçe: traducción automática con la misma IA del informe
  (`WeeklyReports::translateReport`, modelo de redacción de «Ajustes de IA», un intento de como mucho 60 s, nunca el
  modelo de pago, guardada 2 semanas en caché) y aviso «traducido automáticamente» en el PDF. Ya no depende del
  interruptor del agente de WhatsApp (`whatsapp_ai`). Sin IA configurada, o si falla, sale el original en castellano con
  el aviso (también en el selector).
- **3. Acuerdos del jueves**: qué, quién y para cuándo.

## Históricos

*4. Históricos* en el desplegable de vistas (`WeeklyReportHistoryPage`, `informe-semanal/historicos`, fuera del menú
lateral, como los ajustes). Lo ve quien ve el panel común de esa empresa (`WeeklyReportPage::canAccess()`) y solo con
datos de esa empresa (`team_id`). No escribe nada.

- **Lista de semanas** (`WeeklyHistory::weeks`): las que tienen algo guardado (informe, novedades enviadas o acuerdos),
  de la más reciente a la más antigua, con el estado del informe (enviado, borrador, sin informe), la fecha de envío y
  los socios que enviaron. Filtros de la tabla: rango de fechas (cualquier día de la primera y la última semana) y
  socio (quien haya enviado alguna vez, también los que ya no son socios). Una semana con solo filas «sin empezar» no
  sale.
- **Abrir esa semana** (`?semana=`): en solo lectura, el informe guardado, las novedades de cada socio (enviadas o en
  borrador) con sus aclaraciones y los acuerdos del jueves. *Descargar PDF* reutiliza la descarga del panel
  (`WeeklyReportPage::pdfAction`/`pdfResponse`, con su traducción) y solo aparece si esa semana tiene informe guardado:
  aquí no se genera un borrador automático, que crearía filas en una semana pasada. *Abrir en el informe semanal*
  lleva a esa semana del panel para corregirla.
- **Buscador** (`WeeklyHistory::ask`), con las fechas y el socio de los filtros de la lista:
  1. **Búsqueda normal, sin IA** (`search`): las palabras de la pregunta sin tildes, mayúsculas ni palabras vacías
     («¿Quién se encargaba de la web de traslados?» → `encargaba`, `web`, `traslado`) contra cada punto de las
     novedades (y sus aclaraciones respondidas), cada línea de los informes guardados (no si se filtra por socio: son de
     todos) y cada acuerdo, más el nombre del socio. Primero los que tienen más palabras; a igualdad, la semana más
     reciente. Como mucho 25, numerados R1, R2… Se hace en PHP sobre los datos de la empresa (el JSON de las novedades
     se guarda con las tildes escapadas y un `LIKE` no las encontraría); son unos cientos de filas al año.
  2. **IA**: el modelo de redacción de «Ajustes de IA», igual que `aiDraft` (un intento de como mucho 60 s, nunca el
     modelo de pago, sin interruptor propio), recibe la pregunta y esos candidatos enmascarados con
     `WeeklyReports::mask()` (personas como `[[P1]]`, correos y teléfonos como `[[D1]]`) y devuelve
     `{"respuesta", "citas"}`. Se descarta entera si cita (en `citas` o en el texto) un registro que no estaba, una
     persona que no existe, una cifra o fecha que no aparece, o si no cita nada. Si vale, se reponen nombres y datos
     y se muestran los registros citados, en su orden.
  3. Sin IA, si falla o si la respuesta se descarta: los resultados de la búsqueda normal con un aviso que dice por
     qué. Si no hay coincidencias, lo dice; nunca un error.

## Conservación

Las semanas no caducan. Revisado al crear *Históricos*: ningún comando, tarea programada ni job borra filas de
`clarto_weekly_updates`, `clarto_weekly_reports` ni `clarto_weekly_agreements`, y sus `team_id` / `user_id` no tienen
claves foráneas, así que borrar una empresa o un usuario no las arrastra. Lo único que borra es editar *3. Acuerdos del
jueves* de una semana (quitar un acuerdo de la lista y guardar). Aparte, la conservación de valoraciones
(`App\Valuations\Retention`) anonimiza, a los 24 meses, los mensajes sin contacto de cliente enviados a o desde el
teléfono o correo de quien pidió una valoración: si un socio pidiera una valoración con su propio teléfono, también
afectaría a los WhatsApp del informe semanal guardados en Comunicaciones (no a sus novedades, que van en
`clarto_weekly_updates`). No se ha cambiado.

## IA

**Informe del martes** (*Generar informe con IA*, `WeeklyReports::aiDraft`): usa el cliente de IA del panel
(`AiClient`) con el **modelo de redacción de «Ajustes de IA»** (hoy OpenRouter; por defecto
`meta-llama/llama-3.3-70b-instruct:free`). Una sola petición de como mucho 60 s, **nunca el modelo de pago**. No se
contrata ni se activa nada: si no hay clave y modelo de redacción, no se llama a nadie.

- **Qué se le manda:** las novedades enviadas de esa semana, las aclaraciones respondidas y los acuerdos del jueves de
  cada socio, con el área. **Sin nombres**: los socios que han enviado van como «Socio A», «Socio B»… y el resto del
  equipo como «Persona A»…; correos y teléfonos se cambian por `[[D1]]`, `[[D2]]`… Al volver, el panel repone los
  nombres y los datos. No se manda quién falta, ni las decisiones o el seguimiento, que se añaden con reglas.
- **Qué devuelve:** un JSON con pendientes, dependencias (qué y de quién), lo que se va a hacer y el desarrollo de cada
  socio. El panel lo comprueba: forma correcta, todos los socios que enviaron y solo ellos, ninguna etiqueta de
  persona que no exista y **ninguna cifra o fecha que no esté en las novedades** (por ejemplo, «315.000 €» si nadie lo
  dijo). Si algo no cuadra, se descarta entero.
- **Si no hay IA, tarda, no hay cuota o la respuesta no cuadra**, el informe sale igual con reglas, con los mismos dos
  apartados, y un aviso que dice por qué.
- **Traducción del PDF:** la misma IA y la misma protección (nombres como `[[P1]]`, correos y teléfonos como
  `[[D1]]`); si la traducción pierde o inventa una de esas marcas, se descarta.

**Privacidad:** los modelos `:free` de OpenRouter pueden guardar lo que se les manda y usarlo. Por eso no van
nombres, correos ni teléfonos, pero sí el contenido de las novedades (operaciones, importes, fechas). Si eso no es
aceptable para alguna semana, *Generar sin IA* no manda nada fuera.

La conversación por WhatsApp sigue con su propio interruptor (*Pulir y ordenar con la IA gratuita*), aparte.

## Límites conocidos

- El PDF es de texto (`App\Signing\SimplePdf`, el mismo de las vistas previas de firma), con la cabecera de la
  identidad v2.0 (logotipo y filete) pero sin tablas.
- El correo lleva el informe en el texto, no como adjunto (`Communications::send` no adjunta archivos).
- «Generar informe» y «Enviar a los socios» piden confirmación con el diálogo del navegador: en esta página, las
  ventanas de Filament de los botones del pie del formulario no llegan a pintarse.
- Una semana es la que empieza el lunes (hora de Madrid).

## Técnico

- Migración `2026_12_18_000001`: `clarto_weekly_settings` (por empresa), `clarto_weekly_updates` (una fila por socio y
  semana), `clarto_weekly_reports`, `clarto_weekly_agreements`. La semana se guarda como texto `Y-m-d` (su lunes).
- `App\WeeklyReport\WeeklyReports`: recordatorio (`remind`, `runScheduled`), aclaraciones, borrador (`draft`), PDF y
  envío. Usa `App\Communications\Communications::send` para los dos canales.
- Páginas: `WeeklyUpdateForm` (`informe-semanal/mis-novedades`), `WeeklyReportPage` (`informe-semanal`),
  `WeeklyReportSettingsPage` (`informe-semanal/ajustes`), `WeeklyReportHistoryPage` (`informe-semanal/historicos`,
  con `App\WeeklyReport\WeeklyHistory`). Registradas por `ClartoWeeklyReportServiceProvider` (no se
  toca ningún módulo).
- Por WhatsApp: migración `2026_12_19_000001` (`whatsapp_agent`, `whatsapp_ai` y `whatsapp_only` en los ajustes, `chat` con el estado de
  la conversación en cada novedad). `App\WeeklyReport\WeeklyChat` (máquina de estados, reglas, fechas y validación de la
  IA) y `WeeklyChatJob` (cola, tras el commit del webhook; 80 s y 3 intentos). Respuestas con clave de idempotencia
  por mensaje recibido: un reintento no envía dos veces. `AiClient::complete(..., timeout:)`: con tiempo máximo hace un
  solo intento.
- Programador: tarea `clarto-informe-semanal`, cada cinco minutos, `onOneServer`, y `clarto-informe-semanal-plazo`
  (aviso por WhatsApp dos horas antes de la hora límite, `WeeklyChat::remindBeforeDeadline`; una vez por socio y semana
  por su clave de idempotencia).
- Textos: `lang/es/informe.php`, `lang/en/informe.php` y `lang/tr/informe.php` con las mismas claves (la prueba lo comprueba).
  Idioma de cada socio: `WeeklySettings::language()` (Ajustes → su perfil → castellano).
- Prueba: `php artisan clarto:informe-semanal-prueba` (empresa y socios ficticios, correo en memoria, WAHA y OpenRouter
  simulados con `Http::fake`, base de datos revertida).
