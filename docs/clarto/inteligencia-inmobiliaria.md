# Inteligencia inmobiliaria — documento maestro

Módulo provisional **«Inteligencia inmobiliaria»** del panel de CLARTO (Liberu, panel.clarto.es). Es un **módulo
nuevo, separado** de «Valoraciones automáticas» (`docs/clarto/valoraciones.md`), que **lee** sus datos y reutiliza sus
servicios sin cambiarlos (§0.1), y cubre, como **un solo módulo con un solo motor de datos**, seis áreas: estudios de mercado, valoraciones, análisis de inversión, radar de oportunidades,
informes y dosieres, y analista inmobiliario IA.

* Encargo del propietario (19/12/2026): `orquestacion/inteligencia-inmobiliaria/encargo-propietario.md` (fuera del
  repositorio). Este documento cita sus apartados como §1…§13.
* Estado: Fase 0 cerrada (#181). En `integracion/modulos`, sin desplegar: cimientos (#218) y motor financiero (#217).
* Investigación de proveedores (19/12/2026): `orquestacion/inteligencia-inmobiliaria/proveedores/` (fuera del
  repositorio: `matriz-proveedores.md`, `lystos.md`, `resumen-para-propietario.md`). Con la decisión del §0 ya no hace
  falta completar los huecos de proveedores de pago.

---

## 0. Decisión del propietario: sin APIs de pago, solo fuentes directas (19/12/2026)

> «no porque voy a contratar pero la versión que no tiene api, la de api es muy caro, no puedo asumirlo. solo fuentes
> directas» — propietario, 19/12/2026.

**Sustituye a la decisión «Lystos, proveedor prioritario» (§0.2, que se conserva como histórico).**

1. **No se integra ninguna API de pago.** Ni la de Lystos (Business, 300 €/mes publicados) ni la de CASAFARI.
   **Cambio del propietario (24/12/2026):** CASAFARI ya está contratado (plan gratuito y después AI Agent) y tiene su
   propio menú «CASAFARI» (`App\Casafari`, `App\Filament\Casafari`): particulares, consultas, informes, captación y consumo ([casafari.md](casafari.md)). No es una
   fuente de los estudios ni de sus comparables. Solo gastan los administradores, con dos confirmaciones y tope mensual;
   cada consulta queda en `clarto_casafari_calls`. Donde sale más barato se pregunta por MCP con la misma clave.
    La búsqueda automática va a las 7:30 los días elegidos en cada ciudad (de lunes a viernes; si cae en festivo de
    `NUTRICION_WA_FESTIVOS`, el siguiente laborable), desde la última
    búsqueda; a las 10:00 avisa a las personas elegidas en «Captación» (si no hay, al responsable de ventas) por correo, WhatsApp, campana y tarea en «Resumen» (`App\Casafari\DailyReport`).
    Las ciudades se eligen en «Captación» (municipios INE o provincias enteras de la Comunitat Valenciana; Sagunto y València ya marcadas) y cada una
    se programa aparte: una sola búsqueda mide sus anuncios nuevos al día y lo que costaría al mes. Quien
    no contesta vuelve al escritorio el día elegido (`CallBackTask`) y todo descarte lleva motivo. En
    las búsquedas de provincia, el pueblo de cada anuncio se pregunta después, gratis (`PrivateSellers::fillTowns`). También se puede elegir una comarca (`PrivateSellers::COMARCAS`): cuesta como una ciudad, y Camp de Morvedre es la forma de tener Sagunto y Puerto de Sagunto en una sola consulta, porque para CASAFARI son dos ciudades.
    La localidad y el barrio de cada anuncio salen de lo que dice CASAFARI y, si no basta, de sus coordenadas en CartoCiudad
    (IGN, gratis, CC-BY 4.0: hay que citarlo donde se ve).
    El resto de la API está en «Consultas»: 52 consultas con su precio (`App\Casafari\Tools`, `herramientas.json`). El
    catálogo se rehace con `node scripts/casafari-catalogo.mjs` cuando CASAFARI cambie sus definiciones o precios. Cada
    respuesta se guarda en «Informes» sin contactos de particulares. No están los precios de cierre registrados, las zonas de
    Italia, el suelo de Alemania, los certificados energéticos ni los folletos (sin datos en España o sin acceso). Las
    alertas continuas llegan firmadas a `POST /api/v1/casafari/alertas` ([casafari.md](casafari.md)).
2. **Lystos se contrata en su versión de aplicación, sin API**, y el equipo la usa a mano. Lo que el comercial vea allí
   y quiera usar entra como **comparable manual**, con su procedencia («Lystos, aplicación, fecha de consulta») y sin
   copiar en bloque.
3. El módulo se alimenta **solo de fuentes directas**:
   * **oficiales**: Catastro, MIVAU, INE, Registradores Open Data, GVA (incluidas las fianzas de alquiler) y datos
     abiertos municipales (València);
   * **consulta manual**: Notariado (penotariado.com) y MVI de Registradores. Del MVI se **importa el fichero Excel o
     XML** que exporta cada consulta;
   * **propias**: inventario e histórico de CLARTO;
   * **comparables añadidos a mano** por el equipo, siempre con su procedencia.
4. **idealista/data** entra solo si su respuesta trae un precio asumible. El propietario ya les escribió. Hasta
   entonces su adaptador queda bloqueado.
5. **El registro de adaptadores se mantiene** (`ProviderRegistry`, contratos por capacidad). Si un día se contrata una
   API, se añade un adaptador sin reescribir el módulo.
6. **Escenarios del motor financiero:** el propietario acepta los estándar como **valores por defecto editables**,
   marcados como «estimación del sistema» y no como dato verificado.
7. Consecuencia para la hoja de ruta (§11): la Fase 2 deja de ser «integrar proveedores de pago» y pasa a
   **«automatizar fuentes directas y entrada manual asistida»**.

### 0.1 Alcance: la valoración gratuita de la web no cambia (19/12/2026)

> «el informe tal y como está gratuito se queda así; esto es para algo que genera el equipo ya cuando estamos cerrando
> la venta y hemos cerrado o cerrando la operación o acabando de captar el cliente» — propietario, 19/12/2026.

* La valoración automática gratuita de clarto.es (formulario, cálculo, PDF, correo, WhatsApp, GHL) **se queda tal
  cual**: ni su informe, ni su metodología, ni su flujo.
* «Inteligencia inmobiliaria» es **otro módulo**, separado de «Valoraciones automáticas» (`clarto-valoraciones`):
  1. **Propio**: interruptor en «Módulos» (`clarto-inteligencia`), permisos `inteligencia.*`, tablas `clarto_ii_*` y
     `clarto_ai_*`, rutas `routes/clarto-inteligencia.php`, menú «Inteligencia» y código en `app/Intelligence/`.
  2. **Lee, no escribe**, los datos de valoraciones: solicitudes, cálculos, Catastro guardado, valoraciones manuales y
     precios (`clarto_valuation_requests`, `clarto_valuation_runs`, `clarto_market_valuations`,
     `clarto_notarial_prices`, `precios.json`), y usa sus servicios compartidos (`Catastro`, `Municipalities`,
     `InHouseEstimator` como contraste, `BrandPdf`, `ReportChrome`).
  3. **Ningún cambio** en el código, las tablas ni el flujo de `clarto-valoraciones`: ni columnas nuevas en sus tablas
     ni cambios en sus clases, comandos o prompts (incluida la valoración manual y su agente IA).
  4. **Si hay que compartir una pieza** (p. ej. `Catastro`, `BrandPdf`, `ReportLinks`), se **extrae de forma compatible**:
     solo se añaden métodos o se mueve detrás de una clase que la valoración sigue usando igual, y la PR adjunta la
     **prueba de no regresión**: `clarto:valoraciones-prueba` (83), `clarto:valoraciones-manuales-prueba` (34) y
     `clarto:enlaces-prueba` en verde, y los PDF de la valoración idénticos (mismas páginas y mismo texto) en los tres
     formatos.
* Es una **herramienta interna del equipo** para el final del embudo: captando o recién captado el propietario,
  preparando o cerrando la operación, o con inversores. El equipo la genera y la revisa antes de entregarla.
* Fase 1 sin contratar nada: estudio con Catastro, precios oficiales, inventario de CLARTO y comparables que añade a
  mano el comercial (precio, m², fecha); informe, dosier y kit de contenido completos; histórico propio desde el
  primer día.
* Otras respuestas del propietario del mismo día: zonas y tipología de arranque **Russafa (València),
  Sagunto/Puerto de Sagunto y Gandia, pisos**; formato de los estudios a nuestro criterio (estándar propio);
  **CLARTO aún no tiene ventas cerradas** (no hay datos propios para calibrar: se apoya en cierres oficiales —MIVAU, Registradores, Notariado y MVI
  consultados a mano— y todo lo nuestro se registra desde el primer día); usuarios: **todo el equipo**, con permisos
  por rol. idealista/data: el propietario ya les escribió; Lystos y CASAFARI por API: descartados (§0).

### 0.2 Decisión anterior (histórico): Lystos, proveedor prioritario (19/12/2026, sustituida el mismo día)

> «Lystos será una de las herramientas que utilizaremos obligatoriamente dentro de nuestro ecosistema inmobiliario
> […] Diseña su integración como proveedor prioritario de datos inmobiliarios, sin impedir la incorporación
> complementaria de Idealista Data, CASAFARI y fuentes oficiales.» — propietario, 19/12/2026.

Se diseñó Lystos como primer adaptador por API, con Idealista Data y CASAFARI como complementarios. La investigación
de proveedores dio el precio de la API de Lystos (Business, 300 €/mes) y el propietario lo descartó: Lystos se queda
como herramienta de consulta manual (§0). Lo que de esa decisión ya está en código (#218: pestañas `lystos` y
`casafari` en «Proveedores externos», `lystos` primero en el orden por defecto, filas en `clarto_ii_sources`) se
retira o se reordena en #221.

---

## 1. Auditoría del sistema actual (§1)

Rama auditada: `origin/integracion/modulos` en `b65052d6` (19/12/2026). Evidencia con ruta y línea.

### 1.1 Dónde vive el código y qué llega a producción

Regla de despliegue (comprobada en los despliegues de diciembre): la imagen hace `composer install`, que **sustituye
`modules/` y `themes/`** por lo publicado en Packagist. Solo sobreviven a ese paso:

* todo lo que esté en `app/`, `routes/`, `database/migrations/`, `resources/`, `lang/`, `config/` y
  `bootstrap/providers.php` del host;
* los cambios en `modules/` que el repositorio de despliegue (`pwb`, `deploy/clarto-staging/liberu/`) reaplique como
  parche (`clarto-identity.patch`) o como fichero entero en `liberu/overlay/`.

**Norma para este módulo: todo vive en el host** (`app/Intelligence/…`, `app/Valuations/…`, `app/Filament/…`,
`database/migrations/`, `routes/clarto-inteligencia.php`, `lang/{es,va,en,tr}/inteligencia.php`). Para añadir algo a
una pantalla que vive en `modules/` (la ficha de inmueble es `PropertyResource` del paquete inmobiliario) se usa el
mismo mecanismo que ya usa CLARTO —extensión desde un service provider del host— y, solo si no hay otra forma, un
fichero en `liberu/overlay/` de pwb, señalado en la PR para la orquestadora.

### 1.2 Módulo de valoraciones (`app/Valuations/`, 41 ficheros, ~7.500 líneas)

Documentado en `docs/clarto/valoraciones.md`. Todo en el host (sobrevive al despliegue). Proveedor
`app/Providers/ClartoValuationsServiceProvider.php` (gates en `:79`, tareas programadas en `:148-164`), rutas
`routes/clarto-valoraciones.php`, manifiesto `app/Modules/manifests/clarto-valoraciones/module.json`.

| Pieza | Evidencia | Qué hace | Veredicto para el módulo |
|---|---|---|---|
| Contrato de proveedor | `ValuationProvider.php:11-28` | `key()`, `name()`, `simulated()`, `estimate($subject)`; `null` = «sin respuesta, pregunta al siguiente» | **Ampliar**: base de los adaptadores por capacidad (§4); solo devuelve un valor, no comparables ni series |
| Adaptador AVM externo | `ExternalAvm.php:22-165` (`REQUEST_FIELDS :24`, `VALUE_PATHS/MIN/MAX :26-30`) | idealista/Tinsa en modo `off`/`simulado`/`http`; lee el valor por rutas JSON candidatas; **nunca probado contra un proveedor real** | **Reutilizar el patrón** (modos, credenciales, simulado marcado) si algún día se contrata una API (§0) |
| Cadena de proveedores | `ValuationEngine.php:186-235` | AVM activos primero, estimador propio al final; errores por proveedor sin romper el cálculo | **Reutilizar el patrón** en `ProviderRegistry` con prioridad configurable |
| Normalización del inmueble | `ValuationEngine.php:82-183` | superficies declarada/útil/catastral separadas con origen y discrepancia, INE, CP, coordenadas, planta, ascensor, extras | **Reutilizar / extraer** a un normalizador común (capa 1) |
| Estimador propio 2.0.0 | `InHouseEstimator.php:28-573` (`ADJUSTMENTS :39`, `sufficiency() :408`, `adjustments() :438`, `source() :538`) | MIVAU €/m² × m² × ajustes; suficiencia 0–100; intervalo; fuentes con licencia | **Reutilizar tal cual** como método de respaldo y para «contraste oficial»; sin comparables reales |
| Peritaje y valoración manual | `MarketValuation.php:18-211`, `MarketSurvey.php`, `MarketValuationAgent.php:21-426`, tabla `clarto_market_valuations` (migración `2027_01_14_000001`) | peritaje completo, testigos manuales, propuesta IA validada en PHP (±15 %/±30 %), auditor con historial (`recordChanges() :195`), cierre y PDF | **No se toca**. Es lo más cercano a la «valoración profesional», pero el módulo nuevo construye la suya (similitud, exclusión justificada, 3 escenarios, simulador, versión inmutable) y puede **leer** una valoración manual para precargar un estudio |
| Cálculos guardados | `ValuationRun.php`, tabla `clarto_valuation_runs` (`2026_11_25_000001:41-58`) | cada cálculo es una fila con versión, proveedor, simulado, resultado y PDF | **Reutilizar el patrón** de versiones inmutables para los estudios |
| Cola | `ProcessValuation.php:19-49` (`ShouldQueue`) | resumen IA, GHL y entrega fuera de la petición | **Reutilizar el patrón** (Horizon) para estudios largos |
| PDF de marca | `BrandPdf.php:19-499` (lienzo propio, fuentes embebidas, turco `:34`), `ReportChrome.php:48-90` | dibujo vectorial, texto, imágenes, enlaces; usado por `ValuationReport`, `ValuationBrochure`, `ValuationDossier`, `MarketValuationReport` y `WeeklyReports` | **Reutilizar**; tablas multipágina y gráficos (no los tiene: nota `ponytail` en `BrandPdf.php:17-18`) en clases nuevas que dibujan sobre él; dentro de `BrandPdf`, como mucho métodos nuevos con prueba de no regresión |
| Enlaces seguros | `ReportLinks.php:21-202`, tabla `clarto_valuation_report_links` (`2026_11_30_000001`), `InformeEnlaceController` | 128 bits, solo SHA-256, caducidad, revocación, aperturas, redacción en logs | **Reutilizar el esquema**: está atado a `ValuationRequest`/`ValuationRun` (`:74-95`); el módulo nuevo copia el esquema en tabla y clase propias; `ReportLinks` no cambia |
| IA en valoraciones | `ValuationEngine::improveSummary() :273`, `onlyKnownNumbers() :316` | resumen con IA solo si cita números conocidos; si no, plantilla | **Reutilizar** `onlyKnownNumbers` como guarda de la capa 3 |
| GHL | `GhlValuationSync.php:34-578` (`sync() :128`, `reportDelivery() :169`) | contacto + oportunidad, campos de valoración, ganada → `GhlHandoff` | **Reutilizar tal cual** para avisar al comercial (§8 del encargo); sin crear contactos duplicados |
| Permisos | `ValuationAccess.php:17-61` | `valoraciones.ver` / `valoraciones.gestionar` por equipo | **Reutilizar el patrón** (§10) |
| Credenciales de proveedores | `ValuationSetting.php:13-73` (`PROVIDERS :15`, `DRIVERS :17`) | modo, URL, cliente y secreto cifrados | **No se toca**; los proveedores nuevos van en «Proveedores externos» (`app/Support/ProviderSettings.php`) |
| Conservación | `Retention.php`, `clarto:valoraciones-conservacion` | anonimiza a los 24 meses | **Reutilizar el patrón** para la caducidad de datos de proveedores |
| Pruebas | `TestValuations.php` (83 comprobaciones), `TestMarketValuations.php` (34), `TestReportLinks.php` | comandos artisan en transacción revertida | **Mantener en verde**; el módulo nuevo añade pruebas Pest (`tests/`) para el motor y comandos de prueba de extremo a extremo |

Carencias para el encargo: no hay **comparables de mercado reales** (solo testigos que escribe el equipo), ni
histórico de oferta, ni deduplicación, ni estudio de mercado, ni análisis de inversión, ni radar, ni matching; el
estimador da **precio de cierre** con una sola serie oficial (MIVAU, municipios > 25.000 hab.), sin barrio ni
distrito.

### 1.3 Catastro, INE y MIVAU

| Fuente | Evidencia | Estado | Veredicto |
|---|---|---|---|
| **Catastro** (OVC, sin clave, vía Worker de Cloudflare `CATASTRO_URL`) | `app/Valuations/Catastro.php:20-484` (`search() :70`, `byParcel() :113`, `byReference() :154`, `detail() :179`, `source() :192`); `app/Filament/CatastroActions.php:31-108`, usado en la ficha (`app/Filament/PropertyDetailsTab.php:89`) | Real, con caché (168 h) y respuestas grabadas para pruebas; separa vivienda, comunes y anexos; forales fuera | **Reutilizar tal cual** como `CadastreSource`; uso comercial pendiente de confirmar |
| **INE municipios** | `app/Valuations/Municipalities.php:22-306` (`NUCLEOS :25`, `search() :107`, `apply() :126`), `resources/valoraciones/municipios-ine.json` (8.132), `app/Filament/MunicipalityField.php:23-106`, `clarto:municipios-revisar` | Real; nombres oficiales, núcleos y alias; campo de municipio con Places | **Reutilizar tal cual** |
| **INE IPV** (tabla 80270) y **MIVAU** valor tasado (35103500, 35101000, 35103000) | `resources/valoraciones/precios.json` (claves `datos`, `ambitos`, `provincias`, `ipv`, `fuentes`, versión `2026-11-21`); importador `app/Console/Commands/ImportValuationPrices.php:32` (`clarto:valoraciones-datos`); lector `app/Valuations/Xls.php` | Real, **instantánea en fichero** (no tabla), actualización manual por PR cada trimestre | **Ampliar**: volcar las series a `clarto_ii_indicators` con periodo y ámbito, para estudios y gráficos de evolución; el fichero sigue sirviendo a la valoración gratuita |
| **Notariado** | `app/Valuations/NotarialPrices.php:20-102`, tabla `clarto_notarial_prices` (`2026_12_10_000002`), `clarto:notariado-importar` | Preparado, **apagado** hasta autorización del CGN | **Consulta manual** (§0): el comercial anota el dato con su procedencia; la tabla se reutiliza si llega la autorización |
| **Registradores Open Data** | solo en `precios.json` (contexto provincial) | Agregado provincial ODbL | Contexto; insuficiente para micromercados |
| **MVI de Registradores** | — | Aplicación web de pago (50 €/mes según reventa, a confirmar), sin API, certificado electrónico personal; cada consulta exporta PDF, Excel o XML con testigos inscritos (dirección, fecha, precio, €/m²) | **Falta**: importador del Excel/XML como cierres `oficial` (§4) |
| **GVA y datos abiertos municipales** | — | No integrados. GVA: fianzas de alquiler por municipio y CP (2020–2026), viviendas turísticas; València: barrios y distritos | **Falta**: importadores con descarga directa (§4) |

### 1.4 Fichas: inmuebles, propietarios, clientes, demandas e inversores

**[app]** = vive en el host y llega a producción; **[mod]** = vive en `modules/` (lo pisa `composer install`; solo se
lee, o se engancha con una línea `// CLARTO:` que pwb reaplica como parche).

| Pieza | Evidencia | Estado | Veredicto |
|---|---|---|---|
| Inmueble (modelo y tabla) | **[mod]** `Liberu\RealEstate\Properties\Models\Property` (`modules/real-estate-properties/src/Models/Property.php:51`), tabla `real_estate_properties`: `price`, `bedrooms`, `bathrooms`, `area_sqft` (en CLARTO = m² construidos, `app/Support/PropertyDetails.php:53`), `year_built`, `energy_rating`, `latitude`/`longitude`, `postal_code`, `city_id`/`district_id`/`neighborhood_id`, `list_date`/`sold_date` | Funciona; relaciones CLARTO añadidas desde el host (`app/Providers/ClartoServiceProvider.php:223-224`) | **Reutilizar** (lectura) |
| Detalles españoles | **[app]** `app/Support/PropertyDetails.php:30-204`, JSON `characteristics`: planta, útil, orientación, estado, ascensor, terraza, trastero, garaje, energía, IBI | Funciona | **Ampliar** sin migración: año de reforma, vistas, ocupación, superficie catastral y su origen (hoy solo en el peritaje, `MarketSurvey.php:34,67,87`) |
| Referencia catastral y condiciones del encargo | **[app]** `clarto_property_terms` (`2027_01_07_000001…:20-24`, `2027_01_14_000001_add_sale_terms…:17-21`): `cadastral_reference`, `sale_price`, comisión, alquiler | Funciona | **Reutilizar** |
| Pantalla de la ficha | **[mod]** `modules/real-estate-properties-filament/src/Resources/PropertyResource.php` con ganchos CLARTO (`:72`, `:123-131`, `:137`, acciones de fila `:314-405`); `EditProperty` **no tiene `getHeaderActions()`** | Pestaña «Detalles» del host enganchada: `app/Filament/PropertyDetailsTab.php:30-52` (incluye `DealClosingSection`, `:50`) | **Fase 1 sin tocar `modules/`**: sección «Inteligencia» con acciones dentro de `PropertyDetailsTab::tab()`. Una pestaña o botón de cabecera propios exigirían una línea-gancho en `modules/` y su hunk en el parche de pwb |
| Historial de precio y estado | **[mod]** `real_estate_property_history` (cambio de precio en `UpdateProperty.php:84-95`, estado en `TransitionProperty.php:35-38`, `PropertyHistory::scopePriceChanges` `:28`) | Se registra solo | **Reutilizar** (lectura) para «precio de salida y cambios» |
| Visitas y ofertas | **[mod]** `real_estate_viewings`, `real_estate_offers` + `real_estate_offer_events`; **[app]** `clarto_property_updates.kind` (nota, precio, visita, oferta, reserva, cierre) (`2026_12_01_000001…:65-89`) | Datos repartidos y con poca carga; CLARTO casi no usa los del paquete | **Ampliar**: unificar en el histórico propio (§8) |
| Cierres propios | **[app]** `clarto_deal_closings` (`2027_01_16_000001…:18-28`): `listed_price`, `final_price`, arras, escritura; `app/Models/DealClosing.php` | Funciona; **aún sin ventas cerradas** (propietario, 19/12/2026) | **Reutilizar**: única fuente de precio de cierre propio |
| Stock de la competencia | **[app]** `clarto_imported_properties` (`2026_12_05_000001…:41-57`): `data`/`extra` JSON, `first_seen_at`, `last_seen_at`, `withdrawn_at` | Funciona (importación de zona/colaboradores) | **Reutilizar** como observaciones de oferta (con su licencia) y para el radar |
| Clientes y contactos | **[mod]** `real_estate_parties` con `PartyType` (applicant, buyer, vendor…) | Sin tipo «inversor» | **Reutilizar** + perfil inversor en el host |
| Propietarios | **[app]** `clarto_owner_profiles` (`2026_11_21_000007…:18-64`), `OwnerProfile::propertyIds()` (`app/Owners/OwnerProfile.php:316-325`) | Funciona | **Reutilizar** |
| Demandas | **[app]** `clarto_search_requests` (`2026_12_02_000001…:17-53`, `municipality_ine` en `2027_01_13…`): operación (incluye `inversion`), tipo, municipio, zonas (texto libre), superficie, presupuesto, dormitorios | Son peticiones a colaboradores, **sin `party_id`** | **Ampliar**: enlazar cliente y estructurar zonas y requisitos |
| Cruce oferta-demanda | **[mod]** `real_estate_match_profiles` y `CalculateMatchScore` (`modules/real-estate-matching/src/Application/CalculateMatchScore.php`), función pura | **No se usa en el host** | **Reutilizar** `CalculateMatchScore` sin modificarlo como base del matching |
| Inversores | — (solo la etiqueta web «especial-inversores», `2026_12_30_000001…:10`) | No existen | **Falta**: perfil inversor en el host (zonas, presupuesto, rentabilidad mínima, horizonte, reforma, riesgo) |
| Inversión (paquete) | **[mod]** `modules/real-estate-valuations/src/Application/AnalyzePropertyInvestment.php:12-20` (flujo fijo, de juguete), `CalculateRentalYield` | Insuficiente | **No construir sobre él**; motor financiero propio en el host |
| Geografía | **[mod]** `real_estate_regions/cities/districts` (globales), `real_estate_neighborhoods` (con `team_id`, sin relación en el modelo); **[app]** `real_estate_cities.ine_code` (`2027_01_12_000001…:16`); `Property::scopeNearby` (Haversine, `:205`), `scopeWithinBounds` (`:374`) | Radio sí; **polígonos y barrios oficiales no** | **Reutilizar** el radio; **falta** polígono (GeoJSON) y barrios/distritos oficiales de València |
| KPI | **[app]** `app/Statistics/Kpis.php`: `tiempo_venta`, `tiempo_alquiler`, `precio_cierre` (`:40-61`, `:101`, `durations() :341-352`), filtros por municipio (`KpiFilters.php`) | Funciona para la actividad propia | **Reutilizar** `events()`, `closings()`, `durations()`; **ampliar** con indicadores de mercado |
| Informe semanal | **[app]** `app/WeeklyReport/*` | Cualitativo | No sirve como dato; sí su PDF traducido como modelo |

### 1.5 Permisos, roles, idiomas, documentos, IA y auditoría

| Pieza | Evidencia | Estado | Veredicto |
|---|---|---|---|
| Permisos por equipo | `ValuationAccess.php:25-60`; creados por migración idempotente (`2026_11_25_000001…:74-80`); mismo patrón en `app/Rentals/RentalAccess.php:15-52`, `app/Processes/ProcessAccess.php:27-37` y `2026_11_27_000003_add_clarto_process_permissions.php:17-36` (que además concede a `staff`) | Funciona; super_admin y administración del equipo (`ImprovementRequest::isTeamAdmin()`, `app/Models/ImprovementRequest.php:102-121`) pasan siempre | **Reutilizar el patrón**: `IntelligenceAccess` + migración |
| Roles | Sembrados por el paquete: `modules/real-estate-application/src/Database/Seeders/RolesSeeder.php:30-41` (`buyer`, `seller`, `landlord`, `tenant`, `contractor`, `staff`, `admin`, `super_admin`) | En la práctica el panel usa `staff`, `admin`, `super_admin`. **No existen** `comercial`, `analista` ni `responsable` | **Falta**: roles de equipo «Analista» y «Responsable» creados por migración del host (no en `modules/`); «Comercial» = `staff` |
| Idiomas | `config/app.php:110-120` (`APP_LOCALES`: es, en, tr en el panel); `lang/{es,en,tr}/*.php`; `lang/va/` solo `catalogo.php`; PDF semanal traducido (`app/WeeklyReport/WeeklyReports.php:367-371`) | Panel en es/en/tr; valenciano solo en lo público. Deuda: textos fijos en castellano en `ValuationRequestResource.php:133-140` y `MarketValuationReport.php:45-60` | **Ampliar**: `lang/{es,en,tr}/inteligencia.php` para el panel y `lang/{es,va,en,tr}/inteligencia_informes.php` para los documentos (el encargo pide los cuatro) |
| Documentos de ficha | `app/Documents/RecordDocument.php` (tabla `clarto_documents`, `party_id`/`property_id`, `sha256`, categorías `:32-59`); precedente de PDF archivado en ficha: `app/Owners/RgpdConsentDocument.php:99-122`; UI `app/Filament/Documents/RecordFiles.php` | Funciona. Los PDF de valoración **no** se archivan en la ficha (quedan en `clarto_valuation_runs.pdf_path`) | **Ampliar**: categorías `estudio_mercado`, `valoracion`, `inversion`, `dosier` y archivado al compartir |
| Gestor documental de empresa | `app/Documents/CompanyDocument*`, `docs/clarto/gestor-documental.md` | Documentación interna | No aplica a informes de cliente |
| Cliente de IA | `app/Ai/AiClient.php:63` (`complete()`, tareas `writing`/`translation` `:65`, respaldo OpenCode y modelo de pago); claves en `app/Models/AiSetting.php` (cifradas) | Funciona; **no lee tokens ni coste** | **Ampliar**: tarea `analysis`, lectura de `usage`, registro en `clarto_ai_runs` |
| Instrucciones de IA | constantes `SYSTEM` en `MarketValuationAgent.php:31`, `app/Processes/Assistant/Assistant.php:45`, `app/InboundMail/ReplyRewriter.php:31`… | Sin versiones ni edición desde el panel | **Falta**: `clarto_ai_prompts` versionada |
| Auditoría de IA | `clarto_assistant_queries` (`2026_11_28_000001_create_clarto_assistant_tables.php:42-70`): modelo, caracteres, latencia, retención | Solo para el asistente | **Reutilizar el patrón** |
| Histórico de cambios | `spatie/laravel-activitylog` (`composer.json:236`) y `modules/audit` (`AuditRecorder`, `modules/audit/src/Contracts/AuditRecorder.php:9`, visor en `modules/audit-filament`); ningún modelo de `app/` lo usa | Disponible, sin uso en CLARTO | **Reutilizar** `AuditRecorder` para cambios; versiones inmutables tipo `ValuationRun` para estudios |
| Proveedores externos | `app/Support/ProviderSettings.php` (`FIELDS :43-139`, `apply() :147-179`, `probe() :394-443`, `redact() :577-593`), tabla `clarto_provider_settings` cifrada, eventos `ProviderSettingEvent`; página `app/Filament/Pages/ServiceProviders.php` (solo administración) | Funciona: claves cifradas, nunca se muestran, prueba de conexión | **Reutilizar tal cual**. #218 añadió pestañas `lystos`, `idealista_data` y `casafari`; con la decisión del §0 solo se mantiene `idealista_data` (apagada) |
| Interruptor de módulos | `app/Modules/ClartoModules.php` (descubrimiento `:84-98`, `enabled()/ensureEnabled()` `:148-184`), `module_activations` | Funciona | **Reutilizar**: manifiesto `app/Modules/manifests/clarto-inteligencia/module.json` + `ClartoModules::implement('inteligencia', …)` |

### 1.6 Multiempresa (`Team`)

* `Team` **[mod]** (`modules/organizations-teams/src/Models/Team.php:14`); panel con
  `->tenant(Team::class, ownershipRelationship: 'team')` (`modules/real-estate-application/src/Providers/Filament/AdminPanelProvider.php:117`).
* Existe un *global scope* de inquilino (`modules/tenancy/src/Concerns/IsTenantModel.php:15`), pero **ningún modelo de
  CLARTO lo usa**: el aislamiento se hace a mano con `team_id` + `getEloquentQuery()`/`visibleTo()` +
  `isScopedToTenant(): false` (`app/Filament/Resources/MarketValuationResource.php:69,119-124`,
  `ValuationRequest::scopeVisibleTo()` `:45`).
* Llevan `team_id`: `clarto_valuation_requests` (`2026_11_25_000001…:20`), `clarto_market_valuations`
  (`2027_01_14_000001…:21`) y casi todas las `clarto_*` principales. Las hijas (`_runs`, `_report_links`) lo heredan
  del padre; `clarto_notarial_prices` y los ajustes son globales.
* `clarto_market_valuations` **no tiene `property_id`**. Como esa tabla no se toca (§0.1), el enlace con la ficha
  vive en el módulo nuevo (`clarto_ii_studies.property_id` + referencia a la valoración).
* **Veredicto**: replicar el patrón manual (es el que ya funciona y prueban los comandos de prueba). Datos de mercado
  de proveedores: globales solo si la licencia es de la empresa; si no, con `team_id`.

### 1.7 Resumen: qué se reutiliza, qué se amplía y qué falta

**Se reutiliza tal cual**: Catastro, municipios INE y campo de municipio con Places; series MIVAU/IPV y Notariado
(preparado); estimador CLARTO como respaldo y contraste; `onlyKnownNumbers` como guarda de la IA; `BrandPdf` y
`ReportChrome`; patrón de permisos `XAccess` + migración; «Proveedores externos» para credenciales; `ClartoModules`;
`AuditRecorder`; GHL (`GhlValuationSync`, `GhlHandoff`); historial de precio y estado del paquete; cierres propios
(`clarto_deal_closings`); stock importado (`clarto_imported_properties`); `CalculateMatchScore`; KPI de tiempos.

**Se amplía**: contrato `ValuationProvider` → adaptadores por capacidad; valoración profesional
propia por comparables con escenarios y simulador (lee la valoración manual, sin cambiarla); esquema de `ReportLinks`
→ enlaces propios de estudio;
`RecordDocument` → categorías de estudio; `AiClient` → tarea de análisis y lectura de consumo; `PropertyDetails` →
año de reforma, vistas, ocupación, superficie catastral; demandas → cliente y requisitos estructurados; traducciones
`inteligencia.php`; `BrandPdf` → tablas y gráficos.

**Falta**: almacén de mercado con procedencia y licencias; importadores de fuentes directas (GVA, València, MVI) y
entrada manual asistida de comparables; deduplicación;
indicadores con ficha metodológica; estudios de mercado; comparables reales y similitud; motor financiero; radar;
perfil inversor y matching; instrucciones de IA versionadas, auditoría y coste de IA; roles «Analista» y
«Responsable»; polígonos y barrios oficiales; enlace valoración profesional ↔ ficha; histórico propio unificado.

**Dónde vive cada pieza nueva**: todo en el host (`app/Intelligence/…`, `app/Filament/Intelligence/…`,
`database/migrations/`, `lang/`, `routes/clarto-inteligencia.php`, `app/Modules/manifests/clarto-inteligencia/`,
`bootstrap/providers.php`). Única excepción prevista y evitable en Fase 1: una pestaña propia en la ficha (una línea
en `PropertyResource.php` + hunk en el parche de pwb). La Fase 1 usa una sección dentro de `PropertyDetailsTab` para
no necesitarla.

---

## 2. Arquitectura en tres capas (§10)

```
┌──────────────────────────── Interfaz (Filament, ficha de inmueble, informes) ────────────────────────────┐
│  Estudios · Valoraciones · Inversión · Radar · Informes · Analista IA   (un solo menú «Inteligencia»)      │
└───────────────────────────────────────────────┬───────────────────────────────────────────────────────────┘
        ┌───────────────────────────────────────┴───────────────────────────────────────┐
        │ 3. MOTOR DE IA (app/Intelligence/Ai)                                           │
        │  consulta en lenguaje natural → filtro estructurado; elige herramientas;      │
        │  interpreta resultados ya calculados; redacta documentos. Nunca calcula ni     │
        │  inventa cifras: solo cita las que le devuelven las herramientas.               │
        └───────────────────────────────────────┬───────────────────────────────────────┘
        ┌───────────────────────────────────────┴───────────────────────────────────────┐
        │ 2. MOTOR ESTADÍSTICO Y FINANCIERO (app/Intelligence/Analytics, …/Finance)       │
        │  indicadores de mercado, comparables y ajustes, intervalos, escenarios,        │
        │  inversión (VAN, TIR, cash flow…). PHP determinista, versionado y con pruebas.  │
        └───────────────────────────────────────┬───────────────────────────────────────┘
        ┌───────────────────────────────────────┴───────────────────────────────────────┐
        │ 1. MOTOR DE DATOS (app/Intelligence/Data)                                       │
        │  fuentes directas y entrada manual → normalización → geolocalización           │
        │  → deduplicación → control de calidad → almacén con procedencia y licencia.     │
        └───────────────────────────────────────────────────────────────────────────────┘
```

Reglas entre capas:

* La capa 2 solo lee del almacén de la capa 1; nunca llama a un proveedor. Así un cálculo se reproduce con los mismos
  datos (se guarda la lista de observaciones usadas y la versión de la metodología).
* La capa 3 solo llama a la capa 2 y a la 1 a través de **herramientas** con entrada y salida tipadas
  (`buscar_comparables`, `indicadores_mercado`, `valorar`, `analizar_inversion`, `generar_documento`). Toda cifra que
  aparezca en un texto de IA debe existir en el resultado de una herramienta (se reutiliza la comprobación
  `ValuationEngine::onlyKnownNumbers()`, `app/Valuations/ValuationEngine.php:316`).
* Las tres capas registran ejecución, coste, versión y usuario (§7).

### 2.1 Capa 1 — Motor de datos

| Paso | Qué hace | Se apoya en |
|---|---|---|
| Ingesta | Cada adaptador trae observaciones de su fuente directa (índices oficiales, cierres, catastro, inventario) o las recibe de un fichero importado o de un formulario manual | `ValuationProvider`/`ExternalAvm` (patrón actual), `Xls` para ficheros |
| Normalización | Convierte a un esquema común: tipología, superficies separadas (construida, útil, catastral), planta, ascensor, estado, año, extras, precio, fecha, operación | `ValuationEngine::subject()` (`ValuationEngine.php:82`) |
| Geolocalización | Coordenadas, municipio INE, código postal, distrito/barrio; dirección con Google Places | `Catastro`, `Municipalities`, `MunicipalityField`, clave Places del panel |
| Deduplicación | Agrupa el mismo inmueble que llega por varias vías (comparable manual repetido, inventario propio, cierre del MVI): referencia catastral → dirección normalizada → coordenadas + superficie + planta + precio | nuevo |
| Calidad | Marca atípicos, superficies incoherentes, fechas viejas, campos que faltan; nunca borra: marca y explica | reglas de `InHouseEstimator` (umbrales, discrepancias) |
| Procedencia | Cada dato guarda fuente, fecha de obtención, licencia, tipo (observado / oficial / estimado / proyectado) y caducidad de almacenamiento | `InHouseEstimator::source()` (`InHouseEstimator.php:538`), `Catastro::source()` |

### 2.2 Capa 2 — Motor estadístico y financiero

* **Mercado**: medias, medianas, percentiles, €/m², distribución, altas y bajas, cambios de precio, tiempo en el
  mercado, meses de inventario, ratio ventas/altas, series históricas; cada indicador con definición, método, fecha,
  fuente, muestra y fiabilidad (§3).
* **Valoración por comparables**: puntuación de similitud, ajustes trazables (evolución de `InHouseEstimator::ADJUSTMENTS`,
  `InHouseEstimator.php:39`), exclusión de atípicos justificada, intervalo, confianza, tres escenarios comerciales y
  simulador de precio (§5). El estimador actual (MIVAU + ajustes) sigue como **método de respaldo** cuando no hay
  comparables suficientes.
* **Inversión**: flujo de caja anual/mensual, VAN, TIR, rentabilidad bruta y neta, cash-on-cash, plazo de
  recuperación, precio máximo de compra para una TIR objetivo (búsqueda por bisección), escenarios y sensibilidad (§6).
  Una clase por tipología de activo, con el residencial como primera.
* **Modelos predictivos** (Fase 4): probabilidad de venta a 1/3/6/12 meses con análisis de supervivencia
  (Kaplan-Meier y Cox) tratando los anuncios activos y retirados sin causa como **censurados**. No se muestra ninguna
  probabilidad hasta que el modelo pase una validación fuera de muestra documentada.

### 2.3 Capa 3 — Motor de IA

* Cliente único `App\Ai\AiClient` (`app/Ai/AiClient.php:63`, `complete($task, $system, $user, …)`), proveedores
  configurables en «Inteligencia artificial» del panel. No se crea otro cliente.
* **Instrucciones versionadas en base de datos** (tabla nueva `clarto_ai_prompts`: flujo, versión, texto, autor,
  fecha, activa). El equipo autorizado las edita desde el panel; cada cambio crea versión nueva y la anterior se
  conserva. Solo para los flujos del módulo nuevo: las instrucciones de la valoración manual
  (`MarketValuationAgent::SYSTEM`, `MarketValuationAgent.php:31`) y del resto de módulos **no se tocan** (§0.1).
* **Auditoría de ejecuciones** (tabla nueva `clarto_ai_runs`): flujo, versión de instrucciones, modelo, tokens, coste
  estimado, duración, usuario, equipo, herramientas llamadas, resultado o error. Base para el control de coste por
  usuario y proveedor (§12).
* Preferencia del propietario: modelos locales cuando sea viable (medido el 26/11/2026: los LLM de chat no caben en el
  VPS; sí los de *embeddings* pequeños). Las herramientas y el cálculo no dependen del modelo.
* **Hermes/JARVIS** (§10): se integrará como **cliente** de las mismas herramientas por API autenticada (investigaciones
  periódicas, alertas, contenidos), nunca como dependencia del panel. Si Hermes no responde, el módulo funciona igual.

---

## 3. Modelo de datos compartido

Prefijo `clarto_ii_` (inteligencia inmobiliaria). Todas las tablas de trabajo llevan `team_id` (§12). Las tablas de
datos de mercado externos llevan además `licencia_id` y `conservar_hasta`.

| Tabla | Para qué | Claves |
|---|---|---|
| `clarto_ii_sources` | Catálogo de fuentes y licencias: proveedor, producto, tipo de dato, licencia, usos permitidos (mostrar, PDF a terceros, IA, entrenamiento), plazo de conservación, atribución obligatoria | `clave` (`catastro`, `mivau`, `ine`, `registradores`, `mvi`, `gva`, `valencia`, `notariado`, `clarto`, `manual`; `idealista` solo si se contrata) |
| `clarto_ii_listings` | Anuncio único deduplicado (el «inmueble de mercado») con sus atributos normalizados y su ubicación | `team_id`, `source_id`, `id_externo`, `grupo_dedup` |
| `clarto_ii_listing_events` | Histórico de cada anuncio: alta, cambio de precio, retirada, reaparición; precio y fecha | `listing_id`, `tipo`, `fecha` |
| `clarto_ii_transactions` | Operaciones cerradas: notariales/registrales (si la licencia lo permite) y **propias de CLARTO** | `origen` (`proveedor` / `clarto`), `precio`, `fecha_cierre` |
| `clarto_ii_indicators` | Series oficiales ya agregadas (MIVAU, INE IPV, Registradores, GVA fianzas…) por ámbito y periodo | `ambito` (municipio/CP/distrito/barrio), `periodo` |
| `clarto_ii_studies` | Estudio (de mercado, valoración, inversión) con su definición de mercado, versión, estado y autor; **una sola tabla con `tipo`** | `team_id`, `tipo`, `property_id` (ficha, opcional), `version` |
| `clarto_ii_study_items` | Comparables y observaciones usados en un estudio: incluido/excluido, motivo, puntuación, ajustes | `study_id`, `listing_id` o `transaction_id` |
| `clarto_ii_scenarios` | Hipótesis y resultados de inversión por escenario (pesimista/base/optimista) | `study_id`, `escenario` |
| `clarto_ii_watches` | Búsquedas guardadas del radar (zona, presupuesto, tipología, frecuencia) y su dueño | `team_id`, `user_id` |
| `clarto_ii_opportunities` | Oportunidad detectada con puntuación explicable, motivos, riesgos y fiabilidad | `watch_id`, `listing_id` |
| `clarto_ii_documents` | Documento generado a partir de un estudio validado (tipo, idioma, versión, PDF, enlace) | `study_id` |
| `clarto_ii_usage` | Consumo por usuario, proveedor y mes (consultas, coste) | `team_id`, `user_id`, `source_id`, `mes` |
| `clarto_ai_prompts`, `clarto_ai_runs` | Instrucciones versionadas y auditoría de IA (§2.3) | — |

Se **leen sin cambiarlas** (ni columnas nuevas): `clarto_valuation_requests`/`_runs` (la valoración gratuita sigue
siendo el embudo de captación; el módulo la lee para precargar un estudio), `clarto_market_valuations` (valoración
manual: un estudio puede **referenciarla** con `clarto_ii_studies.market_valuation_id` o
`valuation_request_id`; el enlace con la ficha vive en `clarto_ii_studies.property_id`, no en sus tablas),
`clarto_notarial_prices` (una fuente más), `clarto_valuation_report_links` (su **patrón** se copia en una tabla propia
de enlaces de estudio, §9; la tabla y la clase de valoraciones no cambian),
`clarto_imported_properties` (observaciones de oferta), `clarto_deal_closings` (cierres propios),
`real_estate_property_history` (cambios de precio y estado), `real_estate_match_profiles` + `CalculateMatchScore`
(matching) y `clarto_documents` (archivado en la ficha). El inmueble de la cartera **no se copia**:
`clarto_ii_listings` lo referencia por `property_id` cuando la observación es propia.

### 3.1 Procedencia de cada dato

Cada valor que se muestra lleva una de estas cuatro marcas (§3, §6), en el panel y en los PDF:

| Marca | Qué es | Ejemplo | Cómo se muestra |
|---|---|---|---|
| **Observado** | Dato de mercado tal como lo publica una fuente (anuncio, cierre notarial) | precio de un comparable que el comercial anotó desde la aplicación de Lystos o un portal | cifra normal + fuente y fecha |
| **Oficial** | Estadística pública o registro oficial | MIVAU valor tasado, IPV del INE, superficie de Catastro | cifra normal + organismo, periodo y licencia |
| **Estimado** | Calculado por nuestro motor a partir de observados/oficiales | precio de mercado por comparables, €/m² ajustado | cifra + intervalo + método y versión |
| **Proyectado** | Escenario a futuro o hipótesis | precio a 12 meses, renta en el año 5 | cifra en cursiva + «proyección» + supuestos |

Reglas: un anuncio retirado **no** es una compraventa (§3); la superficie catastral **no** es útil ni verificada
(§5): se guardan las tres (construida, útil, catastral) con su origen y se marca la discrepancia; una hipótesis del
usuario se distingue de un dato verificado (§6).

---

## 4. Arquitectura de fuentes y adaptadores (§4)

Evolución del contrato actual `App\Valuations\ValuationProvider` (`app/Valuations/ValuationProvider.php:11`), que ya
sirve para encadenar AVM externos y el estimador propio (`ValuationEngine::providers()`, `ValuationEngine.php:186`).
El módulo necesita más que «un valor»: comparables, cierres e indicadores. Se separa por **capacidades**, y cada
fuente directa implementa solo las que tiene (decisión del §0: sin APIs de pago):

| Fuente | Cómo entra | Capacidad | Procedencia |
|---|---|---|---|
| Catastro (OVC) | servicio web, ya en uso (`app/Valuations/Catastro.php`) | `CadastreSource` | oficial |
| MIVAU valor tasado, INE IPV | descarga de ficheros oficiales (importador `clarto:valoraciones-datos`, lector `Xls`) | `MarketIndicatorSource` | oficial |
| Registradores Open Data | descarga (ODbL) | `MarketIndicatorSource` (cierres agregados) | oficial |
| GVA: fianzas de alquiler, viviendas turísticas | descarga de datos abiertos (#220) | `MarketIndicatorSource` (alquiler) | oficial |
| Datos abiertos de València | descarga (barrios y distritos en GeoJSON, indicadores) | ámbitos geográficos | oficial |
| **MVI de Registradores** | **consulta manual** en su aplicación + **importación del Excel/XML** que exporta (#219) | `ClosedTransactionSource` (testigos inscritos) | oficial |
| Notariado (penotariado.com) | **consulta manual**; el comercial anota la cifra con su fecha | dato manual de cierre | oficial (manual) |
| Inventario y histórico de CLARTO | lectura de las tablas propias | `ListingSource`, `ClosedTransactionSource` | observado propio |
| **Comparables manuales** | formulario asistido: dirección con Google + INE, Catastro autocompleta superficies, el comercial pone precio, fecha y fuente (Lystos app, portal, visita) | `ListingSource` (manual) | observado |
| idealista/data | solo si su precio es asumible (`bloqueado:proveedor`) | las que contrate | observado |

Diseño:

* **El registro se mantiene** (`ProviderRegistry`, ya en #218): orden **configurable en el panel**; por defecto las
  oficiales, luego las propias y las manuales. Si un día se contrata una API, se añade una clase en
  `app/Intelligence/Data/Providers/` sin tocar el resto.
* Modos `off`, `simulado` (respuestas grabadas, marcadas en panel y PDF) y `http`, como `ExternalAvm`, para las fuentes
  con servicio web. Las de fichero se importan con un comando o desde el panel y guardan el fichero original con su
  `sha256` (como `RecordDocument`).
* **Entrada manual asistida**: un comparable manual nunca se queda sin fuente, fecha ni autor. Se avisa si ya existe
  (deduplicación, §2.1) y se marca como `observado` (manual), nunca como cierre si es un anuncio.
* Importación del MVI: valida columnas, municipio INE y fechas; rechaza la fila que no cuadre y explica por qué;
  repetir el mismo fichero no duplica testigos. La licencia del MVI (certificado personal) se registra en
  `clarto_ii_sources` y limita el uso: dentro del equipo y citado en los documentos, sin publicar la base.
* Las credenciales que hagan falta (hoy ninguna de pago) se guardan cifradas en «Proveedores externos». Nunca en el
  repositorio.
* Fallo de una fuente: se registra, se reintenta con espera creciente (máx. 3) y el estudio sigue con las demás,
  diciendo qué faltó (patrón de `ValuationEngine::estimate()`, `ValuationEngine.php:204`).
* **Sin scraping** de portales ni de la aplicación de Lystos (§4 y condiciones de uso).

### 4.1 Qué hace el equipo a mano y qué hace el módulo

| Necesidad | A mano (equipo) | Módulo |
|---|---|---|
| Oferta actual de la zona | consultar Lystos (aplicación) y portales | formulario de comparables, deduplicación, indicadores con lo anotado + inventario propio |
| Cierres | consultar MVI y Notariado | importar el Excel/XML del MVI; guardar la cifra del Notariado con su fecha; cruzar con MIVAU y Registradores |
| Estudio de mercado | definir la zona y elegir comparables | ámbito (polígono, radio, barrio), indicadores con ficha metodológica, comparación de micromercados |
| Valoración | revisar y validar | similitud, ajustes trazables, exclusión de atípicos, 3 escenarios, simulador |
| Inversión, radar, matching | revisar | todo el cálculo (motor financiero de #217) |
| Informes y dosieres | revisar antes de entregar | todo, con marca CLARTO y atribución de cada fuente |
| Histórico propio | registrar visitas, ofertas y cierres | todo (§8) |

---

## 5. Especificación funcional: un módulo, seis áreas (§2)

**Entrada principal: la ficha de inmueble.** En la ficha (`PropertyResource`) se añade una sección **«Inteligencia»**
dentro de la pestaña del host `PropertyDetailsTab` (sin tocar `modules/`) con *Valorar*, *Estudio de mercado* y
*Análisis de inversión*, y la lista de estudios de ese inmueble. Cada acción crea un estudio
con los datos de la ficha ya rellenos (dirección, referencia catastral, superficies, características, propietario) y
abre su pantalla; nada se vuelve a escribir. También se puede empezar desde el menú **Inteligencia** (sin ficha) o
desde una demanda o un inversor.

| Área | Qué hace | Fase |
|---|---|---|
| 1. Estudios de mercado | Formulario o lenguaje natural («dos dormitorios, 60–90 m², con ascensor, en Russafa»); ámbito por municipio, barrio, distrito, CP, dirección, radio o polígono en mapa; indicadores de §3 con ficha metodológica; datos observados/oficiales/estimados/proyectados diferenciados | 1 (oficiales + inventario propio + comparables manuales) · 2 (importadores GVA/València/MVI y entrada asistida) |
| 2. Valoraciones | Comparables con similitud y ajustes, atípicos, intervalo, confianza, selección manual, aprobación profesional, tres escenarios (venta rápida, mercado, aspiracional), simulador de precio; nunca «tasación» | 1 (comparables manuales + estimador actual) · 2 (cierres del MVI y sugerencia de comparables entre lo ya guardado) |
| 3. Análisis de inversión | Motor financiero determinista; hipótesis del usuario vs estimaciones del sistema vs datos verificados; escenarios y sensibilidad; precio máximo para rentabilidad objetivo | 3 (el motor puede adelantarse a Fase 1: no depende de proveedores) |
| 4. Radar de oportunidades | Búsquedas guardadas; detección de infravalorados, bajadas, exceso de tiempo, reforma, alquiler, captación; puntuación explicable; alertas en el panel con frecuencia configurable; sin contacto automático | 3 |
| 5. Informes y dosieres | Del mismo estudio validado: estudio de mercado, informe de valoración, dosier de propietario, propuesta de comercialización, viabilidad, Investment Memorandum, ficha comparativa, seguimiento periódico; contenidos para redes y argumentarios; es, va, en, tr | 1 (valoración y estudio con datos de Fase 1) · 2–3 (resto) |
| 6. Analista IA | Preguntas en lenguaje natural que se traducen a herramientas; respuestas que solo citan cifras calculadas; redacción de documentos | 1 (consulta → filtro) · 3 |

**Matching con demanda e inversores (§8).** Cruza demandas (`app/SearchRequests`) y perfiles de inversor con la
cartera propia y con oportunidades externas utilizables; explica el encaje, prepara la ficha y el análisis preliminar
y **avisa al comercial responsable** (no al cliente). GHL sigue siendo el CRM de captación: se reutiliza
`GhlClient` (el cliente común; `GhlValuationSync` es de la valoración gratuita y no se toca) y no se crean contactos
ni oportunidades duplicados.

### 5.1 Estándar profesional del estudio y del dosier

No hay estudios hechos a mano que sirvan de modelo (propietario, 19/12/2026); este es el estándar propio. Todo
documento sale de un estudio **validado** y sigue esta estructura, en es, va, en o tr:

1. **Portada**: tipo de documento, inmueble o zona, fecha, versión, profesional que lo valida.
2. **Resumen ejecutivo** (1 página): conclusión, cifra o intervalo principal, nivel de confianza y 3–5 claves.
3. **Inmueble**: datos de la ficha con origen de cada uno (Catastro, declarado, visita), superficies construida, útil y
   catastral por separado, y discrepancias.
4. **Mercado**: ámbito delimitado (mapa), indicadores con su ficha (definición, fecha, fuente, muestra, fiabilidad),
   evolución oficial y comparación con micromercados próximos cuando haya datos.
5. **Comparables**: tabla con similitud, ajustes, incluidos y excluidos con su motivo; nunca un anuncio retirado como
   venta.
6. **Conclusión de valor** (valoración) o **análisis financiero** (inversión): tres escenarios, simulador o
   sensibilidad, hipótesis marcadas como del usuario, del sistema o verificadas.
7. **Metodología y fuentes**: versión del método, fuentes con licencia y atribución, limitaciones.
8. **Advertencias**: «no es una tasación oficial (Orden ECO/805/2003)», datos estimados y proyectados señalados,
   datos simulados prohibidos en documentos a terceros.

El **dosier de propietario** y el **kit comercial** (argumentario, guion de reunión, resumen ejecutivo comercial, reel,
carrusel y publicaciones) reutilizan los puntos 2, 4, 5 y 6 en formato corto y conservan las advertencias del 8. Los
ejemplos de referencia se generan con las zonas de arranque (Russafa, Puerto de Sagunto, Gandia) y se revisan con el
propietario antes de dar el estándar por cerrado.

Estados de un estudio: `borrador → calculando → para revisar → validado → compartido`, con `error` y `datos
insuficientes` explícitos. Solo un estudio **validado** genera documentos para terceros (§12).

---

## 6. Fuentes de datos y licencias

Lo verificado hasta hoy (investigación de valoraciones, 21/11/2026 y 10/12/2026; `docs/clarto/valoraciones.md`):

| Fuente | Tipo | Licencia y uso | Estado en CLARTO |
|---|---|---|---|
| Catastro (OVC) | oficial | datos no protegidos, citando a la DGC; uso comercial pendiente de confirmar | **En uso** (`app/Valuations/Catastro.php`), vía Worker de Cloudflare |
| MIVAU valor tasado | oficial | reutilización autorizada (Ley 37/2007) | **En uso** (instantánea `precios.json`) |
| INE (IPV, municipios) | oficial | CC BY 4.0 | **En uso** |
| Registradores Open Data | oficial, agregado | ODbL 1.0 | Solo contexto provincial |
| Notariado (penotariado.com) | oficial, cierres | uso personal; prohíbe bases de datos comerciales sin autorización del CGN | Preparado (`clarto_notarial_prices`), apagado hasta autorización |
| **MVI de Registradores** | oficial, testigos de cierre inscritos | aplicación de pago (50 €/mes según reventa, a confirmar), sin API, certificado electrónico personal; exporta PDF, Excel o XML; uso interno citando la fuente, sin publicar la base | Consulta manual + **importación del Excel/XML** (§4) |
| GVA (fianzas de alquiler, viviendas turísticas) | oficial | datos abiertos de la Generalitat (licencia a registrar en `clarto_ii_sources` al importar) | Falta el importador |
| Datos abiertos de València (barrios, distritos) | oficial | datos abiertos municipales (ídem) | Falta el importador |
| Fotocasa índice / Datavenues | observado | sin API publicada; términos no verificados | No se usa |
| **Lystos (aplicación, sin API)** | observado + cierres notariales | sus condiciones prohíben almacenar sus datos sin permiso escrito | **Consulta manual** del equipo; lo que se use entra como comparable manual con procedencia, sin copiar en bloque (§0) |
| Lystos API, CASAFARI API | observado | API Business de Lystos 300 €/mes; CASAFARI 249 €/mes por equipo | **Descartadas** por el propietario (19/12/2026) |
| idealista/data | observado + AVM + cierres notariales | no publica precio ni condiciones | **En espera** de su respuesta: entra solo si el precio es asumible |
| **Histórico propio CLARTO** | observado propio | nuestro | Parcial (§8) |

Por cada fuente contratada, `clarto_ii_sources` guarda: usos permitidos (mostrar al equipo, mostrar al cliente, PDF
a terceros, IA, entrenamiento), plazo de conservación y atribución. El motor **consulta esos permisos antes de usar un
dato** en un documento o en una llamada a la IA.

---

## 7. Decisiones técnicas

| # | Decisión | Motivo |
|---|---|---|
| D1 | Todo el código en el host (`app/Intelligence`, `app/Valuations`), nada en `modules/` | `composer install` del despliegue borra los cambios en `modules/` |
| D2 | Un módulo nuevo `clarto-inteligencia` en «Módulos» (`app/Modules/manifests/`), **independiente** de `clarto-valoraciones`, que sigue igual | Interruptor propio; la valoración gratuita no cambia (§0.1) |
| D3 | Una tabla de estudios con `tipo`, no tres | Un solo motor y un solo flujo de versiones y validación |
| D4 | Cálculos en PHP puro, deterministas, con pruebas Pest y casos dorados | Reproducibles y auditables; la IA no calcula |
| D5 | Adaptadores por capacidad con prioridad configurable; solo fuentes directas, entrada manual asistida e importación de ficheros (MVI) | Decisión del propietario del 19/12/2026 (§0): sin APIs de pago; el registro queda para una API futura |
| D6 | Procedencia obligatoria en cada observación y cada cifra mostrada | §3 y §12 |
| D7 | Geometría con lat/lng + polígono en GeoJSON y filtro en PHP (punto en polígono) | La base de datos actual no garantiza extensiones espaciales; suficiente para volúmenes de zona |
| D8 | Instrucciones de IA en base de datos, versionadas | §10: el equipo las edita sin desplegar |
| D9 | PDF con el lienzo `BrandPdf` existente: tablas y gráficos en clases nuevas de `app/Intelligence/Documents/` que dibujan sobre `BrandPdf`; si hace falta algo dentro de `BrandPdf`, solo métodos nuevos, con prueba de no regresión de los PDF de valoración | Sin dependencias nuevas; la valoración gratuita no cambia |
| D10 | Enlaces externos con el mismo **esquema** que `ReportLinks` (128 bits, solo hash, caducidad, revocación), en tabla y clase propias | Probado en producción; `ReportLinks` y su tabla no cambian |
| D11 | Probabilidades de venta solo con modelo de supervivencia validado | §5: no inventar probabilidades |
| D12 | Hermes/JARVIS como cliente de la API, no como dependencia | §10 |
| D13 | Módulo separado de `clarto-valoraciones`: solo lectura de sus tablas; piezas compartidas extraídas de forma compatible con prueba de no regresión | Decisión del propietario (§0.1) |

---

## 8. Histórico y conocimiento propio (§11)

Desde la Fase 1 se registra, con fecha y autor, en `clarto_ii_listing_events` y `clarto_ii_transactions`
(`origen = clarto`):

| Hecho | De dónde sale hoy | Qué falta |
|---|---|---|
| Valoraciones realizadas | `clarto_valuation_runs`, `clarto_market_valuations` | Enlazar a la ficha del inmueble y a la operación final |
| Precio de salida y cambios de precio | `clarto_property_terms.sale_price`; `real_estate_property_history` (cambios de precio y estado, se registran solos) | Copiar como eventos con fecha y autor; precio de salida = primer precio publicado |
| Visitas | `real_estate_viewings` **[mod]**; `clarto_property_updates` (`kind = visita`) | Una sola vista unificada; animar al equipo a registrarlas |
| Ofertas recibidas | `real_estate_offers`/`_events` **[mod]**; `clarto_property_updates` (`kind = oferta`) | Ídem |
| Operación cerrada, precio final, fecha | `clarto_deal_closings` (`listed_price`, `final_price`, arras, escritura) | Volcar a `clarto_ii_transactions` (`origen = clarto`) al cerrar |
| Días hasta la venta, desviación valoración/resultado | se calcula | Informe de calibración por zona y metodología |

Uso: calibrar los ajustes del estimador y de los comparables con operaciones reales, medir error (MdAPE) por zona y
versión, y alimentar el modelo de supervivencia. Datos de terceros: solo dentro de su licencia y plazo; **nunca para
entrenar modelos** si la licencia no lo permite. Sin históricos de pago (§0), los cierres de arranque salen de las
fuentes oficiales: testigos del MVI importados, agregados de Registradores y MIVAU y consultas al Notariado. Si
idealista/data entra con un precio asumible, se le pedirá un histórico autorizado.

---

## 9. Calidad, seguridad y usabilidad (§12)

* **Aislamiento por empresa**: `team_id` en todas las tablas de trabajo y ámbito `visibleTo()` como en
  `ValuationRequest::scopeVisibleTo()` (`app/Valuations/ValuationRequest.php:45`). Los datos de mercado de un proveedor
  se comparten entre equipos solo si la licencia es de la empresa.
* **Trazabilidad**: cada cifra enlaza con su cálculo, versión de metodología y observaciones usadas.
* **Versionado**: un estudio validado no se edita; se crea versión nueva. Histórico de cambios con usuario y campo
  (patrón `MarketValuation::recordChanges()`, `app/Valuations/MarketValuation.php:195`).
* **Credenciales** cifradas en base de datos, nunca en el repositorio ni en los registros.
* **Consumo** por usuario y proveedor, con límites.
* **Estados y errores** claros; reintentos con límite (patrón `clarto:valoraciones-reenviar`).
* **Enlaces externos** seguros y revocables (`ReportLinks`).
* **Revisión profesional** obligatoria antes de compartir un documento con un tercero.
* **Nada inventado**: la IA no publica cifras que no vengan de una herramienta; datos simulados siempre marcados.
* **Pruebas**: unitarias del motor estadístico y financiero con casos dorados; de extremo a extremo con muestras
  reales controladas; datos sintéticos solo en pruebas marcadas como tales. Casos obligatorios: sin datos, anuncios
  duplicados, discrepancia de superficies, fuente caída, información insuficiente.

---

## 10. Permisos por rol

Se amplía el patrón actual `ValuationAccess` (`app/Valuations/ValuationAccess.php:17`): permisos de Spatie con equipo,
comprobados por *gates*; super administración y administración del equipo pasan siempre.

| Permiso | Comercial | Analista | Responsable | Administrador |
|---|---|---|---|---|
| `inteligencia.ver` (ver estudios del equipo) | ✔ | ✔ | ✔ | ✔ |
| `inteligencia.crear` (valorar, estudio, inversión desde la ficha) | ✔ | ✔ | ✔ | ✔ |
| `inteligencia.comparables` (incluir/excluir, ajustar) | propios | ✔ | ✔ | ✔ |
| `inteligencia.validar` (aprobar un estudio) | — | ✔ | ✔ | ✔ |
| `inteligencia.compartir` (documento o enlace a terceros) | validados | ✔ | ✔ | ✔ |
| `inteligencia.radar` (búsquedas guardadas y alertas) | propias | ✔ | ✔ | ✔ |
| `inteligencia.inversores` (matching e inversores) | asignados | ✔ | ✔ | ✔ |
| `inteligencia.instrucciones` (editar instrucciones de IA y metodologías) | — | ✔ | ✔ | ✔ |
| `inteligencia.proveedores` (proveedores, credenciales, límites y consumo) | — | — | ver consumo | ✔ |

Roles: hoy solo existen `staff`, `admin` y `super_admin` en la práctica (`RolesSeeder.php:30-41`, del paquete).
Propuesta: **Comercial = `staff`** (recibe el conjunto de comercial por migración, como `procesos.ver`);
**Analista** y **Responsable** = roles de equipo nuevos creados por una migración del host, idempotente, en cada
equipo; **Administrador = `admin`** (y la administración del equipo, que ya pasa siempre). El administrador puede
retocar cada rol desde «Roles» (Shield). `valoraciones.ver` y `valoraciones.gestionar` siguen igual y siguen
gobernando solo la valoración gratuita y la manual.

---

## 11. Hoja de ruta por fases (§13), solo fuentes directas

| Fase | Qué se entrega | Depende de |
|---|---|---|
| **0** | Auditoría, este documento, issues | — (hecha, #181) |
| **1** | Modelo de datos y procedencia; contrato de adaptadores con adaptadores oficiales (MIVAU, INE, Catastro) y el registro para el futuro; inventario propio como fuente; acciones desde la ficha; **histórico propio desde el primer día (prioritario: CLARTO aún no tiene ventas cerradas)**; valoración por comparables manuales con 3 escenarios y simulador; estudio de mercado con Catastro, precios oficiales, inventario y comparables manuales; motor financiero (#217; escenarios estándar como valores por defecto editables); informe, dosier y kit de contenido completos (§5.1); permisos; instrucciones de IA versionadas y auditoría. **Sin cambios en la valoración gratuita** (no regresión en cada PR) | **Nada que contratar** |
| **2** | **Automatizar fuentes directas y entrada manual asistida**: importador del Excel/XML del MVI; importadores de GVA (fianzas, viviendas turísticas) y de barrios y distritos de València; actualización programada de MIVAU, INE y Registradores; formulario asistido de comparables (dirección, Catastro, aviso de duplicado); sugerencia de comparables entre lo ya guardado; estudios de mercado completos. idealista/data solo si su precio es asumible | **Nada que contratar** (salvo la cuenta del MVI, de uso manual) |
| **3** | Radar de oportunidades (sobre inventario propio, comparables guardados y datos oficiales), matching con inversores, dosieres de inversión, analista IA con herramientas | Fase 1 (motor financiero) y datos de Fase 2 |
| **4** | Modelos predictivos validados (supervivencia), automatización y seguimiento periódico, coordinación con Hermes | Histórico suficiente (propio + testigos oficiales) |
| **5** | Metodologías por tipología: hoteles, edificios y carteras, locales, suelo y promoción, cesiones de crédito y de remate | Fases 2–3 |

Ninguna funcionalidad se da por terminada con solo interfaz, integración simulada o código sin pruebas (§13).

Zonas de prueba de la Fase 1 (propietario, 19/12/2026): **Russafa (València), Sagunto/Puerto de Sagunto y Gandia,
pisos**. El motor financiero se adelanta a la Fase 1 porque no depende de ningún proveedor; su pantalla de inversión
completa (dosier, Investment Memorandum) sigue en la Fase 3.

Issues en GitHub: etiquetas `modulo:inteligencia`, `fase:0`…`fase:5`, `area:*`, `listo:sin-contratar` (se puede
hacer ya), `bloqueado:proveedor` (espera contratación o credenciales) y `bloqueado:datos` (espera histórico). La
épica enlaza todas.

### 11.1 Reparto de la Fase 1 en bloques paralelos

Para lanzar sesiones en paralelo sin que choquen. Cada bloque toca solo sus ficheros; todo en el host, nada en `modules/`.

| Bloque | Issues | Ficheros que toca | Depende de |
|---|---|---|---|
| **0. Cimientos** (primero, una sesión) | #182, #183, #184 | `app/Modules/manifests/clarto-inteligencia/`, `app/Providers/ClartoIntelligenceServiceProvider.php`, `bootstrap/providers.php`, `app/Intelligence/IntelligenceAccess.php`, `app/Intelligence/Data/{Models,Contracts}/`, `app/Intelligence/Data/ProviderRegistry.php`, migraciones `clarto_ii_*` y de permisos y roles, pestañas nuevas en `app/Support/ProviderSettings.php` + `lang/*/proveedores.php`, `lang/{es,en,tr}/inteligencia.php` | — |
| **1. Motor financiero** (puede empezar ya, a la vez que el 0) | #194 | `app/Intelligence/Analytics/Finance/`, `tests/Unit/Intelligence/Finance/` | nada (PHP puro) |
| **2. Fuentes e histórico** | #185, #186, #187 | `app/Intelligence/Data/Providers/`, `app/Intelligence/History/`, `app/Console/Commands/Intelligence/`, `tests/Feature/Intelligence/Data/` | bloque 0 |
| **3. Motor de valoración e indicadores** | #189, #190 | `app/Intelligence/Analytics/{Valuation,Market}/`, `tests/Unit/Intelligence/{Valuation,Market}/` | bloque 0 (solo modelos) |
| **4. Pantallas y flujo de estudio** | #188, #191, #192, #193 | `app/Intelligence/Studies/`, `app/Filament/Intelligence/`, `app/Filament/PropertyDetailsTab.php`, `app/Support/PropertyDetails.php`, `lang/{es,en,tr}/inteligencia_pantallas.php` | bloque 0; usa los servicios de 2 y 3 por su interfaz |
| **5. Documentos y enlaces** | #195, #196, #199 | `app/Valuations/BrandPdf.php` (solo métodos nuevos), `app/Intelligence/Documents/`, `app/Documents/RecordDocument.php` (categorías), `lang/{es,va,en,tr}/inteligencia_informes.php` | bloque 0; #199 también #197 |
| **6. IA** | #197, #198 | `app/Ai/AiClient.php`, migraciones `clarto_ai_*`, `app/Intelligence/Ai/`, `app/Filament/Intelligence/Prompts/` | bloque 0 |
| **Cierre** | #200 | `app/Console/Commands/TestIntelligence.php` | todos |

Únicos puntos compartidos: una línea por bloque en `ClartoIntelligenceServiceProvider::boot()` (conflicto trivial) y migraciones con fecha propia de cada bloque. Cada bloque usa su propio fichero de idioma para no pisarse. `app/Filament/PropertyDetailsTab.php` y `BrandPdf.php` solo los toca un bloque (4 y 5). Las pruebas de la valoración gratuita (`clarto:valoraciones-prueba`, `clarto:valoraciones-manuales-prueba`, `clarto:enlaces-prueba`) deben seguir en verde en cada PR.

Épica con todos los issues: #216. Tras la decisión del §0: cerrados como «no planificado» #202 (Lystos API) y #204 (CASAFARI); #203 (idealista/data) en espera de su precio; reescritos #201 y #205; nuevos #219 (MVI), #220 (fuentes oficiales directas) y #221 (retirar Lystos/CASAFARI de la configuración, Fase 1).
