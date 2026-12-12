<?php

declare(strict_types=1);

namespace App\Filament\Resources\MarketValuationResource\Pages;

use App\Filament\Resources\MarketValuationResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

final class ListMarketValuations extends ListRecords
{
    protected static string $resource = MarketValuationResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('Nueva valoración manual')];
    }
}
