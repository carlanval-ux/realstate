<?php

declare(strict_types=1);

namespace App\Filament\Transfers;

use App\Filament\Transfers\TransferResource\Pages\CreateTransfer;
use App\Filament\Transfers\TransferResource\Pages\EditTransfer;
use App\Filament\Transfers\TransferResource\Pages\ListTransfers;
use App\Filament\Transfers\TransferResource\RelationManagers\ChargesRelationManager;
use App\Filament\Transfers\TransferResource\RelationManagers\DepositsRelationManager;
use App\Filament\Transfers\TransferResource\RelationManagers\LeadsRelationManager;
use App\Filament\Transfers\TransferResource\RelationManagers\PeopleRelationManager;
use App\Filament\Transfers\TransferResource\RelationManagers\QuotesRelationManager;
use App\Filament\Transfers\TransferResource\RelationManagers\RequestsRelationManager;
use App\Filament\Transfers\TransferResource\RelationManagers\ReviewRelationManager;
use App\Filament\Transfers\TransferResource\RelationManagers\SignaturesRelationManager;
use App\Transfers\Models\Quote;
use App\Transfers\Models\Transfer;
use App\Transfers\Repricing;
use App\Transfers\TransferAccess;
use App\Transfers\TransferException;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Livewire\Component;

/** Businesses that change hands: the list and the file of each one, with its people, documents, signatures and quotes. */
final class TransferResource extends Resource
{
    use InTransfers;

    protected static ?string $model = Transfer::class;

    protected static ?string $cluster = TransfersCluster::class;

    protected static ?string $slug = 'operaciones';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-building-storefront';

    protected static ?int $navigationSort = 15;

    public static function isScopedToTenant(): bool
    {
        return false;
    }

    public static function getNavigationLabel(): string
    {
        return __('traspasos_ficha.pantallas.operaciones');
    }

    public static function getModelLabel(): string
    {
        return __('traspasos_ficha.pantallas.traspaso');
    }

    public static function getPluralModelLabel(): string
    {
        return __('traspasos_ficha.pantallas.operaciones');
    }

    public static function canViewAny(): bool
    {
        return self::may(TransferAccess::CALCULATE);
    }

    public static function canCreate(): bool
    {
        return self::may(TransferAccess::CALCULATE);
    }

    /** Asked to the database each time: who carries it may have changed. */
    public static function canView(Model $record): bool
    {
        return self::may(TransferAccess::CALCULATE) && self::getEloquentQuery()->whereKey($record->getKey())->exists();
    }

    public static function canEdit(Model $record): bool
    {
        return self::canView($record);
    }

    /** One that comes to nothing is «descartado», with all it had. */
    public static function canDelete(Model $record): bool
    {
        return false;
    }

    /** @return Builder<Transfer> */
    public static function getEloquentQuery(): Builder
    {
        return TransferAccess::limit(Transfer::query(), auth()->user(), Filament::getTenant()?->getKey());
    }

    public static function form(Schema $schema): Schema
    {
        return TransferForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('user'))
            ->defaultSort('id', 'desc')
            ->stackedOnMobile()
            // Those listed are those they may open: asking again for each row would be a query a row.
            ->recordUrl(fn (Transfer $record): string => self::getUrl('edit', ['record' => $record]))
            ->columns([
                TextColumn::make('nombre')->label(__('traspasos_ficha.campos.nombre'))->description(fn (Transfer $record): string => $record->referencia)->weight('semibold')->searchable(['nombre', 'razon_social', 'referencia'])->sortable()->wrap(),
                TextColumn::make('estado')->label(__('traspasos_ficha.campos.estado'))->badge()
                    ->formatStateUsing(fn (string $state): string => __('traspasos_ficha.estados.'.$state))->color(fn (string $state): string => self::color($state)),
                TextColumn::make('actividad')->label(__('traspasos_ficha.campos.actividad'))->placeholder('—')->searchable()->wrap(),
                TextColumn::make('municipio')->label(__('traspasos.campos.municipio'))->placeholder('—')->searchable()->sortable(),
                TextColumn::make('precio')->label(__('traspasos_ficha.lista.precio'))->state(fn (Transfer $record): ?string => ($price = $record->price()) === null ? null : Figures::shown($price)."\u{A0}€")->placeholder('—')->alignEnd(),
                TextColumn::make('user.name')->label(__('traspasos_ficha.campos.user_id'))->placeholder('—')->visible(fn (): bool => self::may(TransferAccess::ADJUST)),
            ])
            ->filters([
                SelectFilter::make('estado')->label(__('traspasos_ficha.campos.estado'))->options(TransferForm::texts('estados', Transfer::STATES)),
            ])
            ->emptyStateIcon('heroicon-o-building-storefront')
            ->emptyStateHeading(__('traspasos_ficha.vacio.operaciones'))
            ->emptyStateDescription(__('traspasos_ficha.vacio.operaciones_ayuda'))
            ->emptyStateActions([
                Action::make('primero')->label(__('traspasos_ficha.acciones.nuevo'))->icon('heroicon-m-plus')->url(fn (): string => self::getUrl('create')),
            ]);
    }

    /**
     * What its new price would change in its quote (App\Transfers\Repricing), for whoever is using the panel.
     *
     * @return ?array<string, mixed>
     */
    public static function proposal(?Transfer $transfer): ?array
    {
        return $transfer === null || ! self::canView($transfer) ? null : Repricing::proposal($transfer, self::person());
    }

    /** It is that quote whose fees can be worked out again with the price of the file. */
    public static function repriced(Quote $quote): bool
    {
        $proposal = self::proposal($quote->transfer);

        return ($proposal['estado'] ?? null) === 'posible' && $proposal['quote']->is($quote);
    }

    /**
     * The fees with the price of the file, in another version that is then opened. What was being typed is kept before.
     *
     * @param  Closure(): ?Transfer  $transfer
     * @param  Closure(): mixed  $keep
     */
    public static function repriceAction(Closure $transfer, Closure $keep): Action
    {
        return Action::make('recalcular')->label(fn (): string => __('traspasos_ficha.acciones.recalcular_'.(self::proposal($transfer())['origen'] ?? 'recomendado')))->icon('heroicon-m-arrow-path')->color('primary')
            ->visible(fn (): bool => (self::proposal($transfer())['estado'] ?? null) === 'posible')
            ->mountUsing($keep)
            ->modalSubmitActionLabel(__('traspasos_ficha.acciones.recalcular'))
            ->modalContent(fn (): ?View => ($proposal = self::proposal($transfer())) === null ? null : view('traspasos::recalculo', ['propuesta' => $proposal]))
            ->action(function (Component $livewire) use ($transfer): void {
                $quote = self::orSay(fn (): Quote => Repricing::apply($transfer() ?? throw new TransferException('recalculo_no_posible'), self::person()));
                self::done('recalcular', 'traspasos_ficha');
                $livewire->redirect(QuoteResource::getUrl('edit', ['record' => $quote]));
            });
    }

    public static function color(string $state): string
    {
        return match ($state) {
            'disponible' => 'success',
            'negociacion' => 'info',
            'cerrado' => 'primary',
            default => 'gray',
        };
    }

    public static function getRelations(): array
    {
        return [PeopleRelationManager::class, RequestsRelationManager::class, SignaturesRelationManager::class, QuotesRelationManager::class, DepositsRelationManager::class,
            ChargesRelationManager::class, ReviewRelationManager::class, LeadsRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTransfers::route('/'),
            'create' => CreateTransfer::route('/nueva'),
            'edit' => EditTransfer::route('/{record}'),
        ];
    }
}
