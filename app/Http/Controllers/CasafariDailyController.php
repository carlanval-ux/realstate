<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Casafari\DailyReport;
use App\Casafari\Models\Daily;
use App\Intelligence\IntelligenceAccess;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** The PDF of a daily search, for the company's staff with the private sellers' permission. */
final class CasafariDailyController
{
    public function __invoke(Request $request): Response
    {
        $team = Filament::getTenant()?->getKey();
        abort_unless(IntelligenceAccess::allows($request->user(), $team, IntelligenceAccess::RADAR), 403);
        $daily = Daily::query()->where('team_id', $team)->findOrFail($request->route('daily'));

        return response(DailyReport::pdf($daily), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="CLARTO-particulares-'.$daily->created_at?->timezone('Europe/Madrid')->format('Y-m-d').'.pdf"',
            'Cache-Control' => 'private, no-store',
            'X-Robots-Tag' => 'noindex',
        ]);
    }
}
