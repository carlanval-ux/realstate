# CASAFARI: captación automática de particulares

Cómo busca Liberu los anuncios de particulares en CASAFARI, qué cuesta y cómo se configura. Datos de CASAFARI comprobados el
24/12/2026 con nuestra cuenta y con [su documentación](https://developers.casafari.com/docs). El uso diario está en el manual
del panel; las demás consultas, en [inteligencia-inmobiliaria.md](inteligencia-inmobiliaria.md).

## 1. Qué cobra CASAFARI

| Operación | Tokens | Euros |
|---|---|---|
| Página de particulares (25 anuncios en Free, 50 en los planes de pago) | 10 | 0,40 € |
| Crear una alerta | 25 | 1,00 € |
| Cada aviso de una alerta | 1 | 0,04 € |
| Buscar lugares, estado de la cuenta, listar o borrar alertas | 0 | 0 € |

* **Se paga por página, no por territorio.** Una página cuesta lo mismo en un pueblo que en la provincia entera.
* Cada búsqueda admite **un solo lugar**. No admite polígonos ni varios lugares a la vez.
* Una búsqueda puede traer venta y alquiler juntos o solo una de las dos. Desde el 25/12/2026 pedimos **solo venta**: en la primera
  prueba, 148 de 193 anuncios eran alquileres. Con ese volumen, el corredor pasa de unos 45 € al mes a unos 32 €.
* **Límites del plan Free**: 1.000 tokens sin caducidad, 500 cada 3 horas, 6 peticiones por minuto, 100 al día, 300 cada 7
  días y 10 búsquedas de lugar al día (se reinician a las 00:00 UTC). Como mucho, 100 anuncios por búsqueda.
* **Plan AI Agent**: 49 € al mes con 1.500 tokens.
* La cuenta tenía el 24/12/2026 980 tokens del plan Free y 300 de prepago.

## 2. Identificadores de lugar

| Lugar | Id de CASAFARI | Municipios |
|---|---|---|
| Provincia de Valencia | 10935 | todos |
| Camp de Morvedre | 3681491 | 16 |
| L'Horta Nord | 3681496 | 22 |
| L'Horta Oest | 3681497 | 9 |
| L'Horta Sud | 3681498 | 12 |
| València | 311522 | 1, con sus pedanías |
| Camp de Túria | 3681492 | 16 |
| Provincia de Castellón | 10937 | 135 |
| Castelló de la Plana | 307055 | 1 |

* CASAFARI conserva la división comarcal antigua: Paterna, Torrent, Mislata, Manises, Alaquàs, Aldaia, Picanya, Quart de Poblet
  y Xirivella están en **L'Horta Oest**. Sin ella, el corredor queda incompleto.
* Sagunto y Puerto de Sagunto son dos ciudades para CASAFARI; la comarca trae las dos.
* No tiene comarcas en Castellón. Almenara, Xilxes, La Llosa y Moncofa irían como cuatro ciudades. El 28/12/2026 se
  comprobó que tampoco existe «Castellón Sur». Una sola búsqueda de la provincia (641.108 habitantes) cubre todo por 10 a 17 € al mes, lunes, miércoles
  y viernes; ir ciudad a ciudad cuesta desde 5 € cada una. El reparto entre Castellón y Castellón Sur lo hacen las zonas comerciales.
* Nueve municipios de L'Horta Nord no salen con nombre propio en su lista, sino en un grupo «Áreas»: Albalat dels Sorells, Albuixech,
  Alfara del Patriarca, Almàssera, Bonrepòs i Mirambell, Emperador, Foios, Massalfassar y Vinalesa. Que estén incluidos es una deducción.

## 3. Comparación económica

Territorio: Camp de Morvedre, L'Horta Nord, Oest y Sud, y València. 1.791.847 habitantes, el 63,9 % de la provincia (INE,
1/1/2026). Anuncios nuevos al día por millón de habitantes: **23,6**, lo medido en Camp de Morvedre (20 en 8 días), y **48,65**, la
media de España. **Solo Morvedre está medido; lo demás es una estimación por población.** Meses de 21 días laborables.

| Opción | Free, medido | Free, media nacional | AI Agent, medido | AI Agent, media nacional |
|---|---|---|---|---|
| A. Todo el territorio por alertas | 51,44 € | 106,00 € | 51,44 € | 106,00 € |
| B. Morvedre por alertas y el resto escalonado | 31,60 € | 51,64 € | 28,24 € | 34,84 € |
| C. Cuatro zonas a diario, sin L'Horta Oest (incompleta) | 36,96 € | 48,72 € | 35,28 € | 36,96 € |
| C. Cinco zonas a diario | 47,04 € | 60,48 € | 43,68 € | 47,04 € |
| **C. Cinco zonas escalonadas (recomendada)** | **36,96 €** | **53,76 €** | **33,60 €** | **36,96 €** |
| C. Cinco zonas, lunes, miércoles y viernes | 33,60 € | 50,40 € | 26,88 € | 33,60 € |
| D. Provincia entera a diario | 33,60 € | 68,88 € | 20,16 € | 35,28 € |

En AI Agent el coste es lo que se consume de los 1.500 tokens incluidos: la cuota es de 49 € aunque se gaste menos.

**Por qué la escalonada.** Camp de Morvedre y València se leen de lunes a viernes; las tres comarcas de L'Horta, lunes, miércoles y
viernes. Cubre todo el corredor y cabe en el tope de 60 €.

* La provincia parece más barata, pero un 36 % de su población está fuera del corredor, y los lunes puede pasar de 100 anuncios.
* La opción B ahorra poco y depende de recibir avisos sin interrupción.
* Un polígono solo se puede pedir en las alertas, que cobran por anuncio.

La primera mañana lee tres días atrás y cuesta 8,00 € como mucho. Tras la primera semana, el panel sustituye la estimación por lo medido.

## 4. Cómo funciona

* **Búsqueda**: `App\Casafari\PrivateSellers`, a las 7:30 los días elegidos, solo laborables. Lee los días completos desde la última
  vez, cuatro páginas como mucho. El avance se guarda tras cada página: lo que no cabe o falla se pide en la siguiente
  (`hueco_desde`, `hueco_hasta`) y lo pagado no se repite. Tres fallos seguidos la apagan y avisan.
* **Avisos**: `App\Casafari\DailyReport::sendPending`, desde las 10:00 y una sola vez por informe (`enviado_en`). El correo y el
  WhatsApp llevan un enlace firmado al PDF (`/particulares/{id}.pdf`) que se abre sin sesión 7 días (`LINK_DAYS`); caducado o
  alterado, lleva al del panel. El PDF se dibuja al abrirlo: quien se opone ya no sale. Si no hay nada nuevo, solo la campana.
* **Sin pagar dos veces**: `App\Casafari\Territory` sabe qué municipios hay en cada comarca y rechaza una búsqueda o una alerta que
  se solape con otra activa. Solo conoce las comarcas de la tabla anterior: con otras, no detecta el solape.
* **Repetidos**: el mismo anuncio no se guarda dos veces. El mismo inmueble en otro portal se marca como repetido.
* **Zonas comerciales** (`clarto_casafari_areas`): agrupan municipios INE por responsable. Son nuestras, independientes de los lugares que se
  buscan, y no generan consultas. Un municipio está en una como mucho: `Area::keep()` lo saca de la que lo tuviera.
* **Cobertura**: `Area::covered()` da los municipios de las zonas en uso, y es la única fuente para los dos circuitos. En la lista de llamadas
  la aplica `Lead::inCoverage()` (lista, tarea, informe diario y gráficas): lo de fuera se guarda y se ve con el filtro **Cobertura**. Lo
  que aún no tiene municipio, y lo que alguien ya ha llamado, no se aparta. Sin ninguna zona en uso no se aparta nada.
* **Una búsqueda pagada al día por lugar**: `PrivateSellers::refuseToday()` rechaza la segunda, también a mano. Un fallo se puede repetir.
* **Oportunidades** (traspaso, local u oficina, suelo, posible inversión, bajada de precio): salen de las palabras del anuncio, sin IA y sin
  consultas. Orientan; pueden equivocarse.
* **Alertas** (`App\Casafari\Alerts`): CASAFARI las envía a `POST /api/v1/casafari/alertas`, firmadas (Standard Webhooks). Se rechazan
  con la firma mal o más de cinco minutos de diferencia, y cada entrega se apunta una vez. CASAFARI no tiene pausa: parar una alerta la
  borra allí. El tope se revisa cada pocos minutos, así que puede pasarse en los avisos que lleguen mientras.
* **Gasto**: antes de cada consulta se comprueba el tope mensual; al llegar, no se consulta. Cada una queda en `clarto_casafari_calls`
  con su lugar, sus anuncios nuevos y sus repetidos. El panel no contrata, no compra tokens y no sube el tope.
* **Permisos**: solo los administradores ven «Captación» y pueden gastar. La clave y el secreto de las alertas se guardan cifrados.
* **Mapa**: contornos municipales del IGN publicados por Opendatasoft (`public/casafari/municipios.json`), sobre OpenStreetMap. Hay
  que citar ambos donde se vea. Están los 135 municipios de Castellón, simplificados a unos 60 m.

## 5. Zonas preparadas y apagadas

* **Camp de Túria**: Bétera, L'Eliana, La Pobla de Vallbona, San Antonio de Benagéber y Riba-roja de Túria.
* **Plana Baixa sur**: Almenara, Xilxes, La Llosa y Moncofa. En CLARTO se sustituyó el 28/12/2026 por Castellón Sur (la Plana Baixa, 20 municipios) y
  Castellón (los otros 115). El reparto en uso cambia por empresa y se mira en el panel, no aquí.

Para usarlas: marca la zona **En uso** y, aparte, programa su búsqueda. Camp de Túria es una sola búsqueda (la comarca); Plana Baixa sur
son cuatro. El panel enseña el coste antes.

## 6. Sin comprobar

* El gasto real de las cinco búsquedas: ninguna se ha ejecutado todavía.
* La recepción de una alerta real. Las pruebas usan respuestas y firmas ficticias.
* El nombre del campo en el que CASAFARI devuelve el secreto: su documentación no lo fija. El panel busca cualquier valor `whsec_…` y,
  si no lo encuentra, no crea la alerta.
