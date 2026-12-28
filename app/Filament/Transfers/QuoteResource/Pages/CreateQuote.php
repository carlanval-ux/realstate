<?php

declare(strict_types=1);

namespace App\Filament\Transfers\QuoteResource\Pages;

use App\Filament\Transfers\InTransfers;
use App\Filament\Transfers\QuoteForm;
use App\Filament\Transfers\QuoteResource;
use App\Transfers\Models\Quote;
use App\Transfers\Quotes;
use Filament\Actions\Action;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

/** The calculator. Nothing is kept until it is saved, and no client is needed to have a price. */
final class CreateQuote extends CreateRecord
{
    use InTransfers;

    protected static string $resource = QuoteResource::class;

    protected static bool $canCreateAnother = false;

    public function getTitle(): string
    {
        return __('traspasos.pantallas.calculadora');
    }

    public function getSubheading(): string
    {
        return __('traspasos.ayudas.calculadora');
    }

    protected function handleRecordCreation(array $data): Model
    {
        return self::orSay(fn (): Quote => Quotes::save(self::team(), self::person(), QuoteForm::toSave($data)));
    }

    protected function getCreateFormAction(): Action
    {
        return parent::getCreateFormAction()->label(__('traspasos.acciones.guardar'));
    }

    protected function getRedirectUrl(): string
    {
        return QuoteResource::getUrl('edit', ['record' => $this->getRecord()]);
    }

    protected function getCreatedNotificationTitle(): string
    {
        return __('traspasos.hecho.guardar');
    }
}
