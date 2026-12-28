<?php

declare(strict_types=1);

namespace App\Filament\Transfers\TransferResource\RelationManagers;

use App\Filament\Transfers\InTransferFile;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Table;

/** What has been sent to be signed (block 4 of the design). */
final class SignaturesRelationManager extends RelationManager
{
    use InTransferFile;

    protected static string $relationship = 'signatures';

    public function table(Table $table): Table
    {
        return $table->columns([])->emptyStateHeading(__('traspasos_ficha.vacio.pestana'));
    }
}
