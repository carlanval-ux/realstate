# Traspasos de negocios

Módulo `clarto-traspasos` (clave `traspasos`). Lleva la ficha del traspaso de un negocio (participantes, documentación, precios, arras, cobros, revisión independiente y otros servicios), calcula los
honorarios, genera el presupuesto y las hojas de encargo y los manda a firmar. El uso diario está en el manual del panel.

Este repositorio es público: la tarifa y las plantillas de Word **no están aquí ni deben estarlo**, tampoco en pruebas, ejemplos o
mensajes de commit. Son datos confidenciales de cada empresa y se cargan desde un archivo privado (**Traspasos → Tarifas → Cargar archivo
privado**). Las pruebas usan una tarifa inventada (`tests/Support/TransferTariff.php`).

## 1. Qué no hace

* **No calcula sin tarifa.** Hasta que haya una versión aprobada, «Módulos» lo muestra como «Pendiente de configurar».
* **No envía nada por su cuenta.** Un documento sale a firmar, y su enlace llega al cliente, solo cuando alguien pulsa el botón. Usa el proveedor de
  firma del panel (`docs/clarto/formularios-firma.md`) y las comunicaciones de siempre. Los avisos internos llegan solo a la campana.
* **No mueve dinero ni factura.** Las arras y los cobros son un registro. Lo más que hace es un albarán en borrador; enviarlo a facturar es cosa de
  «Albaranes».
* **No deriva a nadie.** «Otros servicios» es una lista con el permiso de cada persona. No avisa a otro departamento ni manda datos fuera, tampoco a GoHighLevel.

## 2. Piezas

| Pieza | Qué hace |
|---|---|
| `app/Transfers/Fees/Calculator` | El cálculo. Puro: sin base de datos y sin decimales de coma flotante; entran cadenas y salen céntimos |
| `app/Transfers/Fees/TariffRules` | Formato de la tarifa y qué debe cumplir para aprobarse |
| `app/Transfers/Quotes` | Único camino para guardar, generar, aceptar, revisar o rechazar un presupuesto |
| `app/Transfers/Transfers` | Lo mismo para la ficha: guardarla, vincular presupuestos y cambiar quién la lleva |
| `app/Transfers/People` | Participantes: contactos del panel con un papel en el traspaso |
| `app/Transfers/Requests` | Documentación pedida: lista, estados, archivos y quién puede abrir cada uno (`Requests::opens`) |
| `app/Transfers/Repricing` | Compara el precio de la ficha con el del presupuesto y prepara la versión nueva |
| `app/Transfers/Documents` | Qué documentos tiene cada pagador y cada participante, y qué dato entra en cada uno |
| `app/Transfers/Signatures` | Enviar a firmar, archivar lo firmado en papel, anular, mandar el enlace y descargar |
| `app/Transfers/SignatureFollowUp` | Lo que pasa cuando cambia una solicitud de firma: historial, campana y aceptación |
| `app/Transfers/Deposits` | Arras, exclusiva e importe fijo |
| `app/Transfers/Charges` | Lo que toca facturar, lo facturado y lo cobrado, y el borrador del albarán |
| `app/Transfers/Reviews` | Revisión independiente: hallazgos, conclusiones y documentos entregados |
| `app/Transfers/Leads` | Otros servicios de CLARTO para los participantes y su permiso para pasar sus datos |
| `app/Transfers/Indicators` | Cómo van los traspasos: se calcula al abrirlo y no guarda nada |
| `app/Transfers/PrivateSetup` | Lee el archivo privado y lo deja todo en borrador |
| `app/Transfers/TransferAccess` | Permisos y qué ve cada persona |
| `app/Filament/Transfers` | Las pantallas, en `TransfersCluster`: `QuoteResource` (Presupuestos), `TransferResource` (Operaciones) y `TariffResource` (Tarifas) |

Todo cambio pasa por estas clases, no por el modelo: bloquean la fila, comprueban el permiso y dejan historial. Un rechazo es una
`TransferException` con la clave del motivo.

**Tablas**

| Tabla | Qué guarda |
|---|---|
| `clarto_transfer_tariffs` | Versiones de la tarifa |
| `clarto_transfer_quotes` | Presupuestos (`TR-AAAA-00001`). `transfer_id` los une a su ficha |
| `clarto_transfer_payers` | Quién paga cada presupuesto |
| `clarto_transfer_counters` | Correlativos por empresa y año; `last_transfer` es el de las fichas |
| `clarto_transfers` | La ficha (`TN-AAAA-00001`). `economia` y `laboral` van cifradas |
| `clarto_transfer_people` | Contacto y papel, sin copiar sus datos. No se repite el mismo contacto con el mismo papel |
| `clarto_transfer_requests` | Cada documento pedido. `clave` es la de la lista habitual y evita duplicados |
| `clarto_transfer_signatures` | Une una solicitud de firma con su presupuesto y pagador, o con su traspaso y participante |
| `clarto_transfer_deposits` | Arras y desenlace, en céntimos. No se borra: se anula (`anulado_at`) |
| `clarto_transfer_charges` | Hitos marcados para facturar e importe fijo, con su `albaran_id`. En negativo, abonos. Se anulan, no se borran |
| `clarto_transfer_payments` | Cobros y devoluciones aparte de las arras, con IVA. Se anulan, no se borran |
| `clarto_transfer_reviews` | Una revisión de un presupuesto. Las conclusiones van cifradas |
| `clarto_transfer_findings` | Hallazgos. Descripción, evidencia y recomendación van cifradas |
| `clarto_transfer_reports` | Cada nota o informe entregado, con su versión, su archivo privado y su `sha256` |
| `clarto_transfer_leads` | Un servicio para un contacto que participa, cómo va y cómo y cuándo dio su permiso. No se borran |

`clarto_documents` tiene además `transfer_id` y `transfer_request_id`. Van sin clave foránea a propósito: en SQLite añadirla reconstruye la tabla.

**Textos:** `lang/*/traspasos.php`, `traspasos_motivos.php`, `traspasos_documentos.php` y, del P1, `traspasos_ficha.php`, `traspasos_participantes.php`,
`traspasos_documentacion.php`, `traspasos_firma.php` y `traspasos_arras.php`; del P2, `traspasos_cobros.php` y `traspasos_revision.php`; del P3, `traspasos_servicios.php` y `traspasos_indicadores.php`.

## 3. Cálculo

* Modalidades: `A`, comercialización integral; `B`, gestión con comprador identificado; `C`, revisión independiente. A y B se excluyen. C va sola
  o se suma a una de ellas, con su propio precio.
* **Paga una sola parte**, y lo impone el servidor (`Quotes::charged()`): en A, el vendedor; en B, quien la encarga; la revisión, quien la contrata.
  Los presupuestos antiguos repartidos (`Quote::shared()`) conservan su reparto, y solo ellos pueden cambiarlo.
* **De qué precio sale** (`entrada.origen_precio`): `inicial`, `recomendado` o `definitivo`. Con los dos primeros, los honorarios salen como estimación.
* **Precio cerrado.** `Quote::fixed()`: los honorarios no siguen al precio del traspaso, porque no hay fórmula (B, C) o llevan suplementos o ajustes.
  `Quote::closed()`: además, los calculados con el precio definitivo. Decide si los documentos hablan de estimación.
* **Precio de venta** (`Calculator::salePrice()`): precio del traspaso más honorarios del servicio, sin IVA. Solo en A. Es informativo y nunca entra en
  el cálculo.
* **Importe fijo** (`Calculator::fixedPart()`): la parte que no depende del precio o, si el tramo no la tiene, su mínimo; nunca más que los honorarios
  acordados. Solo en A.
* El servidor calcula siempre. Los importes que mande el navegador, salvo los de `entrada`, se ignoran.

**Recalcular** (`Repricing`). Guardar un precio en la ficha no toca ningún presupuesto. `proposal()` devuelve uno de estos estados y `apply()` solo
actúa con el primero:

| Estado | Qué pasa |
|---|---|
| `posible` | Mismo tramo: se cambia el precio de la simulación o se prepara una versión nueva, con la tarifa de siempre si estaba aceptado |
| `hecho` | Ya hay una versión con ese precio |
| `cerrado` | `fixed()`: solo cambia si cambia el alcance |
| `tramo` | Cae en un tramo distinto del contratado: se enseñan las dos cifras y no se recalcula (ver «Decisiones pendientes») |
| `no` | No se puede desde aquí, y `aviso` dice por qué: el encargo ya terminó con el importe fijo o es un antiguo repartido por importes |

El precio en negociación nunca propone nada.

## 4. Estados

**Presupuesto.** Simulación (`simulacion`) → Presupuesto generado (`emitido`) → Aceptado (`aceptado`). Aparte: Rechazado (`rechazado`) y Sustituido
(`sustituido`). «Caducado» no se guarda: es un presupuesto generado cuyo último día ya ha pasado.

* **Al generarlo se congelan** `entrada`, `resultado`, `tariff_id`, `total_cents` y `negocio` (`Quote::FROZEN`). El modelo rechaza cualquier
  cambio posterior. Solo se completan los datos de contacto de los pagadores.
* **Para generarlo** hacen falta la tarifa en vigor sin cambios desde que se guardó, el nombre del negocio y de cada pagador, la aprobación si
  hay ajustes a mano o una revisión sin precio fijado, y la comprobación de conflicto si llevamos el servicio y la revisión,
  aunque vayan en dos presupuestos del mismo traspaso (`Quotes::lacksConflictCheck()`).
* **Un cambio es otro presupuesto** (`replaces_id`). Si el anterior estaba solo generado, se sustituye al generar el nuevo. Si estaba aceptado,
  cuando todos aceptan el nuevo, que se calcula con la tarifa del primero.
* **Lo que ha cambiado no se pisa.** Cada cambio añade una línea al historial. La pantalla recuerda cuántas había (`Quote::changes()`) y, si ya hay
  otras, `Quotes` se niega con `ha_cambiado`: nadie aprueba ni sobrescribe algo que no ha visto. La ficha hace lo mismo, pero solo cuentan los
  guardados de la propia ficha (`Transfer::changes()`): subir un documento no molesta a quien la está editando.
* **De un presupuesto rechazado sale uno solo.** No se puede generar una segunda revisión mientras otra siga viva.

**Ficha.** `preparacion`, `disponible`, `negociacion`, `cerrado` y `descartado`. Los cambia la persona; el desenlace de unas arras pone el que
corresponda (`Deposits::OUTCOMES`) y anularlo devuelve el anterior (`estado_antes`).

**Documentación.** Ver `Requests::STEPS`. «Caducado» tampoco se guarda: sale de la fecha.

## 5. Tarifas

Cada empresa tiene sus versiones: `borrador`, `aprobada` y `retirada`. Una versión aprobada no se edita ni se borra; un cambio es la versión
siguiente. Se aplica la aprobada con la fecha más reciente que ya haya llegado (`Tariff::current()`). El modelo permite retirar una versión, pero
la pantalla todavía no tiene ese botón: para corregir un error se aprueba otra versión.

## 6. Permisos

Se comprueban en el servidor en cada petición y se editan en Roles.

| Permiso | Para qué | Comercial | Responsable | Administración |
|---|---|---|---|---|
| `traspasos.calcular` | Fichas, participantes, documentación no reservada, otros servicios, presupuestos e indicadores propios | Sí | Sí | Sí |
| `traspasos.tarifas_ver` | Ver las tarifas y la fórmula de un presupuesto | No | Sí | Sí |
| `traspasos.ajustar` | Ver todo lo de la empresa, cambiar quién lleva un traspaso, registrar arras y subir precios o ponerlos a mano | No | Sí | Sí |
| `traspasos.descuentos` | Hacer descuentos y aprobarlos | No | Sí | Sí |
| `traspasos.financiera` | Información económica y laboral de la ficha y documentación reservada | No | Sí | Sí |
| `traspasos.documentos` | Revisar, validar y quitar documentos | No | Sí | Sí |
| `traspasos.firmar` | Enviar a firmar, anular y archivar lo firmado en papel | No | Sí | Sí |
| `traspasos.facturacion` | Pestaña «Cobros»: marcar hitos y apuntar cobros y devoluciones | No | Sí | Sí |
| `traspasos.revisiones` | Pestaña «Revisión»: hallazgos, conclusiones e informes | No | Sí | Sí |
| `traspasos.tarifas_editar` | Crear, cargar y aprobar tarifas | No | No | Sí |

«Analista» no tiene ninguno. Las plantillas se activan en Formularios, que es solo de administradores. Con el módulo apagado no entra nadie; los
datos se conservan.

Preparar un albarán pide además poder abrir «Albaranes» (`AdminScreenFence`), que hoy es solo de administración.

**Documentación reservada** (contabilidad, impuestos, titularidad y personal). Quien no tiene `traspasos.financiera` puede entregarla, pero no
ver ni la petición ni el archivo, y el historial solo dice que hubo un cambio. Los archivos del traspaso no se listan en las fichas de contacto
ni de inmueble.

## 7. Documentos

Son plantillas de Word de «Formularios», con el prefijo `traspaso-`:

| Clave | De quién es | Se firma |
|---|---|---|
| `presupuesto` | Pagador | No |
| `encargo-vendedor`, `encargo-comprador`, `anexo-revision`, `modificacion` | Pagador | Sí, por enlace o en papel |
| `anexo-reparto` | Pagador; solo presupuestos antiguos repartidos | Sí, por enlace o en papel |
| `confidencialidad`, `acta-entrega` | Participante | Solo en papel |
| `solicitud-documentacion` | Participante | No |
| `nota-carencias`, `informe-revision` | Quien contrata la revisión | No |

La exclusiva va dentro de la hoja de encargo del vendedor: no hay plantilla aparte. Esa hoja se niega (`encargo_repartido`) si el vendedor no paga
todo el servicio.

* Se usa la versión activa más alta. Si no hay ninguna activa, el último borrador, con el aviso «BORRADOR · PENDIENTE DE REVISIÓN PROFESIONAL»
  en el campo `aviso_borrador`. Un borrador sin ese campo se rechaza. **Para enviar a firmar o archivar en papel tiene que estar activa.**
* Las plantillas son comunes a todas las empresas del panel (`FormTemplate` no tiene empresa); la tarifa sí es de cada una.
* Los PDF que se descargan no se guardan: cada uno se genera con la plantilla de ese momento. Lo enviado a firmar y lo firmado sí se guarda.
* Las marcas de firma (`{{…;type=signature;role=…}}`) solo viajan en el envío; al descargar se quitan.
* `Documents::fields()` deja fuera lo que un cliente no debe ver: la revisión y los datos de la otra parte, los ajustes, las aprobaciones, las
  notas y el resto de la tarifa. Solo el anexo de reparto lleva los nombres de los demás pagadores.
* **«Qué se transmite» (`bienes`) y «Condiciones especiales» (`condiciones`) salen en la hoja de encargo de la parte que paga.**
* Si la plantilla tiene un campo desconocido o partido por Word, no se genera el documento y se dice cuál es.
* Salen siempre en castellano.

## 8. Firma

* `Signatures::send()` crea la solicitud con `App\Signing\Signing` y la une al presupuesto. La llamada al proveedor va fuera de la transacción, con
  un bloqueo de caché por documento: dos clics no hacen dos envíos.
* Enviar no avisa al cliente. El enlace sale con `deliver()`, por WhatsApp o correo, y solo a quien es contacto.
* `SignatureFollowUp` escucha los cambios de la solicitud y nunca lanza excepciones: un fallo aquí no puede romper el webhook de firma.
* Con todos los documentos de un pagador firmados, `Quotes::acceptSigned()` anota su aceptación. Un rechazo al firmar no rechaza el presupuesto. Si
  el presupuesto ya no estaba en vigor, no se acepta nada: historial y campana.
* Sustituir o rechazar un presupuesto **anula** sus envíos pendientes. Si el proveedor falla, la página del presupuesto sigue ofreciendo «Anular el envío».

## 9. Arras

* Hace falta un presupuesto A aceptado y vinculado. Solo puede haber unas arras abiertas por traspaso.
* La exclusiva cuenta desde la firma de `encargo-vendedor` o, si no consta, desde la primera aceptación de la cadena de versiones. El plazo es
  `Deposits::MONTHS`.
* `Deposits::OUTCOMES` dice en qué estado queda el traspaso. Los de `Deposits::AFTER_DEPOSIT` exigen arras cobradas; los demás, estar en plazo de
  exclusiva.
* Al registrar el desenlace, los importes quedan congelados con el presupuesto del que salen (`cierre_quote_id`). Un error se anula entero y se
  registra de nuevo.
* Se liquida con todo lo cobrado por el servicio **de ese encargo**: sus arras y lo apuntado en «Cobros» que ninguna operación anterior haya liquidado ya
  (`Deposits::moved()`).

## 10. Cobros

* **Una cuenta** es lo que debe una parte por el servicio, o por la revisión, de un encargo (un presupuesto aceptado y los que sustituye). Cada
  apunte guarda su `quote_id`: el dinero de un encargo no paga otro.
* **Cada cargo** es el porcentaje acumulado de los hitos alcanzados sobre los honorarios de ahora, menos lo ya marcado. Así la suma es exacta y el
  siguiente hito recoge cualquier cambio de honorarios. Con todos marcados sale un «Ajuste», que puede ser negativo: es un abono y no lleva albarán.
* El IVA de cada cargo es el de la línea de su albarán. Los céntimos de redondeo frente al presupuesto ni se reclaman ni se devuelven.
* Con importe fijo, este sustituye a los honorarios del servicio. La revisión es otra cuenta y se debe por el trabajo hecho.
* Lo facturado se lee del albarán (`Albaran::INVOICED`). Un cargo con albarán no se anula: si es borrador, se borra antes; si ya se envió, lo rectifica
  la asesoría.
* El historial de la ficha también lo lee el comercial: de la revisión no guarda importes ni motivos, y los de los demás cobros solo los enseña con
  `traspasos.facturacion`.
* Producción usa SQLite. Si dos personas guardan a la vez, solo entra una; la otra recibe el aviso `ocupado` (`InTransfers::orSay()`).

## 11. Revisión independiente

* Se abre desde un presupuesto aceptado con revisión, una viva por cadena de versiones. El alcance se lee siempre de la versión en vigor.
  Si cambia quien la contrata, no sigue: se abre otra.
* Estados: `en_curso`, `nota_entregada`, `informe_entregado` y `cancelada`. Entregar el informe exige conclusiones y la cierra; reabrirla permite
  otra versión.
* Entregar guarda el PDF en el disco privado y no avisa a nadie. La descarga comprueba el `sha256`. Hace falta la plantilla activa.
* Los documentos son de una sola parte. No llevan evidencia, responsable ni fecha límite, y un documento pedido a la otra parte sale sin su nombre.
* Si hay documentación reservada, la nota pide además `traspasos.financiera`, porque nombra lo que falta.

## 12. Otros servicios e indicadores

**Otros servicios** (`Leads`). Solo para quien participa, uno vivo por contacto y servicio.

* `derivada` y `ganada` exigen permiso: cómo lo dio y qué día. No sirve `Party::consent_at`, que es para mensajes comerciales y no para ceder datos.
* El permiso solo se quita con `Leads::withdraw()`: lo derivado vuelve a `interesado` y el historial conserva cuándo se dio y se retiró. Una pantalla
  antigua no puede devolverlo (`Lead::mark()`).
* Si la persona deja de participar o se borra su contacto, sus servicios se quedan y se pueden cerrar, pero no derivar.
* Enviarlo a otro sistema es una decisión pendiente (apartado 15).

**Indicadores** (`Indicators`). Cada uno ve lo de `TransferAccess::limit()`; el desglose por comercial pide `traspasos.ajustar` y los honorarios,
`traspasos.facturacion`.

* Las versiones de un presupuesto cuentan como una, en el periodo del primer `emitido_at`. La fecha de cierre es la última línea del historial que puso
  `cerrado`.
* Los honorarios suman las mismas cuentas que «Cobros» (`Charges::totals()`): no hay otro cálculo. Con 200 traspasos, unas 500 consultas y 0,3 s. Con miles
  habría que guardar las sumas.
* Medido con 200 traspasos: la lista va por páginas y ninguna consulta suya ni de las pestañas pasó de 2 ms. Por eso no se han añadido índices.

## 13. Carga del archivo privado

Desde la pantalla de Tarifas o en el servidor:

```bash
php artisan clarto:traspasos-cargar {archivo} --equipo=ID --usuario=correo
```

El archivo es un JSON con la tarifa y las plantillas en Word. Entra todo o nada, siempre como borrador, y no se conserva. Cargar dos veces lo
mismo no añade nada; lo que haya cambiado entra como versión nueva. Después hay que **aprobar la tarifa** en Tarifas y, tras la revisión
profesional, **activar las plantillas** en Documentación → Formularios.

## 14. Puesta en marcha

1. Ejecutar las migraciones. Las `2027_02_25_*` (P1) y `2027_02_26_*` (P2) crean las tablas y dan los permisos nuevos a Responsable y
   Administración; los que ya hubiera no se tocan. La `2027_02_27_*` (P3) solo crea una tabla.
2. Repasar en Roles que cada perfil tiene lo de la tabla del apartado 6.
3. Cargar el archivo privado actualizado: trae las plantillas nuevas y las cambiadas, como borrador. Uno con los
   documentos de la revisión solo entra con el P2 publicado.
4. Pasar **todas** las plantillas `traspaso-*` por la revisión profesional y activarlas. Hasta entonces no se puede enviar ni archivar nada firmado.
5. Comprobar la firma en Proveedores de servicios: si está en modo de prueba, los envíos son simulados.
6. Comprobar `config('clarto.empresa')`: de ahí salen el representante y el correo de quien firma por la empresa.
7. Comprobar que el módulo de documentos está encendido. Sin él se ve la lista, pero no se puede subir nada.
8. Los presupuestos anteriores siguen valiendo. Se unen a una ficha con «Crear ficha del traspaso» o «Vincular uno que ya existe».

## 15. Decisiones pendientes

* **Cambio de tramo (jurídico).** Si el precio recomendado o el definitivo cae en otro tramo, falta decidir qué cuenta se aplica: la contratada o la del
  tramo nuevo. Hasta entonces la pantalla enseña las dos y no deja recalcular. El sitio que cambiar es el estado `tramo` de `Repricing`.
* **IVA de lo que se retiene de las arras (asesoría).** Se registra con IVA; falta confirmarlo.
* **Precio de venta ante un consumidor (jurídico).** Hoy se enseña con el IVA de los honorarios aparte. Falta saber si, cuando el comprador es
  consumidor, hay que anunciarlo con impuestos incluidos.
* **Tope del importe fijo (propiedad).** Que no pase de los honorarios acordados es un criterio del programa: falta confirmarlo.
* **Otros servicios en GoHighLevel (propiedad).** Hoy solo quedan apuntados en el panel. Falta decidir si se crea una oportunidad allí al derivarlos.

## 16. Pruebas

`tests/Unit/Transfers` cubre el cálculo, el reparto antiguo y las reglas de la tarifa. `tests/Feature/Transfers` cubre los presupuestos, la ficha, los
participantes, la documentación, la firma, las arras, los cobros, la revisión, otros servicios, los indicadores, los documentos, los permisos, las pantallas y la carga privada.

```bash
vendor/bin/pest tests/Unit/Transfers tests/Feature/Transfers
```
