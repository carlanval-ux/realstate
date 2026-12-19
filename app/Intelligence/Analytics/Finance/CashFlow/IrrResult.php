<?php

declare(strict_types=1);

namespace App\Intelligence\Analytics\Finance\CashFlow;

use App\Intelligence\Analytics\Finance\Rate;

final readonly class IrrResult
{
    /**
     * @param  list<Rate>  $roots  Todas las tasas encontradas en el intervalo de búsqueda, de menor a mayor.
     */
    public function __construct(
        public IrrStatus $status,
        public array $roots,
        public int $signChanges,
    ) {}

    /** La TIR solo cuando es única; con varias o ninguna no hay una cifra que dar. */
    public function rate(): ?Rate
    {
        return $this->status === IrrStatus::Unique ? $this->roots[0] : null;
    }

    /**
     * @return array{estado: string, estado_texto: string, tir: ?string, raices: list<string>, cambios_de_signo: int}
     */
    public function toArray(): array
    {
        return [
            'estado' => $this->status->value,
            'estado_texto' => $this->status->label(),
            'tir' => $this->rate()?->toString(),
            'raices' => array_map(fn (Rate $root): string => $root->toString(), $this->roots),
            'cambios_de_signo' => $this->signChanges,
        ];
    }
}
