<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Str;
use Liberu\RealEstate\Properties\Models\Property;
use Liberu\RealEstate\Properties\Models\Region;

/**
 * «Detalles» of a property (a partner's request, 02/12/2026, after a listing of another portal): the fixed list of
 * details, grouped as on the website («Detalles de la propiedad», «Información sobre eficiencia energética»).
 *
 * One list serves the panel (statePath), the public catalog (rows in es/en/tr/va), the AI writer (facts) and the
 * collaborators' import (fromListing). Details without a Liberu column live in the package's own JSON column
 * `characteristics` (key => value, unused until now); the rest point at their existing columns (bedrooms, epc…).
 * Labels: lang/{es,en,tr,va}/catalogo.php, `detalle.<key>` and `opcion.<key>.<option>`.
 */
final class PropertyDetails
{
    /**
     * group => key => [kind, options (option => words that announce it, most specific first), path].
     * Kinds: int, m2, kwh, kg, year, letter (A–G), one (one option), many (several options).
     * Path: where the value lives (default `characteristics.<key>`).
     */
    /** Options of a yes/no detail (labels: `opcion.si_no`). */
    private const YES_NO = ['si' => ['si', 'yes', 'true'], 'no' => ['no', 'false']];

    public const GROUPS = [
        'propiedad' => [
            'tipologia' => ['one', [
                'chalet_pareado' => ['pareado', 'semi-detached', 'semi detached', 'semiadosado'],
                'chalet_adosado' => ['adosad', 'terraced', 'townhouse', 'casa unifamiliar adosada'],
                'chalet_independiente' => ['chalet independiente', 'independiente', 'detached', 'villa', 'chalet'],
                'casa_rural' => ['casa rural', 'casa de campo', 'finca', 'masia', 'country house', 'cortijo'],
                'atico' => ['atico', 'penthouse'],
                'duplex' => ['duplex'],
                'estudio' => ['estudio', 'studio', 'loft'],
                'bajo' => ['planta baja', 'bajo', 'ground floor'],
                'apartamento' => ['apartamento', 'apartment'],
                'piso' => ['piso', 'flat', 'vivienda'],
                'casa' => ['casa', 'house', 'unifamiliar'],
            ]],
            'dormitorios' => ['int', [], 'bedrooms'],
            'habitaciones_total' => ['int'],
            'banos' => ['int', [], 'bathrooms'],
            'salones' => ['int', [], 'reception_rooms'],
            'planta' => ['one', []],   // options: see floorOptions()
            'plantas' => ['int'],
            'garajes' => ['int'],
            'plazas_aparcamiento' => ['int'],
            'superficie_construida' => ['m2', [], 'area_sqft'],
            'superficie_util' => ['m2'],
            'superficie_parcela' => ['m2'],
            'cocina' => ['one', [
                'kitchenette' => ['kitchenette', 'cocina americana pequena'],
                'office' => ['office', 'comedor', 'eat-in', 'dining'],
                'americana' => ['americana', 'abierta', 'open', 'integrada'],
                'independiente' => ['independiente', 'separada', 'separate', 'cerrada'],
            ]],
            'amueblado' => ['one', [
                'sin_amueblar' => ['sin amueblar', 'sin muebles', 'unfurnished', 'vacio', 'no'],
                'parcialmente' => ['parcial', 'semi', 'partly', 'partially'],
                'amueblado' => ['amueblado', 'furnished', 'con muebles', 'si', 'yes'],
            ]],
            'acristalamiento' => ['one', [
                'triple' => ['triple'],
                'doble' => ['doble', 'double', 'climalit'],
                'simple' => ['simple', 'single', 'sencillo'],
            ]],
            'carpinteria' => ['one', [
                'aluminio_rpt' => ['rotura de puente', 'rpt', 'thermal break'],
                'pvc' => ['pvc'],
                'madera' => ['madera', 'wood', 'timber'],
                'aluminio' => ['aluminio', 'aluminium', 'aluminum'],
                'metal' => ['metal', 'hierro', 'acero', 'steel', 'iron'],
            ]],
            'tv' => ['many', [
                'antena' => ['antena', 'tdt', 'aerial', 'antenna'],
                'satelite' => ['satelite', 'parabolica', 'satellite'],
                'cable' => ['cable'],
                'iptv' => ['iptv'],
            ]],
            'internet' => ['many', [
                'fibra' => ['fibra', 'fiber', 'fibre'],
                'adsl' => ['adsl', 'dsl'],
                'cable' => ['cable'],
                'satelite' => ['satelite', 'satellite'],
                'movil' => ['4g', '5g', 'movil', 'mobile'],
            ]],
            'suelos' => ['many', [
                'gres' => ['gres', 'porcelanico', 'porcelain'],
                'baldosa' => ['baldosa', 'azulejo', 'ceramic', 'tile'],
                'marmol' => ['marmol', 'marble'],
                'terrazo' => ['terrazo'],
                'parquet' => ['parquet'],
                'tarima' => ['tarima', 'hardwood', 'wooden'],
                'laminado' => ['laminado', 'laminate'],
                'microcemento' => ['microcemento', 'microcement'],
                'vinilico' => ['vinilic', 'vinilo', 'vinyl'],
            ]],
            'orientacion' => ['many', [
                'noreste' => ['noreste', 'nordeste', 'north-east', 'northeast'],
                'noroeste' => ['noroeste', 'north-west', 'northwest'],
                'sureste' => ['sureste', 'sudeste', 'south-east', 'southeast'],
                'suroeste' => ['suroeste', 'sudoeste', 'south-west', 'southwest'],
                'norte' => ['norte', 'north'],
                'sur' => ['sur', 'south'],
                'oeste' => ['oeste', 'west'],
                'este' => ['este', 'east'],
            ]],
            'estado' => ['one', [
                'segunda_mano' => ['segunda mano', 'second hand', 'second-hand', 'resale'],
                'obra_nueva' => ['obra nueva', 'a estrenar', 'new build', 'brand new', 'nuevo', 'new'],
                'a_reformar' => ['a reformar', 'para reformar', 'reformar', 'needs renovation', 'to renovate', 'to reform'],
                'reformado' => ['reformad', 'renovated', 'refurbished'],
                'buen_estado' => ['buen estado', 'good condition', 'bueno', 'good'],
            ]],
            // Yes/no (Grocasa's «Características del inmueble», 02/12/2026): a «No» is a fact too, so both are kept.
            'ascensor' => ['one', self::YES_NO],
            'balcon' => ['one', self::YES_NO],
            'terraza' => ['one', self::YES_NO],
            'jardin' => ['one', self::YES_NO],
            'patio' => ['one', self::YES_NO],
            'aire_acondicionado' => ['one', self::YES_NO],
            'puerta_blindada' => ['one', self::YES_NO],
            'domotica' => ['one', self::YES_NO],
            // The rest of Grocasa's yes/no data (owner, 02/12/2026: «cuanto más, mejor»).
            'armarios_empotrados' => ['one', self::YES_NO],
            'cocina_equipada' => ['one', self::YES_NO],
            'suite_con_bano' => ['one', self::YES_NO],
            'lavadero' => ['one', self::YES_NO],
            'barbacoa' => ['one', self::YES_NO],
            'salida_humos' => ['one', self::YES_NO],
            'alarma' => ['one', self::YES_NO],
            'videoportero' => ['one', self::YES_NO],
        ],
        'finca' => [   // Grocasa's «Características de la finca»
            'parking' => ['one', self::YES_NO],
            'tipo_via' => ['one', [
                'avenida' => ['avenida', 'avinguda', 'avda', 'avenue'],
                'plaza' => ['plaza', 'placa', 'square'],
                'paseo' => ['paseo', 'passeig', 'promenade'],
                'carretera' => ['carretera', 'road'],
                'ronda' => ['ronda'],
                'travesia' => ['travesia', 'travessia'],
                'urbanizacion' => ['urbanizacion', 'urbanitzacio'],
                'partida' => ['partida', 'paraje', 'diseminado'],
                'camino' => ['camino', 'cami', 'lane'],
                'calle' => ['calle', 'carrer', 'street'],
            ]],
            'trastero' => ['one', self::YES_NO],
            'primera_linea_mar' => ['one', self::YES_NO],
            'piscina_comunitaria' => ['one', self::YES_NO],
            'piscina_privada' => ['one', self::YES_NO],
            'conserje' => ['one', self::YES_NO],
            'vigilancia' => ['one', self::YES_NO],
            'puerta_automatica' => ['one', self::YES_NO],
            'zonas_comunes' => ['one', self::YES_NO],
            'zona_deportiva' => ['one', self::YES_NO],
            'zona_infantil' => ['one', self::YES_NO],
            'gastos_comunidad' => ['eur_mes', [], 'service_charge'],
            'ibi' => ['eur_anio'],
        ],
        'energia' => [
            'anio' => ['year', [], 'year_built'],
            'clase_energetica' => ['letter', [], 'energy_rating'],
            'certificado' => ['one', [
                'en_tramite' => ['tramite', 'in process', 'pending'],
                'exento' => ['exento', 'exempt'],
                'no' => ['no disponible', 'sin certificado'],
                'si' => ['si', 'yes', 'disponible', 'available'],
            ]],
            'certificado_tipo' => ['one', [
                'consumo' => ['consumo', 'consumption'],
                'demanda' => ['demanda', 'demand'],
            ]],
            'consumo' => ['kwh', [], 'epc.consumo_kwh_m2_ano'],
            'clase_emisiones' => ['letter', [], 'epc.calificacion_emisiones'],
            'emisiones' => ['kg', [], 'epc.emisiones_kg_co2_m2_ano'],
            'calefaccion' => ['many', [
                'suelo_radiante' => ['suelo radiante', 'underfloor', 'radiant floor'],
                'radiadores' => ['radiador', 'radiator'],
                'conductos' => ['conducto', 'ducted', 'duct'],
                'splits' => ['split'],
                'estufa' => ['estufa', 'stove'],
                'chimenea' => ['chimenea', 'fireplace'],
                'central' => ['central', 'comunitaria', 'communal'],
                'individual' => ['individual'],
            ]],
            'energia_fuente' => ['many', [
                'bomba_calor' => ['bomba de calor', 'aerotermia', 'heat pump', 'aerothermal'],
                'gas_natural' => ['gas natural', 'natural gas', 'gas ciudad'],
                'propano' => ['propano', 'butano', 'propane', 'butane', 'glp'],
                'gasoil' => ['gasoil', 'gasoleo', 'diesel', 'heating oil'],
                'electricidad' => ['electric', 'electricidad'],
                'solar' => ['solar'],
                'biomasa' => ['biomasa', 'pellet', 'biomass'],
                'lena' => ['lena', 'firewood'],
            ]],
            'placas_solares' => ['one', self::YES_NO],
        ],
        // «Inteligencia inmobiliaria» (#192): what a valuation or an investment analysis needs from the file, with the
        // origin of each surface (the cadastral surface is never the useful one). Panel only: see PRIVATE_GROUPS.
        // Labels: lang/*/inteligencia_pantallas.php (`detalles.*`), see trans().
        'inteligencia' => [
            'superficie_construida_origen' => ['one', self::SURFACE_ORIGINS],
            'superficie_util_origen' => ['one', self::SURFACE_ORIGINS],
            'superficie_catastral' => ['m2'],
            'ano_reforma' => ['year'],
            'vistas' => ['many', [
                'mar' => ['mar', 'sea'], 'montana' => ['montana', 'mountain'], 'ciudad' => ['ciudad', 'city'],
                'parque' => ['parque', 'park'], 'despejadas' => ['despejad', 'open'], 'interior' => ['interior', 'patio de luces'],
            ]],
            'ocupacion' => ['one', [
                'libre' => ['libre', 'vacia', 'vacant'], 'propietario' => ['propietario', 'owner'], 'alquilado' => ['alquilad', 'rented', 'let'],
                'ocupado_sin_titulo' => ['sin titulo', 'okupa', 'squat'],
            ]],
        ],
    ];

    /** Groups never shown on the website nor given to the AI writer: internal data of the file. */
    public const PRIVATE_GROUPS = ['inteligencia'];

    /** Where a surface comes from (same keys as App\Intelligence\Data\Models\Concerns\HasSurfaces::SURFACE_ORIGINS). */
    private const SURFACE_ORIGINS = ['catastro' => [], 'escritura' => [], 'visita' => [], 'declarado' => [], 'anuncio' => []];

    /** Import: «label → value» rows of a listing («otros») that may hold a detail, by ascii-lowercased label. */
    private const IMPORT_LABELS = [
        'plantas' => '/^(n(umero|o|º)?\.? de )?(plantas|alturas|floors|storeys|stories)\b/',
        'habitaciones_total' => '/^(estancias|rooms|total rooms|num(ber)? of rooms|habitaciones totales)$/',
        'garajes' => '/^(n(umero|o|º)?\.? de )?(plazas? de )?(garajes?|garages?|cocheras?)( incluidas?( en el precio)?)?$/',
        'plazas_aparcamiento' => '/^(n(umero|o|º)?\.? de )?(plazas? de )?(aparcamientos?|parkings?|estacionamientos?|parking spaces?)$/',
        'orientacion' => '/^(orientacion|orientation|fachada a)$/',
        'estado' => '/^(estado( de conservacion)?|conservacion|condicion|condition)$/',
        'certificado' => '/^(certificado( energetico)?( disponible)?|energy certificate)$/',
        // Yes/no (a «Sí», «No», «Yes»… value, or the bare name in a feature list): any collaborator's way of naming them.
        'ascensor' => '/^(ascensor|elevador|elevator|lift)$/',
        'balcon' => '/^(balcon(es)?|balcony|balconies)$/',
        'terraza' => '/^(terrazas?|terrace|terraces)$/',
        'jardin' => '/^(jardin( privado)?|garden|private garden)$/',
        'patio' => '/^(patio|courtyard)$/',
        'aire_acondicionado' => '/^(aire acond(icionado)?|a\/a|aa|air[ -]?con(ditioning)?|climatizacion)$/',
        'puerta_blindada' => '/^(puerta (blindada|acorazada)|security door|armou?red door)$/',
        'domotica' => '/^(domotica|home automation|smart home)$/',
        'parking' => '/^(parking|garaje|garage|aparcamiento|plaza de garaje)$/',
        'tipo_via' => '/^(tipo de (via|calle)|street type)$/',
        'trastero' => '/^(trastero|storage( room)?|storeroom)$/',
        'primera_linea_mar' => '/^((1a|primera) linea( de (mar|playa))?|beachfront|seafront|frente al mar)$/',
        'piscina_comunitaria' => '/^(piscina (comunit(aria)?|compartida)|communal pool|community pool|shared pool)$/',
        'piscina_privada' => '/^(piscina privada|private pool)$/',
        'conserje' => '/^(conserje|portero|concierge|porter|doorman)$/',
        'armarios_empotrados' => '/^(armarios? empotrados?|built-?in wardrobes?|fitted wardrobes?)$/',
        'cocina_equipada' => '/^(cocina (equipada|amueblada)|fitted kitchen|equipped kitchen|full kitchen)$/',
        'suite_con_bano' => '/^((dormitorio )?suite( con bano)?|en-?suite( bathroom)?)$/',
        'lavadero' => '/^(lavadero|zona de lavado|laundry( room)?|utility room)$/',
        'barbacoa' => '/^(barbacoa|barbecue|bbq)$/',
        'salida_humos' => '/^(salida de humos|extraccion de humos|smoke outlet|exhaust( pipe| flue)?)$/',
        'alarma' => '/^(alarma|sistema de alarma|security alarm|alarm( system)?)$/',
        'videoportero' => '/^(videoportero|video ?intercom|video door ?phone)$/',
        'vigilancia' => '/^(vigilancia( 24 ?h)?|seguridad( 24 ?h)?|vigilante|security staff|security guard)$/',
        'puerta_automatica' => '/^(puerta (automatica|de garaje automatica)|automatic gate|electric gate)$/',
        'zonas_comunes' => '/^(zonas? comun(es|itarias?)|communal (areas?|gardens?)|community area)$/',
        'zona_deportiva' => '/^(zona deportiva|pista (de )?(padel|tenis)|sports? (area|facilities))$/',
        'zona_infantil' => '/^(zona infantil|parque infantil|play ?ground|children.?s (area|play area))$/',
        'ibi' => '/^(ibi|impuesto de bienes inmuebles|property tax)$/',
        'placas_solares' => '/^(energia solar|placas solares|paneles solares|fotovoltaica|solar panels?|solar energy)$/',
        'cocina' => '/cocina|kitchen/',
        'amueblado' => '/amueblad|mueble|furnish/',
        'acristalamiento' => '/acristal|ventana|glazing|vidrio|cristal|window|carpinter/',   // «Carpintería: aluminio con climalit»
        'carpinteria' => '/carpinter|marco|ventana|frame|window/',
        'tv' => '/\btv\b|televisi|antena|satelit/',
        'internet' => '/internet|fibra|wifi|adsl|broadband/',
        'suelos' => '/^(tipo de )?(suelos?|pavimentos?|flooring|solados?)$/',
        'certificado_tipo' => '/tipo de certificado|certificate type/',
        'calefaccion' => '/calefacc|heating|climatiz|suelo radiante/',
        'energia_fuente' => '/calefacc|heating|fuente de energ|energy source|combustible|fuel|agua caliente|hot water/',
    ];

    /** Official colours of the energy label (A dark green … G red). */
    public const LETTER_COLORS = ['A' => '#00a651', 'B' => '#50b848', 'C' => '#bfd730', 'D' => '#fff200', 'E' => '#fdb913', 'F' => '#f37021', 'G' => '#ed1c24'];

    /** Province slug => autonomous community key (lang catalogo.comunidad.<key>). */
    private const COMMUNITIES = [
        'comunidad-valenciana' => ['valencia', 'valencia-valencia', 'alicante', 'alacant', 'alicante-alacant', 'castellon', 'castello', 'castellon-castello', 'castellon-de-la-plana'],
        'cataluna' => ['barcelona', 'girona', 'gerona', 'lleida', 'lerida', 'tarragona'],
        'andalucia' => ['almeria', 'cadiz', 'cordoba', 'granada', 'huelva', 'jaen', 'malaga', 'sevilla'],
        'madrid' => ['madrid'],
        'murcia' => ['murcia'],
        'baleares' => ['baleares', 'illes-balears', 'islas-baleares', 'mallorca'],
        'canarias' => ['las-palmas', 'santa-cruz-de-tenerife'],
        'aragon' => ['huesca', 'teruel', 'zaragoza'],
        'castilla-la-mancha' => ['albacete', 'ciudad-real', 'cuenca', 'guadalajara', 'toledo'],
        'castilla-y-leon' => ['avila', 'burgos', 'leon', 'palencia', 'salamanca', 'segovia', 'soria', 'valladolid', 'zamora'],
        'extremadura' => ['badajoz', 'caceres'],
        'galicia' => ['a-coruna', 'la-coruna', 'lugo', 'ourense', 'orense', 'pontevedra'],
        'asturias' => ['asturias'],
        'cantabria' => ['cantabria'],
        'pais-vasco' => ['alava', 'araba', 'gipuzkoa', 'guipuzcoa', 'bizkaia', 'vizcaya'],
        'navarra' => ['navarra'],
        'la-rioja' => ['la-rioja'],
        'ceuta' => ['ceuta'],
        'melilla' => ['melilla'],
    ];

    /** @return array<string, array{0: string, 1: array<string, list<string>>, 2: string}> key => [kind, options, path] */
    public static function all(): array
    {
        $out = [];
        foreach (self::GROUPS as $keys) {
            foreach ($keys as $key => $spec) {
                $options = $key === 'planta' ? self::floorOptions() : ($spec[1] ?? []);
                $out[$key] = [$spec[0], $options, $spec[2] ?? 'characteristics.'.$key];
            }
        }

        return $out;
    }

    /** Floors: basement, ground, mezzanine, «principal», 1–40 and penthouse floor. */
    public static function floorOptions(): array
    {
        $numbers = [];
        foreach (range(1, 40) as $n) {
            $numbers[(string) $n] = [];
        }

        return ['semisotano' => ['semisotano', 'semi-basement'], 'sotano' => ['sotano', 'basement'], 'bajo' => ['bajo', 'baja', 'ground'],
            'entresuelo' => ['entresuelo', 'entreplanta', 'mezzanine'], 'principal' => ['principal']] + $numbers + ['atico' => ['atico', 'penthouse', 'top floor']];
    }

    /** Label of a detail in a language (Castilian as fallback). */
    public static function label(string $key, string $locale = 'es'): string
    {
        return self::trans('detalle.'.$key, $locale) ?? $key;
    }

    /** Label of an option (a floor number is itself). */
    public static function optionLabel(string $key, string $option, string $locale = 'es'): string
    {
        return is_numeric($option) ? $option : (self::trans('opcion.'.$key.'.'.$option, $locale) ?? self::trans('opcion.si_no.'.$option, $locale) ?? $option);
    }

    /** @return array<string, string> option => Castilian label, for the panel's selects */
    public static function options(string $key): array
    {
        return collect(self::all()[$key][1])->mapWithKeys(fn ($words, $option): array => [(string) $option => self::optionLabel($key, (string) $option)])->all();
    }

    /** Stored value of a detail, or null when empty. */
    public static function value(Property $p, string $key): mixed
    {
        [$kind, $options, $path] = self::all()[$key];
        $value = data_get($p, $path);
        if ($kind === 'many') {
            $value = array_values(array_intersect(array_map('strval', array_keys($options)), (array) $value));

            return $value === [] ? null : $value;
        }
        if ($kind === 'one') {
            return is_scalar($value) && array_key_exists((string) $value, $options) ? (string) $value : null;
        }
        if ($kind === 'letter') {
            $letter = strtoupper(trim((string) $value));

            return isset(self::LETTER_COLORS[$letter]) ? $letter : null;
        }
        if (! is_numeric($value) || (float) $value <= 0) {
            return null;
        }

        return in_array($kind, ['int', 'year'], true) ? (int) $value : (float) $value;
    }

    /** Value as text in a language («Bomba de calor, Estufa», «269 m²»). */
    public static function display(string $key, mixed $value, string $locale = 'es'): string
    {
        $kind = self::all()[$key][0];
        $number = fn (float $n): string => rtrim(rtrim(number_format($n, 2, $locale === 'en' ? '.' : ',', $locale === 'en' ? ',' : '.'), '0'), ',.');

        return match ($kind) {
            'many' => implode(', ', array_map(fn (string $o): string => self::optionLabel($key, $o, $locale), (array) $value)),
            'one' => self::optionLabel($key, (string) $value, $locale),
            'm2' => $number((float) $value).' m²',
            'kwh' => $number((float) $value).' kWh/m² '.self::trans('unidad.anio', $locale),
            'kg' => $number((float) $value).' kg CO₂/m² '.self::trans('unidad.anio', $locale),
            'eur_mes' => $number((float) $value).' €/'.self::trans('unidad.mes', $locale),
            'eur_anio' => $number((float) $value).' €/'.self::trans('unidad.anio', $locale),
            default => (string) $value,
        };
    }

    /**
     * The «Detalles» of the public catalog: groups with their filled rows only (empty details never go out).
     *
     * @return list<array{grupo: string, titulo: string, filas: list<array<string, mixed>>}>
     */
    public static function rows(Property $p, string $locale): array
    {
        $groups = [];
        foreach (array_diff_key(self::GROUPS, array_flip(self::PRIVATE_GROUPS)) as $group => $keys) {
            $rows = [];
            foreach (array_keys($keys) as $key) {
                if (($value = self::value($p, $key)) === null) {
                    continue;
                }
                $row = ['clave' => $key, 'etiqueta' => self::label($key, $locale), 'valor' => self::display($key, $value, $locale), 'codigo' => $value];
                if (self::all()[$key][0] === 'letter') {
                    $row['color'] = self::LETTER_COLORS[$value];
                }
                $rows[] = $row;
            }
            if ($rows !== []) {
                $groups[] = ['grupo' => $group, 'titulo' => (string) self::trans('grupo.'.$group, $locale), 'filas' => $rows];
            }
        }

        return $groups;
    }

    /** @return array<string, string> Castilian label => value: what the AI writer may say (only the filled details) */
    public static function facts(Property $p): array
    {
        $out = [];
        foreach (array_keys(self::all()) as $key) {
            if (self::isPrivate($key)) {
                continue;
            }
            if (($value = self::value($p, $key)) !== null) {
                $out[self::label($key)] = self::display($key, $value);
            }
        }

        return $out;
    }

    /** Autonomous community of a province («Comunidad Valenciana»), in a language, or null when unknown. */
    public static function community(?Region $region, string $locale = 'es'): ?string
    {
        $slug = $region ? Str::slug((string) ($region->slug ?: $region->name)) : '';
        foreach (self::COMMUNITIES as $key => $provinces) {
            if (in_array($slug, $provinces, true)) {
                return self::trans('comunidad.'.$key, $locale);
            }
        }

        return null;
    }

    /**
     * Panel form data before saving: `characteristics` and `epc` without the empty fields, keeping what the form does
     * not show (the importer's copy of the letter in `epc`).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function fromForm(array $data, ?Property $record = null): array
    {
        foreach (['characteristics', 'epc'] as $column) {
            if (array_key_exists($column, $data)) {
                $merged = self::clean(array_merge((array) $record?->{$column}, (array) $data[$column]));
                $data[$column] = $merged === [] && $column === 'epc' ? null : $merged;
            }
        }

        return $data;
    }

    /** Without empty values. */
    public static function clean(mixed $characteristics): array
    {
        $out = [];
        foreach (is_array($characteristics) ? $characteristics : [] as $key => $value) {
            if (is_array($value)) {
                $value = array_values(array_filter($value, 'filled'));
            }
            if (filled($value)) {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    /**
     * Details a collaborator's listing states (importer's keys and «label → value» rows): only what it says, never a guess.
     *
     * @param  array<string, mixed>  $l
     * @return array<string, mixed> key => value for `characteristics`
     */
    public static function fromListing(array $l): array
    {
        $all = self::all();
        $text = fn (mixed $v): string => is_scalar($v) ? ' '.Str::lower(Str::ascii((string) $v)).' ' : '';
        $number = fn (mixed $v): ?float => \App\Collaborators\Import\CollaboratorImports::number(is_string($v) || is_int($v) || is_float($v) ? $v : null);
        $out = [];

        $out['tipologia'] = self::match('tipologia', $text($l['tipo'] ?? null), $all) ?? self::match('tipologia', $text($l['titulo'] ?? null), $all);
        $out['superficie_util'] = $number($l['m2_util'] ?? null);
        $out['superficie_parcela'] = $number($l['m2_parcela'] ?? null);
        $out['ibi'] = $number($l['ibi'] ?? null);   // community fees go to their own column (service_charge)
        $out['planta'] = self::floor($text($l['planta'] ?? null));
        $out['orientacion'] = self::match('orientacion', $text($l['orientacion'] ?? null), $all);
        $out['estado'] = self::match('estado', $text($l['estado'] ?? null), $all);
        if (in_array('Amueblado', (array) ($l['caracteristicas'] ?? []), true)) {
            $out['amueblado'] = 'amueblado';
        }
        $energy = $text($l['energia_letra'] ?? null);
        if (preg_match('/(?<![a-z])[a-g](?![a-z])/', $energy) || str_contains($energy, 'tramite') || str_contains($energy, 'exento')) {
            $out['certificado'] = self::match('certificado', $energy, $all) ?? 'si';
        }

        // «Label → value» rows: the collaborator's own correspondences first (staff, in its «Importación»), then the
        // common dictionary (IMPORT_LABELS). What neither understands stays only in «Datos importados del colaborador».
        $own = self::correspondences($l['_correspondencias'] ?? null);
        foreach ((array) ($l['otros'] ?? []) as $label => $value) {
            $label = self::labelKey((string) $label);
            $mapped = $own[$label] ?? null;
            foreach ($mapped !== null ? [$mapped] : self::dictionary($label) as $key) {
                $found = self::read($key, $value, $label, $all);
                if ($found !== null && $found !== []) {
                    $out[$key] = $all[$key][0] === 'many' ? array_values(array_unique([...(array) ($out[$key] ?? []), ...$found]))
                        : ($mapped !== null ? $found : ($out[$key] ?? $found));
                }
            }
        }
        // A yes/no detail named in a feature list («Ascensor», «Lift») is a «Sí»; its absence says nothing.
        foreach ((array) ($l['caracteristicas'] ?? []) as $feature) {
            foreach (self::dictionary(self::labelKey((string) $feature)) as $key) {
                if ($all[$key][1] === self::YES_NO) {
                    $out[$key] ??= 'si';
                }
            }
        }

        // Exact details from a site adapter (GrocasaPage): an option key, or words that announce one («Calle»).
        foreach ((array) ($l['detalles'] ?? []) as $key => $value) {
            if (isset($all[$key]) && $all[$key][0] === 'one' && is_scalar($value)) {
                $out[$key] = array_key_exists((string) $value, $all[$key][1]) ? (string) $value : (self::match($key, $text($value), $all) ?? ($out[$key] ?? null));
            }
        }

        return self::clean($out);
    }

    /** @return list<string> details whose common name a collaborator's label is (ascii-lowercased, see labelKey) */
    private static function dictionary(string $label): array
    {
        return array_keys(array_filter(self::IMPORT_LABELS, fn (string $regex): bool => (bool) preg_match($regex, $label)));
    }

    /** «Aire acond.:» → «aire acond»: how labels are compared (dictionary and correspondences). */
    public static function labelKey(string $label): string
    {
        return trim(Str::lower(Str::ascii($label)), " \t:.-");
    }

    /**
     * A collaborator's correspondences (CollaboratorImport::detail_mapping, list of {etiqueta, campo}) as label => key.
     *
     * @return array<string, string>
     */
    public static function correspondences(mixed $mapping): array
    {
        $out = [];
        foreach (is_array($mapping) ? $mapping : [] as $row) {
            if (is_array($row) && array_key_exists((string) ($row['campo'] ?? ''), self::mappable()) && filled($row['etiqueta'] ?? null)) {
                $out[self::labelKey((string) $row['etiqueta'])] = (string) $row['campo'];
            }
        }

        return $out;
    }

    /** @return array<string, string> key => Castilian label: the details a collaborator's label can be assigned to (own column `characteristics`) */
    public static function mappable(): array
    {
        return collect(self::all())->filter(fn (array $spec): bool => str_starts_with($spec[2], 'characteristics.'))
            ->map(fn (array $spec, string $key): string => self::label($key))->all();
    }

    /** Whether a collaborator's label already goes to a detail (common dictionary or its own correspondences). */
    public static function understands(string $label, mixed $mapping = null): bool
    {
        $label = self::labelKey($label);

        return isset(self::correspondences($mapping)[$label]) || self::dictionary($label) !== [];
    }

    /** One row's value as a detail: a number, «si»/«no», an option (from the value; a list may also be named by the label). */
    private static function read(string $key, mixed $value, string $label, array $all): mixed
    {
        [$kind, $options] = $all[$key];
        if (in_array($kind, ['int', 'm2', 'kwh', 'kg', 'eur_mes', 'eur_anio'], true)) {
            $n = \App\Collaborators\Import\CollaboratorImports::number(is_string($value) || is_int($value) || is_float($value) ? $value : null);

            return $n === null ? null : ($kind === 'int' ? (int) $n : $n);
        }
        if ($options === self::YES_NO) {
            return self::yesNo($value);
        }
        $text = is_scalar($value) ? ' '.Str::lower(Str::ascii((string) $value)).' ' : '';
        if ($key === 'planta') {
            return self::floor($text);
        }
        if ($kind === 'one' && array_key_exists(trim($text), $options)) {
            return trim($text);
        }

        // A list may be named by the label («Suelo radiante: Sí»); one option only when the value just says yes.
        return self::match($key, match (true) {
            $kind === 'many' => $text.' '.$label.' ',
            self::yesNo($value) === 'si' => ' '.$label.' ',
            default => $text,
        }, $all);
    }

    /** «Sí», «Yes», true, 1 → «si»; «No», false, 0 → «no»; anything else (a size, «Comunitaria»…) → null. */
    private static function yesNo(mixed $value): ?string
    {
        if (is_bool($value) || $value === 0 || $value === 1) {
            return $value ? 'si' : 'no';
        }
        $v = is_scalar($value) ? self::labelKey((string) $value) : '';

        return match (true) {
            in_array($v, ['si', 'yes', 'true', '1', 'x'], true) => 'si',
            in_array($v, ['no', 'false', '0'], true) => 'no',
            default => null,
        };
    }

    /** Option(s) of a detail announced by a text: one option, a list for «many», null when nothing matches. */
    private static function match(string $key, string $text, array $all): string|array|null
    {
        [$kind, $options] = $all[$key];
        $found = [];
        foreach ($options as $option => $words) {
            foreach ($words as $word) {
                $regex = '/(?<![a-z0-9])'.preg_quote(Str::ascii($word), '/').'[a-z]*/';
                if (preg_match($regex, $text)) {
                    if ($kind !== 'many') {
                        return (string) $option;
                    }
                    $found[] = (string) $option;
                    $text = (string) preg_replace($regex, ' ', $text);   // «sureste» is not also «sur» and «este»
                    break;
                }
            }
        }

        return $found === [] ? null : $found;
    }

    /** «3ª», «Planta 2», «Bajo», «Ático» → option of «planta». */
    private static function floor(string $text): ?string
    {
        if (trim($text) === '') {
            return null;
        }
        foreach (self::floorOptions() as $option => $words) {
            foreach ($words as $word) {
                if (preg_match('/(?<![a-z])'.$word.'/', $text)) {
                    return (string) $option;
                }
            }
        }
        if (preg_match('/(?<!\d)(\d{1,2})(?!\d)/', $text, $m)) {
            $n = (int) $m[1];

            return $n === 0 ? 'bajo' : ($n <= 40 ? (string) $n : null);
        }

        return null;
    }

    /** Is the detail internal (a PRIVATE_GROUPS one)? */
    public static function isPrivate(string $key): bool
    {
        foreach (self::PRIVATE_GROUPS as $group) {
            if (array_key_exists($key, self::GROUPS[$group])) {
                return true;
            }
        }

        return false;
    }

    /** Title of a group in a language. */
    public static function groupLabel(string $group, string $locale = 'es'): string
    {
        return self::trans('grupo.'.$group, $locale) ?? $group;
    }

    /** catalogo.php first; the internal details of «Inteligencia» have their texts in inteligencia_pantallas.php (`detalles.*`). */
    private static function trans(string $key, string $locale): ?string
    {
        foreach (['catalogo.', 'inteligencia_pantallas.detalles.'] as $file) {
            foreach ([$locale, 'es'] as $lang) {
                $text = trans($file.$key, [], $lang);
                if (is_string($text) && $text !== $file.$key) {
                    return $text;
                }
            }
        }

        return null;
    }
}
