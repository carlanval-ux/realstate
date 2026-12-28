<?php

declare(strict_types=1);

namespace App\Filament\Transfers\QuoteResource\Pages;

use App\Filament\Transfers\QuoteResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

final class ListQuotes extends ListRecords
{
    protected static string $resource = QuoteResource::class;

    public function getSubheading(): string
    {
        return __('traspasos.ayudas.lista');
    }

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label(__('traspasos.acciones.calcular'))->icon('heroicon-m-calculator')];
    }
}
