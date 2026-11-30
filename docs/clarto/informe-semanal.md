# Informe semanal de socios

Circuito semanal entre socios (rama `feat/informe-semanal`):

| Día | Qué pasa | Dónde |
|---|---|---|
| Lunes | Sale el recordatorio a cada socio, **por correo y por WhatsApp a la vez**, con el enlace directo a su formulario de esa semana. Límite de entrega: 14:00. | Automático (programador de Laravel) |
| Lunes | Cada socio rellena «Mis novedades de la semana»: cinco pasos guiados y vista previa. | Organización → Mis novedades de la semana |
| Martes | En un panel común que ven todos los socios: quién ha enviado y quién no, reenviar el recordatorio, pedir aclaraciones, generar el informe, editarlo, descargarlo en PDF y enviarlo a los socios. Lo prepara cualquier socio (no hay coordinador fijo). | Organización → Informe semanal de socios |
| Jueves | Se apuntan los acuerdos de la reunión (qué, quién, para cuándo). Aparecen solos en el informe de la semana siguiente. | Informe semanal de socios → 3. Acuerdos del jueves |

## Antes de usarlo: ajustes

**Nadie es socio hasta que lo decides tú.** Como administrador: *Informe semanal de socios → Ajustes del informe
semanal*:

1. **Socios**: elige cada persona, su área (Comercial, Alquileres, Gestoría…) y su WhatsApp. Sin WhatsApp, solo le
   llega el correo.
2. **Quién coordina** (opcional): de momento no hay coordinador fijo, así que se deja vacío y el panel del
   informe lo ven y lo usan todos los socios (y los administradores). Si algún día se elige a alguien que no es
   socio, también tendrá acceso y recibirá el informe.
3. **Recordatorio del lunes**: día (lunes por defecto), hora (09:00) y hora límite (14:00).
4. **Enviar el recordatorio automáticamente**: viene **apagado**. Mientras esté apagado no sale nada solo; el
   cualquier socio puede enviarlo a mano desde «1. Envíos».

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
  botón *Ver*. De momento nadie le contesta automáticamente (ver `informe-semanal-whatsapp-agente.md`).
- Si un canal falla, el otro sale igual y la pantalla dice qué pasó con cada uno (sin correo, sin número, módulo
  WhatsApp desactivado, línea desconectada…). Con el módulo WhatsApp desactivado solo sale el correo.

## El formulario del socio

Pasos, cada uno con una ayuda breve y un ejemplo:

1. **Hecho esta semana** (una cosa por línea).
2. **En curso**, con fecha prevista.
3. **Bloqueos o necesidades**: qué y de quién.
4. **Decisiones para el jueves**, con propuesta.
5. **Datos clave** (opcional).
6. **Vista previa** y «Enviar mis novedades».

Se puede **guardar como borrador** en cualquier momento. Lo enviado después de la hora límite sale marcado «fuera de
plazo». Después de enviar se puede corregir y volver a enviar. Si otro socio pide una aclaración, aparece encima
del formulario para responderla.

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
  *Descargar PDF* y *Enviar a los socios* (por correo, con el informe en el propio correo, a todos los socios y,
  si se ha elegido, a quien coordina; aviso por WhatsApp). Generar de nuevo y enviar piden confirmación.
- **3. Acuerdos del jueves**: qué, quién y para cuándo.

## IA

No se usa. El borrador se arma con las propias novedades y quien prepara el informe reescribe el resumen. La IA local
medida en este VPS (ver la medición de «Preguntar a CLARTO») tarda entre 24 y 94 segundos por respuesta y se inventa
cosas; un resumen de socios mal hecho es peor que ninguno. Si más adelante hay un modelo local más rápido, se puede
añadir un botón «Proponer resumen» que rellene solo el apartado 1.

## Límites conocidos

- El PDF es de solo texto (`App\Signing\SimplePdf`, el mismo de las vistas previas de firma): sin logotipo ni tablas.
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
- Programador: tarea `clarto-informe-semanal`, cada cinco minutos, `onOneServer`.
- Textos: `lang/es/informe.php` (el resto de idiomas usan el castellano).
- Prueba: `php artisan clarto:informe-semanal-prueba` (empresa y socios ficticios, correo en memoria, WAHA simulado con
  `Http::fake`, base de datos revertida).
