# Captación automatizada de inmuebles

Módulo `clarto-captacion-automatizada`. Acompaña a los propietarios que venden por su cuenta, desde el anuncio que ya ha traído
[CASAFARI](casafari.md) hasta el encargo. **Viene apagado y en simulación.** El uso diario está en el manual del panel.

Este repositorio es público: los textos comerciales, los servicios, los honorarios, los teléfonos y los calendarios no están
aquí. Son datos de cada empresa y se cargan desde un archivo privado (**Configuración › Importar textos y servicios**).

## 1. Qué no hace

* **No consulta CASAFARI.** Lee la tabla de particulares que llenan las búsquedas programadas. Su coste añadido es cero, y hay una
  prueba que falla si alguna vez sale una petición.
* **No escribe a nadie sin algo que lo autorice.** Cumplir los criterios (*elegible*) y poder recibir mensajes (*autorizado*) son
  cosas distintas. A *autorizado* solo se llega con `Funnel::grant()`, que guarda qué lo autoriza: un permiso del propietario o el
  criterio que ha validado el servicio jurídico de la empresa (`criterio_contacto`, texto privado de cada equipo). Con ese texto
  escrito, `Funnel::underCriterion()` autoriza solo a los particulares elegibles y la campaña les escribe primero. Consta como
  `juridico`, nunca como consentimiento del propietario. Vaciarlo detiene los mensajes de quien aún no ha contestado.
* **No depende de la lista de llamadas de CASAFARI.** Son dos circuitos sobre los mismos anuncios. Comparten bajas y duplicados;
  además, pasan a la lista la cita, el encargo y el «no me interesa», y de ella cuentan `captado`, «no quiere», «vendido» y
  «agencia» (`Lead::closed()`). Lo demás que se apunta en una no cambia la otra.
* **No da tareas.** Lo ordinario para una persona es la llamada, su resultado y las condiciones del encargo.
* **No usa otro número.** Si el de captación falla, se suspende y espera a que una persona lo revise.
* **No inventa.** CASAFARI da el título del anuncio, pero no la descripción: la oposición a agencias se busca en el título. Si a un
  mensaje le falta un dato, no sale.

## 2. Piezas (`app/Capture`)

| Clase | Qué hace |
|---|---|
| `Engine` | Cada cinco minutos, empresa por empresa. Un paso que falla no detiene los demás |
| `Ingest`, `Classifier`, `Profiles` | Pasan los anuncios de venta a oportunidades y los clasifican con las reglas editables |
| `Funnel` | Único camino para cambiar de estado. Pide motivo y aplica lo que se deriva: mensajes, bajas y ficha de CASAFARI |
| `Closers` | Reparte por zona, capacidad, ausencias, principal y suplente |
| `Campaigns` | Qué le falta a una campaña, a quién escribiría y qué mensajes pone en cola |
| `Sender` | Única puerta de salida. Vuelve a comprobar todo justo antes de cada mensaje |
| `Inbound` | Respuestas, bajas, entregas y estado del número. Las bajas cuentan aunque el módulo esté apagado |
| `Agenda` | Huecos y citas, con los horarios de Liberu o con los calendarios de GoHighLevel |
| `Autopilot` | Hace avanzar o cierra cada oportunidad sin que nadie la mueva |
| `Drafts` | Envía el borrador del contrato y, si el propietario lo esperaba, arranca sus seguimientos solo si ha salido |
| `Proposals` | Solo abre las propuestas en PDF que ya se enviaron: no se envía ninguna más |
| `Mandates` | Encargo de venta: datos, firma, varios titulares y copia firmada |
| `Notices` | Avisos a quien lleva la oportunidad: panel, WhatsApp y correo, una vez por motivo |
| `Ghl` | El mismo embudo en GoHighLevel, en los dos sentidos. Opcional |
| `Metrics` | Cifras contadas a partir del registro de actividad. `control()` es la tabla «Control diario por zona» |
| `PrivateSetup` | Importa el archivo privado, siempre como borrador |

Las pantallas están en `app/Filament/Capture`. Comparten con las de CASAFARI el periodo (`App\Casafari\Period` y `PicksPeriod`), las tarjetas
(`casafari::tarjetas`) y la gráfica (`TrendChart`, con sus números en una tabla). Las tablas empiezan por `clarto_captacion_`. Los permisos son
`captacion_auto.metricas`, `.comercial`, `.operar` y `.configurar`, y se comprueban en el servidor en cada empresa.

## 3. Estados

Detectado → Clasificado → Elegible → Pendiente de permiso → Autorizado → Contactado → Conversación → Cualificado → Cita
concertada → Cita pendiente de resultado → Propuesta y seguimiento → Encargo de venta → Inmueble captado. Aparte: Cita cancelada, Perdido,
Descartado y Baja. A Inmueble captado solo se llega con la firma.

Los anuncios se vuelven a clasificar cuando cambian, cuando cambian las reglas y una vez al día, porque envejecen. Después
del primer contacto ya no. Un anuncio cuenta como «lleva tiempo en venta» desde los 30 días. Lo que se cerró por plazo sin haber
encajado en ningún perfil vuelve si más adelante encaja.

Solo se trabajan los municipios de las zonas comerciales en uso (`Area::covered()`, la misma cobertura que la lista de llamadas). Cuando cambian,
en la siguiente vuelta `Ingest` clasifica de nuevo lo que aún no se ha escrito y pasa a Descartado (`fuera_de_zona`) a quien está Autorizado o
Contactado sin haber contestado: se anulan sus mensajes pendientes y se conserva su historial. Conversación y los estados posteriores no se tocan. Si
la zona vuelve, vuelve lo que no se había escrito; a quien ya se escribió no se le empieza otra vez.

Lo que no tiene salida no se queda esperando: pasa solo a Perdido, con su motivo. Son los anuncios sin teléfono (vuelven si más
adelante aparece uno), las agencias (si es un error, se devuelven a Clasificado desde la ficha), los números sin WhatsApp a los
que nunca se llegó a escribir y los demás anuncios de un propietario al que ya se ha escrito. Nada de eso toca la lista de llamadas.

Nadie tiene que mover el embudo. Avanza con lo que pasa: mensaje enviado, respuesta, interés, cita, cita pasada (a las
`cita_cierre_h` horas), encargo firmado (`Funnel::mandateSigned()`) o plazo vencido (`plazos`, en días sin novedades; 0 no cierra
nunca). Lo que estuvo apagado o parado no cuenta para el plazo. Quien escribe después de cerrarse vuelve a Conversación.

* Quien escribe primero al número de captación está pidiendo información: el permiso se apunta solo, con la fecha. A quien pidió
  que no llamaran agencias se lo apunta una persona.
* Una cita pasada espera su resultado: no cuenta como hecha hasta que alguien lo apunta. Se le pide a quien la lleva 1, 24 y 72 horas después.
* Tras una cita anulada o fallida se ofrece otra, una vez, con el texto `reagendar` aprobado.
* `ia_respuestas` (apagado) lee las respuestas con la IA del panel, sin números, y solo acepta tres palabras. Si no, decide una persona.

## 4. Qué frena un mensaje

Módulo apagado, parada general, comunicación apagada, baja, sin autorización, caducada o con el criterio retirado, anuncio retirado,
campaña parada, mismo propietario en otra secuencia, captado o cerrado por el equipo en CASAFARI (`Lead::closed()`), aviso legal incompleto, fuera de horario o festivo, límite diario, número no disponible, dato que falta, texto sin aprobar o, en «tenemos un comprador», que la búsqueda ya
no siga activa.
El motivo queda en el registro.

* Cada mensaje tiene una clave única: no se crea dos veces. Y nadie recibe dos primeros mensajes, aunque cambie la campaña.
* Lo que se canceló sin salir se retoma si desaparece la causa, salvo baja, respuesta o fin de la secuencia.
* Los recordatorios de cita tienen su propio horario, de lunes a sábado de 10:00 a 20:30: si tocan fuera, se adelantan al último hueco
  permitido. Las confirmaciones y los recordatorios salen antes que los demás mensajes. La confirmación de una
  cita recién acordada y lo que escribe una persona salen en el momento, y ninguno de los tres cuenta para el límite diario.
* **De uno en uno.** Una campaña manda un solo mensaje y descansa una o dos vueltas del motor (`Sender::REST`), que pasa cada
  cinco minutos: salen cada 5 o 10. Los demás mensajes van con 20 a 40 segundos entre uno y otro, cuatro por vuelta como mucho.
* Se marca como «enviando» antes de salir. Si el servidor se corta en ese momento, queda como error y **no se repite**.
* Los simulados no cuentan como enviados: al pasar a real, la secuencia empieza de cero.
* Al aprobar otra versión de un texto, la usan también los mensajes que aún no han salido. Cada mensaje guarda su versión.

## 5. Bajas

«No quiere que le contactemos», BAJA, STOP, «no me contactéis» o una baja en GoHighLevel hacen lo mismo:

1. Se cancelan los mensajes y las citas.
2. El teléfono entra en la lista de bajas de WhatsApp, la misma que respeta el resto del panel.
3. Se borran sus anuncios de CASAFARI y queda solo una huella, para que ninguna búsqueda los traiga de vuelta.
4. Se borran su nombre, su teléfono y las conversaciones. Se conservan las cifras.
5. Si estaba en GoHighLevel, se le marca «no molestar» y se le quita la etiqueta del agente, aunque aquí esté todo apagado o parado.

Si la pide por WhatsApp, recibe al momento un único mensaje que se lo confirma, a cualquier hora y aunque el módulo esté apagado. Si ese mensaje no
puede salir, la baja queda hecha igual y se avisa al equipo para que le conteste.

Si WhatsApp oculta el número de quien pide la baja, el envío se suspende hasta que una persona lo mire en el teléfono.

## 6. Número de WhatsApp

Usa una sesión propia, `captacion-<empresa>`, en el mismo servicio que ya tenemos. Se suspende sola con tres rechazos seguidos,
al desconectarse o si se vincula el número de otra línea.

En GoHighLevel la línea tiene su propio canal. El conector solo deja salir una respuesta si coinciden el canal, la etiqueta «wa: +34…» del
contacto y el número por el que ya habla. Si no, la bloquea y lo dice: nunca usa otro número.

Los colaboradores y los socios no pasan a GoHighLevel, así que el agente no les contesta. Para probar hace falta un móvil que no sea suyo.

## 7. GoHighLevel

Apagado no recibe ninguna llamada, salvo para comunicar una baja, cerrar lo que ya no sigue o retirar el agente a quien ya estaba allí.
Encendido, llegan solo quienes están autorizados, con referencia, municipio, perfil, servicio, fase y responsable; nunca el anuncio.

**Un solo embudo en dos sitios.** `ghl_fase` guarda el último estado en el que los dos estuvieron de acuerdo.

| Quién se ha movido | Qué se hace |
|---|---|
| Solo Liberu | Se lleva a GoHighLevel al momento, y si falla, en la vuelta de cinco minutos |
| Solo GoHighLevel | Se aplica aquí si una persona podría hacerlo (`Funnel::BY_HAND`); si no, se devuelve a su fase |
| Los dos | Vale Liberu |
| Baja, descartado o perdido | Cada uno tiene su fase allí, con su motivo |

* El valor de la tarjeta (`monetaryValue`) son nuestros honorarios sin IVA (`Opportunity::fee()`), nunca el precio del inmueble. Se envía
  desde que hay condiciones acordadas o propuestas y se corrige si cambian. Mientras no las hay, no se toca.
* Cada estado necesita su fase. Sin las trece no se enciende. Al elegir el embudo se emparejan por el nombre.
* No necesita flujos de trabajo: cada cinco minutos lee el embudo y, de quien está hablando, su contacto y sus citas. El agente
  apunta el resultado en el campo de contacto `captacion_resultado` (`interesado`, `sin_interes`, `no_elegible`, `persona`, `baja`) y el interés en `captacion_interes` (`alto`, `medio`, `bajo`,
  `sin_interes`, `no_elegible`). «No elegible» descarta la oportunidad.
* El agente recibe en `captacion_ficha` los datos del inmueble que ya se conocen, nunca el texto del anuncio, y escribe en
  `captacion_resumen` lo que averigua, una línea por dato. Solo escribe en campos vacíos: Liberu los vacía al leerlos y va juntando las
  líneas. Lo guarda cifrado, lo enseña arriba en la ficha y lo borra en los dos sitios con una baja.

* La clave es de una sola empresa: las demás no ven este apartado.
* Necesita un embudo propio: el de los encargos abre fichas por su cuenta al ganar.
* Avisos de vuelta, opcionales, para no esperar a la siguiente lectura: `POST /api/v1/ghl/captacion`, con la clave de los demás avisos. Campos: `evento` (`cita`, `baja`, `humano`,
  `cualificado`, `sin_interes`, `respuesta`, `lectura`), `contact_id` y `cita_id`. `lectura` relee el contacto entero al momento. Las citas
  se vuelven a leer de GoHighLevel.
* Los recordatorios de cita los manda siempre Liberu, también los de las citas que da el agente: los calendarios de GoHighLevel no avisan
  al propietario. La confirmación solo sale si la cita se ha dado aquí; el agente ya la confirma en la conversación.
* Si falla cinco veces seguidas, avisa a quien lleva la oportunidad.
* Identificadores: contacto y oportunidad de GoHighLevel, `captacion_referencia` (oportunidad de Liberu), `captacion_inmueble` (anuncio),
  `captacion_campana` (campaña) y el de cada cita, que se guarda aquí.
* Los textos del agente se descargan en **Agente de IA** y se pegan allí. No llevan los servicios ni sus condiciones: son para la llamada.
* Dar citas desde Liberu en sus calendarios (`agenda_ghl`) necesita que la clave tenga permiso de calendarios. Leer las que da el
  agente no lo necesita.
* **El agente se separa por canal y por etiqueta.** Escucha solo el canal de captación y solo a contactos con la etiqueta `…-agente`.
  No se puede encender hasta anotar la prueba.
* **Agendas rotativas.** Varias personas comparten los mismos dos calendarios y GoHighLevel reparte. `Agenda::booked()` deja la oportunidad a quien
  recibe la cita, y `Agenda::hand()` la cambia si allí se la dan a otra persona. Un encargo en marcha no cambia de manos. Los huecos se piden
  para la persona concreta (`userId`).

**Quién manda en cada estado**

| Estado | Lo decide |
|---|---|
| Detectado, clasificado, elegible, autorizado | Liberu |
| Contactado | Liberu, al enviar el primer mensaje |
| Conversación | Liberu, al recibir la respuesta en el número de captación |
| Cualificado, sin interés, no elegible | El agente en GoHighLevel, o la lectura con IA de Liberu si el agente está apagado. Nunca los dos |
| Cita concertada, cambiada o cancelada | El calendario de GoHighLevel, o la agenda de Liberu si `agenda_ghl` está apagado |
| Propuesta y seguimiento, encargo de venta | El resultado de la llamada, apuntado en Liberu o en GoHighLevel |
| Captado | Liberu, solo con el encargo firmado |
| Perdido, descartado, baja | Cualquiera de los dos, al momento |

**Quién envía cada cosa.** Primer mensaje, seguimiento único, confirmación de las citas dadas en el panel, recordatorios y volver a dar cita:
Liberu. Conversación y confirmación de la cita que da el agente: el agente. Los calendarios y flujos de GoHighLevel no escriben al propietario.

## 8. Cifras (`Metrics`)

Cada propietario cuenta una vez en cada paso, por la fecha en que llegó. Tasas: respuesta y citas sobre los contactados; cualificación sobre los
que han conversado (quien concierta cita cuenta como cualificado); asistencia sobre las citas ya pasadas. El coste por cita usa las
realizadas. Las citas sin confirmar no cuentan como asistencia, y los mensajes simulados no entran en «Por primer mensaje».
`Metrics::series()` da cada cifra a lo largo del periodo, por días, semanas o meses según lo largo que sea. «Por primer mensaje» separa por texto y versión.

## 9. Pruebas

`tests/Feature/Intelligence/CaptacionAutomatizadaTest.php` recorre los casos de aceptación con datos inventados y servicios
simulados. Cualquier petición que no esté simulada hace fallar la prueba.
