<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Capture\Drafts;
use App\Capture\Models\Opportunity;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** The draft of the mandate an owner has been sent, by its signed link. The last one, and nothing once their data is gone. */
final class CaptureDraftController
{
    public function __invoke(Request $request, Opportunity $opportunity, string $clave): Response
    {
        abort_unless($request->hasValidSignature() && hash_equals((string) ($opportunity->borrador['clave'] ?? ''), $clave), 404);
        $pdf = Drafts::stored($opportunity);
        abort_if(blank($pdf), 404);

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="CLARTO-borrador-'.$opportunity->reference().'.pdf"',
            'Cache-Control' => 'private, no-store',
            'X-Robots-Tag' => 'noindex',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
