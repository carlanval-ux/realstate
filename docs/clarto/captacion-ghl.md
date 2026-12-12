# Captación de propietarios con GoHighLevel (Liberu ↔ GHL)

Estrategia y textos: `orquestacion/ghl-estrategia.md` y anexos A–E. Activos creados en GHL (nombres e ids):
`orquestacion/ghl-activos.md`. Aquí, solo lo que hace el panel.

## Quién hace qué

| Paso | Liberu | GHL |
|---|---|---|
| Solicitud web → cálculo + PDF | `ValoracionesController`, `ProcessValuation` | — |
| Contacto (uno por persona) | upsert sin etiquetas; etiquetas por `POST /contacts/{id}/tags`; ficha del lead, consentimientos (reglas §7.3), copia `val_*` | asignación, estado del lead (WF-01…) |
| Oportunidad (una por **inmueble**) | `property_key` = `rc:<ref. catastral>` o `dir:<sha1>`; otra solicitud del mismo inmueble actualiza la oportunidad abierta (`solicitudes_ids` + nota); ganada o perdida → nueva; 400 `OPPORTUNITY_NO_DUPLICATE` → `meta.existingId` | pipeline «CLARTO · Captación de propietarios» |
| Correo 1 + WhatsApp 1 (entrega) | `ValuationDelivery` (B.1/B.1-R, B.2 según plazo, L-16) | — |
| Estado de la entrega | `reportDelivery()`: `entrega_*_estado`, etapa «Valoración entregada», nota; `entrega-error` si un canal sigue fallando a las 2 h | WF-02, WF-10 |
| WhatsApp de cita (A3–A5) | `POST /api/v1/ghl/whatsapp` (`GhlWhatsApp::order`) | acción «Webhook» |
| WhatsApp de nutrición (B.3 v2) | `NurturePlan`: planifica y envía por WAHA, comprueba todo antes de cada envío | reloj común: `POST /api/v1/ghl/nutricion` |
| Respuestas por WhatsApp | nota + `respondio-whatsapp` (agrupadas 10 min); «BAJA/STOP/no me escriban» → DND + `baja-whatsapp` + Revocado + bloqueo local | WF-04, WF-06 |
| Ganada | `POST /api/v1/ghl/oportunidad-ganada` → propietario (con consentimientos, L-10) + inmueble en borrador + encargo + tarea TARMIO; diario `clarto:ghl-ganadas` recoge las que no llegaron (L-8) | WF-08 / WF-08b |

Campos personalizados: Liberu los busca **por clave** (`opportunity.<clave>` / `contact.<clave>` del Anexo A) con
`GET /locations/{id}/customFields` (caché `GHL_FIELDS_CACHE_HORAS`, 6 h). No hace falta un `GHL_FIELD_*` por campo:
solo si GHL generó otra clave, `GHL_FIELD_<CLAVE>` / `GHL_CONTACT_FIELD_<CLAVE>` fuerzan el id (`config/ghl.php`).
Tras crear o actualizar la oportunidad se relee `inmueble_clave` (L-0): si GHL no la guardó, la sincronización queda
en «error» con el motivo.

## Webhooks de GHL

Secreto `GHL_WEBHOOK_SECRET` (solo en el `.env` del servidor y en la acción de GHL): cabecera
`X-Clarto-Webhook-Secret` o, con la acción «Webhook» estándar, dato personalizado `clarto_secreto`.

`POST /api/v1/ghl/whatsapp` — datos personalizados `tipo` (`w2|a3|a4|a5`), `texto` (≤ 1.000, variables ya resueltas),
`clave` (idempotencia, p. ej. `{{contact.id}}:a3:{{appointment.id}}`), `caduca` (ISO, opcional; 24 h por defecto);
`contact_id` del cuerpo estándar. Respuesta `{estado: enviado|en_cola|rechazado|error, motivo}`; 401 secreto; 422
datos o contacto de otra subcuenta; 403 módulo WhatsApp desactivado; 503 GHL no responde. Rechaza: DND WhatsApp,
`baja-whatsapp`, baja local, W2 sin `consentimiento_comercial_whatsapp = Sí`. En cola mientras la línea no esté
vinculada; al caducar, `whatsapp-error` + nota.

## Nutrición por WhatsApp (L-18…L-21, anexo B.3 v2 §5)

Decisión del propietario: los WhatsApp de nutrición los envía Liberu por WAHA, fuera de GHL. GHL lleva los correos y el
reloj: `POST /api/v1/ghl/nutricion` (mismo secreto) con `evento` = `inicio` (`rama` activa|templada|fria, o
revision_* abajo; `asesor_nombre` ya no se usa) | `correo` (`codigo` c2…c5 o r1…r4, `estado` enviado|sin_correo) |
`parada` (WF-13; `ambito` = revision opcional). Cada correo programa su
WhatsApp 2 días laborables después (WA-T1: 3), L–V 17:30–18:30 Europe/Madrid con minuto aleatorio
(`NurturePlan::SLOTS`); festivos en `NUTRICION_WA_FESTIVOS` (lista a revisar con BOE/DOGV y los tres ayuntamientos;
faltan los locales). `clarto:nutricion-whatsapp` (cada minuto en la ventana) envía como mucho uno por ejecución y 30 por
hora y línea; una ventana perdida se omite, nunca se envía tarde. Antes de CADA envío: módulo y línea, día laborable,
idempotencia (`nutricion:{contacto}:{plan}:{código}`), ningún otro mensaje a ese número hoy ni correo de nutrición hoy,
consentimiento WhatsApp de la solicitud y sin BAJA, ningún WhatsApp recibido desde el inicio, no es cliente de CLARTO
(Party con ese teléfono, correo o contacto GHL, o Ganada procesada) y, en GHL, `nutricion-activa` sin etiquetas de
parada, sin DND y con consentimiento «Sí» (si GHL no responde, espera). Paradas inmediatas: WhatsApp recibido o BAJA
(L-20), Party guardada con ese teléfono/correo/contacto o Ganada → `cliente-clarto` en GHL; «más adelante» →
`retomar-mas-adelante` (L-21). Todo queda en la solicitud (sección GoHighLevel → Nutrición por WhatsApp) y en
Comunicaciones (`source = nutricion`). Además: como mucho tres mensajes automáticos por semana sumando canales (entrega,
correos de nutrición, WhatsApp). Textos: `NurturePlan::TEXTS` (B.3 v2 §4 aprobado; automáticos: «Le escribimos desde CLARTO», plural, sin nombre del asesor; WA3 sin duración, D7,
y «visita gratuita», D3). WA2 y WA-T1 (contenido fiscal): revisión legal aprobada (21/11/2026); la retención sigue disponible con
`NUTRICION_WA_REVISION_LEGAL` (vacía por defecto). El W2 por webhook queda retirado.

### Nutrición sin valoración (WF-14, solicitudes en «Revisión del equipo»)

Especificación: `orquestacion/nutricion-sin-valoracion.md` (§3.1 textos, §5.3 contrato). Mismo webhook, mismo reloj y
mismas comprobaciones, con estas diferencias:

* **Ramas** `revision_activa`, `revision_templada`, `revision_fria`. El `inicio` ya programa un WhatsApp (WR1):

  | Rama | WhatsApp tras el evento |
  |---|---|
  | `revision_activa` | `inicio` → `wr1` +2 DL · `r1` → `wr2` +2 · `r2` → `wr3` +2 · `r3` → `wr4` +2 |
  | `revision_templada` | `inicio` → `wr1` +2 · `r2` → `wr3_t` +3 |
  | `revision_fria` | `inicio` → `wr1` +2 · `r2` → `wr_f` +3 |

  Los demás correos (`r1` en Templada y Fría, `r3`, `r4`) se registran sin WhatsApp.
* **Etiqueta exigida en GHL:** `nutricion-revision` (en lugar de `nutricion-activa`), además de `valoracion-gratuita`.
* **Consentimiento:** son servicio (seguimiento de la propia solicitud: decisión 1 del propietario en
  `nutricion-sin-valoracion.md` §6 y `cierre-automatico-leads.md` §5), así que **no** se exige el consentimiento
  comercial ni su caducidad de 12 meses, y se registran con `purpose = servicio`. Se respetan BAJA, DND,
  `baja-whatsapp`, WhatsApp recibido, `cliente-clarto`, etiquetas de parada, ventana, uno al día, tres por semana y
  días laborables.
* **Textos** de tú, con «Equipo CLARTO» y la línea «Si prefieres que no te escribamos, responde BAJA.»; variables
  `{nombre}`, `{zona}`, `{referencia}` (VAL-…) y `{enlace_cita}` (calendario de la oficina, el mismo de
  `val_enlace_cita`; sin calendario: «Si te encaja, responde VISITA y acordamos el día contigo.»). Variantes por el
  `codigo` del cálculo: `wr1:no_vivienda`, `wr1:catastro_foral`, `wr2|wr3|wr4:no_vivienda` (locales y terrenos). La
  visita se ofrece también en zonas forales. `valoraciones.nutricion_whatsapp.textos` admite la clave `código` o
  `código:motivo`.
* **Choques:** un `inicio` de la nutrición normal (activa|templada|fria) **sustituye** al plan `revision_*` activo
  (cancelado con «Pasa a nutrición normal»); un `inicio` de revisión con un plan normal activo se ignora. Una `parada`
  con `ambito = revision` (o `rama = revision_*`) solo cancela planes `revision_*`; sin ámbito cancela todo, como antes.
  «Valorar a mano» (`ValuationEngine::manual`) cancela al momento el plan `revision_*` de esa solicitud («Valorada a
  mano por el equipo»), sin esperar a GHL.
* **`val_motivo`** (campo de contacto, desplegable Zona | No vivienda | Foral | Otro): Liberu lo escribe desde el
  `codigo` del cálculo cuando la solicitud está en `revision` o `error` (`sin_datos_zona`, `zona_no_representativa`,
  `sin_datos`, `sin_datos_autorizados` → Zona; `no_vivienda`; `catastro_foral` → Foral; el resto → Otro) y lo vacía
  cuando hay cifra. Se encuentra por su clave `contact.val_motivo`; `GHL_CONTACT_FIELD_VAL_MOTIVO` solo si la clave es otra.

## Cierre automático de leads (`LeadClosing`, `orquestacion/cierre-automatico-leads.md`)

D1–D5 aprobadas el 10/12/2026. **Apagado por defecto** (`CIERRE_LEADS_ACTIVO=false`): Liberu guarda la fecha de cierre
de cada oportunidad, pero no escribe en GHL ni envía nada hasta que se active.

* **Fecha** (`clarto_lead_closings`, una fila por oportunidad): solicitud + plazo (<3 m → 3 meses; 3–6 → 6; 6–12 y >12
  → 12; solo valor → 60 días; no indicado → 6). La escribe `GhlValuationSync` (una solicitud nueva sobre el inmueble
  la recalcula y pone las rondas a 0) en `cierre_fecha`; si en GHL cambia a mano, manda la de GHL.
* **`clarto:cierre-leads`** (días laborables, 9:00): archiva Ganadas/Perdidas, aplica la respuesta que elija Susel en
  `cierre_respuesta`, y para cada fecha cumplida recorre el árbol de §3: `no-contactar` o sin canal → Baja; nutrición →
  +7 días; WhatsApp recibido o enviado a mano desde el panel, `ultimo_contacto_fecha` o cambio de etapa en los últimos 21
  días → esa fecha + 21; etapas 5–7, `cita-agendada` o idioma sin textos → `cierre-revisar` y +14 (si nada cambia, se
  envía); otro cierre en curso del mismo contacto → espera; tope (2 rondas o 24 meses) → `cierre-revisar` 7 días antes
  y «No quiere vender» sin mensaje; si no, WhatsApp planificado en la ventana 17:30–18:30 (máx.
  `CIERRE_LEADS_MAX_DIA`=10 cierres nuevos al día) o, sin WhatsApp, `cierre-correo` el día 0. Sin respuesta: correo a
  los 3 DL y «Sin respuesta» a los 7 días del último mensaje.
* **`clarto:cierre-leads --enviar`** (cada minuto): las mismas reglas de envío que la nutrición salvo el consentimiento
  (servicio): módulo WhatsApp, línea, uno al día, tres por semana, `max_por_hora`, BAJA/DND; antes vacía
  `cierre_respuesta`, escribe `cierre_inmueble` y pone `cierre-en-curso`. Clave `cierre:{oportunidad}:{ronda}:{solicitud}`.
* **Respuestas** (`GhlWhatsApp::inbound`): 1–4 al principio («1.», «opción 2», «la 3», «1️⃣»), «más adelante» = 3,
  A/B tras el 1; se escribe `cierre_respuesta` y se contesta (A1–A4, U2 si es urgente) sin `respondio-whatsapp`. Texto
  libre → «Sin clasificar» + A0 y el camino de siempre. BAJA → «Baja».
* **D5:** `clarto:cierre-puesta-en-marcha --simular` lista las oportunidades abiertas (lee GHL, no escribe nada) y el
  reparto de las vencidas: desde mañana, la más antigua primero, `ceil(n/20)` al día (máx. 10) en días laborables. Sin
  `--simular` (exige el interruptor encendido) crea los registros y escribe las fechas.
* **Modo prueba:** con `NUTRICION_WA_PRUEBA_TELEFONOS`, la lógica diaria corre cada minuto y los plazos de 3 DL y 7
  días son minutos; para lanzar el cierre basta con poner hoy en `cierre_fecha`.

## Variables de entorno (sin secretos aquí)

| Variable | Uso |
|---|---|
| `GHL_API_TOKEN`, `GHL_LOCATION_ID`, `GHL_WEBHOOK_SECRET` | `scripts/set-ghl.sh` (bundle de despliegue) |
| `GHL_PIPELINE_ID` | pipeline «CLARTO · Captación de propietarios» |
| `GHL_PIPELINE_STAGE_ID` | etapa «Solicitud recibida» |
| `GHL_STAGE_ENTREGADA` | etapa «Valoración entregada» (L-3) |
| `GHL_ALTA_DESDE` | `AAAA-MM-DD`: solicitudes anteriores = `web_valoracion_previa` (L-7) |
| `GHL_ASESORES` | ids de usuario de GHL de los asesores de captación, separados por comas: la oportunidad nace asignada a uno; cada persona nueva va al siguiente asesor (alternancia) y un mismo propietario conserva el suyo en sus otros inmuebles (WF-01 no puede asignar oportunidades). El **contacto** se asigna al mismo asesor que su oportunidad (las tareas y avisos de los workflows van al «usuario asignado del contacto»), salvo que ya tenga usuario en GHL. Por eso WF-01 no debe asignar el contacto: su paso «Asignar a Carlos» se quita al activar. Hoy Carlos `iDQeh2pQX6EhtYpxkW8d` y Jorge `ZmuJVfPRkXqUeO21GFUx` |
| `VALORACIONES_CITA_VALENCIA` / `_SAGUNTO` / `_BELLREGUARD` | enlaces de reserva de «Visita de valoración»; mejor en el panel (Valoraciones automáticas → Visita de valoración), que manda |
| `CIERRE_LEADS_ACTIVO` / `CIERRE_LEADS_MAX_DIA` | cierre automático de leads: interruptor (`false`) y cierres nuevos al día (10) |
| `GHL_FIELD_*`, `GHL_CONTACT_FIELD_*` | opcionales, solo para forzar un id |

Permisos del token (§14 de la estrategia): `contacts.readonly`, `contacts.write`, `opportunities.readonly`,
`opportunities.write`, `locations.readonly`, `locations/customFields.readonly`.

## Oficina y enlaces

`Office::forPostalCode()` (L-11): `465xx` y `12590/12592/12593/12600` → Puerto de Sagunto; `467xx`, `037xx` →
Bellreguard; resto → Valencia centro (fuera de la provincia: alerta `fuera-de-zona`). El mismo enlace de cita va en el
correo 1 (`utm_content=correo1`), el WhatsApp 1 (`whatsapp1`), el PDF (`pdf`, L-17) y la respuesta de la API para la
pantalla final (`enlace_cita` + `oficina_nombre`, `gracias`, L-13). Aperturas del enlace firmado del informe →
`informe_aperturas`; la segunda sube un nivel la temperatura (L-15; los escáneres de enlaces del correo pueden sumar).

## Pruebas

* `php artisan clarto:ghl-prueba` — 56 comprobaciones (incluye las pruebas 17–25 de B.3 v2 y el modo de prueba) con GHL y WAHA simulados (transacción revertida): handoff de
  Ganada y el circuito de captación (validaciones 1–7: contacto + oportunidad + entrega, reenvío sin duplicados, dos
  inmuebles y el mismo inmueble dos veces, respuestas por WhatsApp, BAJA, webhook de WhatsApp, fallo y recuperación de
  la línea, Ganada con consentimientos y conciliación diaria, L-7).
* `php artisan clarto:cierre-prueba` — cierre automático con GHL y WAHA simulados (fechas por plazo, aplazamiento de 21 días,
  cada respuesta, sin respuesta, topes, excepciones y reparto D5).
* `php artisan clarto:valoraciones-prueba` — incluye correo B.1, `enlace_cita`, enlaces del PDF, WhatsApp según plazo.

## Decisiones del propietario (21/11/2026) que afectan a Liberu

* **Sin calendarios por ahora**: la visita se concierta por WhatsApp o teléfono. Sin enlace de calendario, el botón
  «Solicitar valoración personalizada» del correo 1, el PDF y `val_enlace_cita` en GHL llevan a
  `wa.me/34623229779` con la referencia (`ValuationRequest::visitUrl()`); el WhatsApp 1 y el WA3 invitan a responder;
  la API devuelve `enlace_cita = null`. Si se crean calendarios, basta con poner sus enlaces en el panel.
* **Consentimiento comercial: 12 meses**: un WhatsApp de nutrición no sale si el consentimiento tiene más de 12 meses.
* **Casillas del formulario desde el 10/12/2026** (decisión del propietario): **(a) obligatoria**, condiciones de la
  valoración gratuita con seguimiento por correo y WhatsApp → llega como `comercial.email` = `comercial.whatsapp` =
  `comercial.solicitud` = `true`, así que `consentimiento_comercial_email/whatsapp` = «Sí» como siempre (nutrición y
  workflows sin cambios). **(b) opcional**, «cualquier otra información comercial» → `comercial.general` →
  `consentimiento_comercial_general` (Sí/No, mismas reglas §7.3: «Sí» + `consentimiento_comercial_general_fecha` al
  marcarla; «No» solo en un campo vacío; nunca sobre «Sí»/«Revocado»). `consentimiento_comercial_texto` lleva el texto de
  (a) una vez y el de (b) si se marcó. Si el campo aún no existe en GHL se omite sin error; se busca por clave o se fija
  con `GHL_CONTACT_FIELD_CONSENTIMIENTO_COMERCIAL_GENERAL` (y `…_GENERAL_FECHA`). Creados en CLARTO el 10/12/2026
  (carpeta «Preferencias y consentimiento»): `fl1UEXPiV4QGZKebD4Ct` (Sí/No/Revocado) y `VZZI2yX2KRAEWoCKcCav` (fecha,
  texto). **Toda BAJA revoca también (b)** (propietario, 10/12/2026): la de WhatsApp la escribe Liberu
  (`GhlWhatsApp::optOut`: «Revocado» + fecha en GHL, `general` = false y `general_revocado` en la solicitud); la del
  enlace del correo y la del asesor (WF-12 → DND) las escribe WF-06 («Registrar baja de WhatsApp» y «… de correo»
  ponen «Revocado» + `{{right_now.date}}`). Al sincronizar, un «Revocado» con fecha igual o posterior al
  consentimiento de la solicitud no se pisa (`GhlValuationSync::revokedAfter`, también correo y WhatsApp): solo una
  solicitud nueva que marque la casilla vuelve a poner «Sí». La caducidad de 12 meses
  (`Retention`) también lo pone a `false`. **Pendiente en GHL**: workflows que usen (b) para la información general a
  largo plazo, y que la BAJA lo pase a «Revocado» (hoy solo pasa el de WhatsApp).
* **Conservación de los datos de valoración: 24 meses** (política de privacidad). Las búsquedas de Liberu por teléfono
  o correo ya se limitan a 24 meses. **No existe aún** un borrado o anonimización automática de solicitudes antiguas:
  es una tarea aparte (decidir qué se borra y qué se anonimiza, y qué pasa con los PDF).
* **Modo de prueba de la nutrición** (B.3 v2 §8): `NUTRICION_WA_PRUEBA_TELEFONOS` (E.164 separados por comas, solo
  móviles del equipo) y `NUTRICION_WA_PRUEBA_MINUTOS` (2): para esos números un «día laborable» son N minutos, sin
  ventana ni límites de ritmo; todas las paradas siguen activas. Vacío en producción. `clarto:nutricion-whatsapp` corre
  cada minuto (cada mensaje lleva su propia ventana).
