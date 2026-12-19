<?php

declare(strict_types=1);

namespace App\Intelligence\Studies;

use App\Support\PropertyDetails;
use Liberu\RealEstate\Instructions\Models\Instruction;
use Liberu\RealEstate\Parties\Models\Party;
use Liberu\RealEstate\Properties\Models\City;
use Liberu\RealEstate\Properties\Models\Property;

/**
 * The property file, read once to start a study (#192): nothing the file already holds is asked again. It gives the
 * study's subject (address, cadastral reference, surfaces with their origin, features, owner) and a first market
 * around it (its radius, its type, similar size and rooms), which the user then adjusts. Reads only.
 */
final class PropertySubject
{
    /** characteristics.tipologia (PropertyDetails) => the study's type. */
    private const TYPES = [
        'piso' => 'piso', 'apartamento' => 'piso', 'atico' => 'atico', 'duplex' => 'duplex', 'estudio' => 'estudio', 'bajo' => 'bajo',
        'casa' => 'casa', 'casa_rural' => 'casa', 'chalet_pareado' => 'chalet', 'chalet_adosado' => 'chalet', 'chalet_independiente' => 'chalet',
    ];

    /** Property::TYPES of the package => the study's type, when the file has no Spanish type. */
    private const PACKAGE_TYPES = [
        'apartment' => 'piso', 'condo' => 'piso', 'residential' => 'piso', 'house' => 'casa', 'townhouse' => 'chalet', 'villa' => 'chalet',
        'commercial' => 'local', 'land' => 'solar', 'parking' => 'garaje', 'storage' => 'trastero',
    ];

    /**
     * The study's definition, prefilled from the file.
     *
     * @return array<string, mixed>
     */
    public static function definition(Property $property): array
    {
        $detail = fn (string $key): mixed => PropertyDetails::value($property, $key);
        $terms = $property->getRelationValue('clartoTerms');
        $ine = $property->city_id ? City::query()->whereKey($property->city_id)->value('ine_code') : null;
        $hasPoint = $property->latitude !== null && $property->longitude !== null;
        $built = is_numeric($property->area_sqft) && (float) $property->area_sqft > 0 ? (float) $property->area_sqft : null;
        $useful = $detail('superficie_util');
        $rooms = is_numeric($property->bedrooms) ? (int) $property->bedrooms : null;
        $deal = $property->deal_type instanceof \BackedEnum ? $property->deal_type->value : $property->deal_type;
        $type = self::TYPES[(string) $detail('tipologia')] ?? self::PACKAGE_TYPES[(string) $property->property_type] ?? null;

        return [
            'operacion' => $deal === 'sale' || $deal === null ? 'venta' : 'alquiler',
            'tipologia' => $type,
            'ambito' => $hasPoint ? 'radio' : (filled($property->postal_code) ? 'codigo_postal' : 'municipio'),
            'municipio_ine' => $ine,
            'municipio' => $ine ? City::query()->whereKey($property->city_id)->value('name') : null,
            'codigo_postal' => $property->postal_code,
            'distrito' => null,
            'barrio' => null,
            'direccion' => $property->address,
            'zona' => ['lat' => $property->latitude, 'lng' => $property->longitude, 'radio_m' => MarketArea::DEFAULT_RADIUS, 'poligono' => []],
            'filtros' => [
                'dormitorios_min' => $rooms !== null ? max(0, $rooms - 1) : null,
                'dormitorios_max' => $rooms !== null ? $rooms + 1 : null,
                'superficie_min' => ($built ?? $useful) !== null ? (int) floor(($built ?? $useful) * 0.75) : null,
                'superficie_max' => ($built ?? $useful) !== null ? (int) ceil(($built ?? $useful) * 1.25) : null,
                'banos_min' => null,
                'ascensor' => null,
                'precio_max' => null,
                'desde' => null,
            ],
            'sujeto' => array_filter([
                'property_id' => $property->getKey(),
                'referencia' => rescue(fn (): string => $property->reference(), null, false),
                'referencia_catastral' => $terms?->cadastral_reference,
                'precio' => is_numeric($property->price) ? (float) $property->price : null,
                'precio_salida' => is_numeric($terms?->sale_price) ? (float) $terms->sale_price : null,
                'superficie_construida' => $built,
                'superficie_construida_origen' => $built !== null ? ($detail('superficie_construida_origen') ?? 'ficha') : null,
                'superficie_util' => $useful,
                'superficie_util_origen' => $useful !== null ? ($detail('superficie_util_origen') ?? 'ficha') : null,
                'superficie_catastral' => $detail('superficie_catastral'),
                'superficie_catastral_origen' => $detail('superficie_catastral') !== null ? 'catastro' : null,
                'dormitorios' => $rooms,
                'banos' => is_numeric($property->bathrooms) ? (int) $property->bathrooms : null,
                'planta' => $detail('planta'),
                'ascensor' => $detail('ascensor'),
                'estado' => $detail('estado'),
                'ano_construccion' => $detail('anio'),
                'ano_reforma' => $detail('ano_reforma'),
                'vistas' => $detail('vistas'),
                'ocupacion' => $detail('ocupacion'),
                'terraza' => $detail('terraza'),
                'garajes' => $detail('garajes'),
                'trastero' => $detail('trastero'),
                'clase_energetica' => $detail('clase_energetica'),
                'ibi_anual' => $detail('ibi'),
                'comunidad_mensual' => $detail('gastos_comunidad'),
                'alquiler_mensual' => is_numeric($terms?->rent_fixed) ? (float) $terms->rent_fixed : null,
                'propietario' => self::owner($property),
            ], fn ($v): bool => $v !== null && $v !== []),
        ];
    }

    /** Title of a study started from the file: «Valoración · PR-2600001 · Calle Sueca, 12». */
    public static function title(string $type, Property $property): string
    {
        return implode(' · ', array_filter([__('inteligencia.tipos.'.$type), rescue(fn (): string => $property->reference(), null, false), $property->address]));
    }

    /** The owner who brought the property (its mandate), if the panel knows it. */
    private static function owner(Property $property): ?string
    {
        $partyId = Instruction::query()->where('property_id', $property->getKey())->whereNotNull('party_id')->latest('id')->value('party_id');

        return $partyId ? Party::query()->whereKey($partyId)->value('name') : null;
    }
}
