<?php

declare(strict_types=1);

namespace App\Intelligence\Data\Contracts;

/**
 * What a study asks the data engine (§3 of the owner's brief): the market definition (area, type, features) and, for
 * a valuation or a cadastral lookup, the subject property. Adapters read what they understand and ignore the rest.
 */
final readonly class MarketQuery
{
    /**
     * @param  array<string, mixed>|null  $poligono  GeoJSON polygon (D7: filtered in PHP)
     * @param  array<string, mixed>  $filtros  dormitorios_min, superficie_min/max, ascensor, precio_max…
     * @param  array<string, mixed>  $sujeto  the subject property: superficies, planta, estado, año…
     */
    public function __construct(
        public string $operacion = 'venta',
        public ?string $tipologia = null,
        public ?string $municipioIne = null,
        public ?string $codigoPostal = null,
        public ?string $distrito = null,
        public ?string $barrio = null,
        public ?string $direccion = null,
        public ?float $lat = null,
        public ?float $lng = null,
        public ?float $radioMetros = null,
        public ?array $poligono = null,
        public ?string $referenciaCatastral = null,
        public array $filtros = [],
        public array $sujeto = [],
        public ?string $desde = null,
        public ?string $hasta = null,
    ) {}
}
