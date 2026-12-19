<?php

declare(strict_types=1);

namespace App\Intelligence\Documents;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Laravel\Telescope\IncomingEntry;
use Laravel\Telescope\Telescope;

/**
 * Block 5's one line in ClartoIntelligenceServiceProvider::boot(): the public link routes (/r/e/{codigo}), their rate
 * limiter, the page view and the Telescope filter that keeps whole codes out of its entries.
 */
final class StudyDocuments
{
    public static function boot(): void
    {
        View::addNamespace('inteligencia-documentos', __DIR__.'/views');

        RateLimiter::for('estudio-enlace', fn (Request $request): array => [
            Limit::perMinute(max(1, (int) config('inteligencia.enlaces.limite_por_ip', 30)))->by('estudio-enlace:ip:'.$request->ip())
                ->response(fn (Request $r, array $headers) => StudyLinkController::page('limite', 429, $headers)),
            Limit::perMinute(max(1, (int) config('inteligencia.enlaces.limite_global', 600)))->by('estudio-enlace:global')
                ->response(fn (Request $r, array $headers) => StudyLinkController::page('limite', 429, $headers)),
        ]);

        if (class_exists(Telescope::class)) {
            Telescope::filter(fn (IncomingEntry $entry): bool => ! preg_match('#\\\\?/r\\\\?/e\\\\?/'.StudyLinks::PATTERN.'#', (string) json_encode($entry->content)));
        }

        // Same rule as the valuation links: no session, no cookies (outside the web group), own limiter.
        if (! app()->routesAreCached()) {
            Route::prefix(StudyLinks::PREFIX.'/{codigo}')->where(['codigo' => '[A-Za-z0-9_-]{1,64}'])->middleware('throttle:estudio-enlace')->group(function (): void {
                Route::get('/', [StudyLinkController::class, 'show'])->name('inteligencia.enlace');
                Route::get('documento.pdf', [StudyLinkController::class, 'pdf'])->name('inteligencia.enlace.pdf');
            });
        }
    }
}
