# Documentación de la empresa (gestor documental interno)

Archivo de la documentación oficial **propia** de CLARTO en **carpetas y subcarpetas** (contratos con proveedores,
fiscal, escrituras, poderes, contratos de colaboración, identidad de socios…), solo para los **responsables** de la
empresa, con **aprobación por votos** de los que lo necesiten. Cada ficha es un **expediente**: un **texto**, un
**enlace** y/o varios archivos (PDF, imagen, Word, Excel u OpenDocument) con descripción —**al menos una de las tres
cosas**— y un **hilo de anotaciones**. La **caducidad** solo existe en las carpetas que la piden. Menú **Organización → Documentación de la empresa**, solo en el panel `/admin`
(rutas `…/documentacion-empresa` y `…/documentacion-carpetas`). No toca `modules/` ni `themes/`.

En la interfaz se llama **expediente** (en: *case file*; tr: *dosya*, y sus archivos *belge*). En el código, las clases
y tablas siguen llamándose `CompanyDocument*`.

## Cómo está hecho

| Pieza | Dónde |
|---|---|
| Tablas `clarto_company_document_folders` (árbol por empresa con `parent_id`), `clarto_company_documents` (carpeta, título, persona o entidad, fecha, caducidad, archivos JSON con descripción, estado, regla y aprobaciones necesarias, gestor…), `clarto_company_document_votes` (decisión a favor / con condiciones / en contra + comentario o condiciones, uno por persona) y `clarto_company_document_logs` (ver/descargar) | `database/migrations/2026_12_10_000001_*` |
| Tabla `clarto_company_document_annotations` (expediente, autor, texto, adjunto JSON, fecha; sin `updated_at`). Convierte las antiguas notas en la primera anotación y elimina la columna `notes` | `database/migrations/2026_12_11_000001_*` |
| Estado nulo → `disponible` (solo datos; la vuelta atrás lo devuelve a nulo) | `database/migrations/2026_12_12_000001_*` |
| Columna `explanation` (texto, opcional) en `clarto_company_documents` | `database/migrations/2026_12_13_000001_*` |
| Columna `approval_rule` (`numero` por defecto / `mayoria`) en `clarto_company_documents` | `database/migrations/2026_12_14_000001_*` |
| Columna `decision` (`favor` / `condiciones` / `contra`) en `clarto_company_document_votes`, que sustituye a `approved` (verdadero → `favor`, falso → `contra`) | `database/migrations/2026_12_15_000001_*` |
| Columnas `link` (enlace http/https, opcional) en `clarto_company_documents` y `asks_expiry` (verdadero por defecto) en `clarto_company_document_folders`; datos: las carpetas de marca dejan de pedir caducidad y los expedientes de carpetas sin caducidad pierden la fecha (idempotente, no borra nada) | `database/migrations/2026_12_22_000001_*` |
| Reglas: acceso, alta/edición con comprobación de archivos y descripciones, límite de 20, caducidad, anotar, «Disponible» por defecto, aprobación decidida en el alta, pedir aprobación, votar (tres opciones), recuento, umbral, rechazo automático, cerrar como aprobado / aprobado con condiciones / firmado | `App\Documents\CompanyDocument` |
| Anotaciones: borrar solo su autor y en 15 minutos; al borrarla se borra el adjunto | `App\Documents\CompanyDocumentAnnotation` |
| Carpetas: iniciales, rutas, ruta de arriba abajo (`trail`), renombrar comprobando acceso (`rename`), subcarpetas, sin ciclos, sin borrar con contenido | `App\Documents\CompanyDocumentFolder` |
| Avisos (campana + correo) en el idioma de cada destinatario | `App\Documents\CompanyDocumentNotice` |
| Votos y registro de accesos | `App\Documents\CompanyDocumentVote`, `App\Documents\CompanyDocumentLog` |
| Política (documentos y carpetas): solo responsables | `App\Policies\CompanyDocumentPolicy` |
| Lista en dos pestañas: «Carpetas» (ruta, subcarpetas y expedientes de la carpeta abierta, `?carpeta=`, búsqueda y filtros recursivos, «Nueva carpeta», «Renombrar carpeta») y «Aprobaciones» (lo que pidió aprobación, con recuento). Búsqueda en título, persona, explicación y anotaciones; filtros carpeta con subcarpetas, estado, caducidad; marcas de caducidad; estado con recuento + «Nuevo expediente» (con la carpeta abierta) + «Organizar carpetas». Formulario con una subida múltiple (`filesField`) y, al editar, una fila por archivo existente (`fileItems` / `fromForm`) y, solo en el alta, «¿Requiere aprobación?» + «Regla» + «Aprobaciones necesarias» (`approvalFields`, también en «Pedir aprobación») | `App\Filament\Resources\CompanyDocumentResource` + `Pages\ManageCompanyDocuments` |
| Ficha (explicación arriba, datos, archivos por descripción con Ver/Descargar — Word, Excel y OpenDocument solo Descargar —, anotaciones con su botón «Borrar», aprobación con el recuento, las condiciones juntas con su autor y quién respondió qué, registro de accesos) + «Pedir aprobación», «Responder», «Cerrar aprobación», «Añadir anotación», Editar, Borrar | `Pages\ViewCompanyDocument` |
| Carpetas (crear, renombrar, mover; borrar solo vacías) | `App\Filament\Resources\CompanyDocumentFolderResource` (fuera del menú; botón «Organizar carpetas») |
| Archivos y adjuntos de anotaciones (y su vista para el visor, `…/vista`) | rutas `clarto.documentacion.archivo`, `clarto.documentacion.anotacion` y sus `.vista` (`routes/clarto-documentacion.php`, `CompanyDocumentFileController`) |
| Registro sin tocar módulos, aviso diario de caducidad, comando de prueba | `App\Providers\ClartoCompanyDocumentsServiceProvider` (desde `ClartoServiceProvider::register()`) |
| Textos es/en/tr | `lang/{es,en,tr}/documentacion.php` |

## Quién tiene acceso (decisión del propietario)

Solo los **responsables** de la empresa, con los roles que ya existen en el panel (no hay permiso asignable):

- rol Spatie **`admin`** o **`super_admin`** en ese equipo (`model_has_roles.team_id`);
- el **titular** (owner) de la empresa: propietario Jetstream del equipo (`teams.user_id`). En el panel no existe un rol
  «owner»; los roles del equipo son `super_admin`, `admin`, `staff` y los de cliente;
- los superadministradores (`super_admin` en cualquier equipo), coherente con el `Gate::before` de Shield.

Además tiene que ser personal del panel (`hasAdminAccess`), no colaborador y no estar desactivado. Es la regla de
`ImprovementRequest::isTeamAdmin`. Todos los responsables pueden crear, editar, pedir aprobación, cerrarla y borrar. El
rol `staff` y los colaboradores no ven el menú; lista, ficha y carpetas dan 403 y los archivos 404. Otra empresa nunca
ve nada. Fuera de la búsqueda global.

## Carpetas

- Árbol por empresa (`parent_id`). La primera vez que un responsable abre la lista o las carpetas se crean siete carpetas
  que se pueden renombrar: Contratos con proveedores, Documentación fiscal, Documentación de la empresa, Contratos de
  colaboración, Escrituras, Poderes y Documentos de identidad de socios.
- Se crean, renombran y mueven («Dentro de»). Una carpeta no puede ir dentro de sí misma ni de una subcarpeta suya, ni
  dentro de una carpeta de otra empresa. Una carpeta con subcarpetas o documentos **no se borra**: el borrado se
  bloquea en el modelo (`deleting` devuelve `false`) y no hay cascada.
- Cada documento está en una carpeta; se mueve editándolo. El filtro de carpeta incluye sus subcarpetas.

### Caducidad por carpeta (petición del propietario, 30/11/2026: «he subido en marca la identidad de marca y pone fecha de caducidad, lo cual tampoco procede»)

- Antes, el campo «Caducidad» salía **siempre** (opcional) en el formulario, la ficha y la lista, fuera cual fuera la
  carpeta. El propietario subió su identidad de marca (expediente «MARCA», carpeta «IDENTIDAD COORPORATIVA») con fecha
  de caducidad = fecha del expediente, y quedó marcado «caduca hoy» y, al día siguiente, «Caducado».
- Ahora cada carpeta tiene **«Sus expedientes caducan»** (`asks_expiry`, activado por defecto, como hasta ahora). Se
  cambia en «Organizar carpetas» (formulario de carpeta, columna «Caducidad» en la lista de carpetas) y al crear una
  con «Nueva carpeta». Una subcarpeta nueva toma el ajuste de su carpeta (`CompanyDocumentFolder::asksExpiryIn`); de
  primer nivel, activado.
- En una carpeta **sin caducidad**: el formulario no muestra «Caducidad» (aparece al elegir la carpeta,
  `CompanyDocumentResource::folderAsksExpiry`), `saveFor` guarda la fecha vacía aunque llegue una, la ficha no muestra
  el dato y, al navegar dentro de esa carpeta, la lista no tiene la columna. Sin fecha no hay marca ni aviso.
- **Desactivar** el ajuste en una carpeta quita la fecha (y el aviso pendiente) a sus expedientes (`saved` del
  modelo). No se borra ningún archivo ni dato del expediente. Las subcarpetas conservan su propio ajuste.
- **Corrección de lo ya subido**: la migración `2026_12_22_000001` desactiva la caducidad en las carpetas de marca
  (nombre con «Marca(s)», «Identidad corporativa» —también «coorporativa»— o «Imagen corporativa», sin importar
  mayúsculas ni acentos) y deja sin fecha los expedientes de las carpetas sin caducidad. Se puede repetir sin efecto.
  En la copia de staging del 30/11: carpeta 9 «IDENTIDAD COORPORATIVA» → sin caducidad; expediente 6 «MARCA» pierde
  la fecha 30/11/2026; sus dos PDF, su texto y su estado siguen igual.

### Las dos pestañas de la lista (petición del propietario)

«Falta un panel de navegación por carpeta… una con el listado de las cosas que son de aprobaciones y otra con un
navegador de carpetas tipo Google Drive, porque hay documentos de la empresa recurrentes». Son las pestañas nativas de
Filament (`getTabs()` en `Pages\ManageCompanyDocuments`), sobre la misma tabla:

- **Carpetas** (`?tab=carpetas`, la que se abre por defecto). Encima de la tabla, un componente `Html` del esquema de
  la página (`content()`) con la **ruta** *Inicio › Contratos › Colaboración* (`CompanyDocumentFolder::trail()`, cada
  tramo un enlace salvo el último) y las **subcarpetas** como tarjetas con su recuento. La tabla, filtrada por la
  pestaña (`scopeToFolder`), muestra solo los expedientes **de la carpeta abierta** (en Inicio, ninguno: todos están en
  una carpeta). No hace falta una vista Blade propia: la tabla no puede mezclar dos modelos, y las carpetas van en ese
  bloque.
- La carpeta abierta es `?carpeta=ID` (propiedad `#[Url]` `folderId`). Las carpetas y la ruta son **enlaces normales**
  (una página nueva cada vez): así la dirección se puede guardar o enviar, abrir en otra pestaña y volver con «atrás».
  Se probó primero con `#[Url(history: true)]` y `wire:click`, pero Livewire 4.4 deja de actualizar la URL tras la
  primera petición. Un id que no es de la empresa actual (o no existe) se queda en Inicio.
- **Buscador y filtros, recursivos**: con texto en el buscador o cualquier filtro activo, la tabla mira en la carpeta
  abierta y en **todas sus subcarpetas** (`withDescendantIds()`); desde Inicio, en todo el archivo. Las tarjetas pasan a
  ser las carpetas de debajo cuyo nombre contiene el texto, con su ruta completa, y un aviso dice dónde se busca.
- Botones solo en esta pestaña: **Nueva carpeta** (dentro de la abierta, `CompanyDocumentFolder::createFor`) y
  **Renombrar carpeta** (si hay una abierta, `CompanyDocumentFolder::rename`, que comprueba `CompanyDocument::canAccess`).
  **Nuevo expediente** sale con la carpeta abierta ya elegida (`default` del campo `folder_id`, y también el «Dentro de»
  de su «Nueva carpeta»), vía `folderForNewDocument()`. El botón que antes se llamaba «Carpetas» se llama ahora
  **Organizar carpetas** y lleva a la lista de carpetas de siempre (mover, borrar).
- **Aprobaciones** (`?tab=aprobaciones`): los expedientes con estado distinto de «Disponible» (pendientes, aprobados,
  aprobados con condiciones, firmados y rechazados), con el recuento de votos en la columna de estado, como antes. La
  pestaña lleva una insignia ámbar con el número de pendientes.
- Textos vacíos propios para Inicio, carpeta vacía, búsqueda sin resultados y «Aprobaciones» sin nada.
- Acceso: la misma política (lista 403 para `staff`; otra empresa y sin sesión no la reciben).

## Aprobación

Estados: **Disponible** (`disponible`), **Pendiente de aprobación** (`pendiente`), **Aprobado** (`aprobado`),
**Aprobado con condiciones** (`aprobado_condiciones`), **Firmado** (`firmado`) y **Rechazado** (`rechazado`). Sirve para cualquier documento, no depende de la carpeta, porque las carpetas se renombran (no
hay campo «tipo de documento»: lo indica la carpeta).

**Disponible** es el estado por defecto (`$attributes` del modelo): el expediente queda a disposición de los
responsables, sin aprobación y sin avisos. La migración `2026_12_12_000001_*` pasa a `disponible` los expedientes con
estado nulo (los de antes de este cambio); el resto conserva el suyo, y la columna no cambia.

Lista y filtro de estado distinguen los seis, con etiquetas de colores distintos: Disponible gris, Pendiente ámbar,
Aprobado azul, Aprobado con condiciones índigo (paleta propia, `Color::Indigo`, porque el panel no tiene un sexto color
con nombre), Firmado verde y Rechazado rojo. La ficha de un «Disponible» muestra su estado y explica que se puede pedir la aprobación;
el progreso, el gestor y las respuestas solo aparecen cuando ha habido aprobación.

0. **En el alta** («Nuevo expediente»), **¿Requiere aprobación?** (No por defecto). Con «Sí» aparece **Aprobaciones
   necesarias** con su **Regla** (ver «Regla de aprobación» abajo; con «Número de aprobaciones», de 1 al número de los
   demás responsables, por defecto todos). Al guardar se llama a
   `requestApproval` con quien lo sube como gestor: queda **Pendiente de aprobación** y salen los avisos de campana y
   correo, como en el paso 1. El número se comprueba antes de guardar nada (`saveFor`), así que un número fuera de
   rango no deja un expediente a medias ni consume los archivos subidos. Si quien lo sube es el **único responsable**
   (nadie más puede votar), la opción aparece desactivada con un texto que lo explica, y el servidor también lo
   rechaza. La pregunta solo está en el alta: al editar no aparece y, si llegara, se ignora.
1. **Pedir aprobación** (ficha; para un «Disponible», o para otra ronda tras cerrar la anterior o tras un rechazo):
   quien lo pide pasa a ser el **gestor** y fija las **aprobaciones necesarias** con la **Regla**: un número (de 1 al
   número de los demás responsables) o la **mayoría absoluta** de los que votan. Se borran los
   votos anteriores. Se avisa a **todos los demás responsables** (no al gestor) por campana y por correo.
2. **Responder**: cada responsable que no es el gestor elige **A favor**, **A favor con condiciones** (las condiciones
   son obligatorias, hasta 2.000 caracteres) o **En contra** (comentario opcional; «A favor» también admite uno).
   Puede cambiarlo mientras siga pendiente. Solo cuentan los votos de quien sigue siendo responsable. Los dos «a favor»
   cuentan como aprobación. Se guarda en `decision` (`favor` / `condiciones` / `contra`); las condiciones van en
   `comment`.
3. La lista y la ficha muestran el recuento («2 a favor · 1 con condiciones · 1 en contra · 1 sin votar (necesarias: 3)»,
   o con mayoría «… (necesarias: 3, mayoría absoluta de 5)») y quién respondió qué. Si hay votos con condiciones, la
   ficha las muestra todas juntas en **Condiciones**, cada una con su autor.
4. **Rechazo automático**: si tras un voto los votos en contra hacen imposible llegar a las necesarias
   (`en contra > votantes − approvals_required`, que vale igual para número y mayoría), el expediente pasa **solo** a
   **Rechazado**. Con 5 que votan y 3 necesarias, rechaza el 3.er voto en contra. El cambio se hace con un `UPDATE` que
   exige que siga pendiente, así que solo ocurre una vez aunque dos votos lleguen a la vez; entonces se avisa una vez
   al gestor y a todos los que votan (campana y correo). Un rechazado no admite votos ni se cierra: **Pedir aprobación**
   abre una ronda nueva y borra los votos.
5. Al alcanzar el umbral se avisa **una vez** al gestor, por campana y correo; si alguno de los votos es con
   condiciones, el aviso lo dice. El documento **no cambia solo**.
6. **Cerrar aprobación** (cualquier responsable, a mano, `closingStatuses`): desde pendiente, **Aprobado**, **Aprobado
   con condiciones** (solo si hay votos con condiciones) o **Firmado** subiendo la copia firmada (obligatoria; se añade
   a los archivos); desde aprobado o aprobado con condiciones, **Firmado**. Los votos se conservan. Un documento firmado
   no se vuelve a cerrar; para otra ronda se vuelve a **pedir aprobación**. Un «Disponible» no se cierra: primero hay
   que pedir la aprobación.

La migración `2026_12_15_000001_*` añade `decision` a los votos, convierte los que había (`approved` verdadero →
`favor`, falso → `contra`) y quita `approved`. La vuelta atrás repone `approved` (`favor` y `condiciones` → verdadero).

### Regla de aprobación

Columna `approval_rule` (migración `2026_12_14_000001_*`, valor por defecto `numero`, así que los expedientes de antes
quedan con número fijo):

- **Número de aprobaciones** (`numero`): el gestor elige cuántas, de 1 al número de los que votan (los demás
  responsables; el gestor no vota).
- **Mayoría absoluta** (`mayoria`): más de la mitad de los que votan, `floor(votantes / 2) + 1` (`CompanyDocument::majority`):
  5 → 3, 4 → 3, 3 → 2, 1 → 1. El formulario lo muestra junto a la opción («Mayoría absoluta: 3 de 5»). El número se
  calcula **al pedir la aprobación** y se guarda en `approvals_required`, así que el recuento, el aviso al gestor y el
  cierre funcionan igual que con un número fijo. Si después cambia el número de responsables, la cifra no se recalcula
  (el «de N» del progreso sí muestra los que votan ahora); para recalcularla, se vuelve a pedir la aprobación.

Una regla desconocida se rechaza en el servidor. Sin regla en los datos (formularios o llamadas antiguas) es `numero`.
Los avisos no cambian: dicen las aprobaciones necesarias y cuántos votan.

## Avisos (campana y correo)

`CompanyDocumentNotice` va por `database` (campana de Filament, ya activa en `/admin`) y `mail` (el correo saliente
configurado en el panel). Nunca GHL ni WhatsApp. Los textos se generan en el idioma de cada destinatario
(`User::preferredLocale`, es/en/tr; si no tiene, castellano).

| Aviso | A quién |
|---|---|
| Pendiente de aprobación (título, carpeta, quién lo pide, aprobaciones necesarias), al pedirla en la ficha o en el alta | todos los responsables menos el gestor |
| Expediente «Disponible» | nadie (no hay aviso) |
| Ya tiene las aprobaciones (dice si alguna es con condiciones, sin copiar su texto) | el gestor |
| Rechazado (votos en contra, votantes y aprobaciones necesarias), una vez por ronda | el gestor y todos los que votan |
| Caduca pronto / caducado (tarea diaria `clarto-documentacion-caducidad`, 08:00, una vez por documento; vuelve a avisar si cambia la fecha; nunca en carpetas sin caducidad, que no guardan fecha) | todos los responsables |

El correo lleva un botón a la ficha del panel, que exige iniciar sesión. Nunca lleva adjuntos ni el contenido del
documento.

## Archivos

- **Opcionales** (petición del propietario, 30/11/2026: «hay que subir documento obligatoriamente y no, a lo mejor
  quiero enviar un texto o un link»): un expediente se guarda con **un archivo, un texto o un enlace**; al menos uno
  de los tres (`CompanyDocument::saveFor`, también al editar: se puede quitar el último archivo si queda texto o
  enlace). Sin ninguno: «Añade al menos un archivo, un texto o un enlace.» bajo «Archivos» (los errores de `saveFor`
  se pegan a su campo del formulario con `CompanyDocumentResource::saveFromForm`).
- Un expediente sin archivos no tiene nada que ver ni descargar (visor y descarga dan 404), no muestra el apartado
  «Archivos» en la ficha y se aprueba, vota, cierra, anota, busca y avisa igual que los demás. «Firmado» sigue pidiendo
  la copia firmada.
- **Hasta 20 por expediente** (antes 10 por vez): se cuentan los que ya tiene más los nuevos, también al subir la
  copia firmada. Los adjuntos de las anotaciones no cuentan.
- **Subida múltiple**: en el alta, un solo campo «Archivos» (`filesField()`: `FileUpload` `multiple()`, el mismo de
  la copia firmada) donde se eligen o arrastran varios a la vez. Cada uno se guarda con su **nombre original**
  (`storeFileNamesIn('new_file_names')`) y la ficha lo muestra así. No se pide descripción al subir.
- **Al editar**: arriba, la lista de los archivos que ya tiene, una fila por archivo con su nombre original (repeater
  `items` solo en edición: índice + descripción; sin «añadir»). Borrar una fila quita el archivo. Debajo, el mismo
  campo múltiple, «Añadir archivos», no obligatorio.
- La **descripción** corta y opcional (≤ 200 caracteres; p. ej. «Anexo I») solo se escribe en las filas de los
  archivos existentes, al editar. Se guarda en el JSON `files` (`description`) y la ficha la muestra en lugar del
  nombre cuando la hay. Las descripciones que ya existían se conservan y se ven igual.
- Disco privado `local` (`storage/app/private`). Se suben a `gestor-documental/subidas/{usuario}` y al guardar se
  comprueban en el servidor: solo rutas de la carpeta de subida del propio usuario, tipo por **contenido**, ≤ 20 MB
  (`UploadPolicy` del módulo Files). Se mueven a `gestor-documental/{empresa}/{expediente}/{aleatorio}-{nombre}`.
- **Tipos admitidos** (`CompanyDocument::MIME_TYPES`): PDF, JPG, PNG, WebP, Word (`.doc`, `.docx`), Excel (`.xls`,
  `.xlsx`) y OpenDocument (`.odt`, `.ods`). El tipo lo da libmagic (`finfo->file()` sobre el archivo entero en el disco
  local), nunca la extensión. Los formatos que son un zip (`.docx`, `.xlsx`, `.odt`, `.ods`) se abren siempre con
  `ZipArchive`, también cuando libmagic dice `application/zip` u `octet-stream` (pasa según el orden de las entradas):
  Word = `[Content_Types].xml` + `word/document.xml`; Excel = `[Content_Types].xml` + `xl/workbook.xml`; OpenDocument
  = su entrada `mimetype`. Se rechazan los que traen **macros** (`word/vbaProject.bin`, `xl/vbaProject.bin`,
  `Basic/script-lc.xml`), cualquier otro zip y un texto con extensión `.docx`. Solo se lee el índice del zip y, como
  mucho, 100 bytes de `mimetype`: no se descomprime, ejecuta ni convierte nada. `.doc` y `.xls` (formato binario
  antiguo) se aceptan solo si libmagic los reconoce como Word / Excel; no se mira si llevan macros.
- En el navegador, el campo de subida admite esos tipos **y** sus extensiones (`.docx`…), con un mapa extensión →
  tipo para FilePond (`mimeTypeMap`), por si el sistema no da tipo a un `.docx`. La misma lista es la regla
  `mimetypes` que Filament aplica al guardar, y lleva también `application/zip`, porque libmagic puede ver un `.docx`
  como zip; quien decide es la comprobación anterior.
- Solo se sirven por `filament/clarto/documentacion/{expediente}/archivos/{índice}` (sesión + `throttle` + política
  `view`). La URL no lleva el nombre ni la ruta en disco. Sin acceso: 404. Cabeceras `nosniff`, `noindex`,
  `private, no-store`. Sin `?descargar` = `inline`; **Descargar** (`?descargar=1`) = `attachment`. **Word, Excel y
  OpenDocument originales se sirven siempre como `attachment`**, aunque se pida sin `?descargar`; en el registro
  cuentan como «ha descargado». Para verlos está el visor (abajo), que muestra su PDF convertido.

### Visor web (petición del propietario: «actualmente solo se pueden descargar, es incómodo»)

- **Ver**, en cada archivo de la ficha y en cada adjunto de las anotaciones, abre la página
  `…/documentacion-empresa/{expediente}/visor/archivo-{índice}` (o `anotacion-{id}`),
  `Pages\ViewCompanyDocumentFile`, con la misma política que la ficha. Lleva **Anterior** / **Siguiente** por los
  archivos del expediente y después los adjuntos de las anotaciones (`CompanyDocumentPreview::items`), **Descargar** (el
  original, por la ruta de siempre) y **Volver al expediente**.
- El contenido viene de dos rutas nuevas, `…/archivos/{índice}/vista` y `…/anotaciones/{id}/vista`
  (`clarto.documentacion.archivo.vista` y `clarto.documentacion.anotacion.vista`). Tienen el mismo control de acceso
  que la descarga (404 sin acceso), sirven `inline` y se registran como «ha visto». El PDF va en un `<iframe>` y la
  imagen en un `<img>`.
- El panel manda `X-Frame-Options: DENY` en todo (`SecurityHeaders`, que no pisa una cabecera ya puesta). Solo estas
  rutas mandan `X-Frame-Options: SAMEORIGIN` y `Content-Security-Policy: frame-ancestors 'self'`: el visor del propio
  panel puede enmarcarlas y nadie más. Comprobado en Chromium. Debajo del marco hay un enlace «Ábrelo en una pestaña
  nueva», para los móviles que no muestran PDF dentro de un marco.
- **Word, Excel y OpenDocument** se convierten a PDF **en este servidor** con LibreOffice headless
  (`CompanyDocumentPreview::pdfFor`). Nunca se usan visores de fuera, porque son escrituras, DNI y contratos.
  - Cada conversión usa un perfil desechable en un directorio temporal, sin diálogos y con 90 s de límite.
  - El archivo se copia con un nombre neutro (`documento.docx`), así que el nombre original no llega al comando.
  - En una conversión no se ejecutan macros, y los archivos con macros ya se rechazan al subirlos.
  - El PDF queda en caché en el disco privado, dentro de la carpeta del expediente: `gestor-documental/{empresa}/{expediente}/vistas/{sha1}.pdf`.
  - La caché se borra al quitar el archivo, al borrar la anotación o al borrar el expediente. Entra en las copias de
    seguridad igual que los originales.
  - El original de Word o Excel nunca se sirve `inline`.
- **Sin LibreOffice**, o si la conversión falla: «Vista previa no disponible», con el nombre y el botón de descarga. La
  ruta de vista da 404. Las conversiones se hacen al abrir el visor (la primera vez tarda unos 2 s) y después salen de
  la caché.
- **Imagen**: hace falta añadir LibreOffice al Dockerfile del despliegue (`pwb/deploy/clarto-staging/liberu/Dockerfile`,
  base `php:8.5-apache-trixie`):

  ```dockerfile
  RUN apt-get update \
   && apt-get install -y --no-install-recommends libreoffice-writer-nogui libreoffice-calc-nogui fonts-liberation2 fonts-dejavu-core \
   && rm -rf /var/lib/apt/lists/*
  ```

  Medido en `debian:trixie-slim`: 160 paquetes y **438 MB** más de imagen (232 MB de `/usr/lib/libreoffice`). Un
  `.docx` ficticio se convierte en ~2 s. El binario es `soffice`, que está en el PATH; se puede cambiar con
  `config('clarto.documentacion.soffice')`.
- La ruta propia del disco (`/storage/{ruta}`, `serve => true`) exige URL firmada: sin firma falla. El formulario no
  pone los archivos existentes en un `FileUpload` (sus filas solo tienen la descripción), así que Filament no genera
  URLs temporales que se saltarían el registro.
- Sin versiones: sustituir es añadir el nuevo y borrar la fila del antiguo, que se borra del disco. Al borrar el
  expediente se borran sus archivos, sus votos y sus anotaciones con sus adjuntos; el registro de accesos se conserva.

## Texto y enlace

- Campo **Texto** (antes «Explicación»; texto largo, ≤ 10 000 caracteres, `CompanyDocument::MAX_EXPLANATION`) en los
  formularios de alta y de edición: qué es el expediente y por qué se sube, o el propio contenido cuando no hay
  archivo. Columna `explanation`.
- Campo **Enlace** (columna `link`, ≤ 2048 caracteres, `CompanyDocument::MAX_LINK`): solo direcciones completas
  `http://` o `https://`. Se comprueba en el formulario (`url:http,https`) y otra vez en el servidor
  (`CompanyDocument::checkLink`: `FILTER_VALIDATE_URL` + esquema): `javascript:`, `ftp:`, sin esquema o demasiado
  largo se rechazan con «El enlace tiene que ser una dirección web completa que empiece por http:// o https://.». En
  la ficha se muestra completo, clicable, en pestaña nueva y con `rel="noopener noreferrer"` (el sitio no sabe de
  dónde se viene). El panel nunca abre ni descarga el enlace por su cuenta. El buscador también busca en él.
- En la **lista**, bajo el título de cada expediente, qué tiene: «2 archivos · Enlace (drive.google.com) · Texto»
  (`CompanyDocumentResource::contentSummary`), para que un expediente de solo enlace o solo texto se distinga.
- Se guarda sin los espacios del principio y del final. Más de 10 000 caracteres se rechaza también en el servidor.
- En la ficha va **la primera**, con sus saltos de línea (texto escapado, `white-space: pre-line`). Si está vacía, no
  aparece.
- El buscador de la lista también busca en ella.
- No sustituye a las anotaciones: la explicación se reescribe al editar; las anotaciones siguen siendo el hilo con
  fecha y autor. Las descripciones cortas de cada archivo no cambian.

## Anotaciones

- Hilo en la ficha, del más antiguo al más reciente. Cada anotación tiene fecha, autor, texto (≤ 5000 caracteres) y,
  si se quiere, **un** adjunto.
- Puede anotar **cualquier responsable**, también en expedientes aprobados o firmados. No se avisa a nadie por cada
  anotación.
- **No se editan.** Solo su autor puede borrarla, y solo en los **15 minutos** siguientes
  (`CompanyDocumentAnnotation::DELETE_MINUTES`). El botón **Borrar** solo aparece en ese caso. Al borrarla se borra
  también su adjunto del disco.
- El adjunto pasa por la misma comprobación que los archivos del expediente (tipo por contenido, también Word, Excel
  y OpenDocument, 20 MB, subida propia); los Word, Excel y OpenDocument también se sirven solo como descarga. Se guarda en el mismo disco privado, en `gestor-documental/{empresa}/{expediente}/anotaciones/`. Se sirve
  por el mismo controlador y la misma política en `filament/clarto/documentacion/{expediente}/anotaciones/{anotación}`,
  con 404 sin acceso, y cada acceso queda en el mismo registro.
- La búsqueda de la lista también busca en el texto de las anotaciones.

### Las notas de antes

La migración `2026_12_11_000001` convierte el campo `notes` de cada expediente existente en su **primera anotación**.
Autor: quien creó el expediente (`created_by`); fecha: su `created_at`. Las notas vacías o con solo espacios no crean
anotación. Después **elimina la columna `notes`** en la misma migración. En SQLite, la base de datos del panel, la
copia y el borrado van dentro de la transacción del migrador: si algo falla, las notas siguen donde estaban. La vuelta
atrás (`down`) recrea `notes` con el texto de todas las anotaciones, de la más antigua a la más reciente, y borra la
tabla. Los adjuntos de las anotaciones se quedan en el disco sin referencia.

El 24/11/2026 la base de datos real de staging tenía **0 expedientes**, así que allí la migración no convierte nada. La
batería la prueba con notas ficticias.

## Registro de accesos (RGPD)

Cada **Ver** y cada **Descargar**, sea de un archivo del expediente o del adjunto de una anotación, crea una fila con
usuario, acción, nombre del archivo, IP y fecha. La ficha muestra las 200 últimas. Las peticiones denegadas no se
registran.

## Aislamiento

Ningún otro código usa estos modelos: no llegan al asistente IA (solo indexa Procesos), Procesos, GHL, WhatsApp, la web
ni la API. La batería lo comprueba: los recursos solo están en el panel `admin`, ninguna ruta `api/*` los sirve, el
índice del asistente no los contiene, ningún archivo de `app/` fuera de los del gestor menciona `CompanyDocument` ni sus
tablas, y los avisos solo usan campana y correo.

## Copias de seguridad

`deploy/clarto-staging/scripts/backup.sh` (bundle PWB) copia el volumen `liberu_storage`, montado en `storage/app`.
Incluye `storage/app/private/gestor-documental`, y la base de datos (`VACUUM INTO`) incluye carpetas, votos y registro.
Ese script no está programado en el VPS: la política acordada es la copia diaria automática de OVH, que también cubre el
volumen. La copia contiene documentos de identidad sin cifrar aparte, así que hay que guardarla con el mismo cuidado.

## Prueba

```bash
php artisan clarto:gestor-documental-prueba
```

247 comprobaciones con empresas, usuarios y archivos ficticios, en una transacción que se deshace, con el disco privado
simulado y los avisos simulados (`Notification::fake`: no se envía nada).

- **Acceso**: administración, superadministración y titular sí; `staff`, otra empresa y sin sesión no; no existe permiso
  asignable.
- **Carpetas**: las 7 iniciales una sola vez; subcarpeta y renombrado con ruta; sin ciclos ni carpetas de otra empresa;
  mover un documento; filtro con subcarpetas; carpeta con contenido no se borra y la vacía sí.
- **Archivos al subir**: PDF + PNG por contenido en el disco privado; rechazados el binario con extensión `.pdf`, el
  archivo ajeno, la carpeta ajena y el alta sin archivo, texto ni enlace.
- **Caducidad**: marcas; aviso por campana y correo solo a responsables, sin repetir; tarea programada.
- **Sustituir archivo.**
- **Aprobación**:
  - el umbral fuera de rango se rechaza;
  - el aviso «pendiente» llega por los dos canales a todos los responsables menos al gestor, y no al `staff` ni a otra
    empresa;
  - el correo lleva título, carpeta, quién lo pide, aprobaciones y enlace, sin adjuntos;
  - no votan ni el gestor ni el `staff`;
  - recuento «1 a favor · 0 con condiciones · 0 en contra · 2 sin votar (necesarias: 2)», y «En contra» no suma (uno
    solo no rechaza);
  - al llegar al umbral se avisa una vez al gestor y el documento no avanza solo;
  - cambiar el voto (a «con condiciones» y vuelta) no repite el aviso;
  - «Firmado» exige la copia firmada; con umbral 1 se puede cerrar como «Aprobado».
- **Regla «Mayoría absoluta»** (empresa ficticia con titular y 5 administradores):
  - `majority` da 1, 2, 2, 3, 3, 4 para 1…6 votantes;
  - alta con mayoría y 5 que votan: regla guardada y 3 necesarias aunque llegue otro número; aviso «pendiente» a los 5;
  - con 2 «A favor» y 1 «En contra» no hay aviso; al llegar a 3, aviso único al gestor (campana y correo) y el
    expediente sigue pendiente; se cierra a mano;
  - lista y ficha muestran «… (necesarias: 3, mayoría absoluta de 5)»;
  - con 4 que votan (un administrador desactivado), «Pedir aprobación» real (Livewire): selector «Regla», número por
    defecto limitado a 1-4, «Mayoría absoluta: 3 de 4»; con mayoría desaparece el número y queda pendiente con 3;
  - el formulario de alta muestra la regla con «Sí» y oculta el número con la mayoría;
  - número fijo: 0 y 5 de 4 se rechazan, 4 se acepta; regla desconocida rechazada; sin regla, `numero`;
  - migración `down` + `up` (solo SQLite): los expedientes existentes quedan con `numero`.
- **Ruta de archivos**: responsables 200 y registro; `staff` 404 sin registro; otra empresa 404; sin sesión ≠ 200;
  índice inexistente 404; la **descarga directa por la ruta del disco falla**; la ruta exige `auth`.
- **Páginas**: lista con rutas de carpeta y recuento; ficha con quién respondió qué; carpetas; 403 para el `staff` y sin
  menú.
- **Aislamiento**: ver la sección anterior.
- **Borrar**: se van archivos y votos; el registro se conserva.
- **Expedientes**:
  - alta con 3 archivos de golpe (subida múltiple) con sus nombres originales y sin descripción, también con el
    formulario real (Livewire, archivos subidos de verdad); el alta solo tiene ese campo, opcional, y la edición la
    lista de existentes más «Añadir archivos»;
  - al editar, quitar un archivo borrando su fila (también en el formulario real) y describir los que quedan;
  - la ficha muestra la descripción y no el nombre; sin descripción se ve el nombre;
  - 20 archivos sí; el 21 no, ni al editar, ni en el alta, ni como copia firmada; al editar cuentan los que ya tiene
    más los nuevos (18 + 3 no, 18 + 2 sí).
- **Anotaciones**:
  - hilo cronológico con autor, texto y adjunto; anota cualquier responsable (también el titular);
  - adjunto PDF por contenido en el disco privado; rechazados el binario disfrazado, la subida ajena, el texto vacío,
    el `staff` y otra empresa.
- **Adjunto**:
  - responsables 200 (`inline` y `attachment`), con registro;
  - `staff` y otra empresa 404 y sin sesión ≠ 200, sin registro;
  - 404 por la URL de otro expediente o de una anotación sin adjunto; la ruta exige `auth`.
- **Borrar anotaciones**: otra persona no; pasados 15 minutos, tampoco su autor; su autor dentro de plazo sí, y el
  adjunto se borra. Al borrar el expediente se van sus anotaciones y adjuntos.
- **Migración de notas**: `down` + `up` de verdad dentro de la transacción (solo en SQLite, donde la DDL se deshace;
  en otro motor se omite con `SKIP`). Las notas pasan a primera anotación con autor y fecha; las vacías no; la columna
  desaparece.
- **Aprobación en el alta**:
  - sin aprobación (o sin la pregunta) queda «Disponible», sin gestor ni umbral y sin ningún aviso;
  - con aprobación queda «Pendiente», gestiona quien lo sube y se avisa por campana y correo a los otros 3
    responsables (ni a quien lo sube ni al `staff`);
  - 0, más que los demás responsables o sin número se rechaza antes de guardar: ni expediente, ni avisos, y la subida
    sigue para reintentar; al editar la pregunta no cuenta;
  - con un solo responsable no se puede pedir (servidor) y en el formulario la opción sale desactivada con su
    explicación;
  - el formulario de alta (Livewire) tiene la pregunta con No por defecto y su ayuda, «Aprobaciones necesarias» solo
    con «Sí» y rechaza 4 de 3; el de edición no la tiene;
  - ficha «Disponible»: estado, explicación y «Pedir aprobación», sin «Responder» ni «Cerrar aprobación»; no se cierra
    sin pedir antes la aprobación; «Pedir aprobación» desde ahí la deja pendiente y avisa a los demás;
  - seis estados con seis colores; el filtro de estado separa «Disponible» de «Pendiente»; la lista muestra la
    etiqueta;
  - migración: nulo → `disponible` sin tocar los demás estados, y vuelta atrás (solo datos: vale en cualquier motor).
- **Word, Excel y OpenDocument** (archivos reales generados con `ZipArchive` en la prueba):
  - `.docx`, `.xlsx` y `.odt` aceptados con su tipo, junto al expediente; el `.docx` aunque libmagic lo vea como zip;
  - rechazados y borrados: texto plano con extensión `.docx`, un zip cualquiera, un `.docx` con macros y un `.xlsx`
    sin `[Content_Types].xml`;
  - adjunto Word en una anotación aceptado, uno falso rechazado;
  - Word y Excel servidos como `attachment` (también por «Ver»), con su tipo, `nosniff` y sin caché; el PDF sigue
    `inline`; el registro los cuenta como «descargado»; el `staff` recibe 404;
  - la ficha solo pone «Descargar» al Word y «Ver» + «Descargar» al PDF;
  - el campo de subida lleva tipos, extensiones y el mapa de FilePond.
- **Explicación**: guardada sin espacios sobrantes y con su salto de línea; más de 10 000 caracteres rechazado; en la
  ficha arriba (antes de archivos y anotaciones) con los saltos de línea, y sin apartado si está vacía; el buscador la
  encuentra; formularios de alta y edición (Livewire) con el campo, y editarla conserva los archivos; migración
  `down` + `up` (solo SQLite).
- **Tres respuestas, condiciones y rechazo** (empresa ficticia con titular y 5 administradores, uno en inglés):
  - respuesta desconocida, «con condiciones» sin texto (o solo espacios) y más de 2000 caracteres rechazados, sin
    guardar nada; las tres respuestas guardadas en `decision`, y `approved` ya no existe;
  - recuento «1 a favor · 1 con condiciones · 1 en contra · 2 sin votar (necesarias: 3)»; las condiciones cuentan;
  - umbral alcanzado con condiciones: un solo aviso al gestor que lo dice (sin copiar las condiciones), y el
    expediente sigue pendiente; sin condiciones, el aviso normal;
  - «Aprobado con condiciones» solo se ofrece (y el servidor solo lo admite) si hay votos con condiciones; formulario
    real de «Cerrar aprobación» con las tres opciones; cerrado así, después solo «Firmado» y no admite votos;
  - ficha con el recuento, las condiciones juntas con su autor, cada respuesta y la etiqueta índigo;
  - formulario real de «Responder»: tres opciones, «Condiciones (obligatorias)» exigidas, el voto se guarda y se vuelve
    a cargar al cambiarlo;
  - número fijo 4 de 5: el 2.º voto en contra lo pasa solo a «Rechazado»; aviso a gestor y 5 votantes, uno cada uno;
    un voto simultáneo (copia leída antes) no repite rechazo ni avisos; luego no se vota ni se cierra;
  - aviso de rechazo en castellano y en inglés según el destinatario, sin adjuntos, en rojo;
  - lista «Rechazado · … 3 en contra · 2 sin votar (necesarias: 4)»; ficha en rojo con «Pedir aprobación» y sin
    «Responder» ni «Cerrar aprobación»;
  - pedir aprobación tras el rechazo: pendiente, votos borrados, aviso nuevo y se vuelve a votar;
  - mayoría con 5 (3 necesarias): con 2 en contra sigue pendiente, el 3.º lo rechaza con aviso único;
  - el filtro de estado separa «Rechazado» y «Aprobado con condiciones»;
  - migración `down` + `up` (solo SQLite): `approved` vuelve (a favor y con condiciones → verdadero) y, al subir,
    verdadero → `favor` y falso → `contra`.
- **Pestañas «Carpetas» y «Aprobaciones»** (empresa ficticia con titular, administración y `staff`; árbol Contratos ›
  Colaboración › 2026 y Escrituras; una carpeta de otra empresa):
  - ruta de arriba abajo; la página con `?carpeta=` muestra las dos pestañas, la ruta con «Inicio» y «Contratos»
    enlazados y «Colaboración» como actual, la subcarpeta «2026» con su recuento y solo el expediente de «Colaboración»;
  - sin carpeta: «Carpetas» por defecto, en Inicio, con las de primer nivel y sin expedientes; una carpeta de otra
    empresa en la URL (o puesta a mano) se queda en Inicio y no se ve;
  - contenido de cada carpeta; buscador recursivo («zafiro» en «Contratos» encuentra el de «2026» y no el de
    «Escrituras»; desde Inicio, los dos); un filtro de estado también mira en las subcarpetas; al buscar, el aviso
    «Resultados en «Inicio › Contratos» y en todas sus subcarpetas» y las carpetas por nombre con su ruta;
  - «Nueva carpeta» dentro de la abierta, «Renombrar carpeta» (cambia la ruta de sus subcarpetas), «Nuevo expediente»
    con la carpeta rellenada; en Inicio no hay «Renombrar» y en «Aprobaciones» ni «Nueva carpeta» ni «Renombrar», y el
    alta sale sin carpeta;
  - «Aprobaciones»: solo el que pidió aprobación, con su recuento, e insignia con 1 pendiente;
  - `staff`: 403 con `?carpeta=`; otra empresa y sin sesión no reciben la lista; `staff` y otra empresa no crean ni
    renombran carpetas.
- Las comprobaciones antiguas de la lista abren ahora la pestaña que corresponde (`?tab=aprobaciones` para estados y
  recuentos, `?carpeta=` para un expediente concreto).
- **Visor web** (empresa ficticia con titular, administración y `staff`; PDF, PNG, Word, Excel y un adjunto PDF en una
  anotación; LibreOffice simulado: convierte el Word y falla con el Excel):
  - tipos y orden del visor (4 archivos y después el adjunto);
  - página del PDF con marco, «Siguiente» sin «Anterior», «Descargar», «Volver al expediente» y «archivo 1 de 5»;
    imagen tal cual con los dos botones;
  - ruta de vista `inline` con su tipo, `X-Frame-Options: SAMEORIGIN`, `frame-ancestors 'self'`, `nosniff`, sin caché y
    registrada como «ha visto»; el resto del panel sigue con `DENY`;
  - Word convertido una sola vez (con nombre neutro), en caché en `vistas/` del expediente y servido como
    `poder-ficticio.pdf`; el original sigue siendo solo descarga;
  - Excel que no se puede convertir: «Vista previa no disponible», con el nombre y la descarga, y su vista da 404;
  - el adjunto de la anotación, el último, con «Anterior» al último archivo; un archivo inexistente da 404; la ficha
    enlaza «Ver» al visor en todos;
  - `staff` 403 en el visor y 404 en la vista; otra empresa y sin sesión, nada; nada registrado;
  - la copia convertida se borra al quitar el archivo y al borrar el expediente;
  - con LibreOffice instalado, un `.docx` ficticio se convierte de verdad. Sin él, la línea `SKIP` lo dice y se
    comprueba que no hay error.
- **Texto, enlace y caducidad por carpeta** (empresa ficticia con titular y 2 administradores; carpetas
  «Documentación ficticia» y «Marca» sin caducidad):
  - solo texto y solo enlace (sin archivo) se guardan; enlaces `javascript:`, `ftp:`, sin `http(s)://`, `https://` a
    secas y de más de 2048 caracteres se rechazan con su mensaje y sin guardar nada; sin nada de nada, «Añade al menos
    un archivo, un texto o un enlace.»;
  - al editar se puede quitar el único archivo si queda texto (se borra del disco), y no dejarlo vacío;
  - ficha de un enlace (clicable, pestaña nueva, `noopener noreferrer`, sin apartado de archivos) y de un texto; lista
    con «Enlace (drive.google.com)», «Texto» y «1 archivo · Enlace (…) · Texto»; el buscador lo encuentra por el enlace;
  - sin archivos, visor y descarga 404; pedir aprobación, votar, aviso de umbral y cerrar como «Aprobado» funcionan;
  - formulario real (Livewire): alta con solo enlace; vacío → error bajo «Archivos»; enlace no válido → error en
    «Enlace»; «Caducidad» no sale sin carpeta ni en «Marca» y sí en una carpeta con caducidad;
  - en «Marca» la fecha que llegue no se guarda (sin marca ni aviso); la ficha y la lista de esa carpeta no muestran
    «Caducidad» y las de otra carpeta sí; una subcarpeta nueva de «Marca» tampoco caduca;
  - desactivar la caducidad de una carpeta quita la fecha y el aviso pendiente sin tocar los archivos; el ajuste está
    en el formulario de carpeta, activado por defecto;
  - migración: reconoce Marca, Marcas, IDENTIDAD COORPORATIVA, Identidad Corporativa, Imagen corporativa (no
    Escrituras, Marcadores…); un caso como el del propietario («MARCA» caducado en «IDENTIDAD COORPORATIVA») queda sin
    fecha y con archivos, texto y estado intactos, ejecutándola dos veces; `down` + `up` (solo SQLite).

## Fuera de alcance

Versiones, cifrado adicional de los archivos en disco, aviso por WhatsApp, recordatorios a quien no ha votado,
caducidad de los documentos de clientes (eso es el módulo de documentos de las fichas), avisos por cada anotación,
editar anotaciones y buscar por la descripción de los archivos. Tampoco: buscar dentro del contenido de los archivos, mirar macros en `.doc` / `.xls` antiguos, ni admitir
PowerPoint, `.rtf`, `.txt`, `.csv` o `.docm` / `.xlsm`.
