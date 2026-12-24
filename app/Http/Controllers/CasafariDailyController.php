<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Casafari\DailyReport;
use App\Casafari\Models\Daily;
use App\Intelligence\IntelligenceAccess;
use App\Modules\ClartoModules;
use Filament\Facades\Filament;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** The PDF of a daily search: in the panel, for the staff with the private sellers' permission; or by the signed link they are sent. */
final class CasafariDailyController
{
    public function __invoke(Request $request): Response
    {
        $team = Filament::getTenant()?->getKey();
        abort_unless(IntelligenceAccess::allows($request->user(), $team, IntelligenceAccess::RADAR), 403);
        $daily = Daily::query()->where('team_id', $team)->findOrFail($request->route('daily'));

        return self::pdf($daily);
    }

    /** The link of the e-mail and the WhatsApp. Expired or altered, it leads to the panel's, which asks for a session. */
    public function link(Request $request, Daily $daily): Response|RedirectResponse
    {
        abort_unless(ClartoModules::enabled(IntelligenceAccess::MODULE), 404);

        return $request->hasValidSignature() ? self::pdf($daily) : redirect()->to(DailyReport::url($daily));
    }

    private static function pdf(Daily $daily): Response
    {
        return response(DailyReport::pdf($daily), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="CLARTO-particulares-'.$daily->created_at?->timezone('Europe/Madrid')->format('Y-m-d').'.pdf"',
            'Cache-Control' => 'private, no-store',
            'X-Robots-Tag' => 'noindex',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
