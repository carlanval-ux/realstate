<?php

declare(strict_types=1);

namespace App\Filament\Transfers\TransferResource\RelationManagers;

use App\Filament\Transfers\InTransferFile;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Table;

/** The documents it needs and how each one stands (block 3 of the design). */
final class RequestsRelationManager extends RelationManager
{
    use InTransferFile;

    protected static string $relationship = 'requests';

    public function table(Table $table): Table
    {
        return $table->columns([])->emptyStateHeading(__('traspasos_ficha.vacio.pestana'));
    }
}
