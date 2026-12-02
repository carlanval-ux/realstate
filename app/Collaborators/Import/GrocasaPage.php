<?php

declare(strict_types=1);

namespace App\Collaborators\Import;

use Illuminate\Support\Str;

/**
 * Site adapter for grocasa.com listing pages (studied 01/12/2026, docs/clarto/importacion-colaboradores-zona.md): the
 * page carries the whole listing as JSON in «window.__PRELOADED_STATE__» (property.detailData.property), so nothing is
 * guessed and no AI is needed. Only the listing is read: never «agency», the office «phone», lead or visit counters, the
 * mortgage simulation or the related listings. Returns null when the page does not have that shape (any other site, or
 * Grocasa changed it: the generic extractor then takes over and the importer's scope / structure checks stand guard).
 */
final class GrocasaPage
{
    /** Grocasa yes/no fields → canonical features (CatalogoController reads these names). */
    private const FEATURES = [
        'terrace' => 'Terraza', 'pool' => 'Piscina', 'community_pool' => 'Piscina', 'private_pool' => 'Piscina', 'balcony' => 'Balcón',
        'elevator' => 'Ascensor', 'parking' => 'Garaje', 'parking_included' => 'Garaje', 'air_conditioner' => 'Aire acondicionado',
        'heating' => 'Calefacción', 'storage' => 'Trastero', 'furnished' => 'Amueblado', 'wardrobes' => 'Armarios empotrados',
        'garden' => 'Jardín', 'concierge' => 'Portero', 'security_alarm' => 'Alarma', 'full_kitchen' => 'Cocina equipada',
        'laundry' => 'Lavadero', 'commmunity_zone' => 'Zonas comunes', 'community_zone' => 'Zonas comunes',
    ];

    /** Other yes/no fields worth keeping in «otros datos» only when true (Spanish label). */
    private const OTHER_YES = ['is_new' => 'Obra nueva'];

    /**
     * Every yes/no field of the listing, «Sí» and «No» alike (owner, 02/12/2026: all its data, «cuanto más, mejor»): the
     * ones its page shows, with their names, and the ones only its data holds. The common dictionary (PropertyDetails)
     * turns them into «Detalles».
     */
    private const SHOWN_YES_NO = [
        'elevator' => 'Ascensor', 'balcony' => 'Balcón', 'terrace' => 'Terraza', 'garden' => 'Jardín', 'courtyard' => 'Patio',
        'air_conditioner' => 'Aire acond.', 'security_door' => 'Puerta blindada', 'domotica' => 'Domótica', 'parking' => 'Parking',
        'storage' => 'Trastero', 'seafront' => '1ª línea de mar', 'community_pool' => 'Piscina comunit.', 'private_pool' => 'Piscina privada',
        'concierge' => 'Conserje', 'furnished' => 'Amueblado', 'wardrobes' => 'Armarios empotrados', 'full_kitchen' => 'Cocina equipada',
        'has_a_suite_with_bath' => 'Suite con baño', 'laundry' => 'Lavadero', 'barbecue' => 'Barbacoa', 'exhaust_pipe' => 'Salida de humos',
        'security_alarm' => 'Alarma', 'video_intercom' => 'Videoportero', 'security_staff' => 'Vigilancia', 'automatic_gate' => 'Puerta automática',
        'commmunity_zone' => 'Zonas comunes', 'community_zone' => 'Zonas comunes', 'sport_zone' => 'Zona deportiva', 'children_zone' => 'Zona infantil',
        'solar_energy' => 'Energía solar',
    ];

    /** Other text fields worth keeping in «otros datos». */
    private const OTHER_TEXT = [
        'kitchen_type' => 'Cocina', 'floor_type' => 'Suelo', 'type_sanitary_hot_water' => 'Agua caliente', 'type_fuel_heating' => 'Combustible de la calefacción', 'heating_type' => 'Tipo de calefacción', 'street_type' => 'Tipo de vía',
        'premise_facade_length' => 'Fachada del local', 'premise_location' => 'Situación del local', 'premise_distribution' => 'Distribución del local',
        'building_number_floors' => 'Plantas del edificio', 'land_use_allowed' => 'Uso del suelo', 'price_place_parking' => 'Precio de la plaza de garaje',
        'number_parking_spaces_included_in_price' => 'Plazas de garaje incluidas', 'state' => 'Estado comercial',
    ];

    /** @return array<string, mixed>|null listing with the importer's keys (see ListingFields::KEYS), or null */
    public static function listing(string $html, string $url): ?array
    {
        if (! preg_match('~window\.__PRELOADED_STATE__\s*=\s*(\{.*?\})\s*;?\s*</script>~s', $html, $m)) {
            return null;
        }
        $p = data_get(json_decode($m[1], true), 'property.detailData.property');
        if (! is_array($p) || blank($p['reference'] ?? null) || blank($p['price'] ?? null)) {
            return null;
        }
        $text = fn (mixed $v): ?string => is_scalar($v) && trim((string) $v) !== '' && ! in_array(Str::lower(trim((string) $v)), ['null', '0', '-'], true) ? trim((string) $v) : null;
        // «999» is how the page shows a certificate still being processed: no figure, «En trámite» (its letter is kept as shown).
        $figure = fn (mixed $v): ?string => ($t = $text($v)) !== null && (float) str_replace(',', '.', $t) < 999 ? $t : null;
        $pending = collect(['consumption', 'emissions'])->contains(fn (string $k): bool => (float) str_replace(',', '.', (string) data_get($p, 'energy_certificate.'.$k)) >= 999);

        $images = collect((array) ($p['images'] ?? []))->filter(fn ($i): bool => is_array($i) && is_string($i['url'] ?? null))->sortBy(fn (array $i): int => (int) ($i['order'] ?? 0));
        $cover = $text(data_get($p, 'main_image.url'));
        $photos = $images->reject(fn (array $i): bool => (bool) ($i['plane'] ?? false))->pluck('url')->all();
        if ($cover !== null) {
            $photos = [$cover, ...array_values(array_diff($photos, [$cover]))];
        }

        $otros = [];
        foreach (self::SHOWN_YES_NO as $key => $label) {
            if (in_array($p[$key] ?? null, [true, false, 0, 1], true)) {
                $otros[$label] = $p[$key] ? 'Sí' : 'No';
            }
        }
        foreach (self::OTHER_YES as $key => $label) {
            if (($p[$key] ?? null) === true) {
                $otros[$label] = 'Sí';
            }
        }
        foreach (self::OTHER_TEXT as $key => $label) {
            if (($v = $text($p[$key] ?? null)) !== null) {
                $otros[$label] = $v;
            }
        }
        if (($p['is_reserved'] ?? false) === true) {
            $otros['Estado comercial'] = 'Reservado';
        }

        return FeedParser::finish([
            'referencia' => (string) $p['reference'],
            'url' => $url,
            'precio' => $text($p['price']),
            'operacion' => match (Str::lower((string) ($p['operation_type'] ?? ''))) {
                'buy', 'sale', 'venta' => 'venta',
                'rent', 'alquiler' => 'alquiler',
                default => null,
            },
            'tipo' => $text($p['type'] ?? null),
            'm2' => $text(data_get($p, 'sizes.size')),
            'm2_util' => $text(data_get($p, 'sizes.useful')),
            'm2_parcela' => $text($p['house_plot_surface'] ?? null) ?? $text($p['land_total_surface'] ?? null),
            'habitaciones' => $text($p['number_bedrooms'] ?? null),
            'banos' => $text($p['number_bathrooms'] ?? null),
            'anio' => $text($p['construction_year'] ?? null) ?? $text($p['age_building'] ?? null),
            'estado' => $text($p['condition'] ?? null),
            'orientacion' => $text($p['orientation'] ?? null),
            'energia_letra' => $text(data_get($p, 'energy_certificate.rating')),
            'energia_consumo' => $figure(data_get($p, 'energy_certificate.consumption')),
            'emisiones_letra' => $text(data_get($p, 'energy_certificate.rating_emissions')),
            'emisiones' => $figure(data_get($p, 'energy_certificate.emissions')),
            'comunidad' => $text($p['community_expenses'] ?? null),
            'municipio' => $text($p['location'] ?? null),
            'zona' => $text($p['district'] ?? null),
            'provincia' => $text($p['province'] ?? null),
            'direccion' => null,   // the page never shows the street (show_private_address)
            'cp' => null,
            'lat' => $text($p['lat'] ?? null),
            'lon' => $text($p['lng'] ?? null),
            'titulo' => $text($p['title'] ?? null),
            'descripcion' => $text($p['description'] ?? null),
            'titulos' => ($t = $text($p['title'] ?? null)) ? ['es' => $t] : [],
            'descripciones' => ($d = $text($p['description'] ?? null)) ? ['es' => $d] : [],
            'caracteristicas' => array_values(array_unique(array_map(fn (string $k): string => self::FEATURES[$k], array_keys(array_filter(self::FEATURES, fn (string $f, string $k): bool => ($p[$k] ?? null) === true, ARRAY_FILTER_USE_BOTH))))),
            'otros' => $otros,
            'detalles' => $pending ? ['certificado' => 'en_tramite'] : [],
            'fotos' => $photos,
            'planos' => $images->filter(fn (array $i): bool => (bool) ($i['plane'] ?? false))->pluck('url')->values()->all(),
            'videos' => collect((array) ($p['videos'] ?? []))->pluck('url')->filter(fn ($u) => is_string($u))->values()->all(),
            'tours' => ($tour = $text($p['virtual_tour_link'] ?? null)) !== null && preg_match('~^https?://~i', $tour) ? [$tour] : [],
            '_lang' => 'es',
            '_alternates' => [],
            '_ref_estable' => true,
            '_vendido' => ($p['is_sold'] ?? false) === true,
        ]);
    }
}
