# Proveedores de servicios

Una sola pantalla del panel, **Configuración → Proveedores de servicios** (`/admin/{empresa}/proveedores`),
con una pestaña por cada servicio externo que usa el panel. Solo entran administradores.

| Pestaña | Qué configura | Variables del `.env` que sustituye | Probar conexión |
|---|---|---|---|
| IA | proveedor (OpenRouter / OpenAI), claves, modelos, OpenCode como alternativa (clave + modelo; antes que el de pago), respaldo de pago | — (tabla `clarto_ai_settings`; `OPENAI_API_KEY` de respaldo) | sí: clave y una respuesta por modelo |
| WhatsApp | WAHA: dirección, clave, secreto HMAC, sesión | `WAHA_URL`, `WAHA_API_KEY`, `WAHA_WEBHOOK_HMAC_KEY`, `WAHA_SESSION` | sí: estado de la sesión |
| Firma (DocuSeal) | modo real/simulado, entorno, clave y secreto de cada entorno, correo de DocuSeal | `FIRMA_DRIVER`, `DOCUSEAL_ENVIRONMENT`, `DOCUSEAL_API_KEY_SANDBOX/PROD`, `DOCUSEAL_WEBHOOK_SECRET_SANDBOX/PROD`, `DOCUSEAL_SEND_EMAIL` | sí: lo mismo que `clarto:firma-comprobar` |
| SMS | Red Telecom: modo, usuario, contraseña, remitente, solo números de prueba | `FIRMA_SMS_DRIVER`, `REDTELECOM_SMS_*`, `FIRMA_SMS_ONLY_TEST_DESTINATIONS`, `FIRMA_SMS_TEST_DESTINATIONS` | no (sería enviar un SMS) |
| GoHighLevel | token, subcuenta, embudo, secreto del webhook, etapas, asesores, fecha de alta | `GHL_API_TOKEN`, `GHL_LOCATION_ID`, `GHL_PIPELINE_ID`, `GHL_WEBHOOK_SECRET`, `GHL_STAGE_ENTREGADA`, `GHL_PIPELINE_STAGE_ID`, `GHL_ASESORES`, `GHL_ALTA_DESDE` | sí: lee la subcuenta |
| TARMIO | modo, dirección, clave publicable, usuario y contraseña de integración, empresa, proyecto, responsable | `TARMIO_*` | sí: inicia sesión con el usuario de integración |
| Factúralo | modo, envíos activados, dirección, clave, serie, pago, almacén | `FACTURADOR_DRIVER`, `FACTURADOR_ENABLED`, `FACTURADOR_URL`, `FACTURADOR_API_KEY`, `FACTURALO_*` | sí: lee un cliente |
| Correo | buzón de salida (SMTP) y buzón de entrada (IMAP) | `MAIL_*` (vía `clarto_mail_settings`, como antes), `MAIL_IN_*` | sí: inicia sesión en SMTP (sin enviar) e IMAP |
| Google | ID y secreto de cliente OAuth de «Continuar con Google» | `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET` | no: se prueba entrando con Google |
| Google Places (autocompletar direcciones) | clave de navegador de Places API (New), restringida a `https://panel.clarto.es/*`; sin clave en ningún sitio, apagado | `GOOGLE_PLACES_KEY` (`scripts/set-places.sh` de pwb) | sí: un autocompletado («Sagunto») con el origen del panel (`APP_URL`) como Referer |
| CASAFARI | clave de API de su consola (`cf_sk_…`); avisos de gasto por día, semana y mes, tope mensual (en euros), aviso por tokens restantes y correo de los avisos. El secreto que firma sus alertas lo guarda el panel solo, cifrado, al crear la primera | `CASAFARI_API_KEY`, `CASAFARI_WEBHOOK_SECRET`, `CASAFARI_AVISO_DIARIO`, `CASAFARI_AVISO_SEMANAL`, `CASAFARI_AVISO_MENSUAL`, `CASAFARI_LIMITE_MENSUAL`, `CASAFARI_AVISO_SALDO`, `CASAFARI_AVISOS_CORREO` | sí: estado de la cuenta (`GET /v1/account`), sin gastar tokens |
| pisos.com | modo, envíos activados, clave, usuario, código de agencia, teléfono | `PISOS_DRIVER`, `PISOS_ENABLED`, `PISOS_API_KEY`, `PISOS_USER_ID`, `PISOS_AGENCY_ID`, `PISOS_CONTACTO_TELEFONO` | sí: lista los anuncios de la agencia |

Fuera a propósito: las claves internas entre contenedores (`CATALOGO_API_KEY`, `VALORACIONES_API_KEY`,
`CONECTOR_GHL_CLAVE`: cambiarlas solo en el panel rompería la web o el conector), IOPaint (servicio interno sin clave)
y las fuentes de valoración Idealista/Tinsa (apagadas hasta tener licencia).

## Cómo decide qué valor se usa

* **Un único sitio:** `App\Support\ProviderSettings::apply()`, que se ejecuta al arrancar la aplicación (después de
  todos los módulos, en `ClartoServiceProvider`) y tras cada guardado. Pone encima de `config()` lo guardado en el
  panel. Las integraciones no cambian: siguen leyendo `config('ghl.token')`, `config('firma.driver')`…
* **Panel > `.env`.** Si en el panel no hay nada para un campo, se usa el `.env`. Sin tocar nada, en producción todo
  sigue como lo dejaron `set-docuseal.sh`, `set-ghl.sh`, `set-tarmio.sh`, `set-imap.sh` y `set-smtp.sh`.
* Guardar un valor igual al del servidor borra el del panel (vuelve a mandar el `.env`). **Volver a los valores del
  servidor** borra todos los de la pestaña.
* DocuSeal: la clave y el secreto activos son los del entorno elegido (`config/firma.php` expone ahora también
  `api_key_sandbox`, `api_key_prod`, `webhook_secret_sandbox`, `webhook_secret_prod`).
* La IA y el buzón de salida ya se guardaban en sus tablas (`clarto_ai_settings`, `clarto_mail_settings`): sus
  pestañas editan esas mismas filas. Las páginas antiguas («Inteligencia artificial», «Correo saliente») salen del
  menú y redirigen a su pestaña.
* Los procesos en segundo plano (`queue:work`) se reinician solos tras guardar (`queue:restart`) para leer los valores
  nuevos; la sesión cacheada de TARMIO se olvida.

## Claves

* Se guardan **cifradas** con `APP_KEY` (`clarto_provider_settings.value`, cast `encrypted`; las de IA y correo en sus
  tablas, igual) y **nunca se vuelven a mostrar**: el campo aparece vacío con «Guardada ••••abcd»; dejarlo vacío
  conserva la clave.
* Si cambia `APP_KEY` y un valor no se puede descifrar, se ignora y se usa el del servidor (el panel no se cae).
* El resultado de «Probar conexión» se guarda sin claves: se borran del mensaje todas las claves en uso (pisos.com
  las pone en la URL, y los errores de cURL citan la URL).

## Interruptores

Modo real/simulado (firma, SMS, TARMIO, Factúralo, pisos.com), entorno de DocuSeal, «Envíos activados», «Solo a
números de prueba», «DocuSeal envía el correo», «Enviar con este buzón» y «Autorizo usar el modelo de pago»: si al
guardar cambia alguno, el panel enseña qué cambia («Modo: Simulado → DocuSeal real») y pide confirmación.

## Estado y registro

Cada pestaña enseña arriba si está configurada (o qué falta), el modo de cada interruptor, la última prueba
(correcta o el motivo del fallo, cuándo y quién) y el último cambio. **Registro de cambios** (`clarto_provider_setting_events`):
quién cambió qué y cuándo (valor anterior → nuevo; para claves solo «clave sustituida»), las vueltas al servidor y
las pruebas.

## Pruebas

`php artisan clarto:proveedores-prueba`: claves ficticias, proveedores simulados con `Http::fake` (con
`preventStrayRequests`: nada sale fuera), base de datos revertida. Comprueba que sin nada en el panel se usa el `.env`,
que el panel manda, cifrado, que el formulario y la pantalla nunca enseñan una clave, que el registro no la guarda,
interruptores con confirmación (también desde la pantalla), DocuSeal por entorno, «Probar conexión» de cada proveedor
(y que un fallo no enseña la clave), vuelta a los valores del servidor, solo administradores y redirección de las
páginas antiguas.

## Despliegue

Una migración nueva (`2026_12_20_000001_create_clarto_provider_settings_tables`). No toca `modules/` ni `themes/`.
Los scripts `set-*.sh` siguen funcionando igual; lo guardado en el panel tiene prioridad sobre ellos.
