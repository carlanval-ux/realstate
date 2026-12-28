<?php

declare(strict_types=1);

namespace App\Transfers;

use App\Signing\SignatureRequest;

/** What happens in «Traspasos» when a paper of theirs moves on: signed, declined or expired. */
final class SignatureFollowUp
{
    /** Hears every signature request of the panel. It must never throw: it would stop the reconciliation of the others. */
    public static function changed(SignatureRequest $request): void
    {
        // Block 4 of the design: until then nothing follows from a signature.
    }
}
