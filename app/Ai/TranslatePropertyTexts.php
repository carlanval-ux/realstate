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
 * when its approved Castilian changes. One pending job per property (a burst of edits becomes one translation);
 * a used-up AI quota retries an hour later instead of failing.
 */
final class TranslatePropertyTexts implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 6;

    public int $uniqueFor = 900;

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
            $this->release(3600);   // ponytail: fixed one-hour wait; the free model's daily cap resets at midnight UTC
        } catch (AiUnavailable $e) {
            report($e);
        }
    }
}
