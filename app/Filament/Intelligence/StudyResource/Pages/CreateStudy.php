<?php

declare(strict_types=1);

namespace App\Filament\Intelligence\StudyResource\Pages;

use App\Filament\Intelligence\StudyResource;
use App\Intelligence\Studies\StudyFlow;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;

/** «Nuevo estudio» without a property file (from the file, the «Inteligencia» section of its «Detalles» tab). */
final class CreateStudy extends CreateRecord
{
    use AsksAnalyst;

    protected static string $resource = StudyResource::class;

    public function form(Schema $schema): Schema
    {
        return StudyResource::createSchema($schema);
    }

    protected function handleRecordCreation(array $data): Model
    {
        $study = StudyFlow::start((string) $data['tipo'], Filament::getTenant()?->getKey(), auth()->user(), null, (array) ($data['definicion'] ?? []));
        if (filled($data['titulo'] ?? null)) {
            $study->forceFill(['titulo' => $data['titulo']])->save();
        }
        $this->logAnalyst($study);

        return $study;
    }

    protected function getRedirectUrl(): string
    {
        return StudyResource::getUrl('edit', ['record' => $this->getRecord()]);
    }
}
