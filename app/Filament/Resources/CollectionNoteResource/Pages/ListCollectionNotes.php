<?php

declare(strict_types=1);

namespace App\Filament\Resources\CollectionNoteResource\Pages;

use App\Filament\Resources\CollectionNoteResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

final class ListCollectionNotes extends ListRecords
{
    protected static string $resource = CollectionNoteResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
