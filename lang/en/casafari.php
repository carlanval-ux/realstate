<?php

/** «CASAFARI» (App\Casafari, App\Filament\Casafari): private sellers, reports, zones and spending. */
return [
    'sin_clave' => ['titulo' => 'The CASAFARI key is missing', 'texto' => 'Nothing can be queried without it.', 'enlace' => 'Set it in Service providers'],
    'operaciones' => ['sale' => 'Sale', 'rent' => 'Rent'],
    'lugares' => ['region' => 'Region', 'province' => 'Province', 'city' => 'Town', 'district' => 'District', 'neighbourhood' => 'Neighbourhood', 'development' => 'Development'],
    'grupos' => ['vivienda' => 'Flats', 'casa' => 'Houses', 'local' => 'Shops and offices'],
    'tipos' => ['plot' => 'Plot', 'urban_plot' => 'Urban plot', 'room' => 'Room', 'garage' => 'Garage', 'parking' => 'Parking space', 'storage' => 'Storage room', 'warehouse' => 'Warehouse', 'industrial' => 'Industrial unit', 'building' => 'Building', 'hotel' => 'Hotel', 'other' => 'Other', 'apartment' => 'Flat', 'studio' => 'Studio', 'duplex' => 'Duplex', 'penthouse' => 'Penthouse', 'house' => 'House', 'townhouse' => 'Townhouse', 'villa' => 'Villa', 'chalet' => 'Detached house', 'country_house' => 'Country house', 'bungalow' => 'Bungalow', 'country_estate' => 'Country estate', 'retail' => 'Shop', 'office' => 'Office', 'other_commercial' => 'Commercial premises', 'otro' => 'Property'],
    'estados' => ['nuevo' => 'New', 'no_contesta' => 'No answer', 'contactado' => 'Contacted', 'cita' => 'Appointment', 'captado' => 'Won', 'descartado' => 'Discarded'],
    'motivos' => ['zona' => 'We are not interested in the area', 'no_quiere' => 'Does not want an agency', 'vendido' => 'Already sold or let', 'agencia' => 'It is an agency', 'precio' => 'Price out of the market', 'no_encaja' => 'Not a fit for us', 'otro' => 'Other'],
    'situacion' => ['active' => 'Advertised', 'inactive' => 'Withdrawn', 'hold' => 'On hold', 'sold' => 'Sold', 'rented' => 'Rented', 'reserved' => 'Reserved', 'none' => '—'],
    'conservacion' => ['new' => 'New', 'very-good' => 'Very good', 'good' => 'Good', 'used' => 'Used', 'ruin' => 'Needs renovation', 'other' => 'Other'],
    'eventos' => ['new' => 'Listed', 'price_change' => 'Price change', 'decrease' => 'Price cut', 'increase' => 'Price rise', 'status_change' => 'Status change', 'removed' => 'Withdrawn', 'sold' => 'Sold', 'rented' => 'Rented'],

    'gasto' => [
        'precio' => ':euros (:tokens tokens)',
        'precio_entre' => 'between :min and :max (:tokens tokens)',
        'precio_diario' => ':dia each time; per month, :mes',
        'coste' => 'Cost: :precio',
        'aceptar' => 'Accept the price',
        'recordatorio_titulo' => 'Confirm the expense',
        'recordatorio' => 'Remember that this run costs :precio. Do you confirm it?',
        'confirmar' => 'Yes, run it',
        'cubierto' => 'It comes out of the :quedan tokens left in the «:plan» plan: nothing is paid apart.',
        'gratis_agotado' => ':quedan tokens are left in the «:plan» plan, which is not enough: CASAFARI will refuse it until the AI Agent plan (€49 a month) is taken out or tokens are bought.',
        'aparte' => ':quedan tokens are left in the «:plan» plan, which is not enough: :aparte is paid apart, with tokens bought beforehand.',
        'saldo_desconocido' => 'The CASAFARI balance cannot be read right now, so we do not know whether the plan covers it.',
        'tipos' => ['corredor' => 'Turn on the five corridor searches', 'alerta' => 'Create an alert', 'anuncio' => 'Report on a listing', 'cartera' => 'Value one of our properties', 'zona' => 'Report on an area', 'particulares' => 'Look for private sellers', 'diaria' => 'Schedule the automatic search'],
        'explicacion' => [
            'corredor' => 'Schedules Camp de Morvedre and València (every working day) and the three L’Horta comarcas (Monday, Wednesday and Friday) together, at 7:30. Each starts where the last one ended. It does not ask again until you pause it, and stops by itself at the month’s limit.',
            'alerta' => 'CASAFARI will start telling the panel. It is paid when created and for each notice, up to its limit.',
            'anuncio' => 'Who advertises the property, on which portals, since when and its price cuts. With the valuation, also its market price and ten similar properties.',
            'cartera' => 'Market price of one of our properties and the ten most similar ones within a kilometre.',
            'zona' => 'Price per square metre over the last twelve months, how prices spread and how long properties take to sell or rent.',
            'particulares' => 'Brings the private listings published since the last search. The price depends on how many there are and never goes over the maximum shown.',
            'diaria' => 'On the days you choose, at 7:30, it will bring the listings new since the last search; at 10:00 it tells the people chosen by e-mail and WhatsApp. If one falls on a holiday, it searches the next working day. It does not ask again until you turn it off and stops by itself at the monthly limit.',
        ],
    ],

    'avisos' => [
        'diario' => ['titulo' => 'CASAFARI: :gastado spent today', 'texto' => 'Today\'s CASAFARI spending reaches :gastado (:tokens tokens), over the daily warning of :aviso.'],
        'semanal' => ['titulo' => 'CASAFARI: :gastado spent this week', 'texto' => 'This week\'s CASAFARI spending reaches :gastado (:tokens tokens), over the weekly warning of :aviso.'],
        'mensual' => ['titulo' => 'CASAFARI: :gastado spent this month', 'texto' => 'This month\'s CASAFARI spending reaches :gastado (:tokens tokens), over the monthly warning of :aviso.'],
        'limite' => ['titulo' => 'CASAFARI: monthly limit reached', 'texto' => 'The monthly limit of :limite has been reached. The panel will make no more paid queries until next month or until you raise the limit in Service providers.'],
        'saldo' => ['titulo' => 'CASAFARI: :quedan tokens left', 'texto' => ':quedan tokens are left in the CASAFARI «:plan» plan. Once they run out, further queries have to be paid for.'],
        'gratis_agotado' => ['titulo' => 'CASAFARI: the free plan has run out', 'texto' => ':quedan free tokens are left, not enough for another search. To go on, take out the AI Agent plan (€49 a month, 1,500 tokens) in the CASAFARI console.'],
        'agotado' => ['titulo' => 'CASAFARI: the plan\'s tokens have run out', 'texto' => ':quedan tokens are left in the «:plan» plan. Until it renews, each query is paid apart (€0.04 a token) with tokens bought beforehand, from €20.'],
    ],

    'particulares' => [
        'anuncios' => 'Listings', 'graficas' => 'Charts', 'tarjetas' => ['publicados' => 'Published', 'con_telefono' => 'With phone', 'llamados' => 'Already called', 'con_cita' => 'With appointment', 'captados' => 'Won'], 'por_publicacion' => 'by date published', 'por_localidad' => 'By town', 'por_portal' => 'By portal',
        'menu' => 'Private sellers', 'titulo' => 'Owners advertising their property',
        'aviso_titulo' => 'Before you call',
        'aviso' => 'Call only about that property, say from the start who you are and that you saw the listing, and explain that they may ask not to be called again. If they do, press «Do not call again»: their data is deleted and they do not come back. No bulk messages. Data is deleted by itself after 12 months.',
        'visto' => 'Published', 'anuncio' => 'Listing', 'ver' => 'See the listing', 'ver_en' => 'See it on :portal', 'precio' => 'Price', 'dormitorios' => 'Beds', 'telefono' => 'Phone', 'sin_telefono' => 'No phone', 'mismo_telefono' => 'this phone is in :n listings',
        'estado' => 'Status', 'asignado' => 'Handled by', 'nota' => 'Note', 'ciudad' => 'Town', 'sin_localidad' => 'Town not confirmed', 'desde' => 'From', 'hasta' => 'To', 'filtros' => 'Filters', 'sin_descartados' => 'All but the discarded', 'mas_filtros' => 'More filters', 'descartar' => 'Discard the ticked ones', 'descartar_ayuda' => 'They leave the tasks and need no call. Those with an appointment or already signed are not touched. If you make a mistake, filter by «Discarded», tick them and press «Bring back».', 'descartados' => '{0} None discarded|{1} :n discarded|[2,*] :n discarded', 'asignados' => '{0} None assigned|{1} :n assigned|[2,*] :n assigned', 'recuperar' => 'Bring back', 'recuperar_ayuda' => 'Those discarded without having been called are to be called again.', 'recuperados' => '{0} None brought back|{1} :n brought back|[2,*] :n brought back', 'masivo_resto' => 'The rest stay as they were.', 'operacion' => 'Operation', 'con_telefono' => 'With a phone',
        'llamada' => 'Log a call', 'asignar' => 'Assign', 'informe' => 'Property report', 'guardado' => 'Call logged',
        'motivo' => 'Why discarded', 'volver_en' => 'Call again on', 'volver_en_ayuda' => 'That day it appears on the dashboard of whoever handles it. Empty: no reminder.', 'volver_el' => 'call again on :fecha', 'volver_filtro' => 'With a day to call again',
        'volver_tarea' => 'Task: call again', 'volver_tarea_ayuda' => 'Private sellers you left for today or for a day that went by. They go away when the call is logged.',
        'informado' => 'I told them where their data comes from and that they may object', 'informado_ayuda' => 'Required at the first contact (article 14 GDPR).',
        'oposicion' => 'Do not call again', 'oposicion_ayuda' => 'Their data is deleted from all their listings and they will not come back. This cannot be undone.', 'oposicion_hecha' => 'Data deleted: they will not come back', 'oposicion_avisar' => 'If anyone in the team wrote the phone down elsewhere, they must delete it too.',
        'vacio' => 'No private sellers yet', 'vacio_ayuda' => 'An administrator has to add a zone and search in it.',
    ],

    'diario' => [
        'titulo' => 'New private sellers', 'asunto' => '{1} :n new private seller to call|[2,*] :n new private sellers to call', 'nuevos' => '{0} No listing is left|{1} :n new listing|[2,*] :n new listings', 'nada' => 'No new private sellers today',
        'abrir_pdf' => 'Open the report (PDF)', 'abrir_lista' => 'Go to the list', 'telefonos' => 'The phones are in the report. It opens without signing in for :dias days: do not forward it, it holds private sellers’ data.', 'whatsapp' => "PDF report, with the phones: :url\n\nThe link works for :dias days. Do not forward it: it holds private sellers’ data.",
        'dormitorios' => ':n beds', 'mas' => 'And :n more in the report.', 'sin_zona' => 'Other zones', 'pie' => 'Internal document with personal data: do not forward it. CASAFARI data.',
        'tarea' => 'Task: call the new private sellers', 'tarea_ayuda' => 'It goes away by itself once every call is logged. The ones you leave for another day come back that day.', 'anuncios' => 'Listings', 'por_llamar' => 'To call', 'hecha' => 'Mark as done', 'hecha_ayuda' => 'It leaves the dashboard of everyone who is told. The listings not called yet stay in the list of private sellers.',
    ],

    'zonas' => [
        'menu' => 'Automatic capture', 'titulo' => 'Automatic capture of private sellers', 'parada_titulo' => 'CASAFARI: “:lugar” is no longer searched', 'parada' => 'It failed three working days in a row and turned itself off. Reason: :motivo', 'ayuda' => 'A single search in a town measures how many private listings come out a day and what it would cost a month. With that you decide how often to search. Choosing towns is free; you will see the price before searching.',
        'elegir' => 'Choose towns', 'elegir_ayuda' => 'Tick the municipalities, comarcas or provinces of the Comunitat Valenciana where you want to search. Ticking them spends nothing: then you decide, town by town, whether to search only once or how often. A comarca or a province is a single query and costs the same as a town: if you schedule it, do not schedule its towns as well or you will pay twice. For CASAFARI, Sagunto and Puerto de Sagunto are two different places: the comarca Camp de Morvedre has both.', 'ciudades' => 'Towns, comarcas or province', 'provincias' => 'Whole province', 'comarcas' => 'Whole comarca', 'comarca' => 'Comarca :nombre', 'provincia' => 'Province of :nombre', 'operacion_nuevas' => 'Operation of the ones you add', 'guardadas' => 'Towns saved',
        'volumen' => 'New listings a day', 'sin_medir' => 'Not measured', 'coste_mes' => 'Cost a month', 'desde' => 'from', 'a_mano' => 'Choose the place by hand', 'ninguna_encendida' => 'None is scheduled now.', 'total' => '{1} :n town scheduled: about :precio a month.|[2,*] :n towns scheduled: about :precio a month.',
        'lugar' => 'Place', 'lugar_ayuda' => 'Type at least three letters: town, district or neighbourhood. The free plan allows ten places a day.', 'venta_y_alquiler' => 'Sale and rent',
        'dias_atras' => 'Days back in the first search', 'diaria' => 'Frequency', 'apagada' => 'Off', 'encender' => 'Schedule', 'cambiar' => 'Frequency', 'apagar' => 'Turn off', 'diaria_activada' => 'Search scheduled at 7:30',
        'dias' => 'Days it searches', 'dias_ayuda' => 'All five is every working day; only one, once a week. Each search starts where the last one ended.', 'cada_dia' => 'Every working day', 'semanal' => 'Once a week: :dia', 'si_semanal' => ':frecuencia. Once a week: :euros',
        'avisos' => 'Who gets the notices', 'personas' => 'People', 'avisos_guardados' => 'Notices saved', 'avisan' => 'Notices to: :personas.', 'avisos_ayuda' => 'Each person gets the e-mail, the WhatsApp with the report and the task on their dashboard. If you choose several, they share the task: when one marks it as done, it goes away for all.',
        'ultima' => 'Last search', 'buscar' => 'Search now', 'quitar' => 'Remove', 'quitar_ayuda' => 'This zone will no longer be searched. The private sellers already found stay.', 'vacio' => 'No zones',
        'resultado' => ':nuevos new listings; :repetidos were already here.', 'resultado_parcial' => ':nuevos new listings; :repetidos were already here. There were more and it stopped at the maximum cost: the rest comes in the next search.',
    ],

    'informes' => [
        'menu' => 'Reports', 'titulo' => 'CASAFARI reports', 'ayuda' => 'Every report is kept: opening it again is free.', 'informe' => 'Report',
        'nuevo_anuncio' => 'On a listing', 'nuevo_cartera' => 'On one of our properties', 'nuevo_zona' => 'On an area', 'tipo_anuncio' => 'Listing report', 'tipo_cartera' => 'Valuation of our property', 'tipo_zona' => 'Area report', 'tipo_consulta' => 'Query',
        'enlace' => 'Listing link', 'enlace_ayuda' => 'The full address of the listing on the portal or the agency\'s website.', 'con_valoracion' => 'Include a valuation with ten similar properties', 'inmueble' => 'Property', 'tipo_inmueble' => 'Property type',
        'fecha' => 'Date', 'tipo' => 'Type', 'autor' => 'Made by', 'coste' => 'Cost', 'volver' => 'Back to reports', 'imprimir' => 'Print or save as PDF', 'vacio' => 'No reports yet', 'vacio_ayuda' => 'Administrators create them; the team can see them.',
    ],

    'hoja' => [
        'operacion' => 'Operation', 'precio' => 'Price', 'precio_m2' => 'Price per m²', 'superficie' => 'Area', 'parcela' => 'Plot', 'dormitorios' => 'Bedrooms', 'banos' => 'Bathrooms', 'ano' => 'Year built', 'energia' => 'Energy rating', 'conservacion' => 'Condition', 'estado' => 'Status', 'desde' => 'Since', 'lugar' => 'Place', 'referencia' => 'Reference',
        'ver_anuncio' => 'See the listing', 'ver' => 'See', 'valoracion' => 'Indicative valuation', 'rapida' => 'Quick sale', 'mercado' => 'Market price', 'alto' => 'Above the market', 'medias' => 'Average of the similar ones: :precio (:m2), :dias days on the market.', 'sin_valoracion' => 'No valuation: :motivo',
        'comparables' => 'Similar properties', 'distancia' => 'Distance', 'dias' => 'Days', 'anuncios' => 'Where it is advertised', 'donde' => 'Where', 'agencia' => 'Agency', 'historial' => 'History', 'fecha' => 'Date', 'que' => 'What happened', 'antes' => 'Before', 'despues' => 'After',
        'evolucion' => 'Price per square metre, month by month', 'precios' => 'How prices spread', 'tiempos' => 'Time on the market', 'tramo' => 'Price band', 'inmuebles' => 'Properties', 'dias_media' => 'Average days', 'media' => 'the average is here', 'falta' => '«:parte» is missing: :motivo',
        'nota' => 'CASAFARI data as of :fecha, on asking prices, not closing prices. It is an indicative commercial valuation, not an official appraisal.',
    ],

    'periodo' => [
        'titulo' => 'Period', 'elegir' => ['hoy' => 'Today', 'semana' => '7 days', 'mes' => 'One month', 'trimestre' => 'Three months', 'ano' => 'One year', 'fechas' => 'Choose dates'], 'desde' => 'From', 'hasta' => 'To',
        'rango' => 'From :desde to :hasta', 'por' => ['dia' => 'by day', 'semana' => 'by week', 'mes' => 'by month'], 'actual' => 'This period', 'anterior' => 'Previous period',
        'mas' => ':n more than before', 'menos' => ':n fewer than before', 'igual' => 'Same as before', 'tabla' => 'See the numbers', 'vacio' => 'Nothing in this period',
    ],

    'consumo' => [
        'evolucion' => 'Trend', 'gastado' => 'Spent (€)', 'en_que' => 'On what', 'precios_pestana' => 'Prices and plan',
        'menu' => 'Spending', 'titulo' => 'CASAFARI spending', 'configurar' => 'Set warnings and limit', 'quedan' => 'Tokens left', 'plan' => '«:plan» plan', 'sin_respuesta' => 'CASAFARI is not answering now', 'hasta' => 'At the pace of the last 7 days they last until :fecha', 'parada' => 'The account is stopped: :motivo',
        'periodos' => ['diario' => 'Today', 'semanal' => 'This week', 'mensual' => 'This month'], 'tokens' => ':n tokens', 'aviso_en' => 'Warning at :euros', 'tope' => 'Limit: at :euros the panel stops querying',
        'cuando_titulo' => 'When we pay', 'ahora' => 'now',
        'cuando' => [
            'gratis' => ['titulo' => '1. Free plan', 'texto' => '1,000 trial tokens with no end date. While they last, nothing is paid. When they run out, CASAFARI stops answering: there are no surprise charges.'],
            'plan' => ['titulo' => '2. AI Agent plan', 'texto' => '€49 a month, before VAT, with 1,500 tokens. What fits in there is not paid apart. Unused ones do not carry over.'],
            'aparte' => ['titulo' => '3. Beyond the plan', 'texto' => '€0.04 a token, before VAT, and only with tokens bought beforehand, from €20. Without them CASAFARI refuses the query.'],
        ],
        'precios_titulo' => 'What each run costs', 'precios_nota' => 'Only administrators run them, with two confirmations. 1 token = €0.04, before VAT.',
        'precios' => ['anuncio' => 'Report on a listing', 'anuncio_valoracion' => 'Report on a listing with valuation', 'cartera' => 'Value one of our properties', 'zona' => 'Report on an area', 'particulares' => 'Look for private sellers in a zone'],
        'movimientos' => 'Every charge', 'fecha' => 'Date', 'operacion' => 'Query', 'quien' => 'Who', 'coste' => 'Cost', 'resultado' => 'Result', 'correcta' => 'Done', 'automatica' => 'Automatic search', 'fuera' => 'Outside the panel', 'periodo' => 'Period', 'vacio' => 'Nothing has been spent yet',
        'operaciones' => ['alerta_crear' => 'Alert created', 'alerta' => 'Alert notice', 'particulares' => 'Page of private sellers', 'comparables' => 'Valuation with similar ones', 'resolver' => 'Find the property of a listing', 'inmueble' => 'Property record', 'evolucion' => 'Price trend', 'precios' => 'Price spread', 'tiempos' => 'Time on the market', 'fuera_del_panel' => 'Spent from Claude or the console'],
    ],

    'claude' => [
        'titulo' => 'Connect CASAFARI to Claude', 'ayuda' => 'To ask Claude with CASAFARI data. Mind that what is done from Claude spends from the same account and does not go through this panel\'s two confirmations; here it will show as «Outside the panel».',
        'pasos' => [
            'On claude.ai, open Customize → Connectors and press «+» → «Add custom connector».',
            'Name: Casafari. Address: :direccion',
            'Press «Connect» and sign in with the company\'s CASAFARI account.',
            'To check it for free, ask Claude: «How many CASAFARI tokens do I have left?».',
        ],
    ],

    'errores' => [
        'en_marcha' => 'That search is already running. Wait for it to finish.',
        'ciudad' => 'We could not find «:ciudad» in CASAFARI with certainty. Press the three dots of its row and «Choose the place by hand». Nothing was spent.', 'sin_clave' => 'The CASAFARI key is missing.', 'solo_administradores' => 'Only an administrator can run paid queries.', 'limite' => 'Not done: it would go over the monthly limit of :limite (:gastado so far). It is set in Service providers.',
        'sin_respuesta' => 'CASAFARI did not answer. It is not repeated by itself so as not to pay twice: look in «Spending» before running it again.', 'otro' => 'CASAFARI refused the query (:codigo). :detalle',
        'enlace' => 'That link is not the address of a listing.', 'anuncio_no_encontrado' => 'CASAFARI does not know that listing. Try the link of the same property on another portal.', 'sin_valoracion' => 'the listing gives no location or that type of property cannot be compared.',
        'tipo_no_comparable' => 'That type of property cannot be compared in CASAFARI.', 'sin_ubicacion' => 'That property has no place on the map. Correct its address and try again.', 'sin_superficie' => 'The property\'s area is missing.',
        'payment_required' => 'The CASAFARI tokens have run out. Take out the plan or buy more in its console.', 'usage_limit_reached' => 'CASAFARI limits how much can be spent every three hours. Try again later.', 'request_limit_reached' => 'Too many CASAFARI queries in a row. Wait a minute and try again.', 'daily_limit_reached' => 'CASAFARI\'s maximum for today has been reached.',
        'invalid_credential' => 'CASAFARI does not accept the saved key.', 'unauthorized' => 'CASAFARI does not accept the saved key.', 'credential_revoked' => 'The CASAFARI key is revoked: create another in its console.', 'account_suspended' => 'The CASAFARI account is suspended.', 'not_entitled' => 'The CASAFARI plan does not include that query.',
    ],
];
