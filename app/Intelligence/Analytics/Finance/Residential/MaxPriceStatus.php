<?php

declare(strict_types=1);

namespace App\Intelligence\Analytics\Finance\Residential;

enum MaxPriceStatus: string
{
    case Found = 'encontrado';
    case Unreachable = 'inalcanzable';
    case Unbounded = 'sin_limite';
}
