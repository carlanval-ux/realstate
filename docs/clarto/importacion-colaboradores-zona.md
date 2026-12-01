# Importar a un colaborador nacional que solo autoriza una zona (caso Grocasa · Sagunto)

Análisis y diseño del 01/12/2026. Amplía [importacion-colaboradores.md](importacion-colaboradores.md), que explica el
importador básico: autorización por escrito, borradores, marca blanca, fotos y retirados.

## En pocas palabras

- **El importador que ya tenías sirve para Grocasa casi tal cual.** Le faltaban tres cosas, y ya están hechas en esta rama:
  1. un **ámbito autorizado** por colaborador (municipios, códigos postales, provincias, operación, tipo y precio), con un
     **segundo filtro** que revisa cada ficha;
  2. un **adaptador de Grocasa** que lee los datos exactos que la propia ficha lleva incrustados, sin IA;
  3. **bajas confirmadas** y **alarma** si la web cambia. El sitemap de Grocasa está incompleto, así que antes de retirar
     un inmueble se vuelve a abrir su ficha.
- **Marcas de agua.** Pediste quitar las de Grocasa y poner las de CLARTO:
  - **Poner la de CLARTO** ya está hecho. Se estampa siempre, en las fotos propias y en las importadas, en la copia que
    sirve el catálogo (clarto.es y los demás canales); el archivo guardado no cambia.
  - **Quitar la de Grocasa**: se aprende su marca de sus propias fotos y se resta exacta; IOPaint solo rellena el logotipo
    opaco. Solo se enciende con la casilla «Autoriza a retirar sus marcas de agua» y con la cláusula del acuerdo.
  - **Sin supervisión** con la casilla «Publicar automáticamente»: fotos limpias, textos SEO propios y publicación solos
    (ver «Proceso automático»).
- **Todo está apagado.** Sin la fecha de la autorización por escrito no se hace ni una petición. Encender la importación
  real le toca a la sesión orquestadora, con tu sí.

**Cómo queda (decidido el 01/12/2026):**
- **Un feed de Grocasa no es viable.** Se importa leyendo su web con el adaptador y se quita la marca restándola
  (ver «Proceso automático»).
- **El acuerdo tiene que recoger por escrito** el permiso para quitar su marca y poner la de CLARTO.
- **Se publica en clarto.es y en otros canales de captación, nunca en portales.**

## Qué vi en grocasa.com (01/12/2026, solo lectura, 7 peticiones y 1 foto)

| Qué | Resultado |
|---|---|
| `robots.txt` | Deja entrar a cualquier robot salvo en `/legal/*`, `/landing/*` y los PDF. Algunas líneas están mal formadas (varias reglas en una sola), pero el lector de CLARTO las tolera. No pide pausa entre peticiones. |
| Búsqueda `…/inmuebles/busqueda?operation_type=buy&municipality=7204&full_address=Sagunto/Sagunt` | **Error 500 y página en blanco**, con nuestro robot y con un navegador normal. No sirve como origen. `7204` es un número interno de Grocasa, no el código INE de Sagunto (46220), y no se ha podido comprobar si filtra bien. |
| API de la búsqueda | La web carga los resultados de `back.grocasa.com/api/properties/search/list`, una API interna. **No la he usado**: no es pública ni está documentada. Pedir permiso para usarla: no viable (propietario, 01/12/2026). |
| Sitemap | `sitemap.xml` es un índice que apunta, entre otros, a `sitemaps/properties.xml`: **363 inmuebles de toda España, 17 de Sagunto** (todos con URL `…-en-sagunto-sagunt-valencia`). **Está incompleto**: una ficha de Sagunto enlazaba a otra (GV1_1004816) que no figura en el sitemap. Además, escribe las etiquetas `<loc>` partidas en varias líneas, y el importador antiguo no las leía (ya está corregido). |
| Ficha de inmueble | Es una página React que lleva **todo el anuncio en JSON** (`window.__PRELOADED_STATE__`): referencia (`GV1_…`), precio, operación, tipo, m² construidos y útiles, habitaciones, baños, año, estado, certificado energético (letra y cifras; «999» = en trámite), unas 40 características sí/no, municipio («Sagunto/Sagunt»), provincia, coordenadas, descripción, todas las fotos con su orden, plano y vídeo. **No trae calle ni código postal.** También lleva el teléfono y los datos de la oficina, contadores de visitas y contactos, y una simulación de hipoteca: **nada de eso se importa**. |
| Fotos | Están en un almacenamiento de Metodic (`metodic.s3…/images/portals/…`), a 1672×941. **Llevan dos marcas**: una «G» grande y semitransparente en el centro y el logotipo «Grocasa» abajo a la derecha. La «G» central es lo difícil de quitar (ver «Marcas de agua»). |
| Descripción | Empieza por «Grocasa Inmobiliaria presenta…». La marca blanca existente ya quita esa frase del texto público y guarda el original para el equipo. |
| Condiciones de uso | Están en `/legal/aviso-legal`, que su `robots.txt` cierra a los robots, así que no las he leído. Lo que valga para nosotros lo tiene que decir **el acuerdo de colaboración**. |

No he guardado datos de clientes ni de propietarios. Las descargas de estudio estaban en una carpeta temporal y ya están
borradas.

## Casuísticas y cómo se resuelven

| Casuística | Cómo queda | Estado |
|---|---|---|
| **Ámbito**: uno o varios municipios, códigos postales o provincias | Sección «Ámbito autorizado» en la ficha del colaborador. Municipios **o** códigos postales; un código corto cuenta como prefijo (`465` = 465xx). Las provincias solo acotan, y solas valen para toda la provincia. Se compara sin tildes ni mayúsculas y con cada parte de «Sagunto/Sagunt», «Sagunto (Valencia)»… | Hecho |
| Operación, tipos de inmueble, rango de precio | En la misma sección: venta / alquiler / vacacional, los 8 tipos del panel y precio mínimo y máximo. | Hecho |
| URL de origen y sus filtros | «Web del colaborador» (mejor el sitemap) y «Patrón de las fichas» = **primer filtro**, el de su web. Para Grocasa: `…/sitemaps/properties.xml` y `/inmueble/*-sagunto-sagunt-valencia`. Solo se piden las fichas que encajan. | Hecho |
| **El filtro de la web falla** | **Segundo filtro**: cada ficha se comprueba con el ámbito antes de importarla. Lo que cae fuera no se importa y se cuenta como «Fuera del ámbito», con el motivo (otra zona, otra operación…). Una ficha **sin ubicación** no se importa si hay zona definida. | Hecho |
| Altas | Como siempre: borrador, fuera de clarto.es hasta que el equipo lo publique, y aviso «Inmueble de colaborador». | Ya existía |
| Cambios de precio o estado | Solo se reescriben los campos que cambian en el origen; las ediciones del equipo se respetan y todo queda en la auditoría. «Reservado» va a «otros datos». | Ya existía + adaptador |
| **Bajas** | **Nunca se borra nada**: el inmueble pasa a «retirado». Novedades:<br>• **vendido o alquilado** en el origen → retirado;<br>• **si falta en el sitemap, antes de retirarlo se vuelve a abrir su ficha**: si sigue publicada y dentro del ámbito, se mantiene; si da 404, ya no es un anuncio o está fuera de zona, se retira; si no se puede comprobar, se espera a la siguiente pasada;<br>• **si reduces el ámbito**, lo que queda fuera se retira. | Hecho |
| Fichas que no están en el sitemap | Con un patrón definido, también se siguen los enlaces de cada ficha a otras fichas que encajan (inmuebles relacionados). La misma ficha con otra URL no se vuelve a pedir. | Hecho |
| **Duplicados** con otros colaboradores o con cartera propia | Al dar de alta un inmueble se busca uno parecido: misma operación y habitaciones, m² ±5 %, precio ±15 % y mismo CP, municipio o menos de unos 200 m. Si lo hay, aparece el aviso «Posible duplicado de RE-…» en la ficha. **Lo decide el equipo**: no se fusiona ni se oculta nada. | Hecho |
| Frecuencia y horario | Diaria a las 05:30 o solo manual, por colaborador. | Ya existía |
| Límites de peticiones y User-Agent | Una petición cada 5 s, o la que pida su `robots.txt` si es mayor; 1 s entre fotos; máximo 150 peticiones por ejecución; User-Agent `ClartoBot/1.0 (+https://clarto.es; …)`; `robots.txt` respetado. Con Grocasa son unas 25–45 páginas al día y las fotos solo la primera vez. | Ya existía |
| **Cambia la estructura de la web** | **Alarma y parada**: no se retira nada, la ejecución queda en «Alarma: revisa la web del colaborador» y el responsable del colaborador recibe un aviso en el panel. Salta cuando:<br>• no se lee ningún inmueble habiendo páginas candidatas;<br>• se leen menos de la mitad que la vez anterior;<br>• más de la mitad de las fichas no traen ubicación.<br>Si la bajada es real, la siguiente importación la aplica. El adaptador de Grocasa, si deja de encontrar sus datos, cede al lector genérico, y el doble filtro de zona impide meter basura. | Hecho |
| Marca de agua del colaborador | Se quita con IOPaint **solo** si está marcada «Autoriza a retirar sus marcas de agua» (casilla que ya existía en la ficha). El **original se conserva siempre** en privado y cada foto limpia la aprueba el equipo. | Ya existía |
| **Marca de CLARTO** | Se estampa el logotipo de CLARTO (versión en negativo, abajo a la derecha, 22 % del ancho) **al servir** las fotos del catálogo, que es lo que ven clarto.es y los demás canales. **Siempre: en las propias y en las importadas** («tenemos que poner nuestra marca de agua siempre»); en los planos, no. El archivo guardado y el original no cambian. `CATALOGO_MARCA_CLARTO` = `todas` (por defecto), `importadas` o `ninguna`. | Hecho |
| Atribución y referencia del colaborador | Su referencia y la URL del anuncio quedan en la ficha interna («Datos importados del colaborador»). En clarto.es se publica en **marca blanca**, con la referencia de CLARTO. | Ya existía |
| Quién publica dónde | clarto.es: lo decide el equipo en cada ficha (entra como borrador). Portales: **pestaña «Portales» de la ficha del colaborador**, con una casilla por cada portal vinculado al panel y **ninguna marcada por defecto**. Es una decisión del equipo ligada al contrato. Un portal sin marcar no recibe nunca sus inmuebles, tampoco en un envío masivo, y también hace falta la fecha de la autorización por escrito. | Hecho (sustituye a la casilla única «Puede difundirse en portales externos») |
| Datos personales | Ni teléfono, ni oficina, ni agentes, ni contadores de la web. Nada va a GoHighLevel. | Ya existía + adaptador |

## Referencias de los inmuebles: `PR-2600001` y `CL1-2600001`

Lo pediste así: «los inmuebles tienen que tener su referencia, tipo XXX-000000; un código para los propios y uno para
cada colaborador, tipo CL1 para colaboradores y PR para los propios».

| Qué | Cómo queda |
|---|---|
| Formato | **`PR-2600001`** para la cartera propia y **`CL1-2600001`**, **`CL2-2600001`**… para lo que trae cada colaborador: prefijo, guion, **el año en dos cifras (26)** y un correlativo de 5 cifras que **sigue sin reiniciarse**: en 2027 solo cambia el año (si el último de 2026 es `PR-2600153`, el siguiente es `PR-2700154`). Lo pediste así para que un comprador no lea «000001» y piense que es nuestro primer inmueble. Admite 99.999 por prefijo; si se superasen, pasa a 6 cifras sin romper nada. Las valoraciones siguen con `VAL-000001`: si quieres, se les pone también el año. |
| Código del colaborador | `CL1`, `CL2`… por orden de alta. **Se asigna una vez y no cambia**, aunque cambie su nombre o se dé de baja. Recomiendo `CL1` y no `CL01`: es lo que propusiste, no tiene techo (con `CL01` el 100 rompe el formato) y se dicta igual por teléfono. |
| Correlativo | Uno por prefijo, que nunca se reinicia: `PR` lleva su cuenta y cada `CLn` la suya. Son **únicas en todo el panel**, así que una referencia identifica siempre un solo inmueble. Lo reparte un contador que se incrementa dentro de una transacción, así que dos importaciones a la vez nunca repiten número; además hay un índice único como última defensa. **Un número no se reutiliza nunca**: si se borra un inmueble, su número queda sin usar, y es la única forma de que haya un hueco. |
| Cuándo se pone | **Al crear el inmueble, y ya no cambia**: está en portales, documentos firmados y enlaces. Lo crea el equipo → `PR`. Lo importa un colaborador o sale de la propuesta de un colaborador en «Solicitudes» → su `CLn`. |
| Referencia original del colaborador | Aparte, como hasta ahora: en la ficha interna, «Datos importados del colaborador → Referencia del colaborador» (p. ej. `GV1_1006144` de Grocasa), junto con el enlace a su anuncio. Sirve para encontrarlo en su web y para detectar duplicados. Nunca sale en clarto.es. |
| Dónde se ve | Debajo del título de la ficha del panel, en la columna «Referencia» del listado, en «Buscar» (también con trozos: `CL1` encuentra todos los de ese colaborador), en el catálogo público y su API (`/api/v1/catalogo/inmuebles/PR-2600001`), en portales y en documentos, avisos, firmas y valoraciones: todo lo que antes mostraba `RE-2026-00042` muestra ahora la nueva. |
| Inmuebles que ya existían | A 01/12/2026 staging tiene **0 inmuebles** y 2 colaboradores. La migración da código a los colaboradores (`CL1`, `CL2` por orden de alta) y, si hubiera inmuebles, les pone referencia por orden de alta: `PR` o la del colaborador que los trajo. **Los enlaces antiguos no se rompen**: el catálogo y «Buscar» siguen aceptando `RE-2026-00042` y llevan al mismo inmueble. |

Detalle técnico: la referencia se guarda en `real_estate_properties.clarto_reference` y el código en
`clarto_collaborators.reference_code`; el contador está en `clarto_reference_counters` y la lógica en
`App\Support\PropertyReferences`. Para que todo lo que llama a `reference()` muestre la nueva hay un **gancho de 4 líneas
en el módulo `real-estate-properties`** (`Property::$referenceUsing`) y una línea en `real-estate-properties-filament`
(subtítulo de la ficha). **Esto toca `modules/`, así que hay que regenerar el parche de pwb.**

Dudas de las referencias, para ti:
- **Contestada (01/12/2026): la numeración continúa y no se reinicia cada año; solo cambian las dos cifras del año**
  (`PR-2600153` → `PR-2700154`).
- **¿Un inmueble propio que luego aporta un colaborador** (o al revés) debe cambiar de `PR` a `CLn`? Propongo que no:
  la referencia ya puede estar en portales o en un documento firmado. El origen se ve igualmente en el aviso «Inmueble de
  colaborador».
- **¿Prefieres un código con nombre** (`GRO` para Grocasa, `PIS` para Proyectos Inmobiliarios Sagunt) en lugar de
  `CL1`/`CL2`? Se lee mejor, pero hay que inventarlo para cada uno y evitar choques. Con `CLn` no hay que pensar nada.
- **Contestada (01/12/2026): la referencia `CLn-…` se publica tal cual en clarto.es.** En tus palabras: «son referencias
  internas, este colaborador es CL1, que puede significar CL de CLARTO». No hace falta una referencia web aparte.

## Configuración recomendada para Grocasa (cuando firme)

| Campo | Valor |
|---|---|
| Origen | Su página web |
| Web del colaborador | `https://grocasa.com/sitemaps/properties.xml` |
| Patrón de las fichas | `/inmueble/*-sagunto-sagunt-valencia` |
| Municipios | `Sagunto` y `Puerto de Sagunto` (el Puerto cuenta, por si algún día lo escriben así) |
| Provincias | `Valencia` |
| Operaciones | **Solo Venta** (decidido: compraventa, sin alquileres) |
| Programación | Diaria (05:30) |
| Autorización | Fecha del acuerdo firmado y el PDF |
| Pestaña «Portales» | **Ningún portal español marcado**: Grocasa ya los publica en portales. Cuando haya webs internacionales vinculadas, se marcan las que se quieran. |
| Autoriza a retirar sus marcas de agua | **Sí**, en cuanto el acuerdo firmado lo diga por escrito |

Con esa configuración, la primera pasada pide unas 4 páginas de índice y sitemaps, las ~17–25 fichas de Sagunto y sus
fotos (unas 20 por inmueble, desde el almacenamiento de su CRM). Las pasadas siguientes solo piden las fichas y las fotos nuevas.

## Marcas de agua: lo que hay que saber

- **Base legal.** La marca de agua es información para la gestión de derechos (art. 162 LPI): quitarla sin permiso del
  titular es ilícito. Por eso la casilla está apagada por defecto y el acuerdo debe decirlo por escrito, por ejemplo:
  «Grocasa autoriza a CLARTO a retirar sus marcas de agua de las fotografías de los inmuebles de Sagunto y a sustituirlas
  por la de CLARTO, para su publicación en clarto.es y en los canales de captación de CLARTO, excluidos los portales
  inmobiliarios».
- **Cómo se quita (resta exacta, 01/12/2026).** La primera versión pedía a la IA que rellenara la «G» y dejaba un borrón.
  Ahora la marca se **aprende de sus propias fotos** y se **resta**: la habitación que hay debajo vuelve tal cual, sin
  inventar nada. Detalle en «Proceso automático».
- **No hay fotos sin marca.** Un feed no es viable, así que se trabaja con las fotos de su web. Una foto que no se pueda
  limpiar **no se publica** (se oculta del catálogo y de los portales) y se reintenta en la siguiente importación.
- **Diseño de las marcas de CLARTO** (identidad v2.0, aprobado el 01/12/2026 sobre las pruebas de Grocasa). Ocupan el
  lugar de las del colaborador:
  - **en el centro, el isotipo (la aguja) en blanco al 30 %**, con el alto de la «G» y sobre ella
    (`public/brand/clarto-marca-agua-centro.png`);
  - **en la esquina, el logotipo blanco con la punta de la aguja en naranja** `#EF6500`, al 85 % con sombra suave, con
    el ancho y la posición del logotipo de Grocasa (`public/brand/clarto-marca-agua.png`).
  - En las fotos propias y en las de colaboradores sin marca: isotipo centrado al 30 % del alto y logotipo abajo a la
    derecha con el 16,5 % del ancho (lo que mide el de Grocasa) y un margen del 3 %.
  - Los ajustes están en `App\Support\ClartoWatermark` (opacidades, tamaños y margen).

## Proceso automático: marcas de agua y publicación (01/12/2026)

Pediste «un proceso 100 % automatizado sin supervisión, tanto el alta como la baja» y una descripción nueva «con potencia
SEO y que no evoque a la del colaborador». Se enciende con la casilla **«Publicar automáticamente»** de la importación del
colaborador (desmarcada por defecto). Sin ella todo sigue como antes: el equipo aprueba fotos y textos.

1. **Plantilla de la marca** (`WatermarkTemplate`). Con las fotos del colaborador de un mismo tamaño (mínimo 15; se usan
   ~30 de anuncios distintos) se mira, píxel a píxel:
   - lo que es igual en todas las fotos: es el **logotipo opaco** de la esquina;
   - la foto **más oscura** en cada punto: una marca blanca translúcida nunca baja de 255·α, y la habitación casi siempre
     es oscura en alguna foto. Ahí la **«G»** aparece nítida, se mide su transparencia exacta (≈0,48–0,50 en Grocasa, en
     todos los tamaños) y se rellena su forma (la letra es plana). Lo claro que no forma parte de la letra (una ventana,
     un techo) se descarta.

   Se aprende una vez por tamaño (unos 10 segundos) y se guarda en privado (`marcas-agua/plantillas/{colaborador}/`).
   Un tamaño con pocas fotos usa la plantilla de las mismas proporciones, escalada; si no hay ninguna, esa foto no se
   publica (en el ensayo con CL2-2600018, 3 de 20 fotos de tamaños sueltos). Si un colaborador cambia su marca,
   se borra su carpeta y se aprende otra vez.
2. **Limpieza de cada foto.** Se resta la «G» (`I = (J − 255·α)/(1 − α)`). Lo que no tiene nada debajo (el logotipo
   opaco, el borde suave de la «G» y los píxeles quemados a blanco) lo rellena IOPaint en nuestro servidor, y solo se
   pegan esos píxeles. El original se guarda en privado.
3. **Aprobación sola.** Con la casilla, cada foto limpia pasa a ser la pública en el momento, con las marcas de CLARTO en
   el lugar de las del colaborador. La que falla se oculta.
4. **Textos propios de CLARTO.** Antes de publicar, el redactor SEO de los anuncios (#93) reescribe el castellano del
   colaborador con sus propias palabras (palabra clave: tipo + operación + zona, título y descripción SEO) y lo traduce
   al inglés, turco y valenciano. Sus borradores importados se descartan: su texto nunca llega a la web.
5. **Publicación.** Cuando las fotos están listas (al menos una pública) y el castellano reescrito, el inmueble pasa a
   **disponible** y queda en el registro («publicado_automaticamente»).
6. **Reintentos.** Lo que no esté listo (cuota de la IA, una foto que falló) se reintenta tras cada importación diaria.
   Las **bajas** ya eran automáticas.

**Ojo con la IA de textos:** hoy es un modelo gratuito de OpenRouter con límite de cuota. Con 20 inmuebles de golpe puede
quedarse corta y algunos tardarán un día más en publicarse. Si quieres que salgan todos el mismo día, hace falta un
modelo de pago (céntimos por inmueble).

## Preguntas que tienes que contestar tú

**Contestadas (propietario, 01/12/2026):**
- **Marca de agua:** sí, se puede quitar la de Grocasa y poner la de CLARTO. Que conste por escrito en el acuerdo (la
  cláusula de ejemplo está en «Marcas de agua») y se marca «Autoriza a retirar sus marcas de agua».
- **Dónde se publica:** en clarto.es y en otros canales de captación, **no en portales**. En tus palabras: «ellos ya
  publican en portales […] duplicar no tiene sentido». En la pestaña «Portales» de su ficha no se marca ningún portal español,
  como viene por defecto, y el panel ya impide enviarlos a pisos.com u otro portal sin marcar.
- **Feed de Grocasa:** no es viable. Se lee su web: sitemap, fichas y el adaptador.
- **Zona y operación:** de momento, **solo Sagunto** (con el Puerto) y **solo compraventa**, sin alquileres. Un alquiler
  de Sagunto se descarta como «otra operación». Ampliar a otros pueblos o al alquiler es cambiar la sección «Ámbito
  autorizado» de la ficha.
- **API de búsqueda de Grocasa:** no es viable. El sitemap incompleto se compensa así:
  - se siguen los enlaces entre fichas;
  - antes de retirar un inmueble, se vuelve a abrir su ficha;
  - si algún inmueble de Sagunto no aparece por ninguno de los dos caminos, no se importa. Es la limitación que se acepta.
- **Otros canales de captación:** redes sociales, la red de contactos internacionales y otras webs internacionales de
  inmuebles.
  - **Webs internacionales: resuelto con la pestaña «Portales»** (propietario, 01/12/2026). La ficha del colaborador
    lista todos los portales vinculados al panel, cada uno con su casilla y ninguno marcado por defecto. El equipo
    marca los que permite el contrato; lo que no se marca, no se envía.
  - Cuando se conecte una web internacional, aparecerá sola en la pestaña. Con Grocasa se marcan las internacionales y
    pisos.com se deja sin marcar.
  - Las redes sociales y el material para contactos salen del catálogo, que ya pone la marca de CLARTO y la marca blanca.
- **Atribución y precio:** los regula el contrato propio ya firmado con Grocasa; el panel no tiene que hacer nada
  especial. Se publica en marca blanca con la referencia de CLARTO.
- **Mismo piso por dos colaboradores:** se resuelve internamente. Cuando haya un interesado, se avisa de inmediato al
  colaborador que corresponda y se le pasan los datos del interesado. El panel marca «Posible duplicado».
  - **Hecho en esta rama: botón «Avisar de un interesado»**, explicado en `docs/clarto/colaboradores.md` (apartado
    «Avisar de un interesado»).
  - El acuerdo de colaboración firmado cubre el envío de esos datos (lo confirmaste). Aun así, conviene que el interesado
    sepa que su contacto pasa a la agencia que lleva el inmueble.
- **Marca de CLARTO:** siempre, también en las fotos propias. Ya es el valor por defecto.

**Pendientes:** ninguna.

## Qué falta para encenderlo (lo hace la sesión orquestadora con tu sí)

1. Desplegar esta rama, que incluye tres migraciones:
   - `2026_12_24_000001` (`scope`);
   - `2026_12_25_000001` (referencias: da `CL1` y `CL2` a los dos colaboradores actuales);
   - `2026_12_26_000001` (pestaña «Portales»: pasa la casilla antigua a la lista de portales y la borra).

   Antes hay que regenerar el parche de pwb (toca `modules/`).
2. Con el acuerdo firmado, rellenar la sección del colaborador con la configuración de arriba y la fecha de la autorización.
3. Pulsar «Importar ahora» una vez y revisar el resultado: leídos, fuera del ámbito, avisos de duplicado y fotos.
4. Si el acuerdo lo permite: marcar «Autoriza a retirar sus marcas de agua» y aprobar las fotos limpias.
5. Para el proceso sin supervisión: marcar también «Publicar automáticamente» (ver «Proceso automático»). Necesita la
   migración `2026_12_28_000001`.

## Archivos

- Nuevos:
  - `app/Collaborators/Import/ImportScope.php` (ámbito y segundo filtro);
  - `app/Collaborators/Import/GrocasaPage.php` (adaptador);
  - migración `2026_12_24_000001_add_scope_to_clarto_collaborator_imports`;
  - datos grabados ficticios `database/fixtures/importacion/red-nacional-*` (sitemap con etiquetas partidas, `robots.txt`,
    ficha con el estado JSON).
- Cambiados:
  - `CollaboratorImports`: ámbito, vendidos, bajas confirmadas, alarma, duplicados y clave por referencia estable;
  - `WebCrawler`: sitemap tolerante, enlaces entre fichas, `recheck()`;
  - `PageExtractor`: usa el adaptador;
  - `CollaboratorImportUi`: sección «Ámbito autorizado»;
  - `PropertyOrigin`: aviso de duplicado;
  - `CatalogoController` y `config/catalogo.php`: marca de CLARTO;
  - `lang/{es,en}/importacion.php`;
  - la suite.
- Proceso automático (marcas de agua y publicación):
  - nuevos `WatermarkTemplate` (plantilla y resta exacta) y `AutoPublish` (textos con IA y publicación);
  - `WatermarkRemoval`, `CleanWatermarkJob` y `PhotoCleanup` (limpieza con la plantilla, aprobación sola, fotos ocultas);
  - `ClartoWatermark` y `public/brand/clarto-marca-agua{,-centro}.png` (marcas nuevas);
  - `CatalogoController` y `PisosPayload` (marcas en su sitio; nunca una foto con marca del colaborador);
  - `CollaboratorImports` (reintentos tras cada pasada),
    `CollaboratorImportUi` (casilla), `config/importacion.php` (`min_fotos`);
  - migración `2026_12_28_000001_automatic_watermarks_and_publication`.
- Referencias:
  - `app/Support/PropertyReferences.php` y la migración `2026_12_25_000001_add_clarto_property_references`;
  - `Collaborator` (código `CLn`), `CollaboratorImports` y `SearchRequests` (referencia `CLn` al crear);
  - `CatalogoController` y `routes/api.php` (nuevo formato y el antiguo);
  - `PanelDataSearch` («Buscar» por referencia);
  - `ClartoServiceProvider` (registro).
- Pestaña «Portales»:
  - migración `2026_12_26_000001_portals_per_collaborator` (`clarto_collaborators.portals`);
  - `Collaborator::allowsPortal()`, `Portals::collaboratorRefusal($property, $portal)`, `PisosConnector` y
    `PropertyPortals` (permiso por portal);
  - `CollaboratorImportUi::tabs()` y `CollaboratorResource` (pestañas «Importación de inmuebles» y «Portales»);
  - `lang/{es,en}/portales.php`;
  - `docs/clarto/pisos-com.md`.
- **Toca `modules/`** (solo para las referencias):
  - `real-estate-properties/src/Models/Property.php`: gancho `$referenceUsing`;
  - `real-estate-properties-filament/…/EditProperty.php`: subtítulo con la referencia.

  **Hay que regenerar el parche de pwb.**

## Prueba

`php artisan clarto:importacion-prueba` pasa de 74 a 89 comprobaciones (94 con el proceso automático). Las nuevas usan **datos ficticios con la forma
grabada de la web real**, sin llamar nunca a grocasa.com:
- ámbito: municipios con barra y paréntesis, código postal por prefijo, provincia con y sin tilde, operación, tipo y precio;
- sitemap con etiquetas partidas;
- solo se piden fichas de la zona: nunca otra ciudad, `/legal` ni la misma ficha con otra URL;
- una ficha encontrada solo por un enlace;
- el filtro de la web que deja pasar Mataró y el segundo filtro que la descarta;
- alquiler fuera del ámbito y vendido no importado;
- todos los datos de la ficha sin IA, con la cifra «999» descartada;
- fotos en orden con la portada primero, plano y «otros datos»;
- ni teléfono ni oficina, y la marca fuera de los textos públicos;
- posible duplicado con un inmueble propio;
- marca de CLARTO solo en la copia servida;
- proceso automático, con fotos ficticias que llevan una marca translúcida central (α 0,4) y un logotipo opaco: la
  plantilla los encuentra, la resta deja la habitación a 5 niveles de media de la foto sin marca (60 con marca) y fuera
  no cambia ni un píxel; las marcas de CLARTO van en su sitio; una foto sin limpiar no se sirve; con la casilla, textos
  propios en los tres idiomas y el inmueble disponible, sin usar el texto del colaborador;
- baja confirmada: la que sigue publicada se mantiene y la que da 404 se retira sin borrar;
- alarma por cambio de estructura con aviso al responsable;
- ámbito reducido que retira lo que queda fuera sin volver a pedirlo;
- referencias: código `CLn` del colaborador y sus inmuebles `CLn-2600001` y `CLn-2600002` en orden; los propios
  `PR-26…` correlativos (también 25 seguidos, sin repetir ni saltar); la referencia bajo el título de la ficha; el
  catálogo la publica y la encuentra; un enlace antiguo `RE-2026-…` sigue funcionando.

Ejecutada el 01/12/2026 en una copia desechable del contenedor de staging (imagen `58cc8158` más esta rama, con la base
de datos copiada y migrada): importacion **89/89** y las otras **24 suites `clarto:*-prueba` en verde** (colaboradores
96/96, firma 80/80, solicitudes 81/81, valoraciones 84/84, pisos 28/28…). No había Pint en la imagen: el formato
automático queda para el CI.
