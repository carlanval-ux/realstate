<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Capture\Models\Opportunity;
use App\Capture\Proposals;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** The proposal an owner has been sent, by its signed link. Only the last one, and nothing once their data is gone. */
final class CaptureProposalController
{
    public function __invoke(Request $request, Opportunity $opportunity, string $clave): Response
    {
        abort_unless($request->hasValidSignature() && hash_equals((string) ($opportunity->propuesta['clave'] ?? ''), $clave), 404);

        return response(Proposals::pdf($opportunity), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="CLARTO-propuesta-'.$opportunity->reference().'.pdf"',
            'Cache-Control' => 'private, no-store',
            'X-Robots-Tag' => 'noindex',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
