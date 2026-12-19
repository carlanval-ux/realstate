<?php

declare(strict_types=1);

namespace App\Intelligence\Analytics\Valuation;

use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * What describes a property for the comparables method: the subject being valued and each comparable. The three
 * surfaces are kept apart, each with its origin (catastro, ficha, declarado, visita, proveedor, anuncio, escritura):
 * the cadastral surface is never taken for the useful or a verified one (§5).
 *
 * Model attributes read by fromModel() (clarto_ii_listings / clarto_ii_transactions): the surface columns, tipologia,
 * dormitorios, banos, planta, ascensor, referencia_catastral, codigo_postal, municipio_ine, barrio, lat, lng and, in
 * `atributos`: conservacion (a_reformar | buen_estado | reformado | obra_nueva), ano_construccion, terraza_m2, garaje,
 * trastero, vistas, exterior (bools), orientacion, eficiencia (A–G) and ocupacion (libre | ocupado | alquilado).
 */
final readonly class Features
{
    public const STATES = ['a_reformar', 'buen_estado', 'reformado', 'obra_nueva'];

    /** Built vs cadastral gap above which the surfaces are flagged as discrepant (same 15 % as the free valuation). */
    public const DISCREPANCY = 0.15;

    private const FLATS = ['piso', 'atico', 'duplex', 'estudio', 'apartamento', 'loft'];

    private const HOUSES = ['casa', 'chalet', 'adosado', 'pareado', 'unifamiliar'];

    public function __construct(
        public ?float $superficieConstruida = null,
        public ?string $superficieConstruidaOrigen = null,
        public ?float $superficieUtil = null,
        public ?string $superficieUtilOrigen = null,
        public ?float $superficieCatastral = null,
        public ?string $superficieCatastralOrigen = null,
        public ?string $tipologia = null,
        public ?int $dormitorios = null,
        public ?int $banos = null,
        public ?int $planta = null,
        public ?bool $ascensor = null,
        public ?bool $exterior = null,
        public ?string $conservacion = null,
        public ?int $anoConstruccion = null,
        public ?float $terrazaM2 = null,
        public ?bool $garaje = null,
        public ?bool $trastero = null,
        public ?bool $vistas = null,
        public ?string $orientacion = null,
        public ?string $eficiencia = null,
        public ?string $ocupacion = null,
        public ?float $lat = null,
        public ?float $lng = null,
        public ?string $codigoPostal = null,
        public ?string $municipioIne = null,
        public ?string $barrio = null,
        public ?string $referenciaCatastral = null,
    ) {}

    public static function fromModel(Model $model): self
    {
        $a = (array) ($model->getAttribute('atributos') ?? []);
        $num = fn (mixed $v): ?float => is_numeric($v) ? (float) $v : null;
        $int = fn (mixed $v): ?int => is_numeric($v) ? (int) $v : null;
        $bool = fn (mixed $v): ?bool => $v === null ? null : (bool) $v;

        return new self(
            superficieConstruida: $num($model->getAttribute('superficie_construida')),
            superficieConstruidaOrigen: $model->getAttribute('superficie_construida_origen'),
            superficieUtil: $num($model->getAttribute('superficie_util')),
            superficieUtilOrigen: $model->getAttribute('superficie_util_origen'),
            superficieCatastral: $num($model->getAttribute('superficie_catastral')),
            superficieCatastralOrigen: $model->getAttribute('superficie_catastral_origen'),
            tipologia: $model->getAttribute('tipologia'),
            dormitorios: $int($model->getAttribute('dormitorios')),
            banos: $int($model->getAttribute('banos')),
            planta: self::floor($model->getAttribute('planta')),
            ascensor: $bool($model->getAttribute('ascensor')),
            exterior: $bool($a['exterior'] ?? null),
            conservacion: in_array($a['conservacion'] ?? null, self::STATES, true) ? $a['conservacion'] : null,
            anoConstruccion: $int($a['ano_construccion'] ?? null),
            terrazaM2: $num($a['terraza_m2'] ?? null),
            garaje: $bool($a['garaje'] ?? null),
            trastero: $bool($a['trastero'] ?? null),
            vistas: $bool($a['vistas'] ?? null),
            orientacion: $a['orientacion'] ?? null,
            eficiencia: $a['eficiencia'] ?? null,
            ocupacion: $a['ocupacion'] ?? null,
            lat: $num($model->getAttribute('lat')),
            lng: $num($model->getAttribute('lng')),
            codigoPostal: $model->getAttribute('codigo_postal'),
            municipioIne: $model->getAttribute('municipio_ine'),
            barrio: $model->getAttribute('barrio'),
            referenciaCatastral: $model->getAttribute('referencia_catastral'),
        );
    }

    /** «3», «bajo», «entresuelo», «-1» → 3, 0, 0, −1; anything else (ático, sin dato) → null. */
    public static function floor(mixed $value): ?int
    {
        if (is_int($value) || (is_string($value) && preg_match('/^-?\d+$/', trim($value)))) {
            return (int) $value;
        }
        $v = mb_strtolower(trim((string) $value));

        return in_array($v, ['bajo', 'baja', 'b', 'pb', 'entresuelo', 'entreplanta', 'en'], true) ? 0 : null;
    }

    /** Surface of the given kind (construida | util | catastral). */
    public function surface(string $kind): ?float
    {
        $value = match ($kind) {
            'construida' => $this->superficieConstruida,
            'util' => $this->superficieUtil,
            'catastral' => $this->superficieCatastral,
            default => throw new InvalidArgumentException("Superficie desconocida: {$kind}."),
        };

        return $value !== null && $value > 0 ? $value : null;
    }

    public function surfaceOrigin(string $kind): ?string
    {
        return match ($kind) {
            'construida' => $this->superficieConstruidaOrigen,
            'util' => $this->superficieUtilOrigen,
            'catastral' => $this->superficieCatastralOrigen,
            default => throw new InvalidArgumentException("Superficie desconocida: {$kind}."),
        };
    }

    /** flats | houses | null (unknown or other): comparables of another family are not used. */
    public function family(): ?string
    {
        $t = mb_strtolower((string) $this->tipologia);

        return in_array($t, self::FLATS, true) ? 'pisos' : (in_array($t, self::HOUSES, true) ? 'casas' : null);
    }

    /**
     * Surface inconsistencies, in words: built vs cadastral over 15 %, useful above built.
     *
     * @return list<string>
     */
    public function discrepancies(): array
    {
        $out = [];
        $built = $this->surface('construida');
        $cadastral = $this->surface('catastral');
        $useful = $this->surface('util');
        if ($built !== null && $cadastral !== null && abs($built - $cadastral) / $cadastral > self::DISCREPANCY) {
            $out[] = sprintf('La superficie construida (%s m², %s) difiere un %s %% de la catastral (%s m²)',
                self::n($built), $this->superficieConstruidaOrigen ?? 'sin origen', self::n(abs($built - $cadastral) / $cadastral * 100, 1), self::n($cadastral));
        }
        if ($built !== null && $useful !== null && $useful > $built) {
            $out[] = sprintf('La superficie útil (%s m²) es mayor que la construida (%s m²)', self::n($useful), self::n($built));
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return get_object_vars($this);
    }

    public static function n(float $value, int $decimals = 0): string
    {
        return number_format($value, $decimals, ',', '.');
    }
}
