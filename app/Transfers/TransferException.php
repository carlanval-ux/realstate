<?php

declare(strict_types=1);

namespace App\Transfers;

use RuntimeException;

/** Something that cannot be done, with its reason ready to show. */
final class TransferException extends RuntimeException
{
    /**
     * @param  string  $reason  one of lang traspasos_motivos
     * @param  array<string, string|int>  $replace
     */
    public function __construct(public readonly string $reason, array $replace = [])
    {
        parent::__construct((string) __('traspasos_motivos.'.$reason, $replace));
    }
}
