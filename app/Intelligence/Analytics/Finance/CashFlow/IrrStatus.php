<?php

declare(strict_types=1);

namespace App\Intelligence\Analytics\Finance\CashFlow;

enum IrrStatus: string
{
    /** Una sola tasa anula el VAN: es la TIR. */
    case Unique = 'unica';

    /** Varias tasas anulan el VAN (flujos con varios cambios de signo): la TIR no es significativa. */
    case Multiple = 'multiple';

    /** Ninguna tasa anula el VAN (por ejemplo, todos los flujos tienen el mismo signo). */
    case None = 'sin_solucion';

    public function label(): string
    {
        return match ($this) {
            self::Unique => 'TIR calculada',
            self::Multiple => 'Hay varias TIR: decide con el VAN',
            self::None => 'No existe TIR para estos flujos',
        };
    }
}
