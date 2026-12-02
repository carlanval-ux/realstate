# Detalles del inmueble (rama `feat/detalles-inmueble`)

Petición de un socio (02/12/2026), a partir de la ficha de otro portal: ampliar los datos del inmueble con una sección
«Detalles» como la suya, en el panel y en la web.

## Decisión: un campo JSON, no columnas

Los detalles nuevos se guardan en la columna JSON **`characteristics`** que ya trae el paquete
`real-estate-properties` (con su `cast` a array, guardada por `CreateProperty` y `UpdateProperty`, y sin uso en CLARTO:
0 de 21 inmuebles la tenían rellena). La lista cerrada de claves, sus opciones y sus traducciones están en
**`App\Support\PropertyDetails`**. Los detalles que ya tenían columna siguen en ella (`bedrooms`, `bathrooms`,
`reception_rooms`, `area_sqft`, `year_built`, `energy_rating`, `epc`). Sin migraciones para los detalles; una sola
migración añade `zone_text` a `clarto_property_texts` (texto opcional sobre la zona, por idioma).

Los filtros del catálogo ya se hacen en PHP sobre la lista pública, así que cualquier detalle puede filtrarse sin índice.
Hoy cuentan como extras del filtro: plazas de garaje → «garaje», tipo de calefacción → «calefacción», «Amueblado» →
«amueblado» (parcialmente amueblado no).

## Panel

Pestaña **Detalles** (`App\Filament\PropertyDetailsTab`), justo después de «Información básica», con los dos bloques de
la web. Dormitorios, baños, salones, superficie construida, año y clase energética se han movido aquí desde «Precio y
características» y «Energía» (cambio en el módulo `real-estate-properties-filament`, va en el parche de módulos).
`EditProperty`/`CreateProperty` limpian los campos vacíos antes de guardar (`PropertyDetails::fromForm`).

«Texto sobre la zona» en **Textos públicos**, en cada idioma. Opcional: no cuenta como pendiente. La IA lo traduce pero
no lo escribe: al redactar el castellano conserva el que haya.

## Lista de detalles

| Grupo | Clave | Etiqueta (es) | Tipo | Dónde se guarda |
|---|---|---|---|---|
| propiedad | `tipologia` | Tipo de propiedad | una opción: piso, apartamento, ático, dúplex, estudio, bajo, casa, chalet independiente / pareado / adosado, casa rural | characteristics |
| propiedad | `dormitorios` | Dormitorios | número | `bedrooms` |
| propiedad | `habitaciones_total` | Habitaciones (total) | número | characteristics |
| propiedad | `banos` | Baños | número | `bathrooms` |
| propiedad | `salones` | Salones | número | `reception_rooms` |
| propiedad | `planta` | Planta | una opción: semisótano, sótano, bajo, entresuelo, principal, 1–40, ático | characteristics |
| propiedad | `plantas` | Número de plantas | número | characteristics |
| propiedad | `garajes` | Plazas de garaje | número | characteristics |
| propiedad | `plazas_aparcamiento` | Plazas de aparcamiento | número | characteristics |
| propiedad | `superficie_construida` | Superficie construida | m² | `area_sqft` |
| propiedad | `superficie_util` | Superficie útil | m² | characteristics |
| propiedad | `superficie_parcela` | Superficie de la parcela | m² | characteristics |
| propiedad | `cocina` | Distribución de la cocina | una opción: independiente, americana, con comedor, kitchenette | characteristics |
| propiedad | `amueblado` | Amueblamiento | una opción: amueblado, parcialmente, sin amueblar | characteristics |
| propiedad | `acristalamiento` | Acristalamiento de las ventanas | una opción: simple, doble, triple | characteristics |
| propiedad | `carpinteria` | Material de los marcos de las ventanas | una opción: aluminio, aluminio RPT, PVC, madera, metal | characteristics |
| propiedad | `tv` | Recepción de TV | varias: antena, satélite, cable, IPTV | characteristics |
| propiedad | `internet` | Conexión a Internet | varias: fibra, ADSL, cable, satélite, red móvil | characteristics |
| propiedad | `suelos` | Suelos | varias: gres, azulejos, mármol, terrazo, parqué, tarima, laminado, microcemento, vinílico | characteristics |
| propiedad | `orientacion` | Orientación | varias: N, S, E, O y las cuatro intermedias | characteristics |
| propiedad | `estado` | Estado de conservación | una opción: segunda mano, obra nueva, buen estado, reformado, a reformar | characteristics |
| propiedad | `ascensor`, `balcon`, `terraza`, `jardin`, `patio`, `aire_acondicionado`, `puerta_blindada`, `domotica` | Ascensor, Balcón, Terraza, Jardín, Patio, Aire acondicionado, Puerta blindada, Domótica | sí / no (`si`, `no`) | characteristics |
| finca | `parking` | Parking | sí / no | characteristics |
| finca | `tipo_via` | Tipo de vía | una opción: calle, avenida, plaza, paseo, camino, carretera, ronda, travesía, urbanización, partida rural | characteristics |
| finca | `trastero`, `primera_linea_mar`, `piscina_comunitaria`, `piscina_privada`, `conserje` | Trastero, Primera línea de mar, Piscina comunitaria, Piscina privada, Conserje | sí / no | characteristics |
| energia | `anio` | Año de construcción | año | `year_built` |
| energia | `clase_energetica` | Clase de eficiencia energética | letra A–G (con color) | `energy_rating` |
| energia | `certificado` | Certificado energético disponible | sí, no, en trámite, exento | characteristics |
| energia | `certificado_tipo` | Tipo de certificado energético | consumo, demanda | characteristics |
| energia | `consumo` | Consumo de energía | kWh/m² año | `epc.consumo_kwh_m2_ano` |
| energia | `clase_emisiones` | Clase de emisiones | letra A–G (con color) | `epc.calificacion_emisiones` |
| energia | `emisiones` | Emisiones | kg CO₂/m² año | `epc.emisiones_kg_co2_m2_ano` |
| energia | `calefaccion` | Tipo de calefacción | varias: radiador, suelo radiante, conductos, splits, estufa, chimenea, central, individual | characteristics |
| energia | `energia_fuente` | Fuente de energía | varias: bomba de calor, gas natural, propano/butano, gasóleo, electricidad, solar, biomasa, leña | characteristics |

Grupos en este orden: `propiedad` («Detalles de la propiedad»), `finca` («Características de la finca», añadido el
02/12/2026 con los datos de Grocasa) y `energia`. En los sí/no, **«No» también sale** («Ascensor: No»); vacío no sale.

Del ejemplo no se copian «Superficie total», «Superficie habitable» ni «Área utilizable» como campos aparte: en España
se usan construida, útil y parcela, y las tres del ejemplo son la misma cifra.

## API del catálogo (`GET /api/v1/catalogo/inmuebles/{referencia}?idioma=es|en|tr|va`)

Dos claves nuevas en `data` (el resto no cambia; `caracteristicas` se mantiene para la web actual):

```json
"detalles": [
  {"grupo": "propiedad", "titulo": "Detalles de la propiedad", "filas": [
    {"clave": "tipologia", "etiqueta": "Tipo de propiedad", "valor": "Chalet pareado", "codigo": "chalet_pareado"},
    {"clave": "superficie_parcela", "etiqueta": "Superficie de la parcela", "valor": "295 m²", "codigo": 295},
    {"clave": "tv", "etiqueta": "Recepción de TV", "valor": "Satélite", "codigo": ["satelite"]}
  ]},
  {"grupo": "energia", "titulo": "Información sobre eficiencia energética", "filas": [
    {"clave": "clase_energetica", "etiqueta": "Clase de eficiencia energética", "valor": "E", "codigo": "E", "color": "#fdb913"}
  ]}
],
"ubicacion_detalle": {
  "titulo": "Ubicación: Sagunto, Comunidad Valenciana",
  "comunidad_autonoma": "Comunidad Valenciana",
  "texto": "…texto sobre la zona, o null…"
}
```

- Solo salen los grupos y filas con valor; el orden es el de la tabla de arriba.
- `etiqueta`, `valor` y `titulo` vienen ya traducidos al idioma pedido. `codigo` es el valor sin traducir (número,
  clave o lista de claves), por si la web quiere iconos o filtros.
- `color` solo en las letras energéticas (escala oficial A verde oscuro … G rojo).
- `ubicacion_detalle.titulo` es null si el inmueble no tiene municipio ni provincia. `texto` cae al castellano si el
  idioma pedido no tiene traducción.

### Mapa (`data.coordenadas`)

```json
"coordenadas": {"lat": 39.68, "lng": -0.28, "precision": "aproximada", "radio_m": 750}
```

- Con `precision: "aproximada"` (lo que hay configurado, `CATALOGO_PRECISION_UBICACION`) el punto va redondeado a 2
  decimales: la web debe pintar **un círculo de `radio_m` metros**, nunca un marcador, para no señalar la casa. El
  punto real siempre cae dentro de ese círculo.
- `null` si el inmueble no tiene coordenadas o si la precisión es `zona`. Con `exacta` llevan 6 decimales y `radio_m` es null.
- Las coordenadas exactas solo se ven en el panel (pestaña **Detalles → Ubicación en el mapa**, con enlace a Google Maps).
  De los inmuebles de colaboradores nunca se publica la dirección ni la referencia del colaborador.

## Importación de colaboradores e IA

- `CollaboratorImports::attributes()` añade `characteristics` con `PropertyDetails::fromListing()`: lee las claves que
  el importador ya entendía (útil, parcela, planta, orientación, estado, certificado) y las filas «etiqueta: valor» de
  «otros datos» (cocina, ventanas, suelos, TV, Internet, calefacción, fuente de energía, plazas…). Solo lo que el
  anuncio dice; nada se deduce de la descripción.
- En una lectura posterior solo se reescriben los detalles que cambiaron en el origen; los demás, editados por el equipo,
  se respetan.
- **Genérico, no por colaborador** (propietario, 02/12/2026: «vendrán más»). Las filas «etiqueta: valor» de cualquier
  anuncio pasan por:
  1. Las **correspondencias del colaborador**: `clarto_collaborator_imports.detail_mapping`, una lista `{etiqueta, campo}`
     que el equipo edita en su ficha (Importación → Campos del colaborador). Solo admiten detalles guardados en
     `characteristics`.
  2. El **diccionario común** (`PropertyDetails::IMPORT_LABELS`), con sinónimos («Aire acond.», «A/A»,
     «Piscina comunit.», «1ª línea de mar», «Condición»…). Los valores se normalizan: «Sí», «Yes», «true» y 1 dan `si`;
     «No», «false» y 0 dan `no`. Las opciones se reconocen por sus palabras.

  Un sí/no nombrado en la lista de características del anuncio («Lift», «Trastero») cuenta como «Sí» si ninguna fila
  dice otra cosa. Lo que no se entiende queda solo en «Datos importados del colaborador».
  `CollaboratorImports::unmapped()` lo cuenta por etiqueta («Campos sin correspondencia», con el número de inmuebles
  activos que lo traen) para que el equipo lo asigne o pida un campo nuevo.
- **Grocasa** (`GrocasaPage`) saca de su JSON sus características sí/no del inmueble y de la finca, con los nombres de
  su web («Aire acond.: No»). Un `false` se guarda como «No». También saca el tipo de vía, la orientación, el tipo de
  calefacción, el combustible y las coordenadas, y todo pasa por el diccionario común como cualquier colaborador.
  Con «999» en el certificado, `certificado` = `en_tramite` y sin cifras (la letra se guarda como la muestra Grocasa).
  Su referencia (`GV2_…`) queda en «Datos importados del colaborador» y en el aviso de la ficha; nunca en la web.
- `PropertyTextWriter::facts()` añade los detalles rellenos como datos confirmados (ninguno vacío).

## Pruebas

`clarto:modulos-prueba` apartado **4c** (guardar la pestaña desde la ficha, catálogo en los cuatro idiomas, vacíos y
opciones desconocidas que no salen, ubicación y texto de la zona, extras, datos para la IA) y `clarto:importacion-prueba`
(detalles del feed Kyero y de la web, y respeto de lo editado por el equipo).
