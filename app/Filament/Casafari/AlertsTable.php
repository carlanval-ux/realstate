<?php

declare(strict_types=1);

namespace App\Filament\Casafari;

use App\Casafari\Alerts;
use App\Casafari\Casafari;
use App\Casafari\CasafariException;
use App\Casafari\Models\Feed;
use App\Casafari\Models\Zone;
use App\Casafari\Spending;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;

/** «CASAFARI › Captación automática › Alertas»: what CASAFARI tells by itself, each notice paid for, with its own limit. */
final class AlertsTable extends TableWidget
{
    use InCasafariMenu;

    public static function canView(): bool
    {
        return Casafari::mayRun(auth()->user(), Filament::getTenant()?->getKey());
    }

    /** On every request, not only the first: whoever stops being an administrator stops here too. */
    public function boot(): void
    {
        abort_unless(self::canView(), 403);
    }

    public function table(Table $table): Table
    {
        $t = fn (string $key, array $r = []): string => __('casafari_captacion.alertas.'.$key, $r);
        $team = Filament::getTenant()?->getKey();
        $zones = fn (): array => Zone::query()->where('team_id', $team)->orderBy('nombre')->pluck('nombre', 'id')->all();
        $events = array_combine(Feed::EVENTS, array_map(fn (string $e): string => $t('eventos.'.$e), Feed::EVENTS));

        return $table->stackedOnMobile()
            ->heading($t('titulo'))->description($t('ayuda'))
            ->query(fn (): Builder => Feed::query()->where('team_id', $team)->latest('id'))
            ->columns([
                TextColumn::make('nombre')->label($t('nombre'))->weight('medium')->wrap(),
                TextColumn::make('eventos')->label($t('que'))->state(fn (Feed $record): string => implode(', ', array_intersect_key($events, array_flip($record->eventos))))->wrap(),
                TextColumn::make('estado')->label($t('estado'))->badge()->state(fn (Feed $record): string => $t($record->feed_id !== null ? 'activa' : 'parada'))->color(fn (Feed $record): string => $record->feed_id !== null ? 'success' : 'gray')
                    ->description(fn (Feed $record): ?string => $record->parada_por ? $t('parada_por.'.$record->parada_por) : null)->wrap(),
                TextColumn::make('gasto')->label($t('gasto'))->state(fn (Feed $record): string => $t('gasto_de', ['gastado' => Spending::euros($record->spentThisMonth()), 'tope' => Spending::euros($record->tope)])),
                TextColumn::make('recibidas')->label($t('recibidas'))->numeric()->description(fn (Feed $record): ?string => $record->ultima_en?->timezone('Europe/Madrid')->format('d/m/Y H:i')),
            ])
            ->headerActions([
                $this->paidAction('alerta', 'alerta', [
                    Select::make('operacion')->label(__('casafari.particulares.operacion'))->options(['sale' => __('casafari.operaciones.sale'), 'rent' => __('casafari.operaciones.rent')])->default('sale')->required()->helperText($t('operacion_ayuda')),
                    Select::make('zonas')->label($t('lugares'))->multiple()->options($zones)->required()->helperText($t('lugares_ayuda')),
                    CheckboxList::make('eventos')->label($t('que'))->options($events)->default(['price_down'])->required()->columns(2)->helperText($t('que_ayuda')),
                    TextInput::make('tope')->label($t('tope'))->integer()->minValue(1)->maxValue(500)->default(5)->suffix('€')->required()->live(debounce: 500)->helperText($t('tope_ayuda')),
                ])->label($t('nueva'))->icon('heroicon-m-bell-alert'),
            ])
            ->recordActions([
                $this->paidAction('reanudar', 'alerta', [Hidden::make('tope')->default(fn (?Feed $record): float => ($record->tope ?? 0) * Spending::EUROS_PER_TOKEN)], fn (Feed $record): array => ['alerta_id' => $record->getKey()])
                    ->label($t('reanudar'))->icon('heroicon-m-play')->visible(fn (Feed $record): bool => $record->feed_id === null && self::mayRun()),
                Action::make('parar')->label($t('parar'))->icon('heroicon-m-pause')->color('gray')->requiresConfirmation()->modalDescription($t('parar_ayuda'))->visible(fn (Feed $record): bool => $record->feed_id !== null)
                    ->action(function (Feed $record): void {
                        try {
                            Alerts::stop($record, 'persona');
                        } catch (CasafariException $e) {
                            $this->refused($e);
                        }
                    }),
                Action::make('quitar')->label($t('quitar'))->icon('heroicon-m-trash')->color('danger')->requiresConfirmation()->visible(fn (Feed $record): bool => $record->feed_id === null)
                    ->action(fn (Feed $record) => $record->delete()),
            ])
            ->paginated(false)
            ->emptyStateHeading($t('vacio'))->emptyStateDescription($t('vacio_ayuda'));
    }
}
