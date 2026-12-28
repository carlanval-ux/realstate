<?php

declare(strict_types=1);

namespace App\Filament\Transfers\TransferResource\RelationManagers;

use App\Filament\Transfers\InTransferFile;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/** The deposits of the transfer (block 6 of the design). */
final class DepositsRelationManager extends RelationManager
{
    use InTransferFile;

    protected static string $relationship = 'deposits';

    /** ponytail: its table is not there yet. The block that brings it deletes this method and the one of the trait stands. */
    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        return $table->columns([])->emptyStateHeading(__('traspasos_ficha.vacio.pestana'));
    }
}
