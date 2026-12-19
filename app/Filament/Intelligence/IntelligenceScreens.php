<?php

declare(strict_types=1);

namespace App\Filament\Intelligence;

use App\Intelligence\Studies\StudyFlow;
use Illuminate\Support\Facades\View;

/**
 * Block 4 of «Inteligencia inmobiliaria» (screens and study flow), hooked with one line in
 * ClartoIntelligenceServiceProvider::boot(): the views of these screens (namespace «inteligencia») and the guard that
 * keeps a validated study unchanged. The pages and resource themselves are listed in that provider's PAGES/RESOURCES.
 */
final class IntelligenceScreens
{
    public static function boot(): void
    {
        View::addNamespace('inteligencia', __DIR__.'/views');
        StudyFlow::guard();
    }
}
