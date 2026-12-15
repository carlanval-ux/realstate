# Valoraciones automáticas

La web (clarto.es/inmuebles/valoraciones) pide a Liberu una **estimación automática orientativa** del precio de venta
de una vivienda. Liberu localiza el inmueble en Catastro, calcula precio central, intervalo y suficiencia de los datos,
genera un **informe PDF de marca CLARTO (dos páginas de contenido, con portada opcional)** que envía al cliente por correo y WhatsApp, registra contacto y **una oportunidad por solicitud**
en GoHighLevel y guarda todo con su histórico. Si los datos no permiten estimar, la solicitud queda guardada y pasa a
**revisión del equipo** con una explicación clara.

Módulo «Valoraciones automáticas» (`clarto-valoraciones`) en Configuración de la plataforma → Módulos. Código en
`app/Valuations/`, proveedor `ClartoValuationsServiceProvider` (registrado desde un bloque delimitado de
`ClartoServiceProvider::register()`), rutas en `routes/clarto-valoraciones.php`, migración `2026_11_25_000001`.
No toca ningún fichero de `modules/`.

## Qué es real y qué es simulado

| Pieza | Estado |
|---|---|
| Catastro (OVC Callejero y Coordenadas, sin clave) | **Real.** Las pruebas reproducen respuestas reales grabadas el 2026-11-21 (`resources/valoraciones/pruebas/catastro/`). |
| Precios públicos (`resources/valoraciones/precios.json`) | **Reales y fechados**, **toda España** (instantánea `2026-11-21`, MIVAU 2026T2), generados con `php artisan clarto:valoraciones-datos`. En el cálculo solo entra lo de reutilización autorizada (MIVAU valor tasado; IPV del INE para actualizar). |
| Estimador CLARTO 2.0.0 | **Real**, determinista, documentado abajo (metodología v2). |
| idealista/data, Tinsa AVM | **Adaptadores preparados** (`ExternalAvm`): modo `off` (por defecto), `simulado` o `http`. Sin contrato: el modo `http` no se ha probado contra el proveedor. |
| Resumen con IA | Real (`App\Ai\AiClient`, OpenRouter del panel) cuando hay clave y responde; si no, plantilla determinista. |
| GoHighLevel | Real cuando están las variables `GHL_*`; en las pruebas, simulado. |

`datos_simulados: true` en la respuesta y un aviso en el PDF cuando ha respondido un proveedor en modo simulado.

## Metodología (Estimador CLARTO `2.0.0`, metodología v2)

Alineada con `orquestacion/valoraciones-investigacion.md` §1.4 y §4.1. **v2 (21/11/2026)**: toda España (cadena
municipio → provincia, catastros forales, IPV, muestra por columna de antigüedad, códigos de motivo). Lo demás, igual que v1.

**Precio de cierre = €/m² base × m² construidos con comunes × Π(1 + ajuste) [+ importe fijo de anexos]**, redondeado a 1.000 €.

### 0. Territorio y Catastro

* La API admite cualquier provincia, Ceuta y Melilla, en cualquier grafía usual («Alicante», «Illes Balears», «Santa
  Cruz de Tenerife», «A Coruña», «Bizkaia»…), en `inmueble.provincia` y en `GET /catastro?provincia=`
  (`App\Valuations\Provinces`: código INE, nombre que usa la Sede del Catastro —«ALACANT», «S.C. TENERIFE»—, comunidad).
  La provincia del cálculo sale del código INE que da Catastro; si no, de la provincia indicada; si no, del código postal.
* **Catastros forales** (Álava, Gipuzkoa, Bizkaia, Navarra): no están en la Sede Electrónica del Catastro (OVC).
  `GET /catastro` responde `no_encontrada` con `motivo: "catastro_foral"` sin consultar la Sede; la solicitud se acepta
  con los datos aportados y va a **revisión** (`catastro_foral`), aunque el municipio tenga serie del MIVAU (Bilbao,
  Pamplona…): sin la ficha catastral no se puede comprobar superficie, uso ni año. Investigación (21/11/2026): los cuatro
  publican edificios INSPIRE sin clave (Navarra `inspire.navarra.es/services/BU/wfs`, CC BY 4.0; Gipuzkoa
  `b5m.gipuzkoa.eus/inspire/wfs/gipuzkoa_wfs_bu`; Bizkaia ATOM `apli.bizkaia.eus/apps/Danok/INSPIRE/buildings.xml`;
  Álava `geo.araba.eus/WFS_INSPIRE_BU`, CC BY 4.0) con año, uso y número de viviendas **por edificio**, pero ninguno da
  la **superficie de cada vivienda** en un servicio documentado y abierto (Álava la muestra en una página HTML de
  `catastroalava.tracasa.es`, sin API ni términos de uso localizados). No se integra nada: integrable solo de forma parcial
  y sin la superficie, que es el dato imprescindible.
* **Ceuta y Melilla** están en el Catastro del Estado (OVC) y tienen serie municipal del MIVAU: se estiman como cualquier
  municipio.

### 1. Inmueble y superficie

Con la referencia catastral que el usuario confirma se consulta `Consulta_DNPRC`, que separa las unidades: `VIVIENDA`,
`ELEMENTOS COMUNES` y anexos (`APARCAMIENTO`, `ALMACEN`…). `sfc` es el total de la referencia, **no** la vivienda.

* **Superficie de cálculo (pisos)** = vivienda + elementos comunes, **sin anexos**. Es la definición de las fuentes de
  precio: el MIVAU y las estadísticas notariales y registrales dan €/m² **construido**, normalmente con comunes.
* **Casa unifamiliar**: toda la construida de Catastro (garaje y almacenes forman parte de la casa y de su escritura);
  sin ajuste aparte por garaje o trastero. Si la `VIVIENDA` de Catastro es menos de la mitad del total (Bellreguard
  `CL MAJOR 10`: 36 de 113 m²), no se adivina qué es vivienda: **revisión**.
* Las fuentes de precio publican €/m² «construido» sin aclarar si incluye comunes (investigación §2.2): se aplica a la
  construida con comunes y se declara como limitación en el informe.
* Útil declarada → construida con comunes: × 1,25 (supuesto razonado: útil ≈ 0,80–0,85 de la construida sin comunes,
  regla práctica de mercado, más ≈ 5–10 % de comunes).
* Diferencia declarado/Catastro ≤ 15 %: se usa Catastro. Si lo declarado coincide (± 8 %) con el **total** de Catastro
  con anexos, se explica y se usa vivienda + comunes. 15–30 %: se usa Catastro, se marca «superficies discrepantes»
  (sin los 10 puntos de coherencia, intervalo + 5 puntos). > 30 %: **revisión**.
* `cpt` (coeficiente de participación) no se usa (incoherente en edificios antiguos, §1.4).

### 2. Zona y €/m² base

Cadena de ámbitos, en toda España: **código postal** (serie con ≥ 30 operaciones) → **municipio** (≥ 20 tasaciones)
→ **Notariado guardado en el panel** (solo si no hay serie de la instantánea y con autorización del CGN; ver
«Notariado: fuente de conocimiento del panel») → **provincia: solo contexto, nunca precio** → **revisión**
(`sin_datos_zona`). Solo entran las series de fuentes cuya
**reutilización automatizada está permitida** (`precios.json`, `uso: autorizado`); el resto, solo con
`VALORACIONES_FUENTES_PENDIENTES_LICENCIA=true` y marcadas «PRUEBA INTERNA» en el informe. La comunidad autónoma no da
precio (solo su IPV, para actualizar).

* Orden de tipo dentro del ámbito: compraventa > tasación > oferta.
* **MIVAU valor tasado** (hoy la única serie municipal autorizada; publica los **municipios de más de 25.000
  habitantes**: 306 en 2026T2): columna por antigüedad —«hasta 5 años» si el edificio tiene ≤ 5 años, si no «más de 5
  años»— **solo si esa columna tiene ≥ 20 tasaciones** (si no, o si el MIVAU la da como «n.r», la columna total); la
  suficiencia cuenta las tasaciones de la columna usada. Último trimestre publicado (2026T2).
* **Actualización con el IPV** (INE, tabla 80270, índice general de la comunidad autónoma): si el IPV publica un
  trimestre posterior al de la base, € /m² × IPV(último) / IPV(trimestre de la base), y el informe lo dice. Hoy ambos
  llegan a 2026T2: factor 1, no se aplica. Nunca se extrapola más allá del último IPV.
* Tasación → cierre: factor **1,0** (supuesto razonado de la metodología v1: la tasación de compraventa se aproxima
  al precio pactado). El informe da como contexto, **por provincia**, el €/m² de las compraventas registradas
  (Registradores Open Data, ODbL) frente al valor tasado medio provincial del MIVAU (p. ej. Valencia 1.788 frente a
  1.980,1 €/m², −9,7 %; Madrid 4.305 frente a 4.089,6, +5,3 %). Oferta → cierre −10 % (supuesto; hoy no hay serie de
  oferta autorizada).
* **Excepciones de zona** (`codigos_postales.<cp>.excepcion`): si el dato municipal no representa la zona y no hay
  serie del CP utilizable → **revisión** (`zona_no_representativa`). Hoy: Gandia **46730** (playa; Notariado 2.125 €/m²
  frente a 1.511 del municipio, +40 %). Se añaden a mano cuando el equipo detecte otra zona así (playas, urbanizaciones).

**Por qué la provincia no da precio (decisión v2).** Para un municipio pequeño (o una zona de costa sin serie propia)
la única cifra autorizada es la media provincial del MIVAU, y no lo representa:

1. La media provincial está dominada por las ciudades grandes, que son las que tienen más tasaciones. Dentro de una
   misma provincia los municipios con serie ya varían mucho (2026T2: Madrid de 2.184,9 a 5.418,4 €/m²; Málaga de
   1.532,1 a 4.528,3; Illes Balears de 2.649,6 a 6.844,4; Barcelona de 1.530,6 a 5.016,7).
2. Lo confirman los datos oficiales: la media ponderada de los municipios con serie supera a la provincial en casi todas
   las provincias (Madrid 4.582 frente a 4.089,6; Sevilla 2.224 frente a 1.889,8; Málaga 3.472 frente a 3.083,5;
   Zamora 1.436 frente a 1.005,7), así que el resto de la provincia está claramente por debajo, sin que se pueda
   cuantificar bien. Se probó a despejar la media «resto de provincia» con el número de tasaciones (tabla 35103000) y
   salen cifras imposibles (Cuenca 62 €/m², Córdoba 452), porque los recuentos publicados no son exactamente los de
   la media: no es una base fiable.
3. Una cifra que puede estar un 30–50 % por encima del mercado local, aun con suficiencia «baja» y un intervalo de
   ±25 %, es justo la estimación poco fiable que no se debe dar.

Por eso, sin serie municipal: **revisión** con `codigo: "sin_datos_zona"` y, en el cálculo guardado, `contexto` con la
media provincial del MIVAU y de Registradores para que el equipo prepare la valoración (no se envía al cliente). Se
revisará esta regla si se contrata una fuente con datos de municipios pequeños (Notariado, idealista/data, Tinsa).

| Municipio | Serie usada (2026T2, MIVAU) | Hasta 5 años | Más de 5 años | Tasaciones |
|---|---|---|---|---|
| Madrid (28079) | 5.418,4 | 6.205,3 | 5.395,0 | 11.686 |
| València (46250) | 2.972,8 | 3.464,9 | 2.957,4 | 2.735 |
| Las Palmas de Gran Canaria (35016) | 2.337,4 | 3.040,0 | 2.320,5 | 1.058 |
| Ceuta (51001) | 2.214,9 | n.r (7) | 2.209,5 | 170 |
| Sagunto/Sagunt (46220) | 1.628,6 | 2.176,1 | 1.612,3 | 366 |
| Gandia (46131) | 1.757,0 | 1.709,9 | 1.757,6 | 372 |
| Sigüenza (19257), Bellreguard (46048) | no publicado (< 25.000 hab.) | — | — | — |

Cobertura 2026T2: **306 municipios** con serie MIVAU; de ellos 16 están en territorio foral (Bizkaia 9, Gipuzkoa 4,
Álava 1, Navarra 2) y van a revisión por Catastro, así que **se estiman automáticamente 290** (incluidas Ceuta y
Melilla). Todo municipio sin serie (los menores de 25.000 habitantes) va a revisión `sin_datos_zona`.

### 3. Ajustes (`InHouseEstimator::ADJUSTMENTS`)

Hipótesis iniciales de la metodología v1 (supuestos razonados de mercado, **no** derivados de una fuente
estadística), a calibrar con las operaciones cerradas de CLARTO y con el AVM cuando se contrate. Se aplican de forma
multiplicativa; si el producto se aleja más de ±30 % de 1 → **revisión**.

| Factor | Ajuste | Justificación / dato |
|---|---|---|
| Conservación | a reformar −15 %; buen estado 0; reformado +7 %; obra nueva +10 % | Supuesto: coste de reforma y prima de estado; declarado por el usuario |
| Planta y ascensor (pisos) | bajo −7 %; 1.ª–2.ª sin ascensor −3 %; 3.ª sin ascensor −10 % y −3 % por planta más; con ascensor 0; ático con ascensor +5 % | Supuesto: accesibilidad y luz; planta de Catastro o del usuario |
| Exterior | interior −5 % | Supuesto |
| Terraza | > 10 m²: +3 %; en zona de costa (Puerto de Sagunto 46520, Gandia 46730, Bellreguard) +5 % | Supuesto |
| Año de construcción (si no se declara reformada u obra nueva) | < 1960 −5 %; 1960–1980 −3 %; 1981–2005 0; ≥ 2006 +3 % | `ant` de Catastro (año original, no refleja reformas) |
| Tamaño | < 50 m² +5 %; 50–120 0; > 120 −5 %; > 180 −10 % | Supuesto: el €/m² baja con la superficie |
| Garaje / trastero (pisos) | importe fijo por municipio (`precios.json` `anexos.importes`, a fijar por CLARTO); mientras falte, +5 % / +1,5 % **provisional** | Supuesto; el informe lo indica |

### 4. Suficiencia (0–100) e intervalo

| Concepto | Puntos |
|---|---|
| Inmueble identificado en Catastro y confirmado | +30 |
| Superficies coherentes (diferencia ≤ 15 %) | +10 |
| Base del código postal (≥ 30 operaciones) / municipal ≥ 100 / municipal 20–99 (tasaciones de la columna usada) | +30 / +20 / +10 |
| Dato de ≤ 6 meses / ≤ 12 meses | +15 / +8 |

Alta ≥ 70, media 45–69, baja 30–44, **< 30 → revisión**. Intervalo: ±8 % (alta), ±12 % (media), ±18 % (baja),
+2 puntos si la base es municipal (no CP), +5 si hay superficies discrepantes, al menos la mitad de la diferencia entre
fuentes, máximo ±25 %. El desglose de puntos y el margen se guardan en el cálculo y salen en el PDF.

### 5. Revisión del equipo (estado `revision`, sin precio)

La solicitud queda guardada, con su motivo, y se crea igualmente la oportunidad en GHL. El motivo va como texto
(`motivo`) y como **código estable** (`motivo_codigo` en la API; `codigo` en el cálculo guardado), para los textos de
entrega y GHL:

| `motivo_codigo` | Cuándo |
|---|---|
| `sin_datos_zona` | no hay serie autorizada del municipio (menos de 25.000 hab., o solo datos pendientes de licencia como Bellreguard): el correo y el WhatsApp llevan el aviso «no hay datos oficiales de precios para tu zona» (`ValuationDelivery::NO_DATA_CODES`) |
| `catastro_foral` | Álava, Gipuzkoa, Bizkaia o Navarra (§0); aviso general de revisión, no el de «sin datos»: puede haber datos (Bilbao, Pamplona), lo que falta es Catastro |
| `zona_no_representativa` | código postal con excepción (Gandia 46730) |
| `no_vivienda` | no es vivienda, o Catastro no la da como residencial |
| `sin_superficie`, `superficie_atipica`, `discrepancia` | falta la superficie; < 20 o > 300 m²; discrepancia > 30 % |
| `ajustes_extremos`, `insuficiente` | ajustes fuera de ±30 %; suficiencia < 30 |

### 6. Oferta y cierre

El resultado es siempre **precio de cierre** (`tipo_precio: "cierre"`). No se calcula precio de oferta hasta tener
una serie de oferta con licencia (proveedor).

### 7. Ejemplo reproducible (prueba automática)

Puerto de Sagunto, `CL CASTELLON 2 Pl 01 Pt 02` (`9342915YJ3994S0002ZR`, 109 m², 1979, sin fila de comunes),
buen estado, con ascensor, exterior: 1.612,3 €/m² (MIVAU Sagunt, más de 5 años, 2026T2) × 109 m² × 0,97
(1960–1980) = 170.468 → **170.000 €**; suficiencia 30 + 10 + 20 + 15 = **75 (alta)**; intervalo ±(8 + 2) % →
**153.000–187.000 €**. Coincide con el ejemplo de la investigación (§4.1).

Madrid, `CL IBIZA 16 Pl 02 Pt B` (`2645605VK4724F0025QY`, 42 + 2 comunes = 44 m², 1927), buen estado, con
ascensor: 5.395 €/m² (MIVAU Madrid, más de 5 años, 10.839 tasaciones, 2026T2) × 44 m² × 0,95 (antes de 1960) × 1,05
(< 50 m²) = 236.787 → **237.000 €**; 75 puntos (alta), ±10 % → **213.000–261.000 €**.

Cada cálculo (`clarto_valuation_runs`) guarda las entradas normalizadas, la base (fuente, ámbito, periodo, columna,
operaciones), los ajustes, el desglose de suficiencia, las fuentes (nombre, fecha, URL, licencia), `version_calculo`
y `version_datos` (versión de la instantánea `precios.json`).

## Fuentes (instantánea del 2026-11-21)

| Fuente | Tipo | Ámbito y fecha | Superficie | Licencia | En el cálculo |
|---|---|---|---|---|---|
| Sede Electrónica del Catastro (OVC Callejero y Coordenadas) | catastral | inmueble, en el momento de la consulta | construida por unidad | datos no protegidos de los servicios web libres; se cita «Dirección General del Catastro, consulta dd/mm/aaaa»; **uso comercial pendiente de confirmación** (consulta preparada, investigación §4.5) | sí (consulta automática) |
| MIVAU, valor tasado de vivienda libre, municipios > 25.000 hab. (35103500) | tasación | 306 municipios de toda España, 2026T2, por antigüedad y con nº de tasaciones | construida | reutilización autorizada (Ley 37/2007), citar MIVAU | **sí**, desde instantánea fechada |
| MIVAU, valor tasado por provincia (35101000) y nº de tasaciones (35103000) | tasación | 50 provincias, Ceuta y Melilla, 2026T2 | construida | ídem | solo contexto (revisión `sin_datos_zona`, limitación) |
| INE, Índice de Precios de Vivienda (tabla 80270) | índice de cierre | 19 comunidades, 8 trimestres hasta 2026T2 | — | CC BY 4.0 | sí, para actualizar la base si hay trimestre posterior (hoy no) |
| INE, Relación de municipios y códigos (`diccionario26.xlsx`) | códigos | 8.132 municipios a 1/1/2026 | — | CC BY 4.0 | sí (nombre MIVAU → código INE que da Catastro; nombres oficiales en `municipios-ine.json`) |
| Registradores Open Data, compraventas residencial por provincia | compraventa | 52 provincias, 12 meses a 2026T2 | construida | ODbL 1.0 | solo contexto (limitación por provincia) |
| Consejo General del Notariado, Portal Estadístico | compraventa | municipio y CP, últimos 12 meses | construida | sin fines comerciales ni bases de datos sin autorización del CGN | **no** (solo prueba interna, marcada) |
| Notariado guardado en el panel (`clarto_notarial_prices`) | compraventa | municipio y CP, por periodo | construida | la del fichero autorizado por el CGN | solo con `VALORACIONES_NOTARIADO_AUTORIZADO=true`; si no, referencia para el equipo |
| Fotocasa, índice de precios | oferta | municipio, 2026-10 | construida (anuncio) | términos no verificados | **no** (ídem) |

Las cifras se cargan desde una **instantánea fechada** (`resources/valoraciones/precios.json`, versión `2026-11-21`,
consultada el 21/11/2026), no por consulta en cada valoración. Cada cálculo guarda `version_datos` y, en sus fuentes, el
periodo de cada serie. Investigación completa: `orquestacion/valoraciones-investigacion.md` y `orquestacion/valoraciones-datos/`.

### Actualizar los datos: `php artisan clarto:valoraciones-datos`

Con cada trimestre nuevo del MIVAU (el 3T 2026 está aplazado por el MIVAU «por motivos técnicos»):

1. En una copia de trabajo (o en el contenedor, como `www-data`):
   `php artisan clarto:valoraciones-datos --registradores=<csv>` — descarga las tablas del MIVAU, la lista de municipios
   del INE y el IPV, y **solo muestra** el resumen (municipios con serie, provincias, último IPV, nombres sin código INE).
   El CSV de Registradores se descarga **con el navegador** desde la ficha del dataset (su servidor rechaza descargas
   automáticas y su nombre cambia cada trimestre); sin él se conservan las cifras anteriores, que solo son contexto.
   `--dir=<carpeta>` lee todo de ficheros locales (`35103500.xls`, `35101000.xls`, `35103000.xls`, `ipv_80270.json`,
   `registradores.csv`, `diccionario.xlsx`).
2. Si avisa «Sin código INE», añadir el nombre del MIVAU a `ImportValuationPrices::MUNICIPALITY_ALIASES` (hoy 6:
   Santa Cruz deTenerife, Mahón, Palma de Mallorca, Santa Eulalia del Río, Santa Coloma Gramanet, Vitoria). No guarda
   nada si falta algún municipio, hay menos de 200 o faltan provincias.
3. Repetir con `--guardar` (`--etiqueta=AAAA-MM-DD` si se quiere otra versión), revisar el diff de `precios.json` y
   subirlo con una rama y su PR (la imagen lleva el fichero). Se conservan las partes mantenidas a mano: series por
   código postal y sus excepciones, series pendientes de licencia, `alias`, `anexos`, `calibracion` y `umbrales`.

Las tablas del MIVAU solo existen en Excel 97-2003 (`.xls`): las lee `App\Valuations\Xls` (lector BIFF8 mínimo, sin
dependencias; comprobado celda a celda contra SheetJS en las tres tablas: 173.280 celdas iguales; ignora las celdas de
error).

### Municipio de los precios: núcleos y nombres en castellano

El municipio con el que se buscan los precios (`InHouseEstimator::municipalityCode()`) es, por orden: el código INE
que da Catastro (si hay referencia catastral, manda siempre); si no, la tabla `alias` de `precios.json` (mantenida a
mano, el importador la conserva); si no, cualquier grafía oficial del municipio en la provincia. Se compara sin
acentos, mayúsculas, artículos ni «de» (`placeKey()`): «puerto sagunto», «El Puerto de Sagunto» y «Port de Sagunt» son
la misma clave. Hoy la tabla lleva los núcleos de Sagunto (Puerto/Port, Grao/Grau) y de Gandia (Grao, Playa/Platja) y
la forma castellana de municipios valencianos con nombre oficial solo en valenciano (Crevillente, Calpe, Almazora,
Vall de Uxó, Villarreal, Vinaroz, Alcira, Burjasot, Chirivella, Játiva, Onteniente, Torrente). Casos reales:
VAL-000017 («puerto sagunto», sin Catastro) se estimaba como municipio sin datos; ahora usa Sagunto. VAL-000018
(«Crevillente», sin Catastro) se trataba igual aunque Crevillent sí tiene serie MIVAU (88 tasaciones); ahora la
encuentra, pero sin Catastro y con menos de 100 tasaciones la suficiencia es 25 puntos → revisión `insuficiente`.
Para otro núcleo o nombre: añadir `"NOMBRE": "código INE"` a `alias`.

### Notariado: fuente de conocimiento del panel

El Consejo General del Notariado publica el precio medio de compraventa (€/m², nº de compraventas, importe y superficie
medios) por municipio y código postal en el **Portal Estadístico del Notariado** (penotariado.com), actualizado cada
mes. Situación comprobada el 10/12/2026:

* **No hay datos abiertos ni API pública documentada** (ni en el portal ni en datos.gob.es); el visor web usa
  llamadas internas sin documentar, y el 10/12/2026 el portal estaba cerrado «por tareas de mantenimiento».
* **Términos y condiciones** (penotariado.com/inmobiliario/terminos-y-condiciones): uso «exclusivo personal», no
  comercial; prohíbe incorporar los datos «a bases de datos o ficheros informatizados» consultables con fines
  comerciales, aunque se cite la procedencia, y su reproducción o puesta a disposición del público sin autorización
  expresa del CGN. Las autorizaciones se piden a `soporte.penotariado@notariado.org`.

Por eso **el panel no descarga nada de penotariado.com** (el importador rechaza esa dirección) y, mientras el CGN no
autorice a CLARTO por escrito, sus cifras **no ponen precio** a ninguna valoración automática. Queda preparado:

* **Tabla** `clarto_notarial_prices`: provincia, código INE del municipio (si se conoce), municipio, código postal
  (vacío = todo el municipio), tipo (`todas`, `piso`, `casa`), €/m², nº de compraventas, periodo (texto), fin del
  periodo, origen y fecha de importación. Guarda el histórico; se usa el periodo más reciente.
* **Importación**: `php artisan clarto:notariado-importar fichero.csv` o `--url=<dirección del CSV autorizado>` (por
  defecto `VALORACIONES_NOTARIADO_URL`; si está definida, se ejecuta sola el día 10 de cada mes, ya que el Notariado
  publica mensualmente). Si la fuente no responde o el fichero no trae ninguna fila válida, no cambia nada. Repetir la
  importación actualiza las filas (no duplica). CSV con cabecera, separado por `;` o `,` (decimales con coma o punto):

  | Columna | Obligatoria | Ejemplo |
  |---|---|---|
  | `provincia` (nombre o código; o se deduce del CP o del INE) | sí | `Valencia` |
  | `municipio`, `ine` | una de las dos, o `codigo_postal` | `Sagunto/Sagunt`, `46220` |
  | `codigo_postal` | no (vacío = municipio) | `46520` |
  | `tipo_vivienda` | no (`todas`) | `Todas`, `Pisos`, `Casas` |
  | `eur_m2` | sí | `1.530` |
  | `compraventas` (u `operaciones`) | no | `884` |
  | `periodo` | no | `12 meses (sep 2025 - ago 2026)` |
  | `periodo_fin` | sí | `2026-08`, `08/2026`, `31/08/2026` |

* **En la valoración** (`NotarialPrices::forSubject()`): código postal de la vivienda y, si no, su municipio (por INE
  o por nombre, con los alias de arriba); el tipo de la vivienda antes que «todas»; las mismas muestras mínimas (30 en
  CP, 20 en municipio).
  * **Sin serie de Vivienda** (municipio < 25.000 hab.) y con `VALORACIONES_NOTARIADO_AUTORIZADO=true`: se estima con
    el Notariado como precio de cierre (compraventa). El cálculo lo dice (`base_fuente`, `base_ambito`,
    `base_periodo`), «Fuentes» lleva «Consejo General del Notariado · precio medio de compraventa de vivienda ante
    notario», el ámbito (municipio o CP), el periodo, la fecha de importación y la licencia
    (`VALORACIONES_NOTARIADO_LICENCIA`), y las observaciones explican que es compraventa ante notario y por qué no hay
    dato de Vivienda.
  * **Sin autorización**: revisión `sin_datos_zona` como hasta ahora (al cliente no cambia nada), y el cálculo
    guardado lleva en `contexto.notariado` la referencia para el equipo: ámbito, €/m², compraventas, periodo, origen y
    un texto listo («Notariado …: 1.850 €/m² (64 compraventas) × 90 m² ≈ 167.000 € sin ajustes …»).
  * **Con serie de Vivienda**: el cálculo no cambia; `calculo.contraste_notariado` guarda la cifra del Notariado para
    el equipo y, solo con autorización, el informe añade una línea «Contraste, sin efecto en el cálculo».
  * Sin datos de ninguna fuente: revisión `sin_datos_zona`, como siempre.
* `VALORACIONES_FUENTES_PENDIENTES_LICENCIA=true` (pruebas internas) también permite usarlo, marcado «PRUEBA INTERNA».
* Las series del Notariado copiadas a mano en `precios.json` (2026-11-21) siguen como estaban: solo prueba interna.

Pendiente de decidir: pedir al CGN autorización (o licencia de datos) para el uso en las valoraciones automáticas y en
el informe con marca CLARTO, y que entregue un fichero con este formato. Mientras tanto, cargar en el panel cifras
copiadas del portal sería también incorporarlas a una base de datos, que sus términos reservan a la autorización.

## Lo que hay que contratar para completar la valoración automática

1. **Licencia de datos del Consejo General del Notariado** (precio de cierre por municipio y código postal, también
   municipios pequeños como Bellreguard), **o** bien
2. **idealista/data** — «API de valoraciones y datos catastrales» + «API de testigos» (incluye cierres notariales
   desde mayo de 2026), con permiso expreso para mostrar el valor en la web y en un PDF con marca CLARTO; o
   **Tinsa AVM** vía API como segundo presupuesto. Preguntas y borradores: `orquestacion/valoraciones-datos/proveedores/INFORME-proveedores.md`.

Con 2, basta configurar el proveedor en el panel (modo `http`, URL, credenciales) y ajustar en `ExternalAvm` las
rutas de respuesta (`VALUE_PATHS`, `MIN_PATHS`, `MAX_PATHS`) a su documentación.

## API (servidor de la web → Liberu)

Contrato: `orquestacion/valoraciones-api.md`. Base `https://panel.clarto.es/api/v1/valoraciones`, cabecera
`X-Valoraciones-Clave`, la web reenvía la IP del visitante en `X-Cliente-Ip` (límite por IP y global).

* `GET /catastro?direccion=&municipio=&provincia=` o `GET /catastro?rc=` → `ok | varias | no_encontrada | catastro_no_disponible`.
  Cualquier provincia en cualquier grafía usual; en Álava, Gipuzkoa, Bizkaia y Navarra: `no_encontrada` con
  `motivo: "catastro_foral"` (no se consulta la Sede). También `municipio_ine` en lugar de `municipio`, y fincas
  rústicas o «partidas» por polígono y parcela: `GET /catastro?modo=parcela&municipio_ine=03059&poligono=12&parcela=20`
  (`Consulta_DNPPP`), con la misma respuesta.
* `GET /municipios?provincia=<nombre o código>&q=<mínimo 2 caracteres>` → autocompletado del municipio:
  `{"municipios": [{"nombre": "Sagunt/Sagunto", "ine": "46220", "texto": "Sagunt/Sagunto (Puerto de Sagunto)", "nucleo": "Puerto de Sagunto"}]}`,
  máximo 15, primero los que empiezan por el texto y luego los que lo contienen (sin acentos, mayúsculas ni artículos;
  castellano y valenciano; núcleos de `Municipalities::NUCLEOS` y alias de `precios.json`). Lista y nombre: los del INE
  (`resources/valoraciones/municipios-ine.json`, 8.132 municipios con tildes y artículos, forales incluidos). Catastro
  (`ObtenerMunicipios`, en caché) solo añade su grafía para la búsqueda y los municipios que aún no estén en el fichero.
  En provincias forales la lista es completa y la respuesta sigue llevando `"foral": true`; `"parcial": true` solo si
  faltan a la vez el fichero y Catastro (entonces, los ámbitos de `precios.json`). El mismo nombre del INE sale en la
  ficha, los informes, los avisos y GHL, también en solicitudes guardadas antes con el de Catastro.
  Cada año: `php artisan clarto:valoraciones-datos --municipios` (descarga `diccionarioAA.xlsx`; si el certificado de
  ine.es falla, descargarlo con el navegador y pasar `--ine=<fichero>`), revisar el diff y subirlo con una rama.
* `POST /solicitudes` acepta `inmueble.municipio_ine` (5 dígitos, de `GET /municipios`): debe ser de la provincia (422
  en `inmueble.municipio_ine` si no). Sin él, el servidor resuelve el texto con la misma búsqueda. Si hay una coincidencia
  clara se guarda `municipio` (nombre oficial), `municipio_ine` y `municipio_escrito` (lo que escribió el cliente, si
  era distinto); si no la hay → 422 `{"message", "errors": {"inmueble.municipio": [...]}, "sugerencias": [hasta 5 nombres]}`;
  solo con `"parcial"` (sin fichero del INE ni Catastro) se acepta tal cual. Sin provincia se busca en la del código postal o, si
  tampoco, en Valencia.
* `POST /solicitudes` (idempotente por `request_id`; 201 nueva, 200 existente; 422 datos no válidos —el teléfono es
  **obligatorio** y se normaliza a E.164—; 403 módulo desactivado). Responde **sin resultado** (el navegador no lo
  muestra): `{estado: recibida|revision|error|procesando, referencia, envio: {email, whatsapp}, mensaje, motivo, motivo_codigo, datos_simulados}`.
  `inmueble.provincia` (opcional, cualquier provincia, Ceuta o Melilla) y `motivo_codigo` (solo en `revision`, §5) son
  aditivos: lo anterior no cambia.
* `consentimiento.comercial` (formulario del 10/12/2026, aditivo): `solicitud` = casilla **(a) obligatoria** (condiciones
  de la valoración gratuita, seguimiento por correo y WhatsApp; la web la manda también como `email` = `whatsapp` =
  `true`) y `general` = casilla **(b) opcional** (cualquier otra información comercial), con `texto_solicitud` y
  `texto_general`. Si llega `solicitud`, tiene que ser `true` (422 en `consentimiento.comercial.solicitud`); si no llega
  (formularios antiguos, otros orígenes) se acepta. Siempre se guardan `solicitud` y `general` (`false` si faltan). La
  ficha muestra «Otra información comercial: sí/no»; en GHL, `consentimiento_comercial_general` (captacion-ghl.md).
* `GET /solicitudes/{request_id}` → la misma forma; reintenta lo pendiente (GHL, envíos).
* `GET /informes/{request_id}/{n}?expires&signature` — PDF con enlace firmado, **heredado**: ya no se envía; los enviados siguen sirviendo hasta caducar o hasta que el equipo revoque los enlaces de la solicitud (entonces 410). Los enlaces nuevos son los cortos de `valoraciones.clarto.es` (abajo).
* Panel: `/filament/clarto/valoraciones/{id}/informe/{n?}` para el personal autorizado.

El cálculo es síncrono; el resumen con IA, GHL y la entrega al cliente van **en cola** (`ProcessValuation`, el worker).

## Entrega al cliente (correo y WhatsApp)

Tras calcular, `ProcessValuation` (cola): resumen con IA (y PDF de nuevo), GoHighLevel y `ValuationDelivery`:

* **Correo** (buzón del panel, info@clarto.es): HTML de marca con el precio, el intervalo orientativo y el botón
  el enlace corto para consultar y descargar el informe (30 días), el **PDF adjunto** y el bloque «Solicitar una valoración
  personalizada con CLARTO». En `revision`/`error`: aviso de que el equipo la revisará, sin precio ni PDF.
* **WhatsApp** (línea de la empresa, `App\Communications`): texto del propietario (abajo) con el enlace corto; en `revision`, el aviso.
  Si la línea WAHA no está vinculada (QR) queda **`linea_no_vinculada`** y se reintenta sola.
* Estados por canal: `pendiente | enviado | error | linea_no_vinculada`, con fecha, intentos y error, en la solicitud
  (`delivery`, visible en el panel: columnas «Correo» y «WhatsApp» y sección «Envío al cliente») y en el registro de
  comunicaciones (en la ficha del contacto si el correo o el teléfono son de un único contacto; si no, ligado a la solicitud).
* Cada canal se envía **una vez por cálculo** (clave de idempotencia por solicitud, cálculo y canal): reintentar la
  petición, la cola o el panel no duplica correos, WhatsApp ni oportunidades.
* Reintento automático cada 15 minutos (`clarto:valoraciones-reenviar`, programado desde el proveedor) de lo pendiente
  de los últimos 7 días (máx. 40 intentos). Panel: «Reenviar al cliente» (lo pendiente) y «Enviar este cálculo al
  cliente» (un recálculo no se envía solo).
* Las solicitudes creadas **antes** de esta función (sin estado de envío, p. ej. VAL-000001 de pruebas) no se envían
  nunca automáticamente; solo con «Enviar este cálculo al cliente».

## Enlaces públicos del informe (`https://valoraciones.clarto.es/r/{codigo}`)

Encargo del propietario del 21/11/2026 (`orquestacion/encargo-enlaces-informe.md`).

* **Un solo generador** (`App\Valuations\ReportLinks`) para todos los productores: correo y WhatsApp de entrega,
  campos de GHL (`informe_url`, `informe_caduca`, `val_informe_url`, `val_informe_caduca`) y las acciones del panel.
  Las secuencias de nutrición por WhatsApp no llevan el enlace del informe.
* **Código**: 16 bytes de `random_bytes` (128 bits) en base64url sin relleno = 22 caracteres. No deriva de la
  referencia, del `request_id` ni de datos del cliente. **Se guarda solo su SHA-256** (`clarto_valuation_report_links`),
  ligado a la solicitud y al cálculo (versión del informe), con caducidad (`VALORACIONES_INFORME_DIAS`, 30), aperturas,
  revocación y si se escribió en GHL. Un mismo envío (GHL + correo + WhatsApp, en el mismo proceso) comparte un enlace;
  cada proceso nuevo crea el suyo. GHL no se reescribe mientras tenga un enlace vivo del mismo cálculo.
* **Resolución en el servidor** (`InformeEnlaceController`, ruta `r/{codigo}`): página de consulta (zona, referencia,
  intervalo, fechas, «Ver el informe», «Descargar el PDF») y `r/{codigo}/informe.pdf` (`?descargar=1` adjunto), servidos
  desde el mismo host, **sin redirecciones**. El PDF sale del mismo disco privado que antes. Otro host (p. ej. el panel)
  responde 404 en `/r/*`; Caddy solo reenvía `/r/*` de `valoraciones.clarto.es` y el resto da 404 (sin panel ni API).
* **Cabeceras** de todas las respuestas `/r/*` (también 404, 410 y 429): `X-Robots-Tag: noindex, nofollow, noarchive`
  (+ `<meta name="robots">`), `Referrer-Policy: no-referrer`, CSP `default-src 'none'` (CSS con *nonce*, logo en
  `data:`; sin JS, fuentes, analítica ni recursos de terceros), `Cache-Control: private, no-store`, `X-Frame-Options: DENY`.
  Sin sesión ni cookies.
* **Estados**: caducado o revocado → 410 con página clara; desconocido → 404; límite → 429 (30/min por IP y 600/min en
  total: `VALORACIONES_ENLACES_LIMITE_IP`, `VALORACIONES_ENLACES_LIMITE_GLOBAL`).
* **GET idempotente**: abrir el enlace no lo consume. Las vistas previas (WhatsApp, Facebook) y los escáneres de correo
  (Proofpoint, Mimecast, SafeLinks…) no cuentan como apertura (`ValoracionesController::isPreview`, el mismo filtro para
  `/r/*` y los firmados antiguos). Tampoco lo que llega desde nuestra propia red (IP privada o local): WAHA genera la
  vista previa del WhatsApp **desde el VPS** con un user-agent de navegador inventado (visto el 21/11/2026 en VAL-000007),
  ni los *prefetch* del navegador (`Sec-Purpose`/`Purpose: prefetch`); la persona sí (L-15,
  `report_opens` y campo `informe_aperturas` de GHL). Solo cuenta la página, no el PDF.
* **Logs**: el código nunca se escribe entero. Registro de comunicaciones: `…/r/AbCd…` (`ReportLinks::redact`).
  Telescope descarta cualquier entrada que lo contenga. Apache registra `/r/[codigo-oculto]`; Caddy no tiene log de
  accesos. El panel muestra solo una «huella» (8 caracteres del hash).
* **Panel** (Valoraciones automáticas): «Nuevo enlace del informe» revoca los anteriores, crea uno (se muestra una vez
  para copiarlo), actualiza GHL y, si se marca, lo envía por correo y WhatsApp. «Revocar enlaces del informe» desactiva
  los cortos **y los firmados antiguos** de la solicitud y vacía el campo en GHL; nada vuelve a salir con enlace hasta
  crear uno nuevo (un recálculo posterior sí). Detalle: sección «Enlaces del informe».
* Host configurable: `VALORACIONES_ENLACES_HOST` (por defecto `valoraciones.clarto.es`). DNS: registro A
  `valoraciones` → IP del VPS (Hostinger).
* Pruebas: `php artisan clarto:enlaces-prueba`.

### Textos de entrega (tono «tú»; la web y el PDF siguen en «usted» por ahora)

WhatsApp, texto del propietario (03/12/2026, `ValuationDelivery::whatsAppText`), cuando hay valoración estimada:

```
Hola, {{nombre}}. Te acabamos de enviar por correo electrónico tu valoración gratuita de tu inmueble en {{zona}}.

También puedes verla y descargarla aquí hasta el {{fecha_caducidad}}:
{{enlace_corto}}

Es una estimación informativa.

Si quieres más información o quieres vender tu inmueble con nosotros, solo tienes que contestar a este mensaje y una persona del equipo te contactará.

Equipo CLARTO
```

`{{zona}}` = municipio (nunca la dirección: el mensaje se ve con la pantalla bloqueada); `{{fecha_caducidad}}` = caducidad
del enlace, dd/mm/aaaa (Europa/Madrid). **Solo sale cuando el correo se ha enviado**: si el correo falla o está
desactivado, queda «pendiente» y el reintento envía los dos. En `revision`: aviso de que el equipo la revisará, con la
referencia, y la pregunta de franja (o «Te llamaremos por la mañana/tarde…» si el cliente la eligió); no se nombra oficina.
Si la revisión es por **falta de datos oficiales de la zona** (`ValuationDelivery::NO_DATA_CODES`: `sin_datos`,
`sin_datos_autorizados`, `zona_no_representativa`; añadir ahí los códigos nuevos del motor), correo y WhatsApp dicen,
sin plazo, precio ni enlace (propietario, 21/11/2026): «Ahora mismo no hay datos oficiales de precios para tu zona, así
que no podemos darte una estimación automática. Pero el equipo de CLARTO puede preparar una valoración para ti y te
contactaremos.»
El correo usa el mismo tono, el mismo enlace y la misma invitación (y el bloque comercial en «tú»).

## Informe PDF: formatos

«Formato del informe» en Configuración de la plataforma → Valoraciones automáticas (por defecto «Con portada»):

| Formato | Páginas | Qué es |
|---|---|---|
| Con portada (`portada`) | portada + 2 | Portada a sangre con foto, dirección, precio e intervalo; 2 páginas de contenido. El límite de 2 páginas se aplica al contenido. |
| Esencial ilustrada (`esencial`) | 2 | Las mismas 2 páginas de contenido, con la foto como cabecera de la primera. |
| Compacta (`compacta`) | 2 | Versión sobria anterior, con los textos corregidos. |

Contenido común: «Estimación orientativa» (en cabecera, pie y etiquetas), precio de cierre, «Intervalo orientativo»
(indicador semicircular y barra), datos del inmueble con iconos, resumen, cálculo, fuentes, «Observaciones» (la
primera: «Estimación orientativa: no es una tasación oficial (Orden ECO/805/2003)…») e invitación comercial con
«Solicitar una valoración personalizada con CLARTO», 960 30 31 31, WhatsApp 623 22 97 79, info@clarto.es.
La versión del cálculo y de los datos ya no se imprime: va en los metadatos del PDF (`Subject`) y en el cálculo guardado.

Recursos (sin dependencias nuevas; el lienzo `BrandPdf` embebe las fuentes):
* Tipografías **Manrope** (ExtraBold, Bold), **DM Sans** (Regular, Bold) y **Source Serif 4** (Italic), licencia **SIL
  OFL 1.1** (`resources/valoraciones/fonts/OFL-*.txt`), de los paquetes de Fontsource (WOFF 1.0 convertidos a TTF).
* Fotos de la web de CLARTO (`public/images/clarto`, **Unsplash License**, autores en `docs/design/asset-manifest.md`
  de la web): «valencia» (DaYsO) para València y «inmobiliaria» (Stefan Vibes) para el resto, con el pie «Imagen
  ilustrativa · Foto: …». No representan el inmueble.

### Afirmaciones comerciales que el propietario debe confirmar

Texto del propietario (21/11/2026), igual en los tres formatos y en el correo (`ReportData::SALES_*`): «VENDA CON
CLARTO · Vendemos su vivienda con lo último en tecnología. · Cerramos operaciones de más calidad en menos tiempo:
tecnología de última generación, vídeos profesionales de su inmueble y estrategias de venta de vanguardia, con un equipo
de abogados, asesores y gestores a su lado en cada paso», y los pilares «Lo último en tecnología», «Vídeo y estrategia
de vanguardia» y «Un equipo a su lado en cada paso». Por la normativa de publicidad (Ley 3/1991 de Competencia Desleal,
arts. 5 y 7; Ley 34/1988 General de Publicidad) cada afirmación debe poder acreditarse; el propietario confirma que es cierto:
1. «Cerramos operaciones de más calidad en menos tiempo»: es comparativa sin término de comparación; conviene tener
   datos propios que la respalden (plazos y condiciones medios de las ventas de CLARTO frente al mercado).
2. «Lo último en tecnología» / «tecnología de última generación»: superlativo; respaldarlo con lo que se usa de verdad
   (valoración con datos oficiales, difusión digital, firma electrónica, WhatsApp). La firma electrónica y el SMS siguen
   en modo simulado hasta contratar DocuSeal/SMS.
3. «Vídeos profesionales de su inmueble»: que se ofrecen en todas las ventas (o indicar en qué condiciones).
4. «Estrategias de venta de vanguardia» y «estrategia de precio y comercialización».
5. «Abogados, asesores fiscales y gestores de CLARTO: contratos, impuestos de la venta, documentación y firma ante
   notario. En toda España» (servicios y alcance geográfico).
6. Teléfono 960 30 31 31, WhatsApp 623 22 97 79 e info@clarto.es (tomados de clarto.es).

## GoHighLevel

Contacto (upsert, ahora siempre con teléfono) + oportunidad en el pipeline de captación (`GHL_PIPELINE_ID`, etapa
`GHL_PIPELINE_STAGE_ID`) con los campos de `config/ghl.php` (`solicitud_id`, municipio, superficie…) y los de la valoración
(`GHL_FIELD_REFERENCIA_VALORACION`, `_ESTADO_VALORACION`, `_PRECIO_ESTIMADO`, `_INTERVALO`, `_SUFICIENCIA`,
`_VERSION_CALCULO`, `_INFORME_URL`, `_DATOS_APORTADOS`). Un recálculo actualiza la misma oportunidad.
**Ganada** → el flujo existente (`GhlHandoff`: propietario, inmueble en borrador, tarea TARMIO) y además el inmueble en
borrador recibe en sus notas internas la referencia `VAL-…`, el precio, el intervalo y la referencia catastral.

## Panel

* **Valoraciones → Automáticas** (grupo propio justo después de Contactos): solicitudes con estado, precio, envío (correo y WhatsApp) y
  GHL; detalle con datos aportados, Catastro, errores, envíos, historial de cálculos (cada uno con su PDF); acciones
  «Informe», «Recalcular» (nuevo cálculo, el anterior se conserva), «Reenviar al cliente», «Enviar este cálculo al
  cliente», «Reintentar GHL» y «Pasar a valoración manual».
* **Valoraciones → Manuales** (`/valoraciones-manuales`, `MarketValuationResource`, tabla `clarto_market_valuations`,
  referencia `VM-…`): valoración **ajustada a mercado**, no tasación. Ver la sección siguiente.
* **Configuración de la plataforma → Valoraciones automáticas**: formato del informe; modo de cada proveedor, URL y
  credenciales (cifradas con `APP_KEY`, nunca se muestran; un campo vacío conserva lo guardado), estado de la clave de
  la API, de GHL y de los datos.
* Permisos: super administración; administración del equipo; o un rol del equipo con `valoraciones.ver` (ver) /
  `valoraciones.gestionar` (recalcular, envíos, GHL). Otro equipo nunca ve las solicitudes ni sus informes.

## Valoraciones manuales (ajustadas a mercado)

* **Origen**: `MarketValuation::fromAutomatic()` (copia dirección, municipio INE, CP, RC, Catastro, nombre del contacto,
  lo que el cliente dijo de la vivienda y el resultado estimado como `baseline`; no toca la automática; si ya hay una
  abierta, la devuelve) o **Nueva valoración manual** (primeros datos; al crear, `baseline` con el estimador CLARTO).
* **Peritaje** (`MarketSurvey`, hoja `orquestacion/valoraciones/peritaje-inmobiliario.pdf`): columnas JSON `property`,
  `survey`, `owners`, `finances`. Las superficies del Catastro quedan en `catastro` (ya incluyen elementos comunes).
* **Agente** (`MarketValuationAgent`): `AiClient::complete('translation', …)`, modelo `VALORACIONES_IA_MODELO` o el
  modelo de redacción de los ajustes de IA; síncrono, 90 s, un reintento si no devuelve JSON. Entrada sin datos
  personales (ni calle, RC, coordenadas, propietarios, finanzas ni expectativa): peritaje legible, Catastro,
  `valoracion_automatica` y testigos (T* = zona del estimador, A* = testigos del auditor). Salida validada en PHP:
  ajustes ±15 % cada uno y ±30 % en total, valor recalculado (partida × m² + Σ ajustes), solo comparables enviados,
  horquilla 4–40 %, la confianza solo baja, «tasación» → «valoración». Se guarda en `ai_proposal` y se copia a `final`.
* **Auditor**: edita `final`; cada guardado añade a `historial` `{fecha, usuario, campo, ia, antes, despues}`.
* **Cierre**: precio dentro de la horquilla → `cerrada` y PDF `MarketValuationReport` («no es una tasación», Orden
  ECO/805/2003), generado al vuelo (no se guarda).

## Conservación de los datos

24 meses sin contacto → la solicitud se anonimiza (sin datos personales, PDF, enlaces ni nutrición; quedan municipio,
tipo, superficie, estimación y fechas); el consentimiento comercial caduca a los 12 meses sin renovar. Cada día a las
03:40 (`clarto:valoraciones-conservacion`, `--dry-run` para simular). Decisiones, excepciones y lo que debe hacer GHL:
[conservacion-valoraciones.md](conservacion-valoraciones.md). Prueba: `php artisan clarto:conservacion-prueba`.

## Variables de entorno

| Variable | Uso |
|---|---|
| `VALORACIONES_API_KEY` | clave compartida con el servidor de la web (también en Lovable Secrets) |
| `VALORACIONES_INFORME_DIAS` | días de validez de los enlaces del informe (30) |
| `VALORACIONES_CONSERVACION_BLOQUEO` | referencias en bloqueo legal que nunca se anonimizan (`VAL-000123,VAL-000456`; vacío por defecto) |
| `VALORACIONES_LIMITE_IP`, `VALORACIONES_LIMITE_GLOBAL` | peticiones por minuto (20 / 300) |
| `VALORACIONES_ENVIO_EMAIL`, `VALORACIONES_ENVIO_WHATSAPP` | envío al cliente por cada canal (`true`) |
| `CATASTRO_URL`, `CATASTRO_TIMEOUT`, `CATASTRO_CACHE_HORAS` | Catastro (por defecto OVC, 8 s, 168 h) |
| `VALORACIONES_IDEALISTA_DRIVER` / `_URL` / `_TOKEN_URL` / `_CLIENT_ID` / `_SECRET` | idealista/data (`off`) |
| `VALORACIONES_TINSA_DRIVER` / `_URL` / `_TOKEN_URL` / `_CLIENT_ID` / `_SECRET` | Tinsa AVM (`off`) |
| `VALORACIONES_PROVEEDOR_TIMEOUT` | segundos por proveedor (12) |
| `VALORACIONES_FUENTES_PENDIENTES_LICENCIA` | `false`; `true` solo para pruebas internas |
| `VALORACIONES_RESUMEN_IA` | `true` |
| `VALORACIONES_IA_MODELO` | modelo de la propuesta de las valoraciones manuales (vacío = modelo de redacción de los ajustes de IA) |
| `GHL_PIPELINE_STAGE_ID` | etapa inicial de la oportunidad (además de `GHL_API_TOKEN`, `GHL_LOCATION_ID`, `GHL_PIPELINE_ID`) |
| `GHL_FIELD_*` | opcionales: los campos se buscan por clave (docs/clarto/captacion-ghl.md) |

El correo sale con la configuración de «Correo saliente» del panel; el WhatsApp, por la línea vinculada en
«WhatsApp». Requiere el worker de colas en marcha (`liberu-worker`).

## Pruebas

`php artisan clarto:valoraciones-prueba [--ejemplos=/tmp/dir]` — 83 comprobaciones en una transacción revertida
(cola síncrona, `Mail::fake`, WAHA/GHL/IA simulados): Valencia, Puerto de Sagunto (dirección con 26 pisos y el ejemplo
de la metodología), Gandía ciudad (superficies discrepantes), Gandía playa (anexos y excepción de zona) y Bellreguard;
**toda España** (v2): instantánea nacional (≥ 300 municipios, 52 provincias, 19 IPV), grafías de provincias (las 52 de la web → nombre de Catastro), lector
`.xls`, Madrid (búsqueda por dirección, serie municipal, PDF en los 3 formatos), Sigüenza (municipio pequeño → revisión
`sin_datos_zona` con la media provincial guardada), Las Palmas de Gran Canaria (Canarias, serie municipal), Bilbao y
Pamplona, Vitoria y Donostia (`catastro_foral`, también en la búsqueda), Ceuta sin Catastro y «El Puerto de Santa María» escrito como se dice;
sin comparables; fallo de proveedor; teléfono obligatorio; correo con adjunto; WhatsApp con línea sin vincular y
después vinculada; reintentos sin duplicar envíos ni oportunidades; recálculo con histórico y envío bajo demanda;
solicitudes anteriores no enviadas; los 3 formatos (compacta y esencial ≤ 2 páginas, con portada = 3, contadas en los
bytes); enlaces sin firma o de otro equipo. Cada línea indica si usa Catastro real grabado, precios públicos o datos
simulados. Ejemplos: `orquestacion/valoraciones-ejemplos/v2/` (PDF de cada formato y PNG de cada página).

`php artisan clarto:valoraciones-manuales-prueba` — 34 comprobaciones en una transacción revertida (IA y Catastro
simulados, datos ficticios): menú, pasar a manual sin tocar la automática, alta y peritaje por pantalla, entrada de la
IA sin datos personales, respuesta válida, incoherente, basura con reintento y sin clave, cambios del auditor con
historial, cierre, PDF, permisos por equipo y conservación.
