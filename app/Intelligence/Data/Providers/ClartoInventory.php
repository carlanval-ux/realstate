<?php

declare(strict_types=1);

namespace App\Intelligence\Data\Providers;

use App\Collaborators\Import\ImportedProperty;
use App\Intelligence\Data\Contracts\ClosedTransactionSource;
use App\Intelligence\Data\Contracts\ListingSource;
use App\Intelligence\Data\Contracts\MarketQuery;
use App\Intelligence\Data\Contracts\Observation;
use App\Intelligence\Data\Contracts\Provenance;
use App\Intelligence\Data\Contracts\ProviderMode;
use App\Intelligence\Data\Models\Listing;
use App\Intelligence\Data\Models\ListingEvent;
use App\Intelligence\History\OwnHistory;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Liberu\RealEstate\Properties\Models\City;
use Liberu\RealEstate\Properties\Models\Property;

/**
 * CLARTO's own offer as a ListingSource (#186): every property of the company (real_estate_properties + characteristics
 * + clarto_property_terms), read only and never copied, one observation each with its property_id; plus its events.
 *
 *  - Own properties: licence «propia»; their events are the ones OwnHistory recorded (alta, precio, retirada,
 *    reaparicion) from the panel's own history.
 *  - Stock imported from a collaborator (clarto_imported_properties): CLARTO markets it under a written authorisation
 *    that says nothing about third-party documents, so it is «uso interno» and stays out of them; its events come from
 *    first_seen_at (alta) and withdrawn_at (retirada: a withdrawal, never a sale).
 *
 * The data is per company: the query must carry filtros['team_id'] (the registry's adapters receive no team), and
 * without it nothing is answered. Filters understood: operacion, tipologia, municipioIne, codigoPostal, lat/lng/radio
 * and filtros dormitorios_min, superficie_min/max, precio_min/max. Its closed sales (#187) come from StoredClosings.
 */
final class ClartoInventory implements ClosedTransactionSource, ListingSource
{
    public const LICENCE_OWN = 'propia';

    public const LICENCE_IMPORTED = 'Stock importado de un colaborador con autorización escrita: uso interno del equipo, fuera de documentos a terceros (sus condiciones de uso no constan).';

    /** Statuses of a property that never reached the market. */
    private const UNPUBLISHED = ['draft', 'moderation'];

    public function key(): string
    {
        return 'clarto';
    }

    public function isPaid(): bool
    {
        return false;
    }

    public function cost(string $capability): float
    {
        return 0.0;
    }

    public function ping(ProviderMode $mode): string
    {
        return sprintf('Cartera de CLARTO: %d inmuebles (%d importados de colaboradores).',
            Property::query()->count(), ImportedProperty::query()->count());
    }

    /** @return list<Observation> */
    public function listings(MarketQuery $query, ProviderMode $mode): array
    {
        $team = $query->filtros['team_id'] ?? null;
        if (! is_numeric($team)) {
            return [];
        }
        $f = $query->filtros;
        $properties = Property::query()->where('team_id', $team)->whereNotIn('status', self::UNPUBLISHED)
            ->when($query->operacion === 'venta', fn ($q) => $q->where(fn ($q) => $q->where('deal_type', 'sale')->orWhereNull('deal_type')))
            ->when($query->operacion === 'alquiler', fn ($q) => $q->where('deal_type', 'rent'))
            ->when($query->codigoPostal !== null, fn ($q) => $q->where('postal_code', $query->codigoPostal))
            ->when($query->municipioIne !== null, fn ($q) => $q->whereIn('city_id', City::query()->where('ine_code', $query->municipioIne)->select('id')))
            ->when($query->lat !== null && $query->lng !== null && $query->radioMetros !== null, fn ($q) => $q->nearby($query->lat, $query->lng, $query->radioMetros / 1000))
            ->when(is_numeric($f['dormitorios_min'] ?? null), fn ($q) => $q->where('bedrooms', '>=', $f['dormitorios_min']))
            ->when(is_numeric($f['superficie_min'] ?? null), fn ($q) => $q->where('area_sqft', '>=', $f['superficie_min']))
            ->when(is_numeric($f['superficie_max'] ?? null), fn ($q) => $q->where('area_sqft', '<=', $f['superficie_max']))
            ->when(is_numeric($f['precio_min'] ?? null), fn ($q) => $q->where('price', '>=', $f['precio_min']))
            ->when(is_numeric($f['precio_max'] ?? null), fn ($q) => $q->where('price', '<=', $f['precio_max']))
            ->with('city')->orderBy('id')->get();
        if ($query->tipologia !== null) {
            $properties = $properties->filter(fn (Property $p): bool => self::type($p) === $query->tipologia);
        }
        $ids = $properties->modelKeys();
        $imported = ImportedProperty::query()->whereIn('property_id', $ids)->get()->keyBy('property_id');
        $terms = DB::table('clarto_property_terms')->whereIn('property_id', $ids)->pluck('cadastral_reference', 'property_id');
        $events = ListingEvent::query()->whereHas('listing', fn ($q) => $q->whereIn('property_id', $ids)->where('id_externo', 'like', 'property:%'))
            ->with('listing:id,property_id')->orderBy('fecha')->orderBy('id')->get()->groupBy('listing.property_id');

        $out = [];
        foreach ($properties as $p) {
            $import = $imported->get($p->getKey());
            $licence = $import === null ? self::LICENCE_OWN : self::LICENCE_IMPORTED;
            $out[] = new Observation($this->key(), Observation::LISTING, Provenance::Observado, CarbonImmutable::now(),
                self::attributes($p, $terms->get($p->getKey()), $import), OwnHistory::externalId((int) $p->getKey()), $licence);
            foreach ($import === null ? ($events->get($p->getKey()) ?? []) : self::importedEvents($import, $p) as $e) {
                $out[] = new Observation($this->key(), Observation::LISTING_EVENT, Provenance::Observado,
                    $e instanceof ListingEvent ? $e->obtenido_en : $e['obtenido_en'],
                    ['property_id' => $p->getKey(), ...($e instanceof ListingEvent ? $e->only(['tipo', 'fecha', 'precio', 'precio_anterior', 'user_id']) : $e['atributos'])],
                    OwnHistory::externalId((int) $p->getKey()), $licence);
            }
        }

        return $out;
    }

    /** @return list<Observation> CLARTO's own closings (cierre_clarto), stored by OwnHistory */
    public function closedTransactions(MarketQuery $query, ProviderMode $mode): array
    {
        return (new StoredClosings($this->key()))->closedTransactions($query, $mode);
    }

    /**
     * The observation of one property, named as the clarto_ii_listings columns (the property is referenced, not copied).
     *
     * @return array<string, mixed>
     */
    public static function attributes(Property $p, ?string $cadastralReference, ?ImportedProperty $import): array
    {
        $c = (array) $p->characteristics;
        $origin = $import === null ? 'ficha' : 'anuncio';
        $deal = $p->deal_type instanceof \BackedEnum ? $p->deal_type->value : $p->deal_type;
        $status = $p->status instanceof \BackedEnum ? $p->status->value : (string) $p->status;

        return [
            'property_id' => $p->getKey(),
            'operacion' => $deal === 'rent' ? 'alquiler' : 'venta',
            'tipologia' => self::type($p),
            'estado' => OwnHistory::isOnMarket($status) ? 'activo' : 'retirado',
            'estado_ficha' => $status,
            'precio' => $p->price === null ? null : (float) $p->price,
            'superficie_construida' => $p->area_sqft === null ? null : (float) $p->area_sqft,
            'superficie_construida_origen' => $p->area_sqft === null ? null : $origin,
            'superficie_util' => is_numeric($c['superficie_util'] ?? null) ? (float) $c['superficie_util'] : null,
            'superficie_util_origen' => is_numeric($c['superficie_util'] ?? null) ? $origin : null,
            'dormitorios' => $p->bedrooms,
            'banos' => $p->bathrooms,
            'planta' => isset($c['planta']) ? (string) $c['planta'] : null,
            'ascensor' => match ($c['ascensor'] ?? null) {
                'si' => true, 'no' => false, default => null
            },
            // Named as block 3's Features::fromModel() reads them (PropertyDetails keys → valuation keys).
            'conservacion' => $c['estado'] ?? null,
            'ano_construccion' => $p->year_built === null ? null : (int) $p->year_built,
            'garaje' => match (true) {
                (int) ($c['garajes'] ?? 0) > 0 || ($c['parking'] ?? null) === 'si' => true,
                ($c['parking'] ?? null) === 'no' => false,
                default => null,
            },
            'trastero' => match ($c['trastero'] ?? null) {
                'si' => true, 'no' => false, default => null
            },
            'orientacion' => is_array($c['orientacion'] ?? null) ? ($c['orientacion'][0] ?? null) : ($c['orientacion'] ?? null),
            'eficiencia' => $p->energy_rating,
            'referencia_catastral' => $cadastralReference,
            'codigo_postal' => $p->postal_code,
            'municipio_ine' => $p->city?->ine_code,
            'lat' => $p->latitude,
            'lng' => $p->longitude,
            'publicado_en' => $p->published_at?->toDateString(),
            'origen' => $import === null ? 'propio' : 'importado',
            'colaborador_id' => $import?->collaborator_id,
            'uso' => $import === null ? 'propio' : 'interno',
        ];
    }

    /** CLARTO's type (characteristics.tipologia), else the package's property_type. */
    public static function type(Property $p): ?string
    {
        return ((array) $p->characteristics)['tipologia'] ?? $p->property_type;
    }

    /**
     * Alta and retirada of an imported listing, from when the source showed it first and when it disappeared.
     *
     * @return list<array{obtenido_en: CarbonImmutable, atributos: array<string, mixed>}>
     */
    private static function importedEvents(ImportedProperty $import, Property $p): array
    {
        $price = $p->price === null ? null : (float) $p->price;
        $events = [];
        if ($import->first_seen_at !== null) {
            $events[] = ['obtenido_en' => CarbonImmutable::parse($import->first_seen_at), 'atributos' => ['tipo' => 'alta', 'fecha' => $import->first_seen_at->toDateString(), 'precio' => $import->data['price'] ?? $price]];
        }
        if ($import->withdrawn_at !== null) {
            $events[] = ['obtenido_en' => CarbonImmutable::parse($import->withdrawn_at), 'atributos' => ['tipo' => 'retirada', 'fecha' => $import->withdrawn_at->toDateString(), 'precio' => $price]];
        }

        return $events;
    }
}
