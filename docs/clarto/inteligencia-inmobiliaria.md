# Inteligencia inmobiliaria — documento maestro

Módulo provisional **«Inteligencia inmobiliaria»** del panel de CLARTO (Liberu, panel.clarto.es). Es un **módulo
nuevo, separado** de «Valoraciones automáticas» (`docs/clarto/valoraciones.md`), que **lee** sus datos y reutiliza sus
servicios sin cambiarlos (§0.1), y cubre, como **un solo módulo con un solo motor de datos**, seis áreas: estudios de mercado, valoraciones, análisis de inversión, radar de oportunidades,
informes y dosieres, y analista inmobiliario IA.

* Encargo del propietario (19/12/2026): `orquestacion/inteligencia-inmobiliaria/encargo-propietario.md` (fuera del
  repositorio). Este documento cita sus apartados como §1…§13.
* Estado: **Fase 0** (auditoría, documento maestro, issues). No hay código nuevo en esta rama.
* Investigación de proveedores: la hace otra sesión y deja sus resultados en
  `orquestacion/inteligencia-inmobiliaria/proveedores/`. Donde este documento dice **[PENDIENTE proveedores]**, el dato
  sale de esa investigación y se completará aquí cuando esté.

---

## 0. Decisión del propietario: Lystos, proveedor prioritario (19/12/2026)

> «Lystos será una de las herramientas que utilizaremos obligatoriamente dentro de nuestro ecosistema inmobiliario
> […] Diseña su integración como proveedor prioritario de datos inmobiliarios, sin impedir la incorporación
> complementaria de Idealista Data, CASAFARI y fuentes oficiales.» — propietario, 19/12/2026.

Consecuencias en este diseño:

1. **Lystos es el primer adaptador que se construye** y el primero que consulta el motor de datos para oferta,
   comparables, históricos y precios de cierre, siempre que su licencia lo permita para ese uso.
2. **No se duplica lo que Lystos ya da** (deduplicación de anuncios, históricos de oferta, estudios de zona si los
   ofrece): se consume por API y se guarda con su procedencia. Lo que construimos nosotros es lo diferencial (§10.3).
3. **Idealista Data, CASAFARI, Notariado, Registradores, Catastro, INE y MIVAU** quedan como adaptadores
   complementarios, intercambiables, detrás del mismo contrato. Ninguna pieza del módulo depende del nombre de un
   proveedor.
4. Solo se pedirán las credenciales y contrataciones imprescindibles, y siempre con aprobación del propietario. Esta
   sesión **no ha pedido credenciales ni contratado nada**.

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
  **CLARTO aún no tiene ventas cerradas** (no hay datos propios para calibrar: pesan más los históricos autorizados de
  proveedores, y todo lo nuestro se registra desde el primer día); usuarios: **todo el equipo**, con permisos por rol.
  Correo a idealista/data: envío aprobado. Correos a Lystos y CASAFARI: pendientes de aprobación.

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
| Adaptador AVM externo | `ExternalAvm.php:22-165` (`REQUEST_FIELDS :24`, `VALUE_PATHS/MIN/MAX :26-30`) | idealista/Tinsa en modo `off`/`simulado`/`http`; lee el valor por rutas JSON candidatas; **nunca probado contra un proveedor real** | **Reutilizar el patrón** (modos, credenciales, simulado marcado); un adaptador Lystos/Idealista propio por capacidad |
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
| **Notariado** | `app/Valuations/NotarialPrices.php:20-102`, tabla `clarto_notarial_prices` (`2026_12_10_000002`), `clarto:notariado-importar` | Preparado, **apagado** hasta autorización del CGN | **Reutilizar** como `ClosedTransactionSource` agregado cuando haya licencia |
| **Registradores** | solo en `precios.json` (contexto provincial) | Agregado provincial ODbL | Contexto; insuficiente para micromercados |
| **Datos abiertos municipales/autonómicos** | — | No integrados | **Falta** (barrios y distritos de València, GVA) **[PENDIENTE proveedores]** |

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
| Proveedores externos | `app/Support/ProviderSettings.php` (`FIELDS :43-139`, `apply() :147-179`, `probe() :394-443`, `redact() :577-593`), tabla `clarto_provider_settings` cifrada, eventos `ProviderSettingEvent`; página `app/Filament/Pages/ServiceProviders.php` (solo administración) | Funciona: claves cifradas, nunca se muestran, prueba de conexión | **Reutilizar tal cual**: pestañas `lystos`, `idealista_data`, `casafari` |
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

**Falta**: almacén de mercado con procedencia y licencias; adaptadores Lystos/Idealista/CASAFARI; deduplicación;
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
        │  adaptadores de proveedores (Lystos primero) → normalización → geolocalización │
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
| Ingesta | Cada adaptador trae observaciones de su fuente (anuncios, cierres, índices, catastro) en su formato | `ValuationProvider`/`ExternalAvm` (patrón actual) |
| Normalización | Convierte a un esquema común: tipología, superficies separadas (construida, útil, catastral), planta, ascensor, estado, año, extras, precio, fecha, operación | `ValuationEngine::subject()` (`ValuationEngine.php:82`) |
| Geolocalización | Coordenadas, municipio INE, código postal, distrito/barrio; dirección con Google Places | `Catastro`, `Municipalities`, `MunicipalityField`, clave Places del panel |
| Deduplicación | Agrupa el mismo inmueble anunciado varias veces (Lystos la da hecha; para el resto: referencia catastral → coordenadas + superficie + planta + precio) | nuevo |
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
| `clarto_ii_sources` | Catálogo de fuentes y licencias: proveedor, producto, tipo de dato, licencia, usos permitidos (mostrar, PDF a terceros, IA, entrenamiento), plazo de conservación, atribución obligatoria | `clave` (`lystos`, `idealista`, `casafari`, `mivau`, `ine`, `catastro`, `notariado`, `registradores`, `clarto`) |
| `clarto_ii_listings` | Anuncio único deduplicado (el «inmueble de mercado») con sus atributos normalizados y su ubicación | `team_id`, `source_id`, `id_externo`, `grupo_dedup` |
| `clarto_ii_listing_events` | Histórico de cada anuncio: alta, cambio de precio, retirada, reaparición; precio y fecha | `listing_id`, `tipo`, `fecha` |
| `clarto_ii_transactions` | Operaciones cerradas: notariales/registrales (si la licencia lo permite) y **propias de CLARTO** | `origen` (`proveedor` / `clarto`), `precio`, `fecha_cierre` |
| `clarto_ii_indicators` | Series oficiales y de proveedor ya agregadas (MIVAU, INE IPV, Notariado, índices de Lystos…) por ámbito y periodo | `ambito` (municipio/CP/distrito/barrio), `periodo` |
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
| **Observado** | Dato de mercado tal como lo publica una fuente (anuncio, cierre notarial) | precio anunciado de un comparable en Lystos | cifra normal + fuente y fecha |
| **Oficial** | Estadística pública o registro oficial | MIVAU valor tasado, IPV del INE, superficie de Catastro | cifra normal + organismo, periodo y licencia |
| **Estimado** | Calculado por nuestro motor a partir de observados/oficiales | precio de mercado por comparables, €/m² ajustado | cifra + intervalo + método y versión |
| **Proyectado** | Escenario a futuro o hipótesis | precio a 12 meses, renta en el año 5 | cifra en cursiva + «proyección» + supuestos |

Reglas: un anuncio retirado **no** es una compraventa (§3); la superficie catastral **no** es útil ni verificada
(§5): se guardan las tres (construida, útil, catastral) con su origen y se marca la discrepancia; una hipótesis del
usuario se distingue de un dato verificado (§6).

---

## 4. Arquitectura de adaptadores de proveedores (§4)

Evolución del contrato actual `App\Valuations\ValuationProvider` (`app/Valuations/ValuationProvider.php:11`), que ya
sirve para encadenar AVM externos y el estimador propio (`ValuationEngine::providers()`, `ValuationEngine.php:186`).
El módulo necesita más que «un valor»: comparables, históricos, cierres e indicadores. Se separa por **capacidades**:

| Capacidad (interfaz) | Devuelve | Lystos | Idealista Data | CASAFARI | Oficiales |
|---|---|---|---|---|---|
| `ListingSource` | anuncios activos e históricos, deduplicados, con eventos de precio | **[PENDIENTE proveedores]** | [PENDIENTE] | [PENDIENTE] | — |
| `ClosedTransactionSource` | operaciones cerradas comparables | [PENDIENTE] | testigos con cierres notariales (desde 05/2026, según su nota de prensa) | [PENDIENTE] | Notariado (con autorización), Registradores (agregado) |
| `MarketIndicatorSource` | indicadores de zona por periodo | [PENDIENTE] | métricas hasta barrio | [PENDIENTE] | MIVAU, INE IPV |
| `AvmSource` | valor + intervalo de un inmueble | [PENDIENTE] | API de valoraciones | [PENDIENTE] | — (estimador propio) |
| `CadastreSource` | datos catastrales | — | enriquecimiento catastral | — | Catastro (OVC) |

Diseño:

* Una clase por proveedor (`app/Intelligence/Data/Providers/LystosProvider.php`…) que implementa solo las capacidades
  que tiene. Un registro (`ProviderRegistry`) ordena por prioridad **configurable en el panel**; por defecto
  `lystos` primero, luego `idealista`, `casafari`, oficiales y propios.
* Cada adaptador tiene tres modos, como `ExternalAvm` hoy: `off`, `simulado` (respuestas grabadas, marcadas como datos
  simulados en panel y PDF) y `http`. Las credenciales se guardan cifradas con `APP_KEY` en la configuración del
  panel, como `ValuationSetting` (`app/Valuations/ValuationSetting.php:49`), o en «Proveedores externos». Nunca en el
  repositorio.
* Las respuestas del proveedor se guardan **en crudo** (JSON, con fecha) solo si la licencia lo permite y durante el
  plazo que permita (`conservar_hasta`); una tarea diaria purga lo caducado.
* Límite de consultas y coste por proveedor, usuario y mes (`clarto_ii_usage`); al superarlo, la consulta se rechaza
  con un mensaje claro, sin caer en silencio a otro proveedor de pago.
* Fallo de un proveedor: se registra, se reintenta con espera creciente (máx. 3) y el estudio sigue con las demás
  fuentes, diciendo en el resultado qué faltó (patrón de `ValuationEngine::estimate()`, `ValuationEngine.php:204`).
* **Sin scraping** de portales que no lo permitan (§4).

### 4.1 Qué resuelve Lystos y qué construimos nosotros

Hipótesis de trabajo, a confirmar con la investigación **[PENDIENTE proveedores]** y con la documentación de su API
(`https://www.lystos.com/api`):

| Necesidad | Lystos (si se confirma) | Nosotros |
|---|---|---|
| Anuncios deduplicados, alta/baja, cambios de precio | Consumir su API; no reconstruir la deduplicación | Guardar con procedencia; deduplicar solo fuentes que no la traigan |
| Comparables y testigos | Consumir | Similitud, ajustes trazables, exclusión de atípicos, selección manual, aprobación |
| Estudios de mercado de zona | Consumir sus indicadores si los da | Definición de mercado (polígono, radio, barrio), indicadores con ficha metodológica, comparación de micromercados, escenarios |
| Precios de cierre | Consumir si los da y la licencia lo permite | Diferencia oferta/cierre solo con muestras comparables |
| Valoración | Su AVM como una fuente más | Metodología CLARTO, 3 escenarios, simulador, validación profesional |
| Inversión, radar, matching | — (salvo alertas de mercado) | Todo: es el valor diferencial |
| Informes y dosieres | — | Todo, con marca CLARTO y atribución de la fuente |
| Histórico propio | — | Todo (§8) |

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
| 1. Estudios de mercado | Formulario o lenguaje natural («dos dormitorios, 60–90 m², con ascensor, en Russafa»); ámbito por municipio, barrio, distrito, CP, dirección, radio o polígono en mapa; indicadores de §3 con ficha metodológica; datos observados/oficiales/estimados/proyectados diferenciados | 1 (oficiales + inventario propio + comparables manuales) · 2 (Lystos) |
| 2. Valoraciones | Comparables con similitud y ajustes, atípicos, intervalo, confianza, selección manual, aprobación profesional, tres escenarios (venta rápida, mercado, aspiracional), simulador de precio; nunca «tasación» | 1 (comparables manuales + estimador actual) · 2 (automáticos) |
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
| Fotocasa índice | observado | términos no verificados | No se usa |
| **Lystos** | observado + ¿cierres? | **[PENDIENTE proveedores]** | Prioritario (decisión 19/12/2026) |
| Idealista Data | observado + AVM + cierres notariales | **[PENDIENTE proveedores]**; correo preparado en noviembre | Adaptador `ExternalAvm` preparado, apagado |
| CASAFARI | observado | **[PENDIENTE proveedores]** | — |
| Datos abiertos municipales/autonómicos (València, GVA) | oficial | **[PENDIENTE proveedores]** | — |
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
| D5 | Adaptadores por capacidad con prioridad configurable, Lystos primero | Decisión del propietario y proveedores intercambiables |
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
entrenar modelos** si la licencia no lo permite. Se pedirá a Lystos/Idealista/CASAFARI si pueden dar **históricos
autorizados** para no esperar meses **[PENDIENTE proveedores]**.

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

## 11. Hoja de ruta por fases (§13), adaptada a Lystos

| Fase | Qué se entrega | Depende de |
|---|---|---|
| **0** | Auditoría, este documento, issues | — (hecha en esta PR) |
| **1** | Modelo de datos y procedencia; contrato de adaptadores con adaptadores oficiales (MIVAU, INE, Catastro, Notariado) y **adaptador Lystos en modo simulado** a partir de su documentación pública; inventario propio como fuente; acciones desde la ficha; **histórico propio desde el primer día (prioritario: CLARTO aún no tiene ventas cerradas)**; valoración por comparables manuales con 3 escenarios y simulador; estudio de mercado con Catastro, precios oficiales, inventario y comparables manuales; motor financiero; informe, dosier y kit de contenido completos (§5.1); permisos; instrucciones de IA versionadas y auditoría. **Sin cambios en la valoración gratuita** (no regresión en cada PR) | **Nada que contratar** |
| **2** | Lystos en modo `http` (prioritario) y **carga de sus históricos autorizados**, que pesan más mientras no haya calibración propia; comparables automáticos; estudios de mercado completos; Idealista Data y/o CASAFARI si se contratan | Credenciales Lystos (y de los complementarios) |
| **3** | Radar de oportunidades, matching con inversores, dosieres de inversión, analista IA con herramientas | Fase 1 (motor financiero) y datos de Fase 2 para el radar externo |
| **4** | Modelos predictivos validados (supervivencia), automatización y seguimiento periódico, coordinación con Hermes | Histórico suficiente (propio + autorizado) |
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

Épica con todos los issues: #216.
