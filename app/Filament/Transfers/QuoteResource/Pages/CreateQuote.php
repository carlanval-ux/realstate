<?php

declare(strict_types=1);

namespace App\Filament\Transfers\QuoteResource\Pages;

use App\Filament\Transfers\InTransfers;
use App\Filament\Transfers\QuoteForm;
use App\Filament\Transfers\QuoteResource;
use App\Filament\Transfers\TransferResource;
use App\Transfers\Models\Quote;
use App\Transfers\Models\Transfer;
use App\Transfers\Quotes;
use Filament\Actions\Action;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Locked;

/** The calculator. Nothing is kept until it is saved, and no client is needed to have a price. */
final class CreateQuote extends CreateRecord
{
    use InTransfers;

    protected static string $resource = QuoteResource::class;

    protected static bool $canCreateAnother = false;

    /** The transfer it is for, when it was started from its file (?traspaso=). */
    #[Locked]
    public ?int $transfer = null;

    public function getTitle(): string
    {
        return __('traspasos.pantallas.calculadora');
    }

    public function getSubheading(): string
    {
        return $this->transfer === null ? __('traspasos.ayudas.calculadora')
            : __('traspasos_ficha.ayudas.presupuesto', ['traspaso' => Transfer::query()->whereKey($this->transfer)->value('referencia')]);
    }

    protected function fillForm(): void
    {
        parent::fillForm();
        if (request()->filled('traspaso')) {
            $transfer = TransferResource::getEloquentQuery()->findOrFail(request()->integer('traspaso'));
            $this->transfer = $transfer->getKey();
            $this->data = array_replace_recursive($this->data ?? [], QuoteForm::fromTransfer($transfer));
        }
    }

    protected function handleRecordCreation(array $data): Model
    {
        return self::orSay(fn (): Quote => Quotes::save(self::team(), self::person(), [...QuoteForm::toSave($data), 'transfer_id' => $this->transfer]));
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
