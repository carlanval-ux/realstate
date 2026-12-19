<?php

declare(strict_types=1);

namespace App\Intelligence\Analytics\Market;

use App\Intelligence\Data\Contracts\Provenance;
use App\Intelligence\Data\Models\Listing;
use App\Intelligence\Data\Models\Transaction;
use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * One market observation for the indicators: an offer (listing, active or withdrawn) or a closing (transaction with
 * evidence). €/m² is always on the built surface, the only one portals and notaries publish alike; a sample without it
 * counts for prices but not for €/m². A withdrawn listing is an inactive offer, never a closing (§3).
 */
final readonly class MarketSample
{
    public const OFFER = 'oferta';

    public const CLOSING = 'cierre';

    public function __construct(
        public string $id,
        public string $tipo,
        public float $precio,
        public DateTimeImmutable $fecha,
        public string $fuente,
        public ?float $superficieConstruida = null,
        public bool $activo = true,
        public Provenance $procedencia = Provenance::Observado,
        public ?string $evidencia = null,
        public ?string $grupoDedup = null,
        public ?string $referenciaCatastral = null,
        public ?int $dormitorios = null,
        public ?float $lat = null,
        public ?float $lng = null,
        public bool $simulado = false,
    ) {
        if (! in_array($tipo, [self::OFFER, self::CLOSING], true)) {
            throw new InvalidArgumentException("Tipo de muestra desconocido: {$tipo}.");
        }
        if ($tipo === self::CLOSING && ! in_array($evidencia, Transaction::EVIDENCE, true)) {
            throw new InvalidArgumentException('Una compraventa necesita prueba del cierre: un anuncio retirado no es una venta.');
        }
    }

    public static function fromListing(Listing $l): self
    {
        return new self(
            id: 'listing:'.$l->getKey(), tipo: self::OFFER, precio: (float) $l->precio,
            fecha: self::date($l->retirado_en ?? $l->publicado_en ?? $l->getAttribute('obtenido_en')),
            fuente: (string) ($l->getRelationValue('source')?->getAttribute('nombre') ?? $l->getAttribute('source_id')),
            superficieConstruida: is_numeric($l->superficie_construida) ? (float) $l->superficie_construida : null,
            activo: ($l->estado ?? 'activo') !== 'retirado', procedencia: $l->procedencia ?? Provenance::Observado,
            grupoDedup: $l->grupo_dedup, referenciaCatastral: $l->referencia_catastral, dormitorios: $l->dormitorios === null ? null : (int) $l->dormitorios,
            lat: is_numeric($l->lat) ? (float) $l->lat : null, lng: is_numeric($l->lng) ? (float) $l->lng : null, simulado: (bool) $l->getAttribute('simulado'),
        );
    }

    public static function fromTransaction(Transaction $t): self
    {
        return new self(
            id: 'transaction:'.$t->getKey(), tipo: self::CLOSING, precio: (float) $t->precio, fecha: self::date($t->fecha_cierre),
            fuente: (string) ($t->getRelationValue('source')?->getAttribute('nombre') ?? $t->getAttribute('source_id')),
            superficieConstruida: is_numeric($t->superficie_construida) ? (float) $t->superficie_construida : null,
            procedencia: $t->procedencia ?? Provenance::Observado, evidencia: $t->evidencia,
            grupoDedup: $t->listing?->grupo_dedup, referenciaCatastral: $t->referencia_catastral,
            lat: is_numeric($t->lat) ? (float) $t->lat : null, lng: is_numeric($t->lng) ? (float) $t->lng : null, simulado: (bool) $t->getAttribute('simulado'),
        );
    }

    public function eurM2(): ?float
    {
        return $this->superficieConstruida !== null && $this->superficieConstruida > 0 ? $this->precio / $this->superficieConstruida : null;
    }

    private static function date(mixed $value): DateTimeImmutable
    {
        if ($value === null) {
            throw new InvalidArgumentException('La muestra no tiene fecha.');
        }

        return ($value instanceof DateTimeInterface ? DateTimeImmutable::createFromInterface($value) : new DateTimeImmutable((string) $value))->setTime(0, 0);
    }
}
