<?php

declare(strict_types=1);

namespace App\Intelligence\Analytics\Valuation;

use App\Intelligence\Data\Contracts\Provenance;
use App\Intelligence\Data\Models\Listing;
use App\Intelligence\Data\Models\Transaction;
use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * One witness for the comparables method: an offer (a listing, active or withdrawn, at its asking price) or a closing
 * (a transaction with evidence of the sale). A withdrawn listing stays an offer: it is never a closing (§3).
 */
final readonly class Comparable
{
    public const OFFER = 'oferta';

    public const CLOSING = 'cierre';

    public function __construct(
        public string $id,
        public string $tipo,
        public ?float $precio,
        public DateTimeImmutable $fecha,
        public Features $caracteristicas,
        public string $fuente,
        public Provenance $procedencia = Provenance::Observado,
        public string $operacion = 'venta',
        public ?string $grupoDedup = null,
        public ?string $evidencia = null,
        public bool $simulado = false,
    ) {
        if (! in_array($tipo, [self::OFFER, self::CLOSING], true)) {
            throw new InvalidArgumentException("Tipo de comparable desconocido: {$tipo}.");
        }
        if ($tipo === self::CLOSING && ! in_array($evidencia, Transaction::EVIDENCE, true)) {
            throw new InvalidArgumentException('Un cierre necesita prueba de la venta (escritura, notarial, registral…): un anuncio retirado no es una venta.');
        }
    }

    /** An offer at its last asking price; dated when it was withdrawn, or else when it was published or obtained. */
    public static function fromListing(Listing $listing): self
    {
        return new self(
            id: 'listing:'.$listing->getKey(),
            tipo: self::OFFER,
            precio: is_numeric($listing->precio) ? (float) $listing->precio : null,
            fecha: self::date($listing->retirado_en ?? $listing->publicado_en ?? $listing->getAttribute('obtenido_en')),
            caracteristicas: Features::fromModel($listing),
            fuente: (string) ($listing->getRelationValue('source')?->getAttribute('nombre') ?? $listing->getAttribute('source_id')),
            procedencia: $listing->procedencia ?? Provenance::Observado,
            operacion: (string) ($listing->operacion ?? 'venta'),
            grupoDedup: $listing->grupo_dedup,
            simulado: (bool) $listing->getAttribute('simulado'),
        );
    }

    public static function fromTransaction(Transaction $transaction): self
    {
        return new self(
            id: 'transaction:'.$transaction->getKey(),
            tipo: self::CLOSING,
            precio: (float) $transaction->precio,
            fecha: self::date($transaction->fecha_cierre),
            caracteristicas: Features::fromModel($transaction),
            fuente: (string) ($transaction->getRelationValue('source')?->getAttribute('nombre') ?? $transaction->getAttribute('source_id')),
            procedencia: $transaction->procedencia ?? Provenance::Observado,
            operacion: (string) ($transaction->operacion ?? 'venta'),
            grupoDedup: $transaction->listing?->grupo_dedup,
            evidencia: $transaction->evidencia,
            simulado: (bool) $transaction->getAttribute('simulado'),
        );
    }

    /** @return array<string, mixed> canonical form, for the fingerprint and the result */
    public function toArray(): array
    {
        return [
            'id' => $this->id, 'tipo' => $this->tipo, 'precio' => $this->precio, 'fecha' => $this->fecha->format('Y-m-d'),
            'fuente' => $this->fuente, 'procedencia' => $this->procedencia->value, 'operacion' => $this->operacion,
            'grupo_dedup' => $this->grupoDedup, 'evidencia' => $this->evidencia, 'simulado' => $this->simulado,
            'caracteristicas' => $this->caracteristicas->toArray(),
        ];
    }

    private static function date(mixed $value): DateTimeImmutable
    {
        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($value)->setTime(0, 0);
        }
        if ($value === null) {
            throw new InvalidArgumentException('El comparable no tiene fecha.');
        }

        return (new DateTimeImmutable((string) $value))->setTime(0, 0);
    }
}
