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
- El correo sale por el buzón del panel y el WhatsApp por la **línea de la empresa (WAHA)**, la misma de
  «Conversaciones». Los dos quedan en el registro de Comunicaciones con origen `informe-semanal` (sin contacto de
  cliente).
- **Si un socio contesta por WhatsApp**, su mensaje no va a «WhatsApp por vincular» ni a GoHighLevel (el conector
  pregunta a Liberu y los socios cuentan como excluidos, igual que los colaboradores). Se guarda en Comunicaciones con
  origen `informe-semanal`, en sus novedades de esa semana, y el panel común lo enseña: columna «WhatsApp recibidos» y
  botón *Ver*. Con *Rellenar por WhatsApp* encendido, además, el panel le contesta y le pregunta los seis pasos
  (ver «Por WhatsApp»).
- Si un canal falla, el otro sale igual y la pantalla dice qué pasó con cada uno (sin correo, sin número, módulo
  WhatsApp desactivado, línea desconectada…). Con el módulo WhatsApp desactivado solo sale el correo.

## El formulario del socio

Pasos, cada uno con una ayuda breve y un ejemplo:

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
lo prepare esa semana usa estas acciones y su nombre figura en las aclaraciones que pide). Tres vistas y botones para cambiar de semana:

- **1. Envíos**: socio, área, estado (sin empezar, borrador, enviado, fuera de plazo), fecha de envío, último
  recordatorio y aclaraciones. Acciones: *Ver*, *Recordar* (a una persona), *Reenviar el recordatorio a quien
  falta* y *Pedir aclaración* (eliges el punto concreto y escribes la pregunta; le llega por correo y WhatsApp con
  el enlace).
- **2. Informe**: *Generar borrador desde las novedades* crea:
  - resumen general (3 o 4 líneas con cifras, para reescribir);
  - un apartado por área con lo enviado y las aclaraciones respondidas (y quién no ha enviado);
  - la lista de decisiones para el jueves, con su propuesta;
  - el seguimiento de los acuerdos de la semana anterior (qué, quién, para cuándo, estado), más los acuerdos más
    antiguos que sigan abiertos.

  Antes de generarlo, actualiza el estado de esos acuerdos en el apartado 3. Todo el texto se puede editar.
  *Enviar a los socios* (por correo, con el informe en el propio correo, a todos los socios y,
  si se ha elegido, a quien coordina; aviso por WhatsApp). Generar de nuevo y enviar piden confirmación.
- **Descargar PDF** (cabecera, las tres vistas): selector Castellano / English / Türkçe (por defecto el idioma del usuario),
  PDF con `BrandPdf` + `ReportChrome::header`; en inglés o turco, traducción con la IA gratuita (`WeeklyReports::translateReport`,
  un intento, nunca el modelo de pago, guardada 2 semanas en caché) y aviso en el PDF, solo con el interruptor «Pulir y ordenar con la IA gratuita»
  (`whatsapp_ai`) encendido (decisión del propietario); apagado o sin IA, original en castellano y aviso (también en el selector).
- **3. Acuerdos del jueves**: qué, quién y para cuándo.

## IA

En el informe del martes no se usa: el borrador se arma con las propias novedades y quien prepara el informe
reescribe el resumen. (Solo la conversación por WhatsApp puede usar la IA gratuita del panel, y es opcional.) La IA local
medida en este VPS (ver la medición de «Preguntar a CLARTO») tarda entre 24 y 94 segundos por respuesta y se inventa
cosas; un resumen de socios mal hecho es peor que ninguno. Si más adelante hay un modelo local más rápido, se puede
añadir un botón «Proponer resumen» que rellene solo el apartado 1.

## Límites conocidos

- El PDF es de texto (`App\Signing\SimplePdf`, el mismo de las vistas previas de firma), con la cabecera de la
  identidad v2.0 (logotipo y filete) pero sin tablas.
- El correo lleva el informe en el texto, no como adjunto (`Communications::send` no adjunta archivos).
- «Generar borrador» y «Enviar a los socios» piden confirmación con el diálogo del navegador: en esta página, las
  ventanas de Filament de los botones del pie del formulario no llegan a pintarse.
- Una semana es la que empieza el lunes (hora de Madrid).

## Técnico

- Migración `2026_12_18_000001`: `clarto_weekly_settings` (por empresa), `clarto_weekly_updates` (una fila por socio y
  semana), `clarto_weekly_reports`, `clarto_weekly_agreements`. La semana se guarda como texto `Y-m-d` (su lunes).
- `App\WeeklyReport\WeeklyReports`: recordatorio (`remind`, `runScheduled`), aclaraciones, borrador (`draft`), PDF y
  envío. Usa `App\Communications\Communications::send` para los dos canales.
- Páginas: `WeeklyUpdateForm` (`informe-semanal/mis-novedades`), `WeeklyReportPage` (`informe-semanal`),
  `WeeklyReportSettingsPage` (`informe-semanal/ajustes`). Registradas por `ClartoWeeklyReportServiceProvider` (no se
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
