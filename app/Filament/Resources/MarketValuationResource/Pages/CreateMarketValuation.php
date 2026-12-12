<?php

declare(strict_types=1);

namespace App\Filament\Resources\MarketValuationResource\Pages;

use App\Filament\Resources\MarketValuationResource;
use App\Valuations\MarketValuation;
use App\Valuations\MarketValuationAgent;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Filament\Schemas\Schema;

/** «Nueva valoración manual»: the first data, as the automatic one; the survey and the proposal on the edit page. */
final class CreateMarketValuation extends CreateRecord
{
    protected static string $resource = MarketValuationResource::class;

    public function form(Schema $schema): Schema
    {
        return MarketValuationResource::createSchema($schema);
    }

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return [...$data, 'team_id' => Filament::getTenant()?->getKey(), 'status' => 'peritaje', 'created_by' => auth()->id(), 'auditor_id' => auth()->id(),
            'catastro' => is_array($data['catastro'] ?? null) && $data['catastro'] !== [] ? $data['catastro'] : null];
    }

    /** The automatic estimate as starting point (CLARTO's estimator only: nothing is sent or saved elsewhere). */
    protected function afterCreate(): void
    {
        /** @var MarketValuation $record */
        $record = $this->getRecord();
        $record->forceFill(['baseline' => MarketValuationAgent::baseline($record->subject())])->save();
    }

    protected function getRedirectUrl(): string
    {
        return MarketValuationResource::getUrl('edit', ['record' => $this->getRecord()]);
    }
}
