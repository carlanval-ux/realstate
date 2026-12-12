<?php

declare(strict_types=1);

namespace App\Filament\Resources\MarketValuationResource\Pages;

use App\Filament\Resources\MarketValuationResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

/** Read-only record (the form, disabled) for whoever only holds «valoraciones.ver»; the PDF once closed. */
final class ViewMarketValuation extends ViewRecord
{
    protected static string $resource = MarketValuationResource::class;

    protected function getHeaderActions(): array
    {
        return [EditAction::make(), EditMarketValuation::pdfAction()];
    }
}
