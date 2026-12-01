<?php

declare(strict_types=1);

namespace App\Ai;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Liberu\RealEstate\Properties\Models\Property;

/**
 * Automatic translation of one public property into en, tr and va (PropertyTextWriter::autoTranslate), queued
 * when its approved Castilian changes. One pending job per property (a burst of edits becomes one translation).
 * The listing is published complete or not at all; when the AI credits run out the job comes back 12 hours later
 * (15 minutes the first time, in case it was only the per-minute limit), again and again until it is done.
 */
class TranslatePropertyTexts implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Seconds until the next try when the AI credits are used up (owner's rule: every 12 hours until done). */
    public const RETRY_AFTER = 12 * 3600;

    /** 0 = no limit: it keeps coming back every 12 hours until the listing is complete. */
    public int $tries = 0;

    /** Longer than a 12-hour wait, so a new edit meanwhile does not queue a second job for the same listing. */
    public int $uniqueFor = 13 * 3600;

    public function __construct(public readonly int $propertyId)
    {
        $this->afterCommit();
    }

    public function uniqueId(): string
    {
        return (string) $this->propertyId;
    }

    /** Public properties only (statuses the catalogue shows): drafts and imports under review use no AI quota. */
    public static function wanted(Property $property): bool
    {
        $status = $property->status instanceof \BackedEnum ? $property->status->value : (string) $property->status;

        return array_key_exists($status, (array) config('catalogo.estados_publicos'))
            && filled($property->title) && filled($property->description);
    }

    public function handle(): void
    {
        $property = Property::query()->find($this->propertyId);
        if ($property === null || ! self::wanted($property)) {
            return;
        }
        try {
            PropertyTextWriter::make()->autoTranslate($property);
        } catch (AiQuotaExceeded) {
            $this->release($this->attempts() <= 1 ? 900 : self::RETRY_AFTER);
        } catch (AiUnavailable $e) {
            // Empty answer, provider down…: nothing published either; it tries again in 12 hours like a used-up quota.
            report($e);
            $this->release(self::RETRY_AFTER);
        }
    }
}
