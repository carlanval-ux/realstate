# API del catálogo por idioma (es · en · tr · va)

Contrato de `GET /api/v1/catalogo/inmuebles` (listado) y `GET /api/v1/catalogo/inmuebles/{referencia}` (ficha) para
la web clarto.es (`/`, `/en`, `/tr`, `/va`). `sitemap` y `fotos/{id}/{ancho}` no dependen del idioma.
Pruebas: `clarto:modulos-prueba`, apartado 4c. Ejemplos reales: [`catalogo-idiomas-ejemplos/`](catalogo-idiomas-ejemplos/).

## Qué idioma se devuelve

1. `?idioma=es|en|tr|va` (sin distinguir mayúsculas). Valenciano es `va`, el mismo código que usa el panel
   (`PropertyText::LOCALES`, `lang/va/`).
2. Sin `idioma`, la cabecera `Accept-Language`: `en-GB` → `en`, `tr-TR` → `tr`, `ca`, `ca-ES` y `ca-ES-valencia` → `va`.
3. Si no, castellano.

Un `idioma` no válido (`xx`, `fr`, vacío o repetido) da castellano directamente, sin mirar la cabecera. Sin `idioma`,
con un valor no válido o con `Accept-Language: *` (lo que manda hoy el `fetch` del servidor de la web), la respuesta
es **byte a byte la de antes**: comprobado sobre una copia de la base de datos con el código anterior y el nuevo.

La web debe mandar siempre `idioma`: la cabecera es solo un respaldo.

## Qué se traduce

Por campo: el texto aprobado del idioma pedido o, si falta, el castellano. Los borradores no se publican nunca.

| Dónde | Campos |
|---|---|
| Listado y ficha | `titulo`, `resumen`, `tipo_nombre`, `operacion_nombre`, `etiquetas[].nombre`, `foto.alt` |
| Solo ficha | `descripcion`, `seo.titulo`, `seo.descripcion`, `caracteristicas[].etiqueta`, `detalles[].titulo`, `detalles[].filas[].etiqueta` y `.valor`, `ubicacion_detalle.titulo`, `.comunidad_autonoma` y `.texto`, `galeria[].alt`, `planos[].alt` |
| Listado (`facetas`) | `operaciones[].nombre`, `tipos[].nombre`, `extras[].nombre`, `etiquetas[].nombre` |

- Títulos, descripciones, resumen, SEO y texto de la zona salen de `clarto_property_texts` (filas `aprobado`); el
  castellano de título y descripción está en el propio inmueble. Las etiquetas fijas salen de
  `lang/{es,en,tr,va}/catalogo.php`, con el castellano como respaldo.
- `alt` de las fotos: «Foto 3», el nombre que reciben todas las fotos, sale como «Photo 3», «Fotoğraf 3»… Un nombre
  escrito por el equipo se deja como está. Sin nombre, el título del anuncio en el idioma pedido.
- `caracteristicas[].valor` son cifras (`70 m²`, `3`, `E`): no se traducen y llevan el formato español (`1.234 m²`).

## Qué no cambia con el idioma

`referencia`, `slug` (canónico, en castellano), todas las claves técnicas (`tipo`, `operacion`, `estado`,
`etiquetas[].clave`, `extras`, `detalles[].grupo`, `filas[].clave` y `.codigo`), `precio`, `superficie_m2`,
`habitaciones`, `banos`, `ubicacion` (nombres propios y slugs), `coordenadas`, fechas y las URLs de las fotos
(`src`, `srcset`). La prueba compara estos campos en los cuatro idiomas.

## Idioma de la respuesta y de cada texto

| Campo | Dónde | Qué dice |
|---|---|---|
| `meta.idioma` | listado | idioma efectivo de la petición |
| `idioma` | cada tarjeta y la ficha | idioma efectivo de la petición (tras el respaldo de cabecera y valor no válido) |
| `idiomas_textos` | tarjeta y ficha | idioma real de `titulo` y `resumen` (`es` cuando ese campo cae al castellano) |
| `traduccion_completa` | tarjeta y ficha | título y descripción están en el idioma pedido |
| `idiomas_completos` | ficha | idiomas con traducción real (título y descripción) de ese inmueble; `es` siempre que tenga los dos |

Lo que el encargo llamaba `idiomas_disponibles` es `idiomas_completos`, que ya existía: no se añade otra clave para
que la respuesta en castellano no cambie. La web puede usarlo para los `hreflang` y el selector de idioma, y
`traduccion_completa` para avisar de que el texto aún está en castellano.

## Opciones de los filtros

Van en `facetas` del listado, ya traducidas (`?idioma=…`). No hay endpoint aparte. Solo salen las opciones con algún
inmueble publicado (`total > 0`). `municipios` y `zonas` son nombres propios y no se traducen.

En la ficha, `extras` es la lista de claves (`["garaje", "calefaccion"]`), como hasta ahora; los nombres traducidos
están en `facetas.extras` del listado.

## Caché

El panel no guarda en caché las respuestas JSON del catálogo (Laravel responde `Cache-Control: no-cache, private`).
Las fotos sí se cachean (5 minutos), pero no dependen del idioma. Si la web cachea, la clave debe ser la URL con
`idioma`.

## Ejemplos

En `catalogo-idiomas-ejemplos/`, sacados ejecutando el controlador sobre una copia de la base de datos del panel
(03/12/2026):

- `CL2-2600012` (plaza de garaje): traducción completa en los cuatro idiomas.
- `CL2-2600001` (piso): traducción incompleta, **simulada en la copia** porque todos los inmuebles publicados tienen
  ya los cuatro idiomas: sin turco y con el inglés sin descripción ni resumen. En `en` sale el título en inglés y la
  descripción en castellano; en `tr`, los textos en castellano con las etiquetas en turco.
- `listado-{es,en,tr,va}.json`: `meta` y `facetas` completas, y en `data` solo estos dos inmuebles.

Las URLs firmadas de las fotos son las del panel real y caducan cuando el inmueble deja de publicarse.
