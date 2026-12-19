<?php

declare(strict_types=1);

namespace App\Intelligence\Data\Contracts;

use DateTimeInterface;

/**
 * One datum returned by an adapter, normalised and with its provenance (§3.1): source, kind, mark, date obtained,
 * licence, simulated flag and how long it may be kept. Block 2 stores it in clarto_ii_* (Listing, Transaction,
 * Indicator) only when the source's licence allows storing it.
 */
final readonly class Observation
{
    public const LISTING = 'listing';

    public const LISTING_EVENT = 'listing_event';

    public const TRANSACTION = 'transaction';

    public const INDICATOR = 'indicator';

    public const AVM = 'avm';

    public const CADASTRE = 'cadastre';

    /**
     * @param  array<string, mixed>  $atributos  normalised fields, named as the clarto_ii_* columns (precio, superficie_util, superficie_util_origen…)
     */
    public function __construct(
        public string $source,
        public string $kind,
        public Provenance $procedencia,
        public DateTimeInterface $obtenidoEn,
        public array $atributos,
        public ?string $idExterno = null,
        public ?string $licencia = null,
        public bool $simulado = false,
        public ?DateTimeInterface $conservarHasta = null,
    ) {}

    /** @return array<string, mixed> the provenance columns of clarto_ii_* */
    public function provenanceColumns(): array
    {
        return [
            'procedencia' => $this->procedencia, 'obtenido_en' => $this->obtenidoEn, 'licencia' => $this->licencia,
            'simulado' => $this->simulado, 'conservar_hasta' => $this->conservarHasta,
        ];
    }
}
