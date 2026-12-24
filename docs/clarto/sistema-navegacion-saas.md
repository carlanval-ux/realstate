# Corporate SaaS Navigation System v1.0

Patrón de menú lateral para las aplicaciones de gestión del grupo (Liberu, Gestoría, Tarmio, Dealer, Bitstream, Helpdesk,
MantenimientoRed y otras). Nace del rediseño del menú de Liberu (24/12/2026), que es su primera implementación y la única
hasta ahora: en los demás proyectos no se ha tocado nada.

Cómo está hecho en Liberu: [navegacion.md](navegacion.md). Qué había y qué ha cambiado:
[navegacion-rediseno.md](navegacion-rediseno.md).

## 1. Principios

1. **El menú responde a «qué quiero hacer», no a qué módulo lo programó.** Los grupos son áreas de trabajo del cliente.
2. **Reorganizar no es quitar.** Cada pantalla que existía conserva su dirección, su permiso y un sitio en el menú.
3. **El menú no da ni quita acceso.** Lo que oculta ya lo rechaza el servidor. Ocultar una entrada no es seguridad.
4. **Nada vacío ni simulado.** Una función que no existe no aparece, tampoco como «próximamente».
5. **Lo diario arriba, la administración abajo.**
6. **Una entrada nueva sin sitio asignado se ve igual**, en su grupo de origen. Nunca se pierde en silencio.

## 2. Estructura

| Zona | Contenido | Comportamiento |
|---|---|---|
| Cabecera | Empresa activa, buscador, estrella de favorito | Siempre visible |
| Centro: «Espacio de trabajo» | Favoritos y grupos de trabajo | Es lo único que se desplaza, y solo si no cabe |
| Abajo: «Administración» | Organización, Configuración, Administración técnica | Apoyada en el borde inferior si hay sitio; si no, sigue al centro |

* Dos niveles: **grupo → pantalla**. No hay un tercero.
* De 7 a 9 grupos de trabajo y de 2 a 3 de administración.
* Un nombre que solo se entendía dentro de su grupo antiguo («Manuales» en «Valoraciones») pasa a decirse entero.
* Un solo desplazamiento. Sin barra doble y sin entradas inalcanzables con ningún tamaño ni ampliación.

## 3. Medidas

| Elemento | Ordenador | Móvil y tableta estrecha |
|---|---|---|
| Ancho desplegado | 240–260 px (260) | 296 px, sobre la página |
| Ancho plegado | 56–64 px (64) | No se pliega: se abre y se cierra |
| Fila de grupo | 36–40 px (36) | 44 px |
| Fila de pantalla | 32–36 px (32) | 40 px |
| Iconos | 16–18 px (18) | 18 px |
| Letra | 13–14 px (13) | 14 px; el buscador, 16 px para que iOS no amplíe |
| Espacio entre bloques | 8–12 px | 8–12 px |

Entre paréntesis, lo que usa Liberu. Los colores salen del tema de cada aplicación, nunca fijos, con versión clara y oscura.

## 4. Comportamiento

* **Acordeón.** Un grupo abierto cada vez. Al llegar a una pantalla, su grupo sale abierto y ella marcada.
* **Plegado.** Una columna de iconos. El nombre sale al pasar el ratón y la lista del grupo, al pulsar.
* **Buscador.** Filtra las entradas que esa persona puede abrir, sin acentos ni mayúsculas y con sinónimos. Trabaja en el
  navegador, sin peticiones. Intro abre, ↑ ↓ eligen, Esc borra.
* **Favoritos.** La estrella guarda la pantalla actual. Máximo 12. Si se pierde el permiso, el favorito deja de verse.
* **Memoria.** Los favoritos y el plegado se guardan **por persona en el servidor** y le siguen a cualquier dispositivo.
* **Teclado.** Tab entra, ↑ ↓ recorren, Intro abre. Foco siempre visible.
* **Accesibilidad.** `aria-current="page"` en la pantalla actual, `aria-expanded` en grupos y buscador, `aria-pressed` en la
  estrella, nombre accesible en todo botón de solo icono, contraste AA.
* **Idiomas.** Los nombres de grupos y pantallas se traducen a todos los idiomas de la aplicación y caben enteros en todos.

## 5. Contrato para implementarlo

Cada aplicación aporta:

1. **Un mapa** grupo → pantallas, en un solo sitio del código, con el orden.
2. **Las reglas de permiso que ya tiene**, preguntadas por el menú. Ninguna nueva.
3. **Las preferencias por persona**: `favoritos` (lista validada en el servidor) y `plegado` (sí, no o sin elegir).
4. **Los textos** en todos sus idiomas.
5. **Las pruebas** del apartado 6.

La tecnología es libre. No hay paquete compartido: se copia el patrón. Tendrá sentido crearlo cuando una segunda
aplicación con el mismo panel lo use.

## 6. Pruebas obligatorias

* Por cada perfil: **el menú nuevo tiene exactamente las entradas del antiguo que esa persona puede abrir**.
* Las rutas de antes siguen todas y con la misma protección.
* Toda entrada tiene grupo; ninguna sale dos veces; la administración va al final.
* Un perfil sin permisos no ve administración, y el servidor le rechaza la dirección escrita a mano.
* Las preferencias de una persona no cambian las de otra; los datos no válidos se rechazan.
* Visual: 1920×1080, 1440×900, 1366×768, 1280×720, 1024×768, 768×1024, 390×844 y 360×800, al 100, 125 y 150 %; claro y
  oscuro; plegado y desplegado; todos los idiomas. Se mide que nada desborde, que ningún nombre se corte y que la última
  entrada se alcance.

## 7. La documentación forma parte del cambio

Requisito del propietario (24/12/2026), para este sistema y para **toda la metodología de desarrollo de UX del grupo**. Un
cambio de navegación o de interfaz no está terminado hasta que, **en la misma versión**:

1. Los manuales de usuario, administración y agentes describen la interfaz nueva, en todos los idiomas.
2. La guía de inicio, la ayuda, las preguntas frecuentes y los tutoriales que nombran una pantalla dan su ruta nueva.
3. Las capturas son de la versión final, con datos ficticios.
4. El manual explica el menú plegado, el buscador y los favoritos, y trae una tabla «¿Dónde está ahora?».
5. La documentación técnica, la especificación funcional y la del sistema visual están al día.
6. Solo se documenta lo comprobado. No se inventan funciones ni se describe lo que no se ha visto funcionar.

## 8. Versiones

| Versión | Fecha | Cambio |
|---|---|---|
| 1.0 | 24/12/2026 | Primera versión, implementada en Liberu |
