<?php

declare(strict_types=1);

namespace App\Filament\Transfers;

use App\Filament\Transfers\TariffResource\Pages\EditTariff;
use App\Filament\Transfers\TariffResource\Pages\ListTariffs;
use App\Transfers\Models\Tariff;
use App\Transfers\TransferAccess;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** The versions of the fee schedule. Confidential: whoever may not see it does not even get to these addresses. */
final class TariffResource extends Resource
{
    use InTransfers;

    protected static ?string $model = Tariff::class;

    protected static ?string $cluster = TransfersCluster::class;

    protected static ?string $slug = 'tarifas';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-table-cells';

    protected static ?int $navigationSort = 20;

    public static function isScopedToTenant(): bool
    {
        return false;
    }

    public static function getNavigationLabel(): string
    {
        return __('traspasos.pantallas.tarifas');
    }

    public static function getModelLabel(): string
    {
        return __('traspasos.pantallas.tarifa');
    }

    public static function getPluralModelLabel(): string
    {
        return __('traspasos.pantallas.tarifas');
    }

    public static function canViewAny(): bool
    {
        return self::may(TransferAccess::RATES);
    }

    /** They are made with «Nueva versión», never from an empty address. */
    public static function canCreate(): bool
    {
        return false;
    }

    public static function canView(Model $record): bool
    {
        return self::canViewAny() && $record instanceof Tariff && (int) $record->team_id === self::team();
    }

    /** It opens to be read; whether it can also be changed is editable(). */
    public static function canEdit(Model $record): bool
    {
        return self::canView($record);
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function mayChange(): bool
    {
        return self::may(TransferAccess::EDIT_RATES);
    }

    public static function editable(Tariff $tariff): bool
    {
        return self::mayChange() && self::canView($tariff) && $tariff->estado === 'borrador';
    }

    /** @return Builder<Tariff> */
    public static function getEloquentQuery(): Builder
    {
        return Tariff::query()->where('team_id', self::team());
    }

    public static function form(Schema $schema): Schema
    {
        return TariffForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['creadoPor', 'aprobadoPor']))
            ->defaultSort('version', 'desc')
            ->stackedOnMobile()
            ->recordUrl(fn (Tariff $record): string => self::getUrl('edit', ['record' => $record]))
            ->columns([
                TextColumn::make('version')->label(__('traspasos.tarifa.version'))->prefix('v')->weight('semibold')->sortable(),
                TextColumn::make('estado')->label(__('traspasos.lista.estado'))->badge()->state(fn (Tariff $record): string => self::state($record))
                    ->formatStateUsing(fn (string $state): string => __('traspasos.estados_tarifa.'.$state))
                    ->color(fn (string $state): string => match ($state) {
                        'vigente' => 'success',
                        'programada' => 'info',
                        'borrador' => 'warning',
                        default => 'gray',
                    }),
                TextColumn::make('vigente_desde')->label(__('traspasos.tarifa.vigente_desde'))->date('d/m/Y')->placeholder('—'),
                TextColumn::make('creadoPor.name')->label(__('traspasos.tarifa.creada'))->description(fn (Tariff $record): ?string => $record->created_at?->timezone('Europe/Madrid')->format('d/m/Y H:i'))->placeholder('—'),
                TextColumn::make('aprobadoPor.name')->label(__('traspasos.tarifa.aprobada'))->description(fn (Tariff $record): ?string => $record->aprobado_at?->timezone('Europe/Madrid')->format('d/m/Y H:i'))->placeholder('—'),
            ])
            ->recordActions([self::differencesAction()])
            ->paginated(false)
            ->emptyStateIcon('heroicon-o-table-cells')
            ->emptyStateHeading(__('traspasos.vacio.tarifas'))
            ->emptyStateDescription(fn (): string => __('traspasos.vacio.'.(self::mayChange() ? 'tarifas_ayuda' : 'tarifa_comercial')));
    }

    /** What changed from the version it was made from. */
    public static function differencesAction(): Action
    {
        return Action::make('diferencias')->label(__('traspasos.acciones.diferencias'))->icon('heroicon-m-arrows-right-left')->color('gray')
            ->visible(fn (Tariff $record): bool => $record->anterior_id !== null && self::canView($record))
            ->modalWidth('4xl')->modalSubmitAction(false)->modalCancelActionLabel(__('traspasos.acciones.cerrar'))
            ->modalContent(function (Tariff $record): View {
                $before = self::getEloquentQuery()->findOrFail($record->anterior_id);

                return view('traspasos::diferencias', ['antes' => $before, 'ahora' => $record, 'filas' => TariffForm::differences($before, $record)]);
            });
    }

    /** A draft with the figures of another version or, with none, empty. Then it opens to be changed. */
    public static function newVersionAction(?Tariff $from = null): Action
    {
        return Action::make('nuevaVersion')->label(__('traspasos.acciones.nueva_version'))->icon('heroicon-m-plus')
            ->requiresConfirmation()->modalDescription(__('traspasos.ayudas.nueva_version'))
            ->visible(fn (): bool => self::mayChange() && $from?->estado !== 'borrador')
            ->action(function (Action $action) use ($from): void {
                $source = $from ?? Tariff::current(self::team()) ?? self::getEloquentQuery()->orderByDesc('version')->first();
                $draft = $source?->newVersion(self::person())
                    ?? Tariff::query()->create(['team_id' => self::team(), 'valores' => TariffForm::blank(), 'creado_por' => self::person()->getKey()]);
                self::done('nueva_version');
                $action->redirect(self::getUrl('edit', ['record' => $draft]));
            });
    }

    /** Approved ones are told apart by date: the one in force, those to come and those already behind. */
    public static function state(Tariff $tariff): string
    {
        return match (true) {
            $tariff->estado !== 'aprobada' => $tariff->estado,
            $tariff->is(Tariff::current(self::team())) => 'vigente',
            $tariff->vigente_desde?->toDateString() > now('Europe/Madrid')->toDateString() => 'programada',
            default => 'anterior',
        };
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTariffs::route('/'),
            'edit' => EditTariff::route('/{record}'),
        ];
    }
}
