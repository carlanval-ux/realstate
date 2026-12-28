<?php

declare(strict_types=1);

namespace App\Transfers;

use RuntimeException;
use Throwable;

/** Something that cannot be done, with its reason ready to show. */
final class TransferException extends RuntimeException
{
    /**
     * @param  string  $reason  one of lang traspasos_motivos or, with its file in front, of another one («traspasos_arras.motivos.x»)
     * @param  array<string, string|int>  $replace
     */
    public function __construct(public readonly string $reason, array $replace = [], ?Throwable $previous = null)
    {
        parent::__construct((string) __(str_contains($reason, '.') ? $reason : 'traspasos_motivos.'.$reason, $replace), previous: $previous);
    }
}
