<?php

declare(strict_types=1);

namespace App\Intelligence\Analytics\Finance\Tax;

enum TransactionType: string
{
    /** Segunda o posterior transmisión: tributa por ITP. */
    case SecondHand = 'segunda_mano';

    /** Primera entrega por el promotor: IVA y AJD. */
    case NewBuild = 'obra_nueva';

    public function label(): string
    {
        return match ($this) {
            self::SecondHand => 'Segunda mano (ITP)',
            self::NewBuild => 'Obra nueva (IVA y AJD)',
        };
    }
}
