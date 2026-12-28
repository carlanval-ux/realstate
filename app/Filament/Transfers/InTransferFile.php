<?php

declare(strict_types=1);

namespace App\Filament\Transfers;

use App\Transfers\Models\Transfer;
use Illuminate\Database\Eloquent\Model;

/** What the tabs of the file of a transfer share: who opens them, asked again in each request, and their title. */
trait InTransferFile
{
    use InTransfers;

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return TransferResource::canView($ownerRecord);
    }

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('traspasos_ficha.pestanas.'.static::$relationship);
    }

    private function transfer(): Transfer
    {
        $transfer = $this->getOwnerRecord();
        assert($transfer instanceof Transfer);

        return $transfer;
    }
}
