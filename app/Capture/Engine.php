<?php

declare(strict_types=1);

namespace App\Capture;

use App\Capture\Models\Event;
use App\Capture\Models\Settings;
use App\Modules\ClartoModules;
use Throwable;

/** Every five minutes, company by company. Each step on its own: one that fails does not stop the others. */
final class Engine
{
    public static function tick(): void
    {
        $enabled = ClartoModules::enabled(CaptureAccess::MODULE);
        foreach (Settings::query()->get() as $settings) {
            // Off or stopped too: an opt-out gets to GoHighLevel and its agent stops talking.
            rescue(fn (): int => Ghl::settle($settings));
            if (! $enabled || $settings->stopped()) {
                continue;
            }
            if ($settings->get('analisis')) {
                self::step($settings, fn () => Ingest::run($settings));
                self::step($settings, fn () => Closers::share($settings));
            }
            // First what happened there (somebody may have asked for no more messages), then what follows from it, and both sides end up in the same place.
            self::step($settings, fn () => Ghl::pull($settings));
            self::step($settings, fn () => Ghl::listen($settings));
            if ($settings->get('comunicacion')) {
                self::step($settings, fn () => Funnel::underCriterion($settings));
                self::step($settings, fn () => Campaigns::plan($settings));
                self::step($settings, fn () => Sender::run($settings));
                self::step($settings, fn () => Sender::closeSilent($settings));
            }
            self::step($settings, fn () => Autopilot::read($settings));
            self::step($settings, fn () => Autopilot::run($settings));
            self::step($settings, fn () => Ghl::sync($settings));
        }
    }

    private static function step(Settings $settings, callable $work): void
    {
        if ($settings->refresh()->stopped()) {
            return;
        }
        try {
            $work();
        } catch (Throwable $e) {
            report($e);
            Event::log($settings->team_id, 'error', class_basename($e));
        }
    }
}
