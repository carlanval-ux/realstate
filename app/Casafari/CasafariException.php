<?php

declare(strict_types=1);

namespace App\Casafari;

use RuntimeException;

/** What went wrong with CASAFARI, in words for the person who asked; reason is the platform's code or ours. */
final class CasafariException extends RuntimeException
{
    public function __construct(string $message, public readonly string $reason = '')
    {
        parent::__construct($message);
    }
}
