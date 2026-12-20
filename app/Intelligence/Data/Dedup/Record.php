<?php

declare(strict_types=1);

namespace App\Intelligence\Data\Dedup;

use App\Intelligence\Analytics\Valuation\Features;
use App\Intelligence\Data\Models\Listing;
use App\Intelligence\Data\Models\Transaction;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * What deduplication reads of a stored offer (Listing) or closing (Transaction), whatever the way it arrived: a manual
 * comparable, the own inventory, imported stock, an MVI witness or an own closing. `key` is the id the analytics
 * engines use («listing:12», «transaction:7»). Built from the model, never from free text: no record is ever changed.
 */
final readonly class Record
{
    public const OFFER = 'oferta';

    public const CLOSING = 'cierre';

    /** Which closing proves more, best first: own deed, deed, notary, registry, a provider's closing. */
    private const EVIDENCE_RANK = ['cierre_clarto' => 0, 'escritura' => 1, 'notarial' => 2, 'registral' => 3, 'proveedor_cierre' => 4];

    /** @param list<int|float|string> $orden */
    public function __construct(
        public string $key,
        public string $tipo,
        public string $operacion = 'venta',
        public ?string $tipologia = null,
        public ?float $precio = null,
        public ?float $superficie = null,
        public ?DateTimeImmutable $fecha = null,
        public ?DateTimeImmutable $fechaFin = null,
        public ?string $referenciaCatastral = null,
        public ?string $calle = null,
        public ?string $numero = null,
        public ?int $planta = null,
        public ?int $dormitorios = null,
        public ?float $lat = null,
        public ?float $lng = null,
        public ?string $municipioIne = null,
        public ?string $codigoPostal = null,
        public string $via = '',
        public array $orden = [],
    ) {}

    public static function fromModel(Listing|Transaction $m): self
    {
        $attributes = is_array($m->atributos) ? $m->atributos : [];
        $offer = $m instanceof Listing;
        ['calle' => $street, 'numero' => $number] = Address::normalize($offer ? $m->direccion : ($attributes['direccion'] ?? null));
        $surface = self::number($m->superficie_construida) ?? self::number($m->superficie_util) ?? self::number($m->superficie_catastral);
        $floor = $offer ? $m->planta : ($attributes['planta'] ?? null);
        $rooms = $offer ? $m->dormitorios : ($attributes['dormitorios'] ?? null);
        $via = match (true) {
            ! $offer && ($attributes['cita'] ?? null) !== null => (string) $attributes['cita'],
            ($attributes['alta'] ?? null) === 'manual' => 'comparable manual'.(isset($attributes['fuente']) ? ' ('.$attributes['fuente'].')' : ''),
            ! $offer && $m->origen === 'clarto' && $m->evidencia === 'cierre_clarto' => 'cierre propio',
            $offer && $m->property_id !== null => ($attributes['origen'] ?? null) === 'importado' ? 'stock importado' : 'inventario propio',
            default => (string) ($m->getRelationValue('source')?->getAttribute('nombre') ?? 'fuente '.$m->source_id),
        };
        $known = count(array_filter([$m->referencia_catastral, $street, $floor, $rooms, $m->lat, $surface], fn ($v): bool => $v !== null && $v !== ''));
        $rank = $offer ? (($m->property_id !== null ? 0 : (($attributes['alta'] ?? null) === 'manual' ? 1 : 2)) + 10) : (self::EVIDENCE_RANK[$m->evidencia] ?? 5);
        $rc = strtoupper(str_replace(' ', '', (string) $m->referencia_catastral));

        return new self(
            key: ($offer ? 'listing:' : 'transaction:').$m->getKey(), tipo: $offer ? self::OFFER : self::CLOSING,
            operacion: (string) ($m->operacion ?: 'venta'), tipologia: $m->tipologia, precio: self::number($m->precio), superficie: $surface,
            fecha: self::date($offer ? ($m->publicado_en ?? $m->obtenido_en) : $m->fecha_cierre), fechaFin: $offer ? self::date($m->retirado_en) : null,
            referenciaCatastral: $rc === '' ? null : $rc, calle: $street, numero: $number,
            planta: $floor === null || $floor === '' ? null : Features::floor(str_replace(['º', 'ª'], '', (string) $floor)),
            dormitorios: is_numeric($rooms) ? (int) $rooms : null,
            lat: self::number($m->lat), lng: self::number($m->lng), municipioIne: $m->municipio_ine ?: null, codigoPostal: $m->codigo_postal ?: null,
            via: $via, orden: [$rank, -$known, (int) $m->getKey()],
        );
    }

    /** How the record is named in texts: «oferta 12 (inventario propio)». */
    public function name(): string
    {
        return $this->key.' ('.$this->via.')';
    }

    private static function number(mixed $value): ?float
    {
        return is_numeric($value) && (float) $value > 0 ? (float) $value : null;
    }

    private static function date(mixed $value): ?DateTimeImmutable
    {
        return match (true) {
            $value instanceof DateTimeInterface => DateTimeImmutable::createFromInterface($value)->setTime(0, 0),
            is_string($value) && $value !== '' => (new DateTimeImmutable($value))->setTime(0, 0),
            default => null,
        };
    }
}
