# Traspasos de negocios

Módulo `clarto-traspasos` (clave `traspasos`). Calcula los honorarios del traspaso de un negocio, los reparte entre quienes pagan y genera el
presupuesto y las hojas de encargo. El uso diario está en el manual del panel.

Este repositorio es público: la tarifa y las plantillas de Word **no están aquí ni deben estarlo**, tampoco en pruebas, ejemplos o
mensajes de commit. Son datos confidenciales de cada empresa y se cargan desde un archivo privado (**Traspasos → Tarifas → Cargar archivo
privado**). Las pruebas usan una tarifa inventada (`tests/Support/TransferTariff.php`).

## 1. Qué no hace

* **No firma ni envía nada.** Genera los PDF y anota las aceptaciones a mano. La firma electrónica desde esta pantalla está pendiente.
* **No calcula sin tarifa.** Hasta que haya una versión aprobada, «Módulos» lo muestra como «Pendiente de configurar».
* **No avisa fuera del panel.** Pedir una aprobación y responderla llegan solo a la campana.
* **No llama a servicios externos** ni necesita ninguna cuenta.

## 2. Piezas

| Pieza | Qué hace |
|---|---|
| `app/Transfers/Fees/Calculator` | El cálculo y el reparto. Puro: sin base de datos y sin decimales de coma flotante; entran cadenas y salen céntimos |
| `app/Transfers/Fees/TariffRules` | Formato de la tarifa y qué debe cumplir para aprobarse |
| `app/Transfers/Quotes` | Único camino para guardar, generar, aceptar, revisar o rechazar. Bloquea la fila, comprueba el permiso y deja historial |
| `app/Transfers/Documents` | Qué documentos tiene cada pagador y qué dato entra en cada uno |
| `app/Transfers/PrivateSetup` | Lee el archivo privado y lo deja todo en borrador |
| `app/Transfers/TransferAccess` | Permisos y qué presupuestos ve cada persona |
| `app/Filament/Transfers` | Las pantallas: `QuoteResource` (Presupuestos) y `TariffResource` (Tarifas), en `TransfersCluster` |

Tablas: `clarto_transfer_tariffs`, `clarto_transfer_quotes`, `clarto_transfer_payers` y `clarto_transfer_counters` (la referencia
`TR-AAAA-00001`, correlativa por empresa y año). Textos: `lang/*/traspasos.php`, `traspasos_motivos.php` y `traspasos_documentos.php`.

## 3. Cálculo

* Modalidades: `A`, comercialización integral; `B`, gestión con comprador identificado; `C`, revisión independiente. A y B se excluyen. C va sola
  o se suma a una de ellas, con su propio precio.
* El precio del servicio es uno. El reparto se hace después y siempre suma ese precio: los céntimos sueltos se asignan, no se pierden.
* La revisión no se reparte: la paga entera quien la contrata.
* El servidor calcula siempre. Los importes que mande el navegador, salvo los de `entrada`, se ignoran.

## 4. Estados del presupuesto

Simulación (`simulacion`) → Presupuesto generado (`emitido`) → Aceptado (`aceptado`). Aparte: Rechazado (`rechazado`) y Sustituido
(`sustituido`). «Caducado» no se guarda: es un presupuesto generado cuyo último día ya ha pasado.

* **Al generarlo se congelan** `entrada`, `resultado`, `tariff_id`, `total_cents` y `negocio` (`Quote::FROZEN`). El modelo rechaza cualquier
  cambio posterior. Solo se completan los datos de contacto de los pagadores.
* **Para generarlo** hacen falta la tarifa en vigor sin cambios desde que se guardó, el nombre del negocio y de cada pagador, la aprobación si
  hay ajustes a mano o una revisión sin precio fijado, y la comprobación de conflicto si el servicio va con la revisión.
* **Un cambio es otro presupuesto** (`replaces_id`). Si el anterior estaba solo generado, se sustituye al generar el nuevo. Si estaba aceptado,
  cuando todos aceptan el nuevo, que se calcula con la tarifa del primero.
* **Cambiar el reparto** no recalcula: conserva el total y pide de nuevo todas las aceptaciones.

* **Lo que ha cambiado no se pisa.** Cada cambio añade una línea al historial. La pantalla recuerda cuántas había (`Quote::changes()`) y, si ya hay
  otras, `Quotes` se niega con `ha_cambiado`: nadie aprueba ni sobrescribe algo que no ha visto.
* **De un presupuesto rechazado sale uno solo.** No se puede generar una segunda revisión mientras otra siga viva.

## 5. Tarifas

Cada empresa tiene sus versiones: `borrador`, `aprobada` y `retirada`. Una versión aprobada no se edita ni se borra; un cambio es la versión
siguiente. Se aplica la aprobada con la fecha más reciente que ya haya llegado (`Tariff::current()`). El modelo permite retirar una versión, pero
la pantalla todavía no tiene ese botón: para corregir un error se aprueba otra versión.

## 6. Permisos

Se comprueban en el servidor en cada petición y se editan en Roles.

| Permiso | Para qué | Comercial | Responsable | Administración |
|---|---|---|---|---|
| `traspasos.calcular` | Calculadora y presupuestos propios | Sí | Sí | Sí |
| `traspasos.tarifas_ver` | Ver las tarifas y la fórmula de un presupuesto | No | Sí | Sí |
| `traspasos.ajustar` | Ver todos los presupuestos, subir precios o ponerlos a mano | No | Sí | Sí |
| `traspasos.descuentos` | Hacer descuentos y aprobarlos | No | Sí | Sí |
| `traspasos.tarifas_editar` | Crear, cargar y aprobar tarifas | No | No | Sí |

«Analista» no tiene ninguno. Con el módulo apagado no entra nadie; los datos se conservan.

## 7. Documentos

Son plantillas de Word de «Formularios», con estas claves: `traspaso-presupuesto`, `traspaso-encargo-vendedor`, `traspaso-encargo-comprador`,
`traspaso-anexo-reparto`, `traspaso-anexo-revision` y `traspaso-modificacion`.

* Se usa la versión activa más alta. Si no hay ninguna activa, el último borrador, con el aviso «BORRADOR · PENDIENTE DE REVISIÓN PROFESIONAL»
  en el campo `aviso_borrador`. Un borrador sin ese campo se rechaza.
* Las plantillas son comunes a todas las empresas del panel (`FormTemplate` no tiene empresa); la tarifa sí es de cada una.
* Los PDF no se guardan: cada descarga se genera de nuevo con la plantilla de ese momento.
* `Documents::fields()` deja fuera lo que un cliente no debe ver: la revisión y los datos de la otra parte, los ajustes, las aprobaciones, las
  notas y el resto de la tarifa. Solo el anexo de reparto lleva los nombres de los demás pagadores.
* **«Qué se transmite» (`bienes`) y «Condiciones especiales» (`condiciones`) salen en las hojas de encargo de las dos partes.**
* Si la plantilla tiene un campo desconocido o partido por Word, no se genera el documento y se dice cuál es.
* Salen siempre en castellano.

## 8. Carga del archivo privado

Desde la pantalla de Tarifas o en el servidor:

```bash
php artisan clarto:traspasos-cargar {archivo} --equipo=ID --usuario=correo
```

El archivo es un JSON con la tarifa y las plantillas en Word. Entra todo o nada, siempre como borrador, y no se conserva. Cargar dos veces lo
mismo no añade nada; lo que haya cambiado entra como versión nueva. Después hay que **aprobar la tarifa** en Tarifas y, tras la revisión
profesional, **activar las plantillas** en Documentación → Formularios.

## 9. Pruebas

`tests/Unit/Transfers` cubre el cálculo, el reparto y las reglas de la tarifa. `tests/Feature/Transfers` cubre el ciclo del presupuesto, las
versiones, los documentos, los permisos, las pantallas y la carga privada.

```bash
vendor/bin/pest tests/Unit/Transfers tests/Feature/Transfers
```
