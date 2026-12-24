# Navegación: menú lateral, «Buscar en el menú» y enlaces a pantallas en «Preguntar a CLARTO»

## El menú lateral (24/12/2026)

Primera implementación del [Corporate SaaS Navigation System v1.0](sistema-navegacion-saas.md). Qué había, matriz de
correspondencia y comprobaciones: [navegacion-rediseno.md](navegacion-rediseno.md).

| Pieza | Qué hace |
|---|---|
| `App\Filament\SidebarNavigation` | Sustituye al `NavigationManager` de Filament. `GROUPS` es el mapa grupo → pantallas, en orden |
| `App\Filament\MenuPreferences` | Favoritos y plegado de cada persona, en `scoped_settings` (`user.menu`). Se guardan con `POST /clarto/menu` |
| `resources/views/filament/sidebar.blade.php` | Medidas y zonas, con CSS sobre las clases de Filament. No hay vistas copiadas |
| `resources/views/filament/menu-search.blade.php` | Buscador, estrella, favoritos, acordeón y teclado |
| `lang/{es,en,tr}/navegacion.php` | Nombres de grupos y zonas, y de las pantallas que lo necesitan entero |

* **Añadir una pantalla**: pon su dirección (lo que va tras `/admin/{empresa}/`) en su grupo de `GROUPS`. Si se olvida, la
  entrada sale igual, en su grupo de origen y antes de Administración, y la prueba avisa.
* **Permisos**: el menú pregunta a las reglas que ya hay (`ClartoNavigation::hiddenFromMenu()`, `AdminScreenFence`,
  `IntelligenceOnlyFence`) y no añade ninguna. Lo prohibido no se escribe en la página, y el servidor lo rechaza igual.
* **Solo en `/admin`**: `/app` y `/colaboradores` conservan su menú corto con las medidas nuevas.
* **Prueba**: `tests/Feature/SidebarNavigationTest.php`.

## Buscador y enlaces en el chat

Dos peticiones del propietario (01/12/2026):

- un buscador arriba del menú lateral que encuentre funcionalidades («colaboradores» y te sale para pinchar);
- que el chat **Preguntar a CLARTO**, si le preguntas «¿cómo localizo a los colaboradores?», te dé el enlace a la
  pantalla, no solo al manual.

Sin cambios en `modules/` (no hay que regenerar el parche de pwb) ni migraciones, tampoco el menú nuevo.

## Una sola lista de pantallas: `App\Filament\PanelScreens`

- Sale del **propio menú de Filament** (`Filament::getNavigation()`), incluidas las entradas de dentro de los grupos y las
  hijas. Filament ya quita lo que el rol de esa persona o los módulos apagados no permiten.
- Encima se quitan las entradas técnicas que CLARTO esconde por CSS a quien no es superadministrador
  (`ClartoNavigation::hiddenFromMenu()`, misma regla que `technicalNavigationCss()`), y siempre el `/modules` del paquete.
- Cada pantalla lleva sus palabras sin acentos ni mayúsculas y los **sinónimos** de `PanelScreens::SYNONYMS`
  («firmas» → Firmas / Firma electrónica, «factura» → Albaranes, «inquilinos» → Contratos y reservas, «piso» → Inmuebles…).
  Para añadir un sinónimo basta con añadir la palabra a su fila.
- Las palabras se comparan como en el resto del asistente (`App\Processes\Assistant\Text::terms()`): prefijos sin
  acentos, así «firmas» = «firma».

## «Buscar en el menú»

- Render hook `PanelsRenderHook::SIDEBAR_NAV_START` (en `ClartoServiceProvider`) con la vista
  `resources/views/filament/menu-search.blade.php`: Alpine, sin peticiones al servidor; la lista viaja en la página.
- Paneles: `/admin` y `/app` (`PanelScreens::MENU_SEARCH_PANELS`). En `/colaboradores` no, porque su menú son tres
  entradas; el colaborador sí tiene los enlaces a pantallas en su chat.
- Mientras hay texto se esconden los grupos del menú y se ve la lista de resultados (pantalla y su grupo). Primero las
  que coinciden por nombre; después las que solo coinciden por el grupo. **Intro** abre la marcada, ↑ ↓ la cambian,
  **Esc** borra.
- Menú plegado (ordenador): solo se ve una lupa; al pulsarla se despliega el menú con el cursor en el campo. En el
  móvil el campo está dentro del menú desplegable; letra de 16 px para que iOS no haga zoom.

## «Preguntar a CLARTO»: bloque **Pantallas**

- `ManualChat` guarda la lista al montarse (`#[Locked] public array $screens`): en la petición de la página, con el
  idioma y los grupos del menú ya aplicados. Las peticiones de Livewire no pasan por el middleware que traduce el
  menú, por eso no se recalcula al preguntar. Al ser `Locked`, el navegador no puede añadir pantallas.
- `PanelScreens::search()` da como mucho 2 pantallas: gana la que la pregunta nombra entera, luego la de nombre más
  corto; las que quedan lejos de la mejor no salen. Sin pantalla si la pregunta no nombra ninguna.
- Cada pantalla lleva **Verlo en el manual** (`PanelScreens::manualAnchor()`): el apartado titulado como la pantalla
  o el mejor cuyo título la nombra sin nombrar otra pantalla (Inmuebles → «2. Dar de alta un inmueble», no
  «Importación de inmuebles de colaboradores»). Si el apartado está oculto (módulo apagado), no hay enlace.
- El colaborador recibe pantallas de `/colaboradores` y apartados de su manual, nunca del interno.
- Al llegar la respuesta, el chat se coloca en su principio (antes bajaba al final y **Pantallas** quedaba fuera de
  vista). En el móvil, donde el chat ocupa toda la pantalla, seguir cualquiera de sus enlaces lo cierra, para que se
  vea la pantalla abierta.

## Comprobaciones (`clarto:colaboradores-prueba`, bloque «chat · …» y «menú · …»)

Enlace y apartado para «¿Cómo localizo a los colaboradores?»; pantallas solo del menú propio; lista bloqueada; sin
pantallas técnicas para quien no es superadministrador; un rol sin permiso de inventario no recibe Inmuebles (control:
con permiso, sí); otro equipo, solo su equipo; sin `/admin`, nada de `/admin`; el colaborador, solo su panel y su
manual; nada si se pregunta desde otro panel; sinónimos, mayúsculas y acentos; el campo se pinta en `/admin` y no en
`/colaboradores`.

Trampa de pruebas: el `NavigationManager` de Filament es *scoped* (uno por petición). En un comando que cambia de
panel o de usuario hay que llamar a `app()->forgetScopedInstances()` antes de construir el menú; si no, devuelve el
menú del panel anterior. En el servidor no pasa: cada petición tiene el suyo.
