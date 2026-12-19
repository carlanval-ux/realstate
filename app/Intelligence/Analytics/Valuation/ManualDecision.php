<?php

declare(strict_types=1);

namespace App\Intelligence\Analytics\Valuation;

use InvalidArgumentException;

/**
 * A professional's decision on one comparable: exclude it, or include it against the automatic rules (low
 * similarity, excessive adjustment, outlier). Always with a reason and a user. A comparable without price or
 * comparable surface, dated after the valuation, of another type or a duplicate cannot be forced in: the figure
 * could not be computed, or the same property would count twice.
 */
final readonly class ManualDecision
{
    public function __construct(
        public string $comparableId,
        public bool $incluir,
        public string $motivo,
        public int|string $usuario,
    ) {
        if (trim($motivo) === '') {
            throw new InvalidArgumentException('Indica el motivo para incluir o excluir el comparable a mano.');
        }
        if ($usuario === '' || $usuario === 0) {
            throw new InvalidArgumentException('Falta quién toma la decisión sobre el comparable.');
        }
    }

    /** @return array{comparable: string, incluir: bool, motivo: string, usuario: int|string} */
    public function toArray(): array
    {
        return ['comparable' => $this->comparableId, 'incluir' => $this->incluir, 'motivo' => $this->motivo, 'usuario' => $this->usuario];
    }
}
