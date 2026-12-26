<?php

declare(strict_types=1);

namespace App\Capture;

use App\Capture\Models\Event;
use RuntimeException;

/** Something that cannot be done, with its reason ready to show. */
final class CaptureException extends RuntimeException
{
    /** @param  string  $reason  one of lang captacion.motivos, or words */
    public function __construct(public readonly string $reason)
    {
        parent::__construct(Event::why($reason));
    }
}
