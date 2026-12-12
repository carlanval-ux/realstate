<?php

declare(strict_types=1);

namespace App\Filament\Resources\CollectionNoteResource\Pages;

use App\Filament\Resources\CollectionNoteResource;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;

/** A hand-made note (e.g. the buyer's fees): «manual», no signed document behind it. */
final class CreateCollectionNote extends CreateRecord
{
    protected static string $resource = CollectionNoteResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return $data + ['origin' => 'manual', 'created_by' => auth()->id(), 'team_id' => Filament::getTenant()?->getKey() ?? auth()->user()?->current_team_id];
    }
}
