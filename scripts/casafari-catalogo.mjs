// Builds app/Casafari/herramientas.json: what each CASAFARI tool asks for and costs, from its own definitions.
// Usage: node scripts/casafari-catalogo.mjs <folder with tools.json (MCP tools/list) and locations.json (OpenAPI)>
import { readFileSync, writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const [folder] = process.argv.slice(2);
const read = (name) => JSON.parse(readFileSync(join(folder, name), 'utf8'));
const mcp = Object.fromEntries(read('tools.json').tools.map((t) => [t.name, t]));
const rest = read('locations.json');

// our key => [CASAFARI's tool, or 'GET /path'; the fields shown first; the tool that gives its next page]
const AREA = ['custom_location_boundary', 'business_type', 'type_group'];
const TOOLS = {
    evolucion_zona: ['area-insights_get_time_series_data', [...AREA, 'data_point', 'date_interval', 'date_range']],
    tendencia_zona: ['area-insights_get_time_series_operations', ['segment', 'operations']],
    precios_zona: ['area-insights_get_price_distribution', AREA],
    dormitorios_zona: ['area-insights_get_bedrooms_distribution', AREA],
    tiempos_zona: ['area-insights_get_time_on_market_distribution', [...AREA, 'date_range']],
    mapa_zona: ['area-insights_get_heatmap', ['location_id', 'business_type', 'type_group', 'data_point', 'date_range']],
    analisis_zona: ['area-insights_get_market_analysis', ['custom_location_boundary', 'business_type', 'types']],
    muestra_zona: ['area-insights_get_property_sample', AREA],
    buscar_inmuebles: ['property-sourcing_search', ['location_ids', 'operation', 'types', 'price', 'bedrooms', 'total_area_sqm', 'below_market_pct', 'price_cut_pct', 'private', 'sort'], 'inmuebles_siguiente'],
    contar_inmuebles: ['property-sourcing_count', ['location_ids', 'operation', 'types', 'price', 'bedrooms', 'total_area_sqm', 'below_market_pct', 'price_cut_pct', 'private']],
    inmuebles_siguiente: ['property-sourcing_next_page', ['cursor'], 'inmuebles_siguiente'],
    ficha_inmueble: ['property-sourcing_get_property', ['property_id', 'expand']],
    inmueble_por_enlace: ['property-sourcing_resolve_listing', ['url', 'reference']],
    valorar_comparables: ['comparables_get_comparables', ['location_boundary', 'operation', 'comparables_types', 'total_area', 'bedrooms', 'bathrooms', 'condition', 'comparables_count']],
    valorar_obra_nueva: ['comparables_get_new_development_comparables', ['location_boundary', 'operation', 'comparables_types', 'total_area', 'bedrooms', 'bathrooms', 'comparables_count']],
    valor_referencia: ['cadastre_reference_value', ['ref', 'address', 'municipality', 'type']],
    valores_municipio: ['cadastre_area_values', ['municipality', 'type', 'year']],
    bajadas_precio: ['seller-leads_list', ['lat', 'lon', 'radius_m', 'operation', 'min_price_cuts', 'min_price_cut_pct', 'since'], 'bajadas_precio'],
    bajada_ficha: ['seller-leads_get_lead', ['id']],
    anuncio_particular: ['private-sellers_get_listing', ['id']],
    agencias_zona: ['agencygraph_area_benchmark', ['location_id', 'type_group', 'sort'], 'agencias_zona'],
    cuota_mercado: ['agencygraph_market_share', ['location_id', 'type_group'], 'cuota_mercado'],
    buscar_agencia: ['agencygraph_resolve_agency', ['q', 'location_id']],
    ficha_agencia: ['agencygraph_agency_profile', ['agency_id']],
    territorio_agencia: ['agencygraph_territory', ['agency_id', 'type_group'], 'territorio_agencia'],
    red_franquicia: ['agencygraph_network', ['brand', 'location_id'], 'red_franquicia'],
    filtrar_agencias: ['agencygraph_screen_agencies', ['location_ids', 'type_group', 'sort', 'min_properties', 'independent'], 'filtrar_agencias'],
    cambios_agencias: ['agencygraph_changes', ['agency_ids', 'since']],
    cobertura_agencias: ['agencygraph_country_coverage', []],
    compartir_comision: ['connect_find_homes', ['location_ids', 'operation', 'types', 'price', 'bedrooms'], 'comision_siguiente'],
    comision_siguiente: ['connect_next_page', ['cursor'], 'comision_siguiente'],
    agencias_comision: ['connect_agencies', ['location_ids', 'operation']],
    buscar_locales: ['claro_search_premises', ['brief'], 'buscar_locales'],
    afinar_locales: ['claro_refine_search', ['search_id', 'change'], 'afinar_locales'],
    ficha_local: ['claro_get_premises', ['id', 'insights', 'assessment', 'segments']],
    comparar_locales: ['claro_compare_premises', ['ids']],
    mercado_locales: ['claro_market_snapshot', ['question']],
    ubicacion_local: ['claro_explain_location', ['lat', 'lon', 'id']],
    leer_requisitos: ['claro_brief_from_file', ['content_base64']],
    catastro_buscar: ['cadastre_find', ['ref', 'address', 'municipality']],
    catastro_ficha: ['cadastre_get_property', ['ref']],
    urbanismo_parcela: ['parcel-zoning_lookup', ['cadastral_ref', 'lat', 'lon']],
    ficha_compartida: ['property-sourcing_create_smartlink', ['property_ids', 'title', 'agent', 'company']],
    estudio_mercado: ['property-sourcing_create_market_study', ['property_ids', 'agent', 'company']],
    guardar_carpeta: ['property-sourcing_save_to_folder', ['folder', 'property_ids']],
    fichas_compartidas: ['property-sourcing_list_smartlinks', ['title']],
    visitas_ficha: ['property-sourcing_get_smartlink_activity', ['smartlink_id']],
    lugares: ['locations_search', ['query', 'postcode']],
    lugares_dentro: ['GET /v1/locations/{location_id}/children', ['location_id'], 'lugares_dentro'],
    lugar_punto: ['GET /v1/locations/by-coordinates', ['lat', 'lon']],
    webs_zona: ['GET /v1/references/sources', ['location_id']],
    agencias_nombre: ['GET /v1/references/agencies', ['name']],
};

/** A definition without references, descriptions or anything a form does not need. */
const slim = (s, defs) => {
    const keep = (inner) => slim({ ...inner, ...(s.default != null ? { default: s.default } : {}) }, defs);
    if (s.$ref) return keep(defs[s.$ref.split('/').pop()]);
    if (s.anyOf ?? s.oneOf) return keep((s.anyOf ?? s.oneOf).find((x) => x.type !== 'null'));
    if (s.allOf) return keep(s.allOf[0]);
    const out = { type: [].concat(s.type ?? 'string').find((t) => t !== 'null') };
    if (s.enum) {
        // Spain only: the German kinds of home and the provinces of the other countries, which come after Zaragoza, are left out.
        const last = s.enum.indexOf('zaragoza');
        out.enum = (last < 0 ? s.enum : s.enum.slice(0, last + 1)).filter((v) => v !== null && !/haus|haeuser|wohnung|betriebe|werkstatt/.test(v));
    }
    if (s.default != null) out.default = s.default;
    if (out.type === 'string' && (s.format?.startsWith('date') || s.pattern?.includes('{4}-') || s.description?.includes('YYYY-MM-DD'))) out.date = true;
    for (const k of ['minimum', 'maximum', 'maxLength', 'maxItems', 'minItems']) if (s[k] !== undefined) out[k] = s[k];
    if (s.items) out.items = slim(s.items, defs);
    if (s.properties) {
        const range = (k) => s.properties.gte && ['gt', 'lt'].includes(k);
        out.type = 'object';
        out.properties = Object.fromEntries(Object.entries(s.properties).filter(([k]) => !range(k)).map(([k, v]) => [k, slim(v, defs)]));
        if (s.required?.length) out.required = s.required;
    }
    return out;
};

const catalogue = {};
for (const [key, [source, first, next]] of Object.entries(TOOLS)) {
    let method = 'MCP', path = source, inside, schema, tokens;
    if (source.startsWith('GET ')) {
        [method, path] = source.split(' ');
        const operation = rest.paths[path].get;
        const parameters = operation.parameters.map((p) => (p.$ref ? rest.components.parameters[p.$ref.split('/').pop()] : p)).filter((p) => p.in !== 'header');
        tokens = operation['x-casafari-units'];
        schema = { type: 'object', properties: Object.fromEntries(parameters.map((p) => [p.name, slim(p.schema, rest.components.schemas ?? {})])), required: parameters.filter((p) => p.required).map((p) => p.name) };
        path = path.replace('/v1', '');
    } else {
        const tool = mcp[source];
        tokens = tool._meta['com.casafari/cost'].units;
        schema = slim(tool.inputSchema, tool.inputSchema.$defs ?? {});
        if (schema.properties?.request_data) {
            inside = 'request_data';
            schema = schema.properties.request_data;
        }
    }
    schema.properties ??= {};
    const unknown = first.find((field) => !schema.properties[field]);
    if (unknown || typeof tokens !== 'number') throw new Error(`${key}: ${unknown ?? 'no price'}`);
    catalogue[key] = { method, path, tokens, ...(inside ? { inside } : {}), ...(next ? { next } : {}), first, schema };
}
writeFileSync(join(dirname(fileURLToPath(import.meta.url)), '..', 'app', 'Casafari', 'herramientas.json'), `${JSON.stringify(catalogue)}\n`);
console.log(`${Object.keys(catalogue).length} tools`);
