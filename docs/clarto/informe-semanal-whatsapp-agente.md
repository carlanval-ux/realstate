# Informe semanal de socios por WhatsApp, como si hablaras con un agente — análisis

Estado: **análisis** (30/11/2026, actualizado el mismo día con tu decisión sobre la IA de la fase 1). La **fase 0 está
desplegada** (PR #70): los socios quedan fuera de GHL y de «por vincular», y sus mensajes se ven en el panel común.
La **fase 1 está desplegada** (PR #71, #72 y #75) y la **fase 3 está implementada** (rama `feat/informe-semanal-martes-jueves`); cómo se usan, en `informe-semanal.md` § Por WhatsApp. La fase 2 (notas de voz) está en medición. Parte del módulo desplegado hoy (`informe-semanal.md`, PR #68) y de la integración de
WhatsApp (`whatsapp.md`).

## Resumen y recomendación

Se puede hacer, y con lo que ya hay en Liberu basta para la mayor parte. Te recomiendo:

1. **Primero (fase 0, medio día, hecha):** que los mensajes de los socios **no lleguen a GoHighLevel** ni se queden
   en la cola «WhatsApp por vincular». Hasta ahora pasaban las dos cosas si un socio contestaba al aviso del lunes
   (ver § 2.3).
2. **El agente: la máquina de estados manda y la IA gratuita del panel pule y ordena (fase 1, 3–4 días).** Te
   pregunta los cinco pasos uno a uno y contestas como quieras. Después, el modelo gratuito que ya está en «Ajustes de
   IA» (OpenRouter, `writing_model`) mejora la redacción y convierte el texto libre en listas: en curso con fecha,
   bloqueos con de quién, decisiones con propuesta. La máquina repregunta lo que siga faltando, te enseña el resumen
   y no guarda nada sin tu «sí». Si la IA falla o tarda, se sigue con tu texto tal cual, sin bloquear.
3. **Notas de voz con transcripción local (fase 2, 2 días + medición).** whisper.cpp en el propio VPS: es la parte de
   «IA» que sí cabe en esta máquina. Hay que medirla antes, como se hizo con el modelo de texto.
4. **Martes y jueves por WhatsApp (fase 3, 2 días):** recordatorio antes de la hora límite, responder aclaraciones,
   consultar el informe enviado y apuntar acuerdos.
5. **La antigua fase 4 (IA externa para entender mensajes largos) queda casi absorbida por la fase 1.** Solo
   haría falta si el modelo gratuito no da la talla, se queda sin cuota o decides que estos datos no pueden ir a un
   modelo que registra las peticiones (§ 3.4). En ese caso bastaría con cambiar a un modelo de pago sin registro.

El orden importa: la fase 0 corrige algo que podía pasar desde hoy, y la 1 da casi todo el valor.

## 1. Cómo sería la conversación

### 1.1 Lunes: rellenar las novedades

El aviso del lunes ya sale por WhatsApp. Solo cambia el texto: además del enlace, invita a contestar por ahí.

```
CLARTO  Hola, Marta. Toca enviar tus novedades de la semana (Comercial), hasta hoy a las 14:00.
        ¿Lo hacemos por aquí? Contesta «sí» y te lo pregunto paso a paso.
        Si prefieres el formulario: https://panel.clarto.es/…
Marta   sí
CLARTO  1/5 · ¿Qué has hecho esta semana? Cuéntamelo como quieras. «nada» si no hay.
Marta   pues visité con los de calle mayor y por fin firmamos la exclusiva de ruzafa
CLARTO  Apuntado. 2/5 · ¿Qué tienes en curso y para cuándo?
Marta   la tasacion de benimaclet para el viernes y el contrato de arras de ruzafa
CLARTO  3/5 · ¿Algún bloqueo o algo que necesites? Dime qué y de quién.
Marta   nada
CLARTO  4/5 · ¿Alguna decisión para el jueves? Tema y tu propuesta.
Marta   subir la comision minima, yo diria un 3
CLARTO  5/5 · ¿Algún dato clave? (opcional, «nada» para saltar)
Marta   🎤 nota de voz de 20 s
CLARTO  He entendido: «Este mes llevamos seis captaciones y dos ventas.»
        Dame un momento, lo ordeno…
          (en segundo plano: el modelo gratuito pule y convierte en listas; como mucho 30 s)
CLARTO  ¿Para cuándo «Contrato de arras de Ruzafa»? (una fecha o «sin fecha»)
Marta   12/12
CLARTO  Así queda (redacción mejorada; escribe «original» si prefieres tu texto tal cual):
        Hecho esta semana:
        - Visita con los clientes de la calle Mayor
        - Firmada la exclusiva de Ruzafa
        En curso:
        - Tasación de Benimaclet (prevista: 04/12/2026)
        - Contrato de arras de Ruzafa (prevista: 12/12/2026)
        Decisiones para el jueves:
        - Subir la comisión mínima · propuesta: 3 %
        Datos clave:
        Este mes llevamos seis captaciones y dos ventas.
        ¿Lo envío? «sí» para enviar · «cambiar 2» para rehacer un paso · «borrador» para dejarlo guardado
Marta   sí
CLARTO  Enviado a las 10:42. Gracias, Marta.
```

Reglas del flujo:

- **La máquina de estados manda.** Decide qué se pregunta, cuándo se guarda y qué se envía. La IA no habla con el
  socio ni decide nada: recibe el texto de ese socio y devuelve una propuesta (texto pulido y listas). **Nada se
  guarda como enviado sin el «sí» del socio** sobre el resumen que ve.
- **Cada respuesta se guarda al momento como borrador**, tal cual la escribe el socio, en el mismo `WeeklyUpdate`
  del formulario del panel. Así puedes empezar por WhatsApp y acabar en el panel, o al revés. Si ya lo enviaste desde
  el panel, el agente te lo dice y te ofrece corregir. **Durante los pasos no se espera a la IA:** la siguiente
  pregunta sale en 1–2 s.
- **Un paso de IA por ronda, no uno por mensaje.** Al acabar el paso 5 va **una sola petición** con las cinco
  respuestas. Pide un JSON con la misma forma que `WeeklyUpdate::content`: cada punto separado y con la redacción
  pulida, en curso con fecha, bloqueos con de quién y decisiones con propuesta. Así se gasta poca cuota (§ 3.4). Si
  el socio usa «cambiar N», se vuelve a pedir la ronda entera (una petición más).
- **Comprobación de la respuesta de la IA:** JSON válido con los cinco apartados, textos de 500 caracteres como
  mucho, fechas reales y no anteriores a la semana, y no más puntos que frases escribió el socio. Si no cumple, se
  descarta y se sigue sin IA.
- **Si la IA falla, tarda más de 30 s o no hay cuota**, el agente sigue sin ella y avisa: «Te lo enseño tal cual
  lo escribiste». Separa por líneas, «;» o viñetas, y reconoce las fechas con reglas fijas. Nunca bloquea ni deja al
  socio esperando.
- **Repregunta lo que siga faltando** después de ordenar, una vez por punto. «En curso» sin fecha → «¿para
  cuándo?». «Bloqueo» sin «de quién» → «¿de quién depende?». «Decisión» sin propuesta → «¿qué propones?». Si
  contestas «sin fecha» o «no sé», se acepta tal cual.
- **«original»** cambia el resumen a tu texto sin pulir (con las listas hechas por reglas). **«sin ia»** apaga la IA
  para ti desde ese momento.
- **Fechas en español** también sin IA: `12/12`, `12-12-2026`, `viernes`, `el lunes que viene`, `fin de mes`,
  `mañana`. Si no la entiende, la repregunta con un ejemplo.
- **Palabras clave** en cualquier momento: `atrás`, `cambiar N`, `resumen`, `borrador`, `enviar`, `ayuda`, `parar`
  (deja de preguntarte esta semana; el aviso automático sigue).
- **Resumen = el mismo texto que ve el panel** (`WeeklyUpdate::text()`), y se guarda con el mismo método que el
  formulario (que hay que sacar de la página a `WeeklyReports`, ver § 5). «Fuera de plazo» funciona igual.
- **Sin respuesta**: la conversación se queda en el paso en que estaba hasta el domingo. Pasado ese día empieza de
  cero con la semana nueva.

### 1.2 Después (fase 3)

| Momento | Qué hace el agente |
|---|---|
| Lunes, 2 h antes de la hora límite | Recordatorio corto solo a quien no ha enviado: «Te quedan 2 h. ¿Seguimos? Ibas por el paso 3.» |
| Martes, aclaraciones | La aclaración pedida desde el panel ya llega por WhatsApp. Si contestas ahí, el agente la guarda como respuesta (`clarifications[].answer`). Con varias pendientes, te las numera y eliges. |
| Martes, informe | «informe» → te manda el resumen del informe **ya enviado** de la semana y el enlace al PDF del panel. Antes de que se envíe, solo te dice quién falta (lo mismo que ve cualquier socio en el panel). |
| Jueves, acuerdos | «acuerdo: revisar comisiones · Marta · 15/12» (o paso a paso: qué, quién de una lista numerada, para cuándo). Se crea un `WeeklyAgreement` como desde el panel. |
| Cualquier día | «mis acuerdos» → tus acuerdos abiertos. «mis novedades» → lo que enviaste esta semana. |

## 2. Cómo llegan los mensajes a Liberu

### 2.1 Lo que ya existe

- **Webhook de WAHA → Liberu**: `POST /api/v1/whatsapp/webhook` (`WhatsAppWebhookController`), solo desde la red interna
  y con firma HMAC SHA-512. Eventos `message`, `message.ack`, `session.status` de la sesión `default`.
- `WhatsApp::handleEvent()` procesa cada evento una vez (tabla `clarto_whatsapp_events`) y `WhatsApp::receive()` guarda
  el mensaje en `clarto_communications`: ignora los propios y los de grupos, resuelve el teléfono (también los `@lid`)
  y lo vincula a un contacto (`Party`) del equipo.
- Al crearse el mensaje saltan dos oyentes (`Communication::created`): `SearchRequests::inbound` (respuestas de
  colaboradores) y `GhlWhatsApp::inbound` (respuestas de contactos de valoración → nota en GHL y corte de la nutrición).
- Hay **cola Redis con worker** en staging (`clarto-staging-liberu-worker-1`), así que el agente puede trabajar fuera
  del webhook.

**No hay que crear otro webhook ni tocar la configuración de WAHA.** El agente se cuelga del que ya hay.

### 2.2 Identificar al socio

`WeeklySettings::partners` ya guarda el WhatsApp de cada socio (usuarios 3–8 del equipo 1, los 6 con número). La
identificación es: equipo de la línea (`WhatsAppLine::team_id`) + teléfono normalizado (`Phone::e164`) igual a uno de
`partnerList()[*].whatsapp`, también normalizado. Hace falta una función pequeña, `WeeklyReports::partnerByPhone($teamId,
$phone)`, porque hoy los números se guardan tal cual se escriben en Ajustes.

En `WhatsApp::receive()`, **antes** de buscar contacto:

1. Si el teléfono es de un socio → se guarda el mensaje con `source = informe-semanal`, sin contacto, estado
   `recibido` (no `sin_vincular`), relacionado con su `WeeklyUpdate` de la semana. Se encola el trabajo del agente
   **después del commit** (`afterCommit`) y el webhook responde al momento, como ahora.
2. Si no → todo sigue exactamente igual que hoy.

El trabajo del agente:

- toma un bloqueo por socio (`Cache::lock`) y procesa **en orden** todos sus mensajes pendientes, así no se cruzan si
  escribe tres seguidos;
- contesta con `Communications::send(..., ['key' => 'informe-agente:'.$idWhatsApp, 'source' => 'informe-semanal'])`:
  si WAHA reintenta el evento o el trabajo se repite, no sale una respuesta doble;
- si algo falla, el socio recibe «No he podido guardarlo, prueba otra vez o usa el formulario: …» y el error queda en
  el registro. Nunca rompe el webhook.

El estado de la conversación (paso, pregunta pendiente) va en una tabla pequeña nueva
(`clarto_weekly_chats`: equipo, usuario, semana, estado JSON, actualizado). El contenido no va ahí: va directo al
`WeeklyUpdate` como borrador.

### 2.3 Convivir con el conector WAHA↔GHL (y lo que pasa hoy)

El conector (`/srv/conector-ghl`, proyecto aparte) recibe **los mismos eventos** por el webhook global de WAHA
(`WHATSAPP_HOOK_*`), no por el de la sesión. Por eso Liberu y el conector conviven sin tocarse: cada uno recibe su
copia. Lo comprobé hoy en staging (solo lectura):

- Los 6 socios tienen WhatsApp, **ninguno es colaborador** y ninguno es contacto (`Party`).
- El conector pregunta a Liberu `POST /api/v1/conector/excluido` antes de pasar un mensaje a GHL, y esa ruta solo
  excluye a **colaboradores** (`Collaborator::ownsAddress`).
- Consecuencia, antes de la fase 0: **si un socio contestaba al aviso del lunes**, su mensaje
  1. entraba en GoHighLevel CLARTO como conversación (el bot de Conversation AI solo contesta a quien lleva la etiqueta
     de prueba, así que no respondería, pero el texto queda en GHL), y
  2. en Liberu caía en «Contactos → WhatsApp por vincular».

  Hoy no ha contestado ningún socio (los 3 entrantes antiguos de esos números son del 21/11 y están descartados),
  y los 6 avisos de hoy no se han copiado en GHL: la línea de CLARTO no emite `message.any`, así que el conector no
  refleja lo que envía Liberu (0 «saliente_reflejado» hoy en su registro).

Arreglo (fase 0, **hecho** en esta rama), una sola regla en Liberu para los dos sitios, y además los mensajes de los socios se
guardan con origen `informe-semanal` y se ven en el panel común (columna «WhatsApp recibidos» y *Ver*):

- `ConnectorExclusionController`: excluido = colaborador **o socio**. El conector ya actúa «a prueba de fallos»
  (si la ruta falla, no envía nada a GHL) y aplica la exclusión también al reflejo de salientes (`mirror`). Así, aunque
  algún día se active `message.any`, las respuestas del agente tampoco irían a GHL.
- `GhlWhatsApp::inbound`: salir también si el número es de un socio (antes solo miraba colaboradores).

**No hay que cambiar nada en el conector** ni recrear WAHA.

## 3. Motor del agente

### 3.1 Opciones

| | Máquina de estados (sin IA) | Modelo local en el VPS | IA gratuita del panel (OpenRouter `:free`, ya configurada) | API de pago sin registro (p. ej. Claude Haiku 5.5) |
|---|---|---|---|---|
| Tiempo de respuesta | 1–2 s | 24–94 s por respuesta (medido el 26/11 con modelos de 1–3B); con 6 socios a la vez a las 9:00, en cola, varios minutos | Sin medir. Los modelos `:free` van más lentos y a veces hacen cola; puede ir de segundos a más de un minuto | 2–5 s |
| Fiabilidad | Total dentro de lo que sabe hacer; lo que no entiende, lo repregunta | Se inventa cosas y entra en bucles (medición) | Buena para pulir y separar texto, según el modelo; puede reescribir de más o inventar un detalle, y por eso el socio confirma | Buena; igual, con confirmación |
| Qué entiende | Un paso cada vez, una cosa por línea, fechas habituales | En teoría todo; en la práctica, mal | Texto libre y mezclado, o un audio transcrito | Igual |
| Datos | No salen del VPS | No salen del VPS | Salen a OpenRouter y a quien sirve el modelo gratuito, **que puede registrar las peticiones** (§ 3.4) | Salen al proveedor, con contrato y sin entrenamiento (§ 3.4) |
| Coste | 0 | 0 € más, pero 3–4 GB de RAM y 3 núcleos mientras genera, en un VPS de 4 vCPU y 7 GB que ya lleva Liberu, WAHA, IOPaint… | 0 €, con cuota limitada y compartida con traducciones y correo (§ 3.4) | Céntimos al mes (§ 3.4) |
| Ya está en el panel | — | No | Sí: `App\Ai\AiClient`, «Ajustes de IA», `writing_model = nvidia/nemotron-3-ultra-550b-a55b:free`, sin modelo de pago de reserva | No |

### 3.2 Recomendación (tu decisión): máquina de estados + IA gratuita para pulir y ordenar

El informe semanal ya está estructurado en cinco preguntas: la máquina de estados las hace en orden, guarda y
confirma. El modelo local no cumple ni en velocidad ni en precisión. Ahí entra la IA gratuita del panel, que ya se usa
en traducciones y en la clasificación del correo, con un papel acotado:

- **Qué hace:** con las respuestas de ese socio, devuelve el texto pulido y separado en listas (JSON con la forma de
  `WeeklyUpdate::content`). Sin herramientas, sin acceso a nada más y sin el texto de otros socios.
- **Cómo se llama:** `AiClient::make()->complete('writing', $sistema, $respuestasDelSocio, paidFallback: false)`.
  Nunca usa un modelo de pago, aunque algún día se configure uno de reserva. Va en el trabajo en cola, nunca en el
  webhook.
- **Un retoque en `AiClient`:** hoy espera hasta 180 s por petición y reintenta los 429 a los 10 y 25 s, lo que puede
  sumar varios minutos. Hace falta un tiempo máximo por llamada (hecho: `timeout:` de 30 s y un solo intento; el worker corta cada trabajo a los 60 s, y el trabajo del agente tiene 80 s).
  Sin él, un socio esperaría demasiado y el único worker de la cola se quedaría ocupado con los demás trabajos
  (correos, avisos) parados. Si una petición se pasa de tiempo, se sigue sin IA.
- **Qué no hace:** no conversa, no decide qué preguntar y no envía nada. Si falla, el flujo sigue igual sin ella.

Así, la antigua fase 4 queda casi absorbida: lo que proponía (entender un mensaje largo y repartirlo en los cinco
apartados) lo hace ya este paso. Solo quedaría **cambiar de modelo** si el gratuito no da la talla, se queda sin
cuota o decides que estos datos no deben ir a un modelo que registra peticiones (§ 3.4). Es un cambio de
configuración y de una llamada, no un desarrollo aparte.

### 3.3 Notas de voz en local

**Hecho (fase 2).** Medido en el VPS el 30/11 y el 01/12/2026, con audios ficticios (piper) y `--cpus=3`:

| Idioma | Modelo | Nota de 60 s | Peor caso | Datos clave fallados, limpio / con ruido |
|---|---|---|---|---|
| castellano | faster-whisper `small` int8 + vocabulario | ~20–26 s | 32,5 s | 4 de 78 / 11 de 78 |
| inglés | ídem | ~18 s | 18,7 s | 0 de 80 / 3 de 80 |
| turco | ídem | ~18 s | 18,7 s | 4 de 38 / 13 de 38 (con ruido, WER 40 %) |

whisper.cpp `small` acertaba parecido, pero era irregular (hasta 72 s), y `base` inventaba frases con ruido. El panel
no se resiente (mediana 158–177 ms frente a 156 ms en reposo). Ninguna variante escribió bien «185.000 euros» en
castellano («180 y 5000»), y con ruido fallan días y cifras: por eso cada nota se repite al socio con cifras y fechas
en negrita, y el resumen final se confirma.

- **Servicio `voz`** (paquete de despliegue, `deploy/clarto-staging/voz`): faster-whisper 1.2.1, modelo `small` dentro
  de la imagen, red interna sin salida a internet, 3 CPU a prioridad baja y 1,5 GB. Atiende de una en una. El modelo se
  carga en la primera nota (~2 s) y se suelta tras 5 min sin uso. Se activa con `VOZ_URL` y `VOZ_CLAVE` en `.env`.
- **El audio:** WAHA de CLARTO **ya descarga los medios de los eventos** (`WAHA_EVENTS_DOWNLOAD_MEDIA=true` desde el
  21/11, por el conector de GHL) y guarda el archivo 180 s. `WhatsApp::receive` marca como «[🎤 Nota de voz]» el
  audio sin texto **de un socio** y guarda el enlace en la caché. El trabajo de la cola lo descarga; si ya no está,
  pide a WAHA ese mensaje con `?downloadMedia=true` (comprobado en el código de GOWS 2026.10: el parámetro manda
  sobre `WAHA_API_DOWNLOAD_MEDIA=false`). No se ha cambiado WAHA.
- **Flujo (`VoiceNotes`, `WeeklyChat::listen`):** audio → servicio con el idioma del socio (es/en/tr), máximo 90 s y
  un vocabulario (barrios de Valencia y calles de los inmuebles) → **cuenta en el momento como si lo hubiera escrito**
  (pasos, preguntas, IA, órdenes). La respuesta empieza repitiendo lo que se oyó («🎤 «…»», cifras, horas y fechas en
  *negrita*) y sigue con la siguiente pregunta, sin pedir confirmación por nota (1/12/2026, a petición del propietario:
  confirmar cada nota era poco fluido). Si el socio dice que no le ha entendido bien («no lo has entendido bien», «te
  has equivocado», «está mal», «that's wrong», «yanlış anladın»…, al principio del mensaje), vuelve a esa pregunta. Lo
  que cuenta de verdad se confirma una sola vez, en el resumen. Nota larga, servicio caído o apagado → se le pide que
  lo escriba.
- **Frases naturales** (también por voz): «sí, es correcto», «está bien», «vale, envíalo» = «sí»; «quiero modificar»,
  «quiero corregir» = «cambiar»; «Nada, está todo terminado» = «nada».
- **Tiempos:** 55 s como máximo de espera al servicio, dentro de los 80 s del trabajo. Lo que llega detrás de una nota
  va en un trabajo propio.
- **Privacidad:** el audio no se guarda en ningún sitio (memoria del trabajo → servicio → se descarta). En Comunicaciones
  queda «[🎤 Nota de voz transcrita] texto». Interruptor propio en Ajustes («Entender notas de voz»), apagado.
- **Antes de activarlo para todos:** probar con 2 o 3 notas grabadas por el propietario (voz real, acento y ruido de
  verdad), sobre todo en turco, que con ruido sale bastante peor.

### 3.4 IA fuera del VPS: cuota, lentitud, privacidad y RGPD

**Qué datos salen.** Las novedades de los socios son información interna de la empresa (operaciones, cifras,
decisiones) y pueden llevar nombres de clientes o propietarios, es decir, datos personales de terceros. Es más
sensible que traducir una ficha de inmueble.

**Con el modelo gratuito de OpenRouter (fase 1):**

- **Privacidad.** Los modelos `:free` los sirven proveedores que **pueden registrar las peticiones y usarlas para
  mejorar sus modelos**. Para usar muchos de ellos, la cuenta de OpenRouter tiene que permitirlo en su configuración
  de privacidad. No hay contrato de encargo de tratamiento con quien sirve el modelo. Antes de activarlo, revisa en la
  ficha del modelo (`nvidia/nemotron-3-ultra-550b-a55b:free`) qué hace ese proveedor con los datos. Lo mínimo que
  propongo:
  - interruptor propio en Ajustes del informe («Pulir y ordenar con la IA gratuita»), apagado hasta que lo actives;
  - avisar a los socios en el primer mensaje: «Para ordenar tu texto uso un servicio de IA externo gratuito que puede
    guardar lo que le mando. Escribe «sin ia» si prefieres que no.»;
  - minimizar: solo el texto de ese socio, sin su nombre ni el de la empresa, nunca el informe de otros ni datos del
    CRM;
  - apuntarlo en el registro de actividades de tratamiento.
- **Cuota.** Los modelos gratuitos tienen límite por minuto y por día por clave. Según las condiciones publicadas
  por OpenRouter que conozco, son unas 20 peticiones por minuto y 50 al día si la cuenta no ha comprado al menos 10 $
  de créditos (1.000 al día si los ha comprado). Compruébalo en «Ajustes de IA → Probar conexión», que ya enseña el
  límite de la clave. La cuota **se comparte** con las traducciones y la clasificación del correo, que usan la misma
  clave. Con una petición por socio y ronda, el lunes serían unas 6–15 peticiones, pero si el correo ya gasta mucho,
  el informe puede quedarse sin cuota. Entonces sigue sin IA, sin bloquear. Si pasa a menudo: comprar 10 $ de créditos
  (sube el límite diario sin pagar por petición) o cambiar de modelo.
- **Lentitud.** Un modelo de 550B gratuito puede tardar o hacer cola. El límite de 30 s por petición y el seguir
  sin IA lo cubren. Hay que medirlo en la fase 1 con respuestas ficticias, como se midió el modelo local.

**Si algún día no encaja (lo que era la fase 4):** cambiar a un modelo de pago sin registro.

- **Coste estimado** (una petición por socio y ronda, ~3.000 tokens de entrada y ~600 de salida, 6 socios y
  2 rondas por semana):
  - Claude Haiku 5.5 (0,10 $/M de entrada y 0,50 $/M de salida, precios de noviembre de 2026): **menos de 0,01 $ a
    la semana**.
  - Claude Sonnet 5.5 (2 $ y 10 $/M): unos 0,15 $ a la semana.
- **Condiciones:**
  - contrato de encargo de tratamiento (DPA) y transferencia internacional cubierta (cláusulas contractuales tipo o
    Marco de Privacidad de Datos UE-EE. UU.);
  - confirmar por escrito la retención y que no se entrena con los datos;
  - la región de inferencia se puede fijar por petición (`inference_geo`): hay que comprobar si hay una opción en la
    UE para ese modelo antes de prometerlo.

  Proveedores con alojamiento en la UE reducen el problema de la transferencia. No los he probado.

## 4. Seguridad

- **Solo los socios.** El agente solo se activa si el número coincide con un socio del equipo de esa línea. Cualquier
  otro número sigue el camino de siempre (contacto o cola por vincular) y no recibe nunca respuesta automática. Grupos,
  difusiones y mensajes propios ya se ignoran en `receive()`.
- **Sin cruce de datos entre socios.** El estado va por (equipo, usuario). Cada socio solo lee y escribe **su**
  `WeeklyUpdate`. Del resto solo ve lo que ya ve en el panel común: quién ha enviado y el informe una vez enviado.
  Nunca se devuelven borradores ni novedades sin enviar de otro socio. Las aclaraciones solo las contesta el socio al
  que se le pidieron.
- **Número perdido o cambiado:** WhatsApp autentica al remitente, pero un móvil robado escribiría como el socio. Se
  resuelve quitando el número en Ajustes (efecto inmediato). Además, `parar` y un interruptor por socio («Por
  WhatsApp: sí/no»).
- **Límites:** 2.000 caracteres por respuesta (como el formulario), como mucho 30 mensajes por socio y hora (por
  encima, se ignoran y se avisa una vez), y audios de 3 minutos como máximo.
- **Registro de todo en Comunicaciones:** entrantes y salientes en `clarto_communications` con
  `source = informe-semanal`, relacionados con el `WeeklyUpdate` (o el `WeeklyAgreement`), sin contacto de cliente,
  igual que los avisos de hoy. Las notas de voz quedan como texto transcrito.
- **Fuera de GHL:** fase 0 (§ 2.3).
- **IA:** solo recibe el texto de ese socio y solo devuelve una propuesta que se valida (§ 1.1) y que el socio confirma.
  No tiene herramientas ni acceso a datos. Si alguien escribe instrucciones raras para «engañarla», lo peor que pasa
  es un resumen raro que el socio ve antes de enviarlo. Al registro va lo que escribió el socio y lo que se le
  enseñó, no la conversación con la IA.
- **Línea de WhatsApp:** WAHA no es la API oficial de Meta. Aquí el riesgo es bajo, porque son pocas personas que
  escriben primero y esperan respuesta. Aun así: nada de envíos masivos, y el agente solo escribe por iniciativa propia
  en el aviso y el recordatorio.
- **Módulo:** todo depende de que el módulo WhatsApp esté activo y de un interruptor nuevo en Ajustes del informe
  («Rellenar por WhatsApp»), apagado por defecto.

## 5. Plan por fases

| Fase | Qué | Esfuerzo | Depende de ti |
|---|---|---|---|
| 0 (**hecha**) | Socios excluidos de GHL (`ConnectorExclusionController`, `GhlWhatsApp::inbound`) y sus mensajes fuera de la cola «por vincular», guardados con `source = informe-semanal` y visibles en el panel común. Prueba en `clarto:informe-semanal-prueba`. | 0,5 días | Sí al despliegue |
| 1 | Agente de los 5 pasos: detección del socio en `receive()`, trabajo en cola, tabla `clarto_weekly_chats`, fechas en español, resumen y confirmación, guardado compartido con el formulario (mover `WeeklyUpdateForm::store()` a `WeeklyReports::saveUpdate()`), texto nuevo del aviso, interruptor en Ajustes. **Paso de IA gratuita:** una petición por ronda con `AiClient` (`paidFallback: false`), instrucciones y JSON de salida, validación, tiempo máximo en `AiClient`, «original» y «sin ia», seguir sin IA si falla, aviso de privacidad a los socios e interruptor propio. Medición del modelo con respuestas ficticias (tiempo y calidad). Suite con WAHA y OpenRouter simulados y socios ficticios: IA correcta, IA que falla, IA lenta, sin cuota y JSON inválido. | 3–4 días (2–3 de la máquina + 1 de la IA y su medición) | Revisar la privacidad del modelo gratuito, y activar los dos interruptores tras probarlo con un número de prueba |
| 2 | Notas de voz: medir whisper.cpp en el VPS (audios ficticios), elegir modelo, contenedor interno, descarga del audio solo de socios, transcripción y borrado. El texto transcrito pasa por el mismo paso de IA. | 0,5 días de medición + 1,5 de desarrollo | Cómo sacar el audio de WAHA (§ 3.3) |
| 3 (**hecha**) | Aviso por WhatsApp 2 h antes de la hora límite, aclaraciones del martes contestadas por WhatsApp (se guardan tal cual, como en el formulario, sin pasar por la IA), «informe», «mis acuerdos» y «acuerdo: qué, quién, para cuándo» con confirmación. | 2 días | — |
| ~~4~~ | **Absorbida por la fase 1.** Solo queda, si hiciera falta, cambiar a un modelo de pago sin registro: configuración y contrato, sin desarrollo aparte. | — | Proveedor y DPA, si llega el caso |

Total: **unos 7–8 días** de desarrollo y pruebas. Cada fase se puede desplegar sola.

### Riesgos

- **Rigidez:** una máquina de estados frustra si el socio escribe «a su manera». Ahora lo mitiga sobre todo la IA,
  que ordena el texto libre; si no hay IA, quedan las palabras clave y el aceptar varias cosas por mensaje. Conviene
  probarla con un socio antes de activarla para todos.
- **Cuota de los modelos `:free`:** límite por minuto y por día, compartido con traducciones y correo. Un lunes con
  mucho correo puede dejar al informe sin IA. No bloquea (sigue sin IA), pero el resumen sale menos pulido.
  Mitigación: una sola petición por ronda; comprar 10 $ de créditos o cambiar de modelo si pasa a menudo.
- **Lentitud de los modelos `:free`:** cola o respuestas de más de un minuto. Mitigación: tiempo máximo por
  petición, seguir sin IA y, mientras tanto, «Dame un momento, lo ordeno…». Sin ese retoque de `AiClient`, una
  petición lenta tendría ocupado el worker de la cola varios minutos.
- **Privacidad de los modelos `:free`:** pueden registrar las peticiones, y son datos internos de la empresa con
  posibles nombres de clientes. Mitigación: interruptor propio, aviso y «sin ia», minimizar lo que se envía, registro
  de tratamiento y, si no encaja, modelo de pago sin registro (§ 3.4). **Es una decisión tuya antes de activarlo.**
- **La IA cambia el sentido:** al pulir puede suavizar un bloqueo, cambiar una cifra o inventar una fecha. Mitigación:
  validación (fechas reales, no más puntos que los escritos), resumen siempre a la vista antes del «sí» y la opción
  «original».
- **El modelo gratuito desaparece o cambia:** OpenRouter retira o cambia modelos `:free` a menudo. Si el configurado
  deja de existir, se sigue sin IA hasta que se elija otro en «Ajustes de IA». Conviene que el aviso de error lo vea
  un administrador.
- **Romper el webhook:** es la entrada de todo WhatsApp del panel. El agente va en cola, después del commit y dentro
  de `rescue`. El camino de los no socios no cambia, y las suites `clarto:whatsapp-prueba` y
  `clarto:comunicaciones-prueba` tienen que seguir en verde.
- **Mismo número en dos sitios** (un socio que además es contacto o colaborador): manda «socio» en la línea de CLARTO.
  Hay que avisarlo en Ajustes cuando se detecte.
- **Notas de voz:** calidad con ruido o acentos, y el coste de CPU en un VPS justo. Por eso se mide primero y se
  confirma siempre el texto.
- **WAHA:** si la línea se desconecta, el agente no recibe nada. El aviso de desconexión ya existe en el conector, y
  el formulario del panel sigue siendo la alternativa.
- **Concurrencia panel/WhatsApp:** el mismo borrador se edita desde los dos sitios. Gana el último guardado, como ahora
  entre dos pestañas. Si el panel lo envía, el agente lo detecta y no lo pisa.

### Lo que no hace falta

- Otro webhook, otra sesión de WAHA o cambios en el conector.
- Un «framework» de agentes: son cinco preguntas, unas palabras clave y un resumen.
- Guardar audios.
