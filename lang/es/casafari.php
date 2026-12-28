<?php

/** «CASAFARI» (App\Casafari, App\Filament\Casafari): particulares, informes, zonas y consumo. */
return [
    'sin_clave' => ['titulo' => 'Falta la clave de CASAFARI', 'texto' => 'Sin ella no se puede consultar nada.', 'enlace' => 'Ponerla en Proveedores de servicios'],
    'operaciones' => ['sale' => 'Venta', 'rent' => 'Alquiler'],
    'lugares' => ['region' => 'Comunidad', 'province' => 'Provincia', 'city' => 'Municipio', 'district' => 'Distrito', 'neighbourhood' => 'Barrio', 'development' => 'Urbanización'],
    'grupos' => ['vivienda' => 'Pisos', 'casa' => 'Casas y chalets', 'local' => 'Locales y oficinas'],
    'tipos' => ['plot' => 'Terreno', 'urban_plot' => 'Solar', 'room' => 'Habitación', 'garage' => 'Garaje', 'parking' => 'Aparcamiento', 'storage' => 'Trastero', 'warehouse' => 'Nave', 'industrial' => 'Nave industrial', 'building' => 'Edificio', 'hotel' => 'Hotel', 'other' => 'Otro', 'apartment' => 'Piso', 'studio' => 'Estudio', 'duplex' => 'Dúplex', 'penthouse' => 'Ático', 'house' => 'Casa', 'townhouse' => 'Adosado', 'villa' => 'Villa', 'chalet' => 'Chalet', 'country_house' => 'Casa de campo', 'bungalow' => 'Bungaló', 'country_estate' => 'Finca', 'retail' => 'Local', 'office' => 'Oficina', 'other_commercial' => 'Local', 'otro' => 'Inmueble'],
    'estados' => ['nuevo' => 'Nuevo', 'no_contesta' => 'No contesta', 'contactado' => 'Contactado', 'cita' => 'Cita', 'captado' => 'Captado', 'descartado' => 'Descartado'],
    'motivos' => ['zona' => 'No nos interesa la zona', 'no_quiere' => 'No quiere agencia', 'vendido' => 'Ya vendido o alquilado', 'agencia' => 'Es una agencia', 'precio' => 'Precio fuera de mercado', 'no_encaja' => 'No nos encaja', 'otro' => 'Otro'],
    'situacion' => ['active' => 'Anunciado', 'inactive' => 'Retirado', 'hold' => 'En pausa', 'sold' => 'Vendido', 'rented' => 'Alquilado', 'reserved' => 'Reservado', 'none' => '—'],
    'conservacion' => ['new' => 'A estrenar', 'very-good' => 'Muy bueno', 'good' => 'Bueno', 'used' => 'Usado', 'ruin' => 'Para reformar', 'other' => 'Otro'],
    'eventos' => ['new' => 'Se anuncia', 'price_change' => 'Cambio de precio', 'decrease' => 'Baja de precio', 'increase' => 'Subida de precio', 'status_change' => 'Cambio de estado', 'removed' => 'Se retira', 'sold' => 'Vendido', 'rented' => 'Alquilado'],

    'gasto' => [
        'precio' => ':euros (:tokens tokens)',
        'precio_entre' => 'entre :min y :max (:tokens tokens)',
        'precio_diario' => ':dia cada vez; al mes, :mes',
        'coste' => 'Coste: :precio',
        'aceptar' => 'Aceptar el precio',
        'recordatorio_titulo' => 'Confirma el gasto',
        'recordatorio' => 'Te recordamos que esta ejecución tiene un coste de :precio. ¿La confirmas?',
        'confirmar' => 'Sí, ejecutar',
        'cubierto' => 'Sale de los :quedan tokens que te quedan en el plan «:plan»: no se paga nada aparte.',
        'gratis_agotado' => 'Quedan :quedan tokens del plan «:plan» y no alcanzan: CASAFARI la rechazará hasta contratar el plan AI Agent (49 € al mes) o comprar tokens.',
        'aparte' => 'Quedan :quedan tokens en el plan «:plan» y no alcanzan: :aparte se pagan aparte, con tokens comprados por adelantado.',
        'saldo_desconocido' => 'Ahora no se puede leer el saldo de CASAFARI, así que no sabemos si entra en el plan.',
        'tipos' => ['corredor' => 'Activar las cinco búsquedas del corredor', 'alerta' => 'Crear una alerta', 'anuncio' => 'Informe de un anuncio', 'cartera' => 'Valorar un inmueble nuestro', 'zona' => 'Informe de una zona', 'particulares' => 'Buscar particulares', 'diaria' => 'Programar la búsqueda automática'],
        'explicacion' => [
            'corredor' => 'Programa a la vez Camp de Morvedre y València (cada día laborable) y las tres comarcas de L’Horta (lunes, miércoles y viernes), a las 7:30. Cada una empieza donde acabó la anterior. No vuelve a preguntar hasta que la pauses y se detiene sola al llegar al tope del mes.',
            'alerta' => 'CASAFARI empezará a avisar al panel. Se paga al crearla y por cada aviso, hasta su tope.',
            'anuncio' => 'Quién anuncia ese inmueble, en qué portales, desde cuándo y sus bajadas de precio. Con la valoración, además, el precio de mercado y diez inmuebles parecidos.',
            'cartera' => 'Precio de mercado de uno de nuestros inmuebles y los diez más parecidos a un kilómetro a la redonda.',
            'zona' => 'Precio por metro cuadrado de los últimos doce meses, reparto de precios y tiempo que tardan en venderse o alquilarse.',
            'particulares' => 'Trae los anuncios de particulares aparecidos desde la última búsqueda. El precio depende de cuántos haya; nunca pasa del máximo indicado.',
            'diaria' => 'Los días que elijas, a las 7:30, traerá los anuncios nuevos desde la última búsqueda; a las 10:00 avisará por correo y WhatsApp a las personas elegidas. Si cae en festivo, busca el siguiente día laborable. No vuelve a preguntar hasta que la apagues y se detiene sola al llegar al tope del mes.',
        ],
    ],

    'avisos' => [
        'diario' => ['titulo' => 'CASAFARI: hoy se han gastado :gastado', 'texto' => 'El gasto de hoy en CASAFARI llega a :gastado (:tokens tokens) y pasa del aviso diario de :aviso.'],
        'semanal' => ['titulo' => 'CASAFARI: esta semana se han gastado :gastado', 'texto' => 'El gasto de esta semana en CASAFARI llega a :gastado (:tokens tokens) y pasa del aviso semanal de :aviso.'],
        'mensual' => ['titulo' => 'CASAFARI: este mes se han gastado :gastado', 'texto' => 'El gasto de este mes en CASAFARI llega a :gastado (:tokens tokens) y pasa del aviso mensual de :aviso.'],
        'limite' => ['titulo' => 'CASAFARI: tope del mes alcanzado', 'texto' => 'Se ha llegado al tope mensual de :limite. El panel no hará más consultas de pago hasta el mes que viene o hasta que subas el tope en Proveedores de servicios.'],
        'saldo' => ['titulo' => 'CASAFARI: quedan :quedan tokens', 'texto' => 'Quedan :quedan tokens en el plan «:plan» de CASAFARI. Cuando se acaben, las siguientes consultas habrá que pagarlas.'],
        'gratis_agotado' => ['titulo' => 'CASAFARI: se ha acabado el plan gratuito', 'texto' => 'Quedan :quedan tokens gratis: no alcanzan para otra búsqueda. Para seguir hay que contratar el plan AI Agent (49 € al mes, 1.500 tokens) en la consola de CASAFARI.'],
        'agotado' => ['titulo' => 'CASAFARI: se han acabado los tokens del plan', 'texto' => 'Quedan :quedan tokens en el plan «:plan». Hasta que se renueve, cada consulta se paga aparte (0,04 € por token) con tokens comprados por adelantado, desde 20 €.'],
    ],

    'particulares' => [
        'anuncios' => 'Anuncios', 'graficas' => 'Gráficas', 'tarjetas' => ['publicados' => 'Publicados', 'con_telefono' => 'Con teléfono', 'llamados' => 'Ya llamados', 'con_cita' => 'Con cita', 'captados' => 'Captados'], 'por_publicacion' => 'por fecha de publicación', 'por_localidad' => 'Por localidad', 'por_portal' => 'Por portal',
        'menu' => 'Particulares', 'titulo' => 'Particulares que anuncian su inmueble',
        'aviso_titulo' => 'Antes de llamar',
        'aviso' => 'Llama solo por ese inmueble, di desde el principio quién eres y que has visto su anuncio, y explica que puede pedir que no se le vuelva a llamar. Si lo pide, pulsa «No volver a llamar»: se borran sus datos y no vuelve a aparecer. Nada de envíos masivos. Los datos se borran solos a los 12 meses.',
        'visto' => 'Publicado', 'anuncio' => 'Anuncio', 'ver' => 'Ver el anuncio', 'ver_en' => 'Ver en :portal', 'precio' => 'Precio', 'dormitorios' => 'Dorm.', 'telefono' => 'Teléfono', 'sin_telefono' => 'Sin teléfono', 'mismo_telefono' => 'este teléfono está en :n anuncios',
        'estado' => 'Estado', 'asignado' => 'Lo lleva', 'nota' => 'Nota', 'ciudad' => 'Localidad', 'sin_localidad' => 'Localidad sin confirmar', 'desde' => 'Desde', 'hasta' => 'Hasta', 'filtros' => 'Filtros', 'sin_descartados' => 'Todos menos los descartados', 'mas_filtros' => 'Más filtros', 'descartar' => 'Descartar los marcados', 'descartar_ayuda' => 'Se quitan de las tareas y no hay que llamarlos. Los que tienen cita o están captados no se tocan. Si te equivocas, filtra por «Descartado», márcalos y pulsa «Recuperar».', 'descartados' => '{0} No se ha descartado ninguno|{1} :n descartado|[2,*] :n descartados', 'asignados' => '{0} No se ha asignado ninguno|{1} :n asignado|[2,*] :n asignados', 'recuperar' => 'Recuperar', 'recuperar_ayuda' => 'Vuelven a estar por llamar los que se descartaron sin haberlos llamado.', 'recuperados' => '{0} No se ha recuperado ninguno|{1} :n recuperado|[2,*] :n recuperados', 'masivo_resto' => 'Los demás se quedan como estaban.', 'operacion' => 'Operación', 'con_telefono' => 'Con teléfono',
        'llamada' => 'Apuntar llamada', 'asignar' => 'Asignar', 'informe' => 'Informe del inmueble', 'guardado' => 'Llamada apuntada',
        'motivo' => 'Motivo del descarte', 'volver_en' => 'Volver a llamar el', 'volver_en_ayuda' => 'Ese día aparece en el escritorio de quien lo lleva. Vacío: no se recuerda.', 'volver_el' => 'volver a llamar el :fecha', 'volver_filtro' => 'Con fecha para volver a llamar',
        'volver_tarea' => 'Tarea: volver a llamar', 'volver_tarea_ayuda' => 'Particulares que dejaste para hoy o para un día que ya ha pasado. Se quitan al apuntar la llamada.',
        'informado' => 'Le he dicho de dónde sale su dato y que puede oponerse', 'informado_ayuda' => 'Obligatorio en el primer contacto (artículo 14 del RGPD).',
        'oposicion' => 'No volver a llamar', 'oposicion_ayuda' => 'Se borran sus datos en todos sus anuncios y no volverá a aparecer. No se puede deshacer.', 'oposicion_hecha' => 'Datos borrados: no volverá a aparecer', 'oposicion_avisar' => 'Si alguien del equipo tenía apuntado su teléfono en otro sitio, que lo borre también.',
        'vacio' => 'Todavía no hay particulares', 'vacio_ayuda' => 'Un administrador tiene que añadir una zona y buscar en ella.',
    ],

    'diario' => [
        'titulo' => 'Particulares nuevos', 'asunto' => '{1} :n particular nuevo por llamar|[2,*] :n particulares nuevos por llamar', 'nuevos' => '{0} Ya no queda ningún anuncio|{1} :n anuncio nuevo|[2,*] :n anuncios nuevos', 'nada' => 'Hoy no hay particulares nuevos',
        'abrir_pdf' => 'Abrir el informe (PDF)', 'abrir_lista' => 'Ir a la lista', 'telefonos' => 'Los teléfonos están en el informe. Se abre sin iniciar sesión durante :dias días: no lo reenvíes, lleva datos de particulares.', 'whatsapp' => "Informe en PDF, con los teléfonos: :url\n\nEl enlace vale :dias días. No lo reenvíes: lleva datos de particulares.",
        'dormitorios' => ':n dorm.', 'mas' => 'Y :n más en el informe.', 'sin_zona' => 'Otras zonas', 'pie' => 'Documento interno con datos personales: no lo reenvíes. Datos de CASAFARI.',
        'tarea' => 'Tarea: llamar a los particulares nuevos', 'tarea_ayuda' => 'Se quita sola cuando has apuntado todas las llamadas. Las que dejes para otro día vuelven ese día.', 'anuncios' => 'Anuncios', 'por_llamar' => 'Sin llamar', 'hecha' => 'Marcar como hecha', 'hecha_ayuda' => 'Se quita del escritorio de todos los que reciben el aviso. Los anuncios sin llamar siguen en la lista de particulares.',
    ],

    'zonas' => [
        'menu' => 'Captación automática', 'titulo' => 'Captación automática de particulares', 'parada_titulo' => 'CASAFARI: «:lugar» deja de buscarse', 'parada' => 'Ha fallado tres días laborables seguidos y se ha apagado sola. Motivo: :motivo', 'ayuda' => 'Una sola búsqueda en una ciudad mide cuántos anuncios de particulares salen al día y cuánto costaría al mes. Con eso decides con qué frecuencia buscar. Marcar ciudades no cuesta nada; antes de buscar verás el precio.',
        'elegir' => 'Elegir ciudades', 'elegir_ayuda' => 'Marca los municipios, comarcas o provincias de la Comunitat Valenciana donde quieres buscar. Marcarlos no gasta nada: después decides, ciudad a ciudad, si buscas una sola vez o con qué frecuencia. Una comarca o una provincia es una sola consulta y cuesta como una ciudad: si la programas, no programes además sus ciudades o pagarás dos veces. Para CASAFARI, Sagunto y Puerto de Sagunto son dos sitios distintos: la comarca Camp de Morvedre los reúne.', 'ciudades' => 'Ciudades, comarcas o provincia', 'provincias' => 'Provincia entera', 'comarcas' => 'Comarca entera', 'comarca' => 'Comarca :nombre', 'provincia' => 'Provincia de :nombre', 'operacion_nuevas' => 'Operación en las que añadas', 'guardadas' => 'Ciudades guardadas',
        'volumen' => 'Anuncios nuevos al día', 'sin_medir' => 'Sin medir', 'coste_mes' => 'Coste al mes', 'desde' => 'desde', 'a_mano' => 'Elegir el lugar a mano', 'ninguna_encendida' => 'Ahora no hay ninguna programada.', 'total' => '{1} Programada :n ciudad: unos :precio al mes.|[2,*] Programadas :n ciudades: unos :precio al mes.',
        'lugar' => 'Lugar', 'lugar_ayuda' => 'Escribe al menos tres letras: municipio, distrito o barrio. Con el plan gratuito se pueden consultar diez lugares al día.', 'venta_y_alquiler' => 'Venta y alquiler',
        'dias_atras' => 'Días hacia atrás en la primera búsqueda', 'diaria' => 'Frecuencia', 'apagada' => 'Apagada', 'encender' => 'Programar', 'cambiar' => 'Frecuencia', 'apagar' => 'Apagar', 'diaria_activada' => 'Búsqueda programada a las 7:30',
        'dias' => 'Qué días se busca', 'dias_ayuda' => 'Los cinco es cada día laborable; uno solo, una vez por semana. Cada búsqueda empieza donde acabó la anterior.', 'cada_dia' => 'Cada día laborable', 'semanal' => 'Una vez por semana: :dia', 'si_semanal' => ':frecuencia. Una vez por semana: :euros',
        'avisos' => 'Quién recibe los avisos', 'personas' => 'Personas', 'avisos_guardados' => 'Avisos guardados', 'avisan' => 'Avisos a: :personas.', 'avisos_ayuda' => 'Cada persona recibe el correo, el WhatsApp con el informe y la tarea en su escritorio. Si eliges a varias, comparten la tarea: cuando una la marca como hecha, se quita para todas.',
        'ultima' => 'Última búsqueda', 'buscar' => 'Buscar ahora', 'quitar' => 'Quitar', 'quitar_ayuda' => 'Se deja de buscar en esta zona. Los particulares ya encontrados se quedan.', 'vacio' => 'No hay zonas',
        'resultado' => ':nuevos anuncios nuevos; :repetidos ya estaban.', 'resultado_parcial' => ':nuevos anuncios nuevos; :repetidos ya estaban. Había más y se paró en el gasto máximo: el resto llega en la próxima búsqueda.',
    ],

    'informes' => [
        'menu' => 'Informes', 'titulo' => 'Informes de CASAFARI', 'ayuda' => 'Cada informe queda guardado: volver a abrirlo no cuesta nada.', 'informe' => 'Informe',
        'nuevo_anuncio' => 'De un anuncio', 'nuevo_cartera' => 'De un inmueble nuestro', 'nuevo_zona' => 'De una zona', 'tipo_anuncio' => 'Informe de un anuncio', 'tipo_cartera' => 'Valoración de un inmueble nuestro', 'tipo_zona' => 'Informe de zona', 'tipo_consulta' => 'Consulta',
        'enlace' => 'Enlace del anuncio', 'enlace_ayuda' => 'La dirección completa del anuncio en el portal o en la web de la agencia.', 'con_valoracion' => 'Incluir valoración con diez inmuebles parecidos', 'inmueble' => 'Inmueble', 'tipo_inmueble' => 'Tipo de inmueble',
        'fecha' => 'Fecha', 'tipo' => 'Tipo', 'autor' => 'Hecho por', 'coste' => 'Coste', 'volver' => 'Volver a los informes', 'imprimir' => 'Imprimir o guardar en PDF', 'vacio' => 'Todavía no hay informes', 'vacio_ayuda' => 'Los crean los administradores; el equipo puede verlos.',
    ],

    'hoja' => [
        'operacion' => 'Operación', 'precio' => 'Precio', 'precio_m2' => 'Precio por m²', 'superficie' => 'Superficie', 'parcela' => 'Parcela', 'dormitorios' => 'Dormitorios', 'banos' => 'Baños', 'ano' => 'Año de construcción', 'energia' => 'Certificado energético', 'conservacion' => 'Conservación', 'estado' => 'Estado', 'desde' => 'Desde', 'lugar' => 'Lugar', 'referencia' => 'Referencia',
        'ver_anuncio' => 'Ver el anuncio', 'ver' => 'Ver', 'valoracion' => 'Valoración orientativa', 'rapida' => 'Venta rápida', 'mercado' => 'Precio de mercado', 'alto' => 'Fuera de mercado', 'medias' => 'Media de los parecidos: :precio (:m2), :dias días en el mercado.', 'sin_valoracion' => 'Sin valoración: :motivo',
        'comparables' => 'Inmuebles parecidos', 'distancia' => 'Distancia', 'dias' => 'Días', 'anuncios' => 'Dónde se anuncia', 'donde' => 'Dónde', 'agencia' => 'Agencia', 'historial' => 'Historial', 'fecha' => 'Fecha', 'que' => 'Qué pasó', 'antes' => 'Antes', 'despues' => 'Después',
        'evolucion' => 'Precio por metro cuadrado, mes a mes', 'precios' => 'Reparto de precios', 'tiempos' => 'Tiempo en el mercado', 'tramo' => 'Tramo de precio', 'inmuebles' => 'Inmuebles', 'dias_media' => 'Días de media', 'media' => 'aquí está la media', 'falta' => 'Falta «:parte»: :motivo',
        'nota' => 'Datos de CASAFARI a :fecha, sobre precios anunciados, no de cierre. Es una valoración comercial orientativa, no una tasación oficial.',
    ],

    'periodo' => [
        'titulo' => 'Periodo', 'elegir' => ['hoy' => 'Hoy', 'semana' => '7 días', 'mes' => 'Un mes', 'trimestre' => 'Tres meses', 'ano' => 'Un año', 'fechas' => 'Elegir fechas'], 'desde' => 'Desde', 'hasta' => 'Hasta',
        'rango' => 'Del :desde al :hasta', 'por' => ['dia' => 'por días', 'semana' => 'por semanas', 'mes' => 'por meses'], 'actual' => 'Este periodo', 'anterior' => 'Periodo anterior',
        'mas' => ':n más que antes', 'menos' => ':n menos que antes', 'igual' => 'Igual que antes', 'tabla' => 'Ver los números', 'vacio' => 'Nada en este periodo',
    ],

    'consumo' => [
        'evolucion' => 'Evolución', 'gastado' => 'Gastado (€)', 'en_que' => 'En qué', 'precios_pestana' => 'Precios y plan',
        'menu' => 'Consumo', 'titulo' => 'Consumo de CASAFARI', 'configurar' => 'Configurar avisos y tope', 'quedan' => 'Tokens que quedan', 'plan' => 'Plan «:plan»', 'sin_respuesta' => 'CASAFARI no responde ahora', 'hasta' => 'Al ritmo de los últimos 7 días, llegan hasta el :fecha', 'parada' => 'La cuenta está parada: :motivo',
        'periodos' => ['diario' => 'Hoy', 'semanal' => 'Esta semana', 'mensual' => 'Este mes'], 'tokens' => ':n tokens', 'aviso_en' => 'Aviso al llegar a :euros', 'tope' => 'Tope: a :euros el panel deja de consultar',
        'cuando_titulo' => 'Cuándo se paga', 'ahora' => 'ahora',
        'cuando' => [
            'gratis' => ['titulo' => '1. Plan gratuito', 'texto' => '1.000 tokens de prueba, sin caducidad. Mientras queden, no se paga nada. Al acabarse, CASAFARI deja de responder: no cobra por sorpresa.'],
            'plan' => ['titulo' => '2. Plan AI Agent', 'texto' => '49 € al mes, sin IVA, con 1.500 tokens. Lo que entre ahí no se paga aparte. Los que sobran no pasan al mes siguiente.'],
            'aparte' => ['titulo' => '3. Por encima del plan', 'texto' => '0,04 € por token, sin IVA, y solo con tokens comprados por adelantado, desde 20 €. Sin ellos, CASAFARI rechaza la consulta.'],
        ],
        'precios_titulo' => 'Qué cuesta cada ejecución', 'precios_nota' => 'Solo las lanzan los administradores, con dos confirmaciones. 1 token = 0,04 €, sin IVA.',
        'precios' => ['anuncio' => 'Informe de un anuncio', 'anuncio_valoracion' => 'Informe de un anuncio con valoración', 'cartera' => 'Valorar un inmueble nuestro', 'zona' => 'Informe de una zona', 'particulares' => 'Buscar particulares en una zona'],
        'movimientos' => 'Todos los gastos', 'fecha' => 'Fecha', 'operacion' => 'Consulta', 'quien' => 'Quién', 'coste' => 'Coste', 'resultado' => 'Resultado', 'correcta' => 'Correcta', 'automatica' => 'Búsqueda automática', 'fuera' => 'Fuera del panel', 'periodo' => 'Periodo', 'vacio' => 'Todavía no se ha gastado nada',
        'operaciones' => ['alerta_crear' => 'Alta de una alerta', 'alerta' => 'Aviso de una alerta', 'particulares' => 'Página de particulares', 'comparables' => 'Valoración con parecidos', 'resolver' => 'Buscar el inmueble del anuncio', 'inmueble' => 'Ficha del inmueble', 'evolucion' => 'Evolución de precios', 'precios' => 'Reparto de precios', 'tiempos' => 'Tiempo en el mercado', 'fuera_del_panel' => 'Gastado desde Claude o la consola'],
    ],

    'claude' => [
        'titulo' => 'Conectar CASAFARI a Claude', 'ayuda' => 'Para preguntarle a Claude con datos de CASAFARI. Ojo: lo que se haga desde Claude gasta de la misma cuenta y no pasa por las dos confirmaciones de este panel; aquí se verá como «Fuera del panel».',
        'pasos' => [
            'En claude.ai, abre Personalizar → Conectores y pulsa «+» → «Añadir conector personalizado».',
            'Nombre: Casafari. Dirección: :direccion',
            'Pulsa «Conectar» e inicia sesión con la cuenta de CASAFARI de la empresa.',
            'Para comprobarlo sin gastar, pídele a Claude: «¿Cuántos tokens me quedan en CASAFARI?».',
        ],
    ],

    'errores' => [
        'en_marcha' => 'Esa búsqueda ya está en marcha. Espera a que acabe.',
        'ciudad' => 'No hemos encontrado con seguridad «:ciudad» en CASAFARI. Pulsa los tres puntos de su fila y «Elegir el lugar a mano». No se ha gastado nada.', 'sin_clave' => 'Falta la clave de CASAFARI.', 'solo_administradores' => 'Solo un administrador puede lanzar consultas de pago.', 'limite' => 'No se ha hecho: pasaría del tope mensual de :limite (van :gastado). Se cambia en Proveedores de servicios.',
        'sin_respuesta' => 'CASAFARI no ha respondido. No se repite sola para no pagar dos veces: mira en «Consumo» antes de volver a lanzarla.', 'otro' => 'CASAFARI ha rechazado la consulta (:codigo). :detalle',
        'enlace' => 'Ese enlace no es la dirección de un anuncio.', 'anuncio_no_encontrado' => 'CASAFARI no conoce ese anuncio. Prueba con el enlace del mismo inmueble en otro portal.', 'sin_valoracion' => 'el anuncio no da la ubicación o el tipo de inmueble no se puede comparar.',
        'tipo_no_comparable' => 'Ese tipo de inmueble no se puede comparar en CASAFARI.', 'sin_ubicacion' => 'Ese inmueble no tiene ubicación en el mapa. Corrige su dirección y vuelve a probar.', 'sin_superficie' => 'Falta la superficie del inmueble.',
        'payment_required' => 'Se han acabado los tokens de CASAFARI. Hay que contratar el plan o comprar más en su consola.', 'usage_limit_reached' => 'CASAFARI limita cuánto se puede gastar cada tres horas. Vuelve a probar más tarde.', 'request_limit_reached' => 'Demasiadas consultas seguidas a CASAFARI. Espera un minuto y vuelve a probar.', 'daily_limit_reached' => 'Se ha llegado al máximo de CASAFARI por hoy.',
        'invalid_credential' => 'CASAFARI no acepta la clave guardada.', 'unauthorized' => 'CASAFARI no acepta la clave guardada.', 'credential_revoked' => 'La clave de CASAFARI está anulada: crea otra en su consola.', 'account_suspended' => 'La cuenta de CASAFARI está suspendida.', 'not_entitled' => 'El plan de CASAFARI no incluye esa consulta.',
    ],
];
