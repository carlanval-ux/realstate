<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Capture\SalesDocument;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** How the company sells, for whoever has accepted on the call, by its signed link. */
final class CaptureDocumentController
{
    public function __invoke(Request $request, int $team): Response
    {
        abort_unless($request->hasValidSignature(), 404);
        $pdf = SalesDocument::stored($team);
        abort_if(blank($pdf), 404);

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.SalesDocument::NAME.'"',
            'Cache-Control' => 'private, no-store',
            'X-Robots-Tag' => 'noindex',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
