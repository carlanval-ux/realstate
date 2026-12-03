# Identidad corporativa v2.0 en el panel («Lo complejo, claro»)

Aplicación al panel (Liberu, `panel.clarto.es`) de la identidad CLARTO v2.0 que entregó el propietario el 30/11/2026
(paquete `CLARTO-Evolucion-Identidad-v2.0`, manual reducido y ampliado). La web `clarto.es` se publica aparte (Lovable)
y no está aquí.

## Decisiones

- **Isotipo principal: el de la aguja naranja** (L03 «01 principal», plumín verde #108474 y aguja #EF6500), como pidió
  el propietario. Sobre fondo oscuro, la variante «06 negativa con aguja naranja». Los PNG de `04-Favicon-Iconos` del
  paquete y su `favicon.svg` usan la variante verde/azul **sin** aguja naranja, así que el favicon y los iconos se han
  generado desde el L03 principal (mismos vectores, sin redibujar).
- **Logotipo del panel: L05 CLARTO SOLUTIONS horizontal** (el manual pone CLARTO SOLUTIONS en cabeceras web). Se usa el
  SVG del paquete tal cual, recortando solo el área de respeto del `viewBox` (el panel ya deja su margen). En la
  cabecera mide 2,5rem de alto (unos 170 px de ancho, por encima del mínimo digital de 110 px del manual) y en las
  pantallas de acceso 3,75rem, para que «SOLUTIONS» se lea.
- **Colores**: verde #108474 = `primary` de Filament y azul #117D9B = `info`. El naranja **no** entra en la paleta de
  Filament: solo la aguja del logotipo y acentos pequeños (la etiqueta bajo el logotipo en el acceso, filetes cortos,
  viñetas y el botón de llamada a la acción de los informes). Avisos (`warning`) y errores siguen con sus colores
  de Filament: son estados, no marca.
- Los botones salen exactamente en #108474 con texto blanco. Para eso el tono 500 de la paleta es algo más oscuro que
  el de Filament (L 0,60): con el estándar, la comprobación de contraste de Filament elige el tono 400 claro con texto
  oscuro.
- **Modo oscuro**: logotipo negativo (blanco con aguja naranja) y etiqueta en naranja claro (#FFB188).
- **No hay un mecanismo de «marca blanca» de logotipos** en el panel: lo que se llama así en `app/` es la limpieza de
  los textos importados de colaboradores (ver [importacion-colaboradores.md](importacion-colaboradores.md)). En su
  lugar hay un único sitio para la marca (abajo).

## Dónde está

| Pieza | Fichero |
|---|---|
| Colores, rutas de los logotipos, paletas, enlaces de favicon/manifiesto, dibujo vectorial en PDF | `app/Support/Brand.php` |
| Plugin de Filament (logotipo claro/oscuro, favicon, iconos, fuente DM Sans, colores) | `app/Filament/ClartoBrand.php`, registrado en `/admin`, `/app` y `/colaboradores` |
| Logotipos e isotipos (SVG) y PNG para correo | `public/brand/` |
| Favicon (`favicon.svg`, `favicon.ico` 16/32/48, `favicon-32.png`), `apple-touch-icon.png`, iconos 192/512, `site.webmanifest` | `public/` |
| Tema de los correos de aviso de Laravel (colores) y cabecera con logotipo | `resources/views/vendor/mail/html/` |
| Pie de correo por defecto y datos de empresa | `App\InboundMail\MailSignature::defaultHtml`, `config/clarto.php` (`pie_correo`) |

**Si cambia el logotipo**: se sustituyen los SVG de `public/brand/` (mismos nombres) y se regeneran los PNG
(`clarto-solutions-correo.png`, `clarto-solutions-negativo-correo.png`, iconos y favicon). Los PDF leen los SVG en
tiempo real: solo aceptan rutas `M L C Z` absolutas con relleno par-impar, como las del paquete; otro SVG da error en
vez de dibujarse mal.

**Despliegue**: el Dockerfile de pwb (`deploy/clarto-staging/liberu/Dockerfile`) copiaba los logotipos v1 encima de
`public/favicon.svg` y `public/favicon-32.png`; la rama de pwb `feat/identidad-v2-panel` quita esas líneas. Hay que
desplegar las dos cosas juntas. El cambio toca `modules/real-estate-application` (proveedores de los paneles `/admin` y
`/app`), así que hay que **regenerar el parche de módulos** de pwb (`clarto-identity.patch`).

## Qué cambia

- **Paneles** `/admin`, `/app` y `/colaboradores`: logotipo en cabecera y acceso (claro y oscuro), favicon, icono de
  iPhone/Android y manifiesto, colores. También las pantallas de invitado de Jetstream (`/forgot-password`…), que
  seguían con el pictograma de una casa.
- **PDF**:
  - Informes de valoración (los tres formatos): logotipo vectorial en las bandas, verde abisal #094D43 en lugar del
    petróleo, naranja solo en filetes y viñetas, gráficos del intervalo en azul, iconos de datos en verde.
  - Contratos generados en el panel (acuerdo de colaboración y vistas previas de firma) e informe semanal
    (`App\Signing\SimplePdf`): cabecera con el logotipo y un filete verde con arranque naranja, títulos en verde y
    texto en azul marino. Sigue siendo determinista (mismos bytes y hash para el mismo texto) y las etiquetas de
    DocuSeal no cambian. No es la maquetación completa de la plantilla del acuerdo; ver
    [formularios-firma.md](formularios-firma.md).
- **Correos**: avisos de Laravel (invitaciones, restablecer contraseña, documentación de empresa…) con logotipo y
  botón verde; correo de la valoración con la paleta v2.0 y el logotipo negativo; páginas públicas del informe y de
  solicitudes con la paleta v2.0.
- **Pie de correo** (Correo entrante): ver [correo-entrante.md](correo-entrante.md). El nuevo pie por defecto mantiene
  el texto de empresa guardado el 30/11/2026 y lo ordena como la firma del manual (nombre, CLARTO SOLUTIONS, lema,
  actividad, «T. · E. · web», oficinas y aviso). Sin logotipo ni colores: el editor del panel y el saneado de HTML no
  admiten estilos ni imágenes externas, y `tel:` no es un esquema permitido. **Los pies ya guardados no cambian.**
  Para pasarlos al nuevo (decisión del propietario):

  ```
  php artisan clarto:pie-correo-v2 --equipo=1            # lista quién cambiaría
  php artisan clarto:pie-correo-v2 --equipo=1 --aplicar  # los sustituye
  ```

  En staging, el 30/11/2026, los 6 pies del equipo 1 cambiarían (se añade el nombre de cada persona arriba y
  «Tel.» pasa a «T.»).

## Pendiente o fuera de alcance

- La web `clarto.es` y el catálogo de pwb (`inmuebles.clarto.es`, en pausa) siguen con sus logotipos.
- Textos de Filament y de Laravel que tratan de usted («Entre a su cuenta», «Si tiene problemas…»): no son de esta
  tarea.
- Tarjetas, hoja A4 y carpeta del paquete (`06-Papeleria`) no tienen equivalente en el panel.

## Informe de valoración con la imagen de clarto.es (diciembre 2026)

El informe de valoración (los tres formatos), el correo y la página pública del enlace dejan las bandas verde oscuro, el
logotipo «CLARTO SOLUTIONS» y la letra con serifa, y toman el aspecto de la web: fondo claro, logotipo horizontal en color
(`public/brand/clarto-horizontal.svg`, el de `public/brand/v2/` de la web con el área de respeto recortada; PNG para
correo al lado), Manrope y DM Sans, titulares verdes, acentos naranjas, esquinas redondeadas, intervalo destacado en una
banda verde oscuro y un pie con «Teléfono · WhatsApp · Email» una vez por página. Cabecera y pie compartidos:
`app/Valuations/ReportChrome.php`. El panel, los contratos y el informe semanal siguen con el logotipo L05.

Texto sobre naranja: solo blanco grande y en negrita (el botón de la invitación). Muestra con datos inventados:
[docs/qa/valoraciones-pdf](../qa/valoraciones-pdf/README.md). Cálculo, avisos legales, textos comerciales y contrato
de `POST /solicitudes` no cambian.
