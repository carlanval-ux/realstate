<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Collaborators\Import\ImportedProperty;
use App\Collaborators\Import\PhotoDuplicates;
use Illuminate\Console\Command;
use Liberu\RealEstate\MediaAndDocuments\Models\MediaDocument;

/**
 * Repeated photos of the properties already imported (PhotoDuplicates): first a dry run that only says what it would
 * hide; with --aplicar they are hidden (flagged, never deleted: the file and the record stay, and a later import or
 * cleanup works the flags out again).
 *
 *   php artisan clarto:fotos-repetidas                    dry run, every imported property
 *   php artisan clarto:fotos-repetidas --aplicar
 *   php artisan clarto:fotos-repetidas --colaborador=3
 */
final class HideRepeatedPhotos extends Command
{
    protected $signature = 'clarto:fotos-repetidas {--aplicar : Hide them (without it, only says what it would do)} {--colaborador= : Only this collaborator (id)}';

    protected $description = 'Find (and with --aplicar hide) repeated photos of imported collaborator properties';

    public function handle(): int
    {
        $apply = (bool) $this->option('aplicar');
        $rows = ImportedProperty::query()->with('property')->orderBy('property_id')
            ->when($this->option('colaborador') !== null, fn ($q) => $q->where('collaborator_id', (int) $this->option('colaborador')))->get();
        [$properties, $photos] = [0, 0];
        foreach ($rows as $row) {
            $property = $row->property;
            if ($property === null || $property->trashed()) {
                continue;
            }
            $repeated = $apply ? PhotoDuplicates::mark($property) : PhotoDuplicates::find($property);
            if ($repeated === []) {
                continue;
            }
            $order = MediaDocument::query()->whereIn('id', [...array_keys($repeated), ...array_values($repeated)])->pluck('sort_order', 'id');
            $this->line(sprintf('%s (%s): %d %s — %s', $property->reference(), $property->status?->value ?? '?', count($repeated),
                $apply ? 'ocultas' : 'se ocultarían', collect($repeated)->map(fn (int $kept, int $id): string => '#'.$order[$id].' repite #'.$order[$kept])->implode(', ')));
            [$properties, $photos] = [$properties + 1, $photos + count($repeated)];
        }
        $this->line(sprintf('%s: %d fotos repetidas en %d de %d inmuebles importados.', $apply ? 'HECHO' : 'SIMULACIÓN (nada cambiado; repetir con --aplicar)', $photos, $properties, $rows->count()));

        return self::SUCCESS;
    }
}
