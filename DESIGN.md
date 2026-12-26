# Diseño y revisión de interfaz

## Convenciones de este proyecto

- Seguir `docs/THEME_VISUAL_OVERVIEW.md` y `docs/THEME_QUICK_REFERENCE.md`. Mantener separados los estilos públicos de los de administración.
- En el tema por defecto, reutilizar los tokens de `themes/real-estate-default/resources/css/app.css`, incluidas sus variantes clara/oscura; no extender cambios a otros temas por defecto. Los estilos de Filament siguen su propio archivo `resources/css/filament/theme.css`.
- Probar las rutas del tema afectadas, los estados de filtro, tarjetas y formularios según la tarea. Utilizar las pruebas y configuración del tema; `themes/real-estate-default/.github/workflows/visual.yml` describe pasos de prueba visual y accesibilidad, sin asumir que un workflow anidado se ejecute en el repositorio raíz.


## Requisitos para cambios de interfaz

- Objetivo de accesibilidad: WCAG 2.2 AA en web. Contraste de texto normal 4,5:1 y grande 3:1; contrastes no textuales exigidos por el criterio 1.4.11, 3:1. Verificar los estados y colores realmente renderizados, según las excepciones del estándar. No utilizar el color como único indicador.
- Los objetivos de puntero en web deben satisfacer WCAG 2.2 2.5.8 (24 × 24 CSS px o excepciones documentadas); procurar 44 × 44 CSS px para controles frecuentes, sin agrandar necesariamente el símbolo. Para interfaz nativa, usar las unidades y recomendaciones de la plataforma, no igualar dp, pt y píxeles CSS.
- Navegación con teclado, nombre accesible, foco distinguible y no oculto, etiquetas de formularios y errores legibles; mantener contenido y función al aumentar texto, cambiar orientación o reducir ancho. Aplicar reflow web a 320 CSS px, con las excepciones del estándar; respetar la preferencia de movimiento reducido.
- Antes de modificar UI, identificar los componentes y tokens existentes. Conservar su función, consistencia y jerarquía. No introducir frameworks, paletas o escalas alternativas sin una necesidad comprobada.
- Probar con información ficticia y entorno de desarrollo; no incluir credenciales, información personal ni datos reales en capturas o informes.

## Recomendaciones de composición

- Agrupar elementos relacionados mediante espacios coherentes; utilizar separaciones mayores entre secciones que dentro de una sección. Alinear contenido, tratar títulos y acciones según importancia y ajustar densidad a la tarea.
- Utilizar variables semánticas para tipografía, color, radios y separaciones; conservar la escala actual en vez de dispersar números arbitrarios.
- Adaptar la composición al espacio disponible, cambiando columnas y navegación donde haga falta, sin perder contenido ni acciones. Una cuadrícula de 24 unidades es una posibilidad para repartir proporciones, no una exigencia de tecnología o biblioteca.

## Revisión del cambio de interfaz

1. Leer las reglas y fuentes del proyecto antes de implementar. Comprobar los casos relevantes con sus pruebas existentes y el navegador o emulador de desarrollo.
2. Inspeccionar rutas y estados normal, vacío, carga y error según proceda; probar anchos móvil, tableta y escritorio (en web, por ejemplo, 320, 390, 768 y 1440 CSS px); verificar teclado, foco, contraste y controles. Anotar excepciones.
3. Corregir los problemas del cambio y ejecutar las comprobaciones pertinentes de nuevo. Adjuntar evidencia reproducible (commit, ruta, tamaño, resultado y capturas no sensibles). Distinguir revisión de código, prueba automatizada y comprobación real en navegador o dispositivo; declarar los casos no ejecutados.

## Fuentes públicas de referencia

- [Apple Human Interface Guidelines — Buttons](https://developer.apple.com/design/human-interface-guidelines/buttons)
- [Android — Adapt layouts](https://developer.android.com/design/ui/mobile/guides/layout-and-content/adapt-layout)
- [Microsoft Fluent 2 — Layout](https://fluent2.microsoft.design/layout)
- [IBM Carbon — Spacing](https://www.carbondesignsystem.com/building-blocks/foundations/spacing/overview)
- [W3C — WCAG 2.2](https://www.w3.org/TR/WCAG22/), [contrast minimum](https://www.w3.org/WAI/WCAG22/Understanding/contrast-minimum), [target size minimum](https://www.w3.org/WAI/WCAG22/Understanding/target-size-minimum), [reflow](https://www.w3.org/WAI/WCAG22/Understanding/reflow)
- [Atlassian — Spacing](https://atlassian.design/foundations/spacing)
- [Ant Design — Grid](https://ant.design/components/grid/)

WCAG define los requisitos AA aplicables; las guías de sistemas de diseño son criterios de referencia y no sustituyen las convenciones del proyecto. Este documento no certifica conformidad.

## Complemento local opcional

Si existe `DESIGN.local.md`, léelo antes de crear, modificar o auditar interfaces, además de este contrato. Conserva las reglas del proyecto y no publiques complementos locales privados ni sus evidencias.
