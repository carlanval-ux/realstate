<?php

declare(strict_types=1);

namespace App\Filament\Transfers;

use App\Filament\Transfers\QuoteResource\Pages\CreateQuote;
use App\Filament\Transfers\QuoteResource\Pages\EditQuote;
use App\Filament\Transfers\QuoteResource\Pages\ListQuotes;
use App\Transfers\Models\Quote;
use App\Transfers\Models\Tariff;
use App\Transfers\Quotes;
use App\Transfers\TransferAccess;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/** Quotes for the transfer of a business: the list, the calculator (new) and each one with its papers. */
final class QuoteResource extends Resource
{
    use InTransfers;

    /** How many can be put side by side. */
    private const COMPARE = [2, 4];

    protected static ?string $model = Quote::class;

    protected static ?string $cluster = TransfersCluster::class;

    protected static ?string $slug = 'presupuestos';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-calculator';

    protected static ?int $navigationSort = 10;

    public static function isScopedToTenant(): bool
    {
        return false;
    }

    public static function getNavigationLabel(): string
    {
        return __('traspasos.pantallas.presupuestos');
    }

    public static function getModelLabel(): string
    {
        return __('traspasos.pantallas.presupuesto');
    }

    public static function getPluralModelLabel(): string
    {
        return __('traspasos.pantallas.presupuestos');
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

    /** An issued one opens as well, with its form locked: what can still be done with it are its actions. */
    public static function canEdit(Model $record): bool
    {
        return self::canView($record);
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    /** @return Builder<Quote> */
    public static function getEloquentQuery(): Builder
    {
        return TransferAccess::limit(Quote::query(), auth()->user(), Filament::getTenant()?->getKey());
    }

    public static function form(Schema $schema): Schema
    {
        return QuoteForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('user'))
            ->defaultSort('id', 'desc')
            ->stackedOnMobile()
            // Those listed are those they may open: asking again for each row would be a query a row.
            ->recordUrl(fn (Quote $record): string => self::getUrl('edit', ['record' => $record]))
            ->columns(self::columns())
            ->filters([
                SelectFilter::make('estado')->label(__('traspasos.lista.estado'))->options(array_combine(Quote::STATES, array_map(fn (string $state): string => __('traspasos.estados.'.$state), Quote::STATES))),
                Filter::make('por_aprobar')->label(__('traspasos.lista.por_aprobar'))->toggle()->query(fn (Builder $query): Builder => $query->where('estado', 'simulacion')->where('aprobacion->estado', 'pendiente')),
            ])
            ->recordActions([self::duplicateAction()])
            ->toolbarActions([
                BulkAction::make('comparar')->label(__('traspasos.acciones.comparar'))->icon('heroicon-m-scale')->color('gray')
                    ->modalHeading(__('traspasos.comparar.titulo'))->modalWidth('5xl')->modalSubmitAction(false)->modalCancelActionLabel(__('traspasos.acciones.cerrar'))
                    ->modalContent(fn (Collection $records): View => self::comparison($records)),
            ])
            ->emptyStateIcon('heroicon-o-calculator')
            ->emptyStateHeading(fn (): string => __('traspasos.vacio.'.(self::hasTariff() ? 'presupuestos' : 'sin_tarifa')))
            ->emptyStateDescription(fn (): string => __('traspasos.vacio.'.match (true) {
                self::hasTariff() => 'presupuestos_ayuda',
                self::may(TransferAccess::RATES) => 'tarifa_admin',
                default => 'tarifa_comercial',
            }))
            ->emptyStateActions([
                Action::make('primero')->label(__('traspasos.acciones.calcular'))->icon('heroicon-m-calculator')->visible(fn (): bool => self::hasTariff())->url(fn (): string => self::getUrl('create')),
                Action::make('tarifas')->label(__('traspasos.acciones.ir_a_tarifas'))->visible(fn (): bool => ! self::hasTariff() && self::may(TransferAccess::RATES))->url(fn (): string => TariffResource::getUrl()),
            ]);
    }

    /** @return list<TextColumn> also those of the quotes of a transfer */
    public static function columns(): array
    {
        return [
            TextColumn::make('referencia')->label(__('traspasos.lista.referencia'))->description(fn (Quote $record): ?string => $record->titulo ?? $record->negocio['nombre'] ?? null)->searchable(['referencia', 'titulo'])->sortable()->wrap(),
            TextColumn::make('estado')->label(__('traspasos.lista.estado'))->badge()->state(fn (Quote $record): string => self::state($record))
                ->formatStateUsing(fn (string $state): string => __('traspasos.estados.'.$state))->color(fn (string $state): string => self::color($state)),
            TextColumn::make('servicio')->label(__('traspasos.lista.servicio'))->state(fn (Quote $record): string => QuoteForm::services($record))->wrap(),
            TextColumn::make('precio')->label(__('traspasos.lista.precio'))->state(fn (Quote $record): ?string => ($price = $record->resultado['precio'] ?? 0) > 0 ? Figures::euros($price) : null)->placeholder('—')->alignEnd(),
            TextColumn::make('total_cents')->label(__('traspasos.lista.total'))->formatStateUsing(fn (int $state, Quote $record): string => $record->resultado === null ? '—' : Figures::euros($state))->weight('semibold')->alignEnd()->sortable(),
            TextColumn::make('user.name')->label(__('traspasos.lista.responsable'))->placeholder('—')->visible(fn (): bool => self::may(TransferAccess::ADJUST)),
            TextColumn::make('valido_hasta')->label(__('traspasos.lista.valido_hasta'))->date('d/m/Y')->placeholder('—')->sortable(),
        ];
    }

    /**
     * Another scenario with the same data. It is opened, to change in it what makes it another one.
     *
     * @param  ?callable(): void  $before  what has to be kept first
     */
    public static function duplicateAction(?callable $before = null): Action
    {
        return Action::make('duplicar')->label(__('traspasos.acciones.duplicar'))->icon('heroicon-m-document-duplicate')->color('gray')
            ->action(function (Quote $record, Action $action) use ($before): void {
                $before === null || $before();
                $copy = self::orSay(fn (): Quote => Quotes::duplicate($record, self::person()));
                self::done('duplicar');
                $action->redirect(self::getUrl('edit', ['record' => $copy]));
            });
    }

    /** Expired is not a state of its own: it is an issued one past its last day. */
    public static function state(Quote $quote): string
    {
        return $quote->expired() ? 'caducado' : $quote->estado;
    }

    public static function color(string $state): string
    {
        return match ($state) {
            'emitido' => 'info',
            'aceptado' => 'success',
            'rechazado' => 'danger',
            'caducado' => 'warning',
            default => 'gray',
        };
    }

    public static function getPages(): array
    {
        return [
            'index' => ListQuotes::route('/'),
            'create' => CreateQuote::route('/nuevo'),
            'edit' => EditQuote::route('/{record}'),
        ];
    }

    /** @param  Collection<int, Quote>  $quotes */
    private static function comparison(Collection $quotes): View
    {
        [$least, $most] = self::COMPARE;

        return view('traspasos::comparar', ['quotes' => $quotes->loadMissing('payers')->values(), 'cuadra' => $quotes->count() >= $least && $quotes->count() <= $most, 'min' => $least, 'max' => $most]);
    }

    private static function hasTariff(): bool
    {
        return Tariff::current(self::team()) !== null;
    }
}
