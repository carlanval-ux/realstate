<?php

declare(strict_types=1);

namespace App\Filament\Transfers\TransferResource\RelationManagers;

use App\Filament\Transfers\InTransferFile;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Table;

/** Who takes part in the transfer, and as what (block 2 of the design). */
final class PeopleRelationManager extends RelationManager
{
    use InTransferFile;

    protected static string $relationship = 'people';

    public function table(Table $table): Table
    {
        return $table->columns([])->emptyStateHeading(__('traspasos_ficha.vacio.pestana'));
    }
}
