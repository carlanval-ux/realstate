<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Ai\TranslatePropertyTexts;
use App\Models\PropertyText;
use Illuminate\Console\Command;
use Liberu\RealEstate\Properties\Models\Property;

/**
 * Queues the automatic translation (en, tr, va) of every public property that still lacks one of those languages
 * (or has one made stale by a change in the Castilian). Texts written by a person are never touched.
 */
final class TranslateListings extends Command
{
    protected $signature = 'clarto:traducir-anuncios {--dry-run : List what would be translated}';

    protected $description = 'Queue the automatic translation of public properties into en, tr and va';

    public function handle(): int
    {
        $queued = 0;
        Property::query()->with('clartoTexts')->orderBy('id')->each(function (Property $property) use (&$queued): void {
            $missing = array_values(array_filter(PropertyText::TRANSLATIONS, fn (string $l): bool => PropertyText::autoUpdatable($property, $l)
                && PropertyText::query()->where('property_id', $property->getKey())->where('locale', $l)->where('status', PropertyText::APPROVED)->where('source', PropertyText::SOURCE_AUTO)->whereNull('review_required_at')->doesntExist()));
            if ($missing === [] || ! TranslatePropertyTexts::wanted($property)) {
                return;
            }
            $this->line($property->reference().': '.implode(', ', $missing));
            if (! $this->option('dry-run')) {
                TranslatePropertyTexts::dispatch($property->getKey());
            }
            $queued++;
        });
        $this->info(($this->option('dry-run') ? 'Por traducir: ' : 'En cola: ').$queued);

        return self::SUCCESS;
    }
}
