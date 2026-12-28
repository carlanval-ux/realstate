<?php

declare(strict_types=1);

namespace App\Filament\Transfers\TransferResource\Pages;

use App\Filament\Transfers\TransferResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

final class ListTransfers extends ListRecords
{
    protected static string $resource = TransferResource::class;

    public function getSubheading(): string
    {
        return __('traspasos_ficha.ayudas.lista');
    }

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label(__('traspasos_ficha.acciones.nuevo'))->icon('heroicon-m-plus')];
    }
}
