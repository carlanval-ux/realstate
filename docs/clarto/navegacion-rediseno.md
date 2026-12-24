# Rediseño del menú lateral de Liberu (24/12/2026)

Auditoría de partida, mapa antiguo y nuevo, matriz de correspondencia y resultado. El patrón general está en
[sistema-navegacion-saas.md](sistema-navegacion-saas.md) y el funcionamiento, en [navegacion.md](navegacion.md).

Las tablas salen de medir el menú en una instalación de prueba con datos ficticios, a 1366×768 y con los mismos cuatro
perfiles antes y después.

## 1. Qué había

* Grupos por módulo de origen, no por tarea: lo de un propietario estaba en tres grupos; «Venta y alquiler» mezclaba
  inmuebles, visitas, correo y ajustes.
* Todos los grupos abiertos a la vez y filas altas: había que recorrer hasta ocho pantallas de alto.
* La configuración y los diagnósticos, mezclados con el trabajo diario.
* Nombres que no se entendían solos: «Notas», «Manuales», «Automáticas», «Estudios».
* Sin favoritos, y el plegado no se recordaba en otro dispositivo.
* En el menú de algunos perfiles, las entradas prohibidas se ocultaban con estilos: seguían escritas en la página.

| Perfil | Alto antes | Alto ahora | Reducción | Pantallas antes | Pantallas ahora |
|---|---|---|---|---|---|
| Superadministrador | 4961 px | 674 px | 86 % | 87 | 88 |
| Administrador | 2600 px | 651 px | 75 % | 38 | 39 |
| Comercial | 1356 px | 651 px | 52 % | 19 | 20 |
| Responsable de valoraciones | 780 px | 651 px | 17 % | 9 | 10 |

«Pantallas ahora» suma una: «CASAFARI: consultas», que llegó en la misma versión.

| Antes | Ahora |
|---|---|
| ![Menú antes, superadministrador](navegacion-capturas/antes-super.png) | ![Menú ahora, superadministrador](navegacion-capturas/ahora-super.png) |
| ![Menú antes, comercial](navegacion-capturas/antes-comercial.png) | ![Menú ahora, comercial](navegacion-capturas/ahora-comercial.png) |

En el móvil (390×844) y plegado:

| Móvil | Plegado |
|---|---|
| ![Menú en el móvil](navegacion-capturas/ahora-movil.png) | ![Menú plegado](navegacion-capturas/ahora-plegado.png) |

## 2. Mapa antiguo y nuevo

| Antes (15 grupos) | Pantallas |
|---|---|
| Inicio | 2 |
| Procesos y conocimiento | 6 |
| Venta y alquiler | 11 |
| Prefactura | 3 |
| Contactos | 6 |
| Valoraciones | 2 |
| Marketing y portales | 3 |
| Herramientas | 2 |
| Encargos y documentos | 3 |
| Organización | 6 |
| Configuración inmobiliaria | 9 |
| Ajustes de la plataforma | 6 |
| Operación y diagnóstico | 21 |
| Inteligencia | 3 |
| CASAFARI | 4 |

| Ahora (12 grupos) | Pantallas |
|---|---|
| Inicio | 3 |
| Inmuebles | 5 |
| Contactos | 6 |
| Operaciones comerciales | 8 |
| Comunicaciones | 2 |
| Marketing y portales | 3 |
| Valoraciones e inteligencia | 9 |
| Documentación | 3 |
| Procesos y ayuda | 3 |
| Organización | 10 |
| Configuración | 14 |
| Administración técnica | 22 |

## 3. Matriz de correspondencia

Las direcciones y los permisos no cambian. «Sí» indica que ese perfil de prueba ve la entrada; en cada empresa depende de
sus roles y de los módulos encendidos.

| Pantalla | Dirección (tras `/admin/{empresa}`) | Grupo anterior | Grupo nuevo | Superadmin. | Administrador | Comercial | Responsable |
|---|---|---|---|---|---|---|---|
| Resumen | `/` | Inicio | Inicio | Sí | Sí | Sí | Sí |
| Informe semanal de socios | `/informe-semanal` | Organización | Inicio | Sí | Sí | — | — |
| Estadísticas | `/estadisticas` | Organización | Inicio | Sí | Sí | — | — |
| Inmuebles | `/properties` | Venta y alquiler | Inmuebles | Sí | Sí | — | Sí |
| Anuncios | `/listings` | Venta y alquiler | Inmuebles | Sí | — | — | — |
| Propietarios | `/propietarios` | Contactos | Inmuebles | Sí | Sí | — | — |
| Pendientes de vinculación | `/propietarios-pendientes` | Contactos | Inmuebles | Sí | Sí | — | — |
| Unidades alquilables | `/alquileres-unidades` | Venta y alquiler | Inmuebles | Sí | Sí | Sí | — |
| Contactos | `/parties` | Contactos | Contactos | Sí | — | — | — |
| Interesados | `/leads` | Contactos | Contactos | Sí | — | — | — |
| Solicitudes de inmuebles | `/solicitudes-inmuebles` | Venta y alquiler | Contactos | Sí | Sí | — | — |
| Perfiles de búsqueda | `/match-profiles` | Herramientas | Contactos | Sí | — | — | — |
| Búsquedas guardadas | `/property-saved-searches` | Herramientas | Contactos | Sí | Sí | — | — |
| Colaboradores | `/colaboradores` | Contactos | Contactos | Sí | Sí | — | — |
| Visitas | `/viewings` | Venta y alquiler | Operaciones comerciales | Sí | — | — | — |
| Ofertas | `/offers` | Venta y alquiler | Operaciones comerciales | Sí | — | — | — |
| Seguimiento de ventas | `/sales-progressions` | Venta y alquiler | Operaciones comerciales | Sí | — | — | — |
| Contratos y reservas | `/alquileres` | Venta y alquiler | Operaciones comerciales | Sí | Sí | Sí | — |
| Habilitaciones y registros | `/alquileres-habilitaciones` | Venta y alquiler | Operaciones comerciales | Sí | Sí | Sí | — |
| Notas de cobro (antes, «Notas») | `/notas-cobro` | Prefactura | Operaciones comerciales | Sí | Sí | — | — |
| Albaranes | `/albaranes` | Prefactura | Operaciones comerciales | Sí | Sí | — | — |
| Artículos de albarán | `/articulos-albaran` | Prefactura | Operaciones comerciales | Sí | Sí | — | — |
| Correo entrante | `/correo-entrante` | Venta y alquiler | Comunicaciones | Sí | Sí | Sí | — |
| WhatsApp enviados | `/whatsapp-enviados` | Contactos | Comunicaciones | Sí | Sí | — | — |
| Campañas | `/marketing-campaigns` | Marketing y portales | Marketing y portales | Sí | — | — | — |
| Noticias | `/news-articles` | Marketing y portales | Marketing y portales | Sí | Sí | — | — |
| Informes de portales | `/portal-reports` | Marketing y portales | Marketing y portales | Sí | — | — | — |
| Valoraciones automáticas (antes, «Automáticas») | `/valoraciones` | Valoraciones | Valoraciones e inteligencia | Sí | Sí | Sí | — |
| Valoraciones manuales (antes, «Manuales») | `/valoraciones-manuales` | Valoraciones | Valoraciones e inteligencia | Sí | Sí | Sí | — |
| Estudios de mercado (antes, «Estudios») | `/inteligencia/estudios` | Inteligencia | Valoraciones e inteligencia | Sí | Sí | Sí | Sí |
| Comparables | `/inteligencia/comparables` | Inteligencia | Valoraciones e inteligencia | Sí | Sí | Sí | Sí |
| CASAFARI: particulares (antes, «Particulares») | `/inteligencia/casafari/particulares` | CASAFARI | Valoraciones e inteligencia | Sí | Sí | Sí | Sí |
| CASAFARI: consultas | `/inteligencia/casafari/consultas` | (nueva: CASAFARI) | Valoraciones e inteligencia | Sí | Sí | Sí | Sí |
| CASAFARI: informes (antes, «Informes») | `/inteligencia/casafari/informes` | CASAFARI | Valoraciones e inteligencia | Sí | Sí | Sí | Sí |
| CASAFARI: captación (antes, «Zonas») | `/inteligencia/casafari/zonas` | CASAFARI | Valoraciones e inteligencia | Sí | Sí | — | — |
| CASAFARI: consumo (antes, «Consumo») | `/inteligencia/casafari/consumo` | CASAFARI | Valoraciones e inteligencia | Sí | Sí | — | Sí |
| Encargos | `/instructions` | Encargos y documentos | Documentación | Sí | — | — | — |
| Formularios | `/formularios` | Encargos y documentos | Documentación | Sí | — | — | — |
| Firmas | `/firmas` | Encargos y documentos | Documentación | Sí | — | — | — |
| Procesos | `/procesos` | Procesos y conocimiento | Procesos y ayuda | Sí | Sí | Sí | — |
| Manual de uso | `/manual` | Inicio | Procesos y ayuda | Sí | Sí | Sí | Sí |
| Incidencias y mejoras | `/solicitud-mejoras` | Procesos y conocimiento | Procesos y ayuda | Sí | Sí | Sí | — |
| Usuarios | `/users` | Organización | Organización | Sí | — | — | — |
| Equipos | `/teams` | Organización | Organización | Sí | Sí | — | — |
| Roles | `/shield/roles` | Organización | Organización | Sí | — | — | — |
| Agencias | `/agencies` | Configuración inmobiliaria | Organización | Sí | — | — | — |
| Oficinas | `/branches` | Configuración inmobiliaria | Organización | Sí | — | — | — |
| Documentación de la empresa | `/documentacion-empresa` | Organización | Organización | Sí | Sí | — | — |
| Gestión de procesos | `/gestion-procesos` | Procesos y conocimiento | Organización | Sí | Sí | Sí | — |
| Áreas y puestos | `/procesos-areas` | Procesos y conocimiento | Organización | Sí | Sí | Sí | — |
| Puestos | `/procesos-puestos` | Procesos y conocimiento | Organización | Sí | Sí | Sí | — |
| Personas y puestos | `/procesos-asignaciones` | Procesos y conocimiento | Organización | Sí | Sí | Sí | — |
| Ajustes del sitio | `/manage-site-settings` | Ajustes de la plataforma | Configuración | Sí | Sí | — | — |
| Proveedores de servicios | `/proveedores` | Ajustes de la plataforma | Configuración | Sí | — | — | — |
| WhatsApp | `/whatsapp` | Ajustes de la plataforma | Configuración | Sí | — | — | — |
| Módulos | `/modulos` | Ajustes de la plataforma | Configuración | Sí | — | — | — |
| Ajustes de valoraciones | `/ajustes-valoraciones` | Ajustes de la plataforma | Configuración | Sí | — | — | — |
| Ajustes de alquileres | `/alquileres-ajustes` | Venta y alquiler | Configuración | Sí | Sí | Sí | — |
| Instrucciones de IA | `/inteligencia/instrucciones-ia` | Inteligencia | Configuración | Sí | Sí | — | Sí |
| Categorías de inmueble | `/property-categories` | Configuración inmobiliaria | Configuración | Sí | — | — | — |
| Plantillas de inmueble | `/property-templates` | Configuración inmobiliaria | Configuración | Sí | — | — | — |
| Estados | `/status-definitions` | Configuración inmobiliaria | Configuración | Sí | — | — | — |
| Territorios | `/territories` | Configuración inmobiliaria | Configuración | Sí | — | — | — |
| Provincias | `/regions` | Configuración inmobiliaria | Configuración | Sí | — | — | — |
| Municipios | `/cities` | Configuración inmobiliaria | Configuración | Sí | — | — | — |
| Zonas | `/districts` | Configuración inmobiliaria | Configuración | Sí | — | — | — |
| Registro de auditoría | `/activity-logs` | Operación y diagnóstico | Administración técnica | Sí | — | — | — |
| Instalación inicial (antes, «Asistente de instalación») | `/installation-setup` | Ajustes de la plataforma | Administración técnica | Sí | — | — | — |
| Archivo general | `/media-documents` | Operación y diagnóstico | Administración técnica | Sí | — | — | — |
| Actividad y comentarios | `/overview-activity-comments` | Operación y diagnóstico | Administración técnica | Sí | — | — | — |
| Analítica | `/overview-analytics-core` | Operación y diagnóstico | Administración técnica | Sí | — | — | — |
| Acceso a la API | `/overview-api-access` | Operación y diagnóstico | Administración técnica | Sí | — | — | — |
| Núcleo de la aplicación | `/overview-application-core` | Operación y diagnóstico | Administración técnica | Sí | — | — | — |
| Moneda | `/overview-currency-context` | Operación y diagnóstico | Administración técnica | Sí | — | — | — |
| Herramientas de desarrollo | `/overview-developer-experience` | Operación y diagnóstico | Administración técnica | Sí | — | — | — |
| Funcionalidades activables | `/overview-feature-flags` | Operación y diagnóstico | Administración técnica | Sí | — | — | — |
| Archivos y multimedia | `/overview-files-media` | Operación y diagnóstico | Administración técnica | Sí | — | — | — |
| Importación y exportación | `/overview-import-export` | Operación y diagnóstico | Administración técnica | Sí | — | — | — |
| Integraciones | `/overview-integrations` | Operación y diagnóstico | Administración técnica | Sí | — | — | — |
| Puente de Jetstream | `/overview-jetstream-bridge` | Operación y diagnóstico | Administración técnica | Sí | — | — | — |
| Idiomas y traducciones | `/overview-localization` | Operación y diagnóstico | Administración técnica | Sí | — | — | — |
| Notificaciones | `/overview-notifications` | Operación y diagnóstico | Administración técnica | Sí | — | — | — |
| Monitorización | `/overview-observability` | Operación y diagnóstico | Administración técnica | Sí | — | — | — |
| Perfiles | `/overview-profiles` | Operación y diagnóstico | Administración técnica | Sí | — | — | — |
| Tareas programadas y colas | `/overview-scheduler-queues` | Operación y diagnóstico | Administración técnica | Sí | — | — | — |
| Búsqueda | `/overview-search` | Operación y diagnóstico | Administración técnica | Sí | — | — | — |
| Autenticación en dos pasos | `/overview-two-factor-authentication` | Operación y diagnóstico | Administración técnica | Sí | — | — | — |
| Webhooks | `/overview-webhooks` | Operación y diagnóstico | Administración técnica | Sí | — | — | — |

No salen aquí, porque dependen de datos o de ajustes que la instalación de prueba no tenía: **Mis novedades de la semana**
(Inicio), **Respuestas por vincular** (Contactos) y **Preguntar a CLARTO** (Procesos y ayuda). También tienen sitio las
pantallas de módulos instalados y sin activar (inspecciones, mantenimiento, órdenes de trabajo, portales del Reino Unido):
hoy no existen en el panel y no se muestran.

## 4. Decisiones

| Decisión | Motivo |
|---|---|
| No hay grupo «Agenda y tareas» | No existe una pantalla de agenda ni de tareas: sería un acceso vacío. Las tareas están en «Resumen» y las visitas, en «Operaciones comerciales» |
| Grupo propio «Comunicaciones» | El correo y los WhatsApp enviados son de todos los clientes, no de una operación |
| «Procesos y ayuda» en lugar de «Herramientas» | Es lo que contiene de verdad |
| Las pantallas de Prefactura, en «Operaciones comerciales» | Son el cierre de una operación |
| Propietarios, en «Inmuebles»; Colaboradores, en «Contactos» | Se buscan así: el dueño, desde el inmueble; el colaborador, como persona |
| «Archivo general» y diagnósticos, en «Administración técnica» | Solo los usan los superadministradores |
| El menú de usuario y el botón de plegar siguen en la barra superior | Es su sitio en Filament; moverlos exigía copiar sus vistas |
| `/app` y `/colaboradores` conservan su menú corto, con las medidas nuevas | Tienen muy pocas entradas |

## 5. Comprobaciones

* **Rutas**: las 688 de antes siguen, con la misma protección. Dos nuevas: la consulta de CASAFARI y `POST /clarto/menu`,
  que guarda las preferencias.
* **Pruebas** (`tests/Feature/SidebarNavigationTest.php`): por cada perfil, el menú nuevo tiene las entradas del antiguo que
  esa persona puede abrir y ninguna más.
* **Comprobaciones del panel** (`clarto:*-prueba`): las 33, sobre copias desechables, sin fallos nuevos. Tres se han adaptado porque
  exigían los grupos o el nombre antiguo de una pantalla.
* **Visual**: ocho tamaños al 100, 125 y 150 %; los tres idiomas; claro y oscuro; plegado y desplegado; teclado; buscador;
  favoritos entre navegadores y personas. Sin desbordes, nombres cortados ni entradas inalcanzables.

A 1366×768 y tamaños mayores el menú cerrado cabe entero. Con más ampliación o pantallas más bajas se desplaza solo la
parte central.

## 6. Pendiente

* No hay en el repositorio una guía corporativa de UX, una especificación funcional maestra ni registro de decisiones
  (ADR). El requisito de documentar cada cambio queda escrito en el apartado 7 del patrón hasta que exista esa guía.
* El manual en inglés y en turco no tiene varios apartados que sí tiene el español (propietarios, colaboradores,
  alquileres, valoraciones, firma). Ya faltaban antes de este cambio.
* No hay apartado propio en el manual para Estadísticas, Estudios de mercado, Comparables e Instrucciones de IA. También
  faltaban antes.
* Los demás proyectos no se han tocado, por orden del propietario.
