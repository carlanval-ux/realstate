<?php

declare(strict_types=1);

namespace App\Filament\Transfers\TransferResource\Pages;

use App\Filament\Transfers\InTransfers;
use App\Filament\Transfers\TransferForm;
use App\Filament\Transfers\TransferResource;
use App\Transfers\Models\Transfer;
use App\Transfers\Transfers;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

/** A new file: only the name of the business is needed. */
final class CreateTransfer extends CreateRecord
{
    use InTransfers;

    protected static string $resource = TransferResource::class;

    protected static bool $canCreateAnother = false;

    public function getTitle(): string
    {
        return __('traspasos_ficha.acciones.nuevo');
    }

    public function getSubheading(): string
    {
        return __('traspasos_ficha.ayudas.nuevo');
    }

    protected function handleRecordCreation(array $data): Model
    {
        return self::orSay(fn (): Transfer => Transfers::save(self::team(), self::person(), TransferForm::toSave($data)));
    }

    protected function getRedirectUrl(): string
    {
        return TransferResource::getUrl('edit', ['record' => $this->getRecord()]);
    }

    protected function getCreatedNotificationTitle(): string
    {
        return __('traspasos_ficha.hecho.crear_ficha');
    }
}
