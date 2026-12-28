<?php

declare(strict_types=1);

namespace App\Filament\Transfers\TransferResource\RelationManagers;

use App\Filament\Transfers\InTransferFile;
use App\Filament\Transfers\TransferResource;
use App\Transfers\TransferAccess;
use Filament\Resources\RelationManagers\RelationManager;
use Illuminate\Database\Eloquent\Model;

final class ChargesRelationManager extends RelationManager
{
    use InTransferFile;

    protected static string $relationship = 'charges';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return TransferResource::canView($ownerRecord) && self::may(TransferAccess::BILLING);
    }
}
