<?php

declare(strict_types=1);

namespace App\Intelligence\Data\Contracts;

use RuntimeException;

/** A paid provider's monthly limit for this user is used up: the query is refused, never sent to another paid one. */
final class UsageLimitReached extends RuntimeException
{
    public function __construct(public readonly string $source, public readonly int $limit)
    {
        parent::__construct(__('inteligencia.errores.limite', ['fuente' => $source, 'limite' => $limit]));
    }
}
