<?php

declare(strict_types=1);

namespace App\Filament\Intelligence\StudyResource\Pages;

use App\Filament\Intelligence\ComparablesPage;
use App\Filament\Intelligence\StudyResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

final class ListStudies extends ListRecords
{
    protected static string $resource = StudyResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('comparables')->label(__('inteligencia_pantallas.comparables.menu'))->icon('heroicon-o-map-pin')->color('gray')
                ->url(fn (): string => ComparablesPage::getUrl()),
            Action::make('analista')->label(__('inteligencia_pantallas.ia.analista'))->icon('heroicon-o-sparkles')->color('gray')
                ->visible(fn (): bool => StudyResource::canCreate())->url(fn (): string => StudyResource::getUrl('create')),
            CreateAction::make()->label(__('inteligencia_pantallas.estudios.nuevo')),
        ];
    }
}
