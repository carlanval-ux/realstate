<?php

declare(strict_types=1);

namespace App\Filament\Resources\CollectionNoteResource\Pages;

use App\Filament\Resources\CollectionNoteResource;
use Filament\Resources\Pages\EditRecord;

/** Editable while «prevista» (e.g. to complete the amount); converted or lost notes are read only. Never deleted. */
final class EditCollectionNote extends EditRecord
{
    protected static string $resource = CollectionNoteResource::class;

    protected function getHeaderActions(): array
    {
        return [CollectionNoteResource::convertAction(), CollectionNoteResource::loseAction()];
    }

    protected function beforeSave(): void
    {
        abort_unless($this->getRecord()->isOpen(), 403);
    }

    protected function getFormActions(): array
    {
        return $this->getRecord()->isOpen() ? parent::getFormActions() : [];
    }
}
