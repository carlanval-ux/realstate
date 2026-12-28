<?php

declare(strict_types=1);

namespace App\Filament\Transfers\TransferResource\RelationManagers;

use App\Filament\Transfers\Figures;
use App\Filament\Transfers\InTransferFile;
use App\Filament\Transfers\QuoteForm;
use App\Filament\Transfers\TransferResource;
use App\Intelligence\Analytics\Finance\Money;
use App\Transfers\Deposits;
use App\Transfers\Fees\TariffRules;
use App\Transfers\Models\Deposit;
use App\Transfers\TransferAccess;
use App\Transfers\TransferException;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\HtmlString;

/** The deposits of the transfer, how each one ended and the fixed fee that is owed: only a record of it (App\Transfers\Deposits). */
final class DepositsRelationManager extends RelationManager
{
    use InTransferFile;

    protected static string $relationship = 'deposits';

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['quote', 'closing']))
            ->defaultSort('id', 'desc')
            ->stackedOnMobile()
            ->description(fn (): HtmlString => new HtmlString(implode('<br>', array_map(e(...), $this->notes()))))
            ->columns([
                TextColumn::make('situacion')->label(__('traspasos_arras.lista.situacion'))->badge()->state(fn (Deposit $record): string => $record->anulado_at !== null ? 'anulado' : $record->desenlace ?? 'cobrado')
                    ->formatStateUsing(fn (string $state): string => __('traspasos_arras.situaciones.'.$state))->color(fn (string $state): string => ['cobrado' => 'success', 'republicado' => 'info', 'anulado' => 'gray'][$state] ?? 'warning')
                    ->description(fn (Deposit $record): string => implode(' · ', array_filter([$record->caida_el?->format('d/m/Y'), $record->anulado_motivo ?? $record->motivo])))->wrap(),
                TextColumn::make('cobrado_cents')->label(__('traspasos_arras.lista.cobrado'))->formatStateUsing(fn (int $state): string => Figures::euros($state))->placeholder(__('traspasos_arras.lista.sin_arras'))
                    ->description(fn (Deposit $record): ?string => $record->cobrado_el?->format('d/m/Y'))->alignEnd(),
                TextColumn::make('fijo_cents')->label(__('traspasos_arras.lista.fijo'))->formatStateUsing(fn (Deposit $record): string => Figures::euros($record->fixed()))->placeholder('—')
                    ->description(fn (Deposit $record): ?string => $record->fijo_cents === null ? null : __('traspasos_arras.lista.desglose', ['base' => Figures::euros($record->fijo_cents), 'iva' => Figures::euros($record->fijo_iva_cents)]))->alignEnd()->wrap(),
                TextColumn::make('devolucion_cents')->label(__('traspasos_arras.lista.devolucion'))->formatStateUsing(fn (int $state): string => Figures::euros($state))->placeholder('—')
                    ->description(fn (Deposit $record): ?string => self::when($record, $record->devolucion_cents, $record->devuelto_el))->alignEnd(),
                TextColumn::make('pendiente_cents')->label(__('traspasos_arras.lista.pendiente'))->formatStateUsing(fn (int $state): string => Figures::euros($state))->placeholder('—')
                    ->description(fn (Deposit $record): ?string => self::when($record, $record->pendiente_cents, $record->pendiente_cobrado_el))->alignEnd(),
                TextColumn::make('presupuesto')->label(__('traspasos_arras.lista.presupuesto'))->placeholder('—')
                    ->state(fn (Deposit $record): string => implode(' → ', array_unique(array_filter([$record->quote?->referencia, $record->closing?->referencia]))))->wrap(),
            ])
            ->headerActions([$this->collect(), $this->settle()])
            ->recordActions([ActionGroup::make([$this->complete(), $this->annul()])])
            ->emptyStateIcon('heroicon-o-banknotes')
            ->emptyStateHeading(__('traspasos_arras.vacio.titulo'))
            ->emptyStateDescription(__('traspasos_arras.vacio.ayuda'));
    }

    private function collect(): Action
    {
        return $this->step('cobrar', 'heroicon-m-banknotes')
            ->visible(fn (): bool => $this->adjusts() && ($now = $this->now())['quote'] !== null && $now['vivo'] === null && ! $now['fijo'])
            ->schema([
                TextInput::make('importe')->label(__('traspasos_arras.campos.importe'))->helperText(__('traspasos_arras.ayudas.importe'))->inputMode('decimal')->suffix('€')->maxLength(20)->autocomplete(false)->required()
                    ->default(fn (): ?string => ($left = Deposits::left($this->now())) === 0 ? null : Figures::shown(Money::fromCents($left)->toString()))
                    ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                        TariffRules::isAmount(Figures::amount($value)) || $fail(__('traspasos_arras.motivos.importe_no_valido'));
                    }),
                self::day()->label(__('traspasos_arras.campos.cobrado_el')),
                $this->mark(),
            ])
            ->action(function (array $data): void {
                self::orSay(fn (): Deposit => Deposits::collect($this->transfer(), self::person(), (string) Figures::amount($data['importe']), (string) $data['fecha'], (string) $data['marca']));
                self::done('cobrar', 'traspasos_arras');
            });
    }

    private function settle(): Action
    {
        return $this->step('terminar', 'heroicon-m-flag')
            ->visible(fn (): bool => $this->adjusts() && ($now = $this->now())['quote'] !== null && ! $now['fijo'])
            ->modalWidth('2xl')
            ->modalSubmitAction(fn (Action $action): Action => $action->color('danger'))
            ->schema([
                Radio::make('desenlace')->label(__('traspasos_arras.campos.desenlace'))->required()->live()
                    ->options(fn (): array => $this->outcomes('desenlaces'))->descriptions(fn (): array => $this->outcomes('desenlaces_ayuda')),
                self::day()->label(__('traspasos_arras.campos.caida_el'))->live(),
                Html::make(fn (Get $get): ?View => $this->sums($get('desenlace'), $get('fecha'))),
                QuoteForm::reason()->label(__('traspasos_arras.campos.motivo'))->helperText(null),
                Checkbox::make('seguro')->label(__('traspasos_arras.campos.seguro'))->accepted(),
                $this->mark(),
            ])
            ->action(function (array $data): void {
                self::orSay(fn (): Deposit => Deposits::settle($this->transfer(), self::person(), (string) $data['desenlace'], (string) $data['fecha'], (string) $data['motivo'], (string) $data['marca']));
                self::done('terminar', 'traspasos_arras');
                $this->reopen();
            });
    }

    private function complete(): Action
    {
        return $this->step('saldar', 'heroicon-m-check')
            ->label(fn (?Deposit $record): string => __('traspasos_arras.acciones.'.($record?->awaits() ?? 'saldar')))
            ->visible(fn (Deposit $record): bool => $this->adjusts() && $record->awaits() !== null)
            ->modalDescription(fn (Deposit $record): string => __('traspasos_arras.ayudas.saldar', ['importe' => Figures::euros($record->awaits() === 'devuelto_el' ? $record->devolucion_cents : $record->pendiente_cents)]))
            ->schema([self::day()->label(__('traspasos_arras.campos.fecha'))])
            ->action(function (Deposit $record, array $data): void {
                self::orSay(fn (): Deposit => Deposits::complete($record, self::person(), (string) $data['fecha']));
                self::done('saldar', 'traspasos_arras');
            });
    }

    private function annul(): Action
    {
        return $this->step('anular', 'heroicon-m-x-circle')->color('danger')
            ->visible(fn (Deposit $record): bool => $this->adjusts() && $record->anulado_at === null)
            ->schema([QuoteForm::reason()->helperText(null)])
            ->action(function (Deposit $record, array $data): void {
                $row = self::orSay(fn (): Deposit => Deposits::annul($record, self::person(), (string) $data['motivo']));
                self::done('anular', 'traspasos_arras');
                if ($row->desenlace !== null) {
                    $this->reopen();
                }
            });
    }

    private function step(string $name, string $icon): Action
    {
        return Action::make($name)->label(__('traspasos_arras.acciones.'.$name))->modalSubmitActionLabel(__('traspasos_arras.acciones.confirmar'))->icon($icon)->color('gray')->modalDescription(__('traspasos_arras.ayudas.'.$name));
    }

    /** What has to be known before touching anything, in lines. @return list<string> */
    private function notes(): array
    {
        $now = $this->now();
        ['quote' => $quote, 'vivo' => $live] = $now;
        $notes = [__('traspasos_arras.avisos.solo_registro'), __('traspasos_arras.avisos.iva')];
        if ($quote === null) {
            return [...$notes, __('traspasos_arras.motivos.sin_presupuesto')];
        }
        $notes[] = __('traspasos_arras.avisos.exclusiva'.($now['hasta'] < now('Europe/Madrid')->toDateString() ? '_terminada' : ''), ['fecha' => Carbon::parse($now['hasta'])->format('d/m/Y')]);
        if ($now['fijo']) {
            $notes[] = __('traspasos_arras.motivos.fijo_ya');
        }
        if ($quote->resultado['revision'] !== null) {
            $notes[] = __('traspasos_arras.avisos.revision');
        }
        [$before, $after] = [$live?->quote === null ? null : Deposits::due($live->quote), Deposits::due($quote)];
        if ($before !== null && $before !== $after) {
            $change = $after - $before;
            $notes[] = __('traspasos_arras.avisos.cambio', ['antes' => Figures::euros($before), 'ahora' => Figures::euros($after), 'diferencia' => ($change > 0 ? '+' : '').Figures::euros($change), 'cobrado' => Figures::euros($live->cobrado_cents)]);
        }

        return $notes;
    }

    private function sums(mixed $outcome, mixed $date): ?View
    {
        if (! is_string($outcome) || ! isset(Deposits::OUTCOMES[$outcome])) {
            return null;
        }
        try {
            return view('traspasos::arras', ['aviso' => null, 'cuentas' => Deposits::preview($this->transfer(), $outcome, substr(is_string($date) ? $date : '', 0, 10)), 'estado' => Deposits::OUTCOMES[$outcome],
                'hitos' => $outcome === 'republicado' && $this->transfer()->charges()->whereNull('anulado_at')->where('concepto', 'servicio')->whereIn('quote_id', $this->now()['encargo']->pluck('id'))->exists()]);
        } catch (TransferException $e) {
            return view('traspasos::arras', ['aviso' => $e->getMessage()]);
        }
    }

    /** @return array<string, string> without a deposit, only what may happen without one */
    private function outcomes(string $texts): array
    {
        $ways = $this->now()['vivo'] === null ? array_diff(array_keys(Deposits::OUTCOMES), Deposits::AFTER_DEPOSIT) : array_keys(Deposits::OUTCOMES);

        return array_combine($ways, array_map(fn (string $way): string => __('traspasos_arras.'.$texts.'.'.$way), $ways));
    }

    /** What the amounts on screen were worked out with, to refuse them if somebody changes it meanwhile. */
    private function mark(): Hidden
    {
        return Hidden::make('marca')->default(fn (): string => $this->now()['marca']);
    }

    private static function day(): DatePicker
    {
        return DatePicker::make('fecha')->required()->default(fn (): string => now('Europe/Madrid')->toDateString())->maxDate(fn (): string => now('Europe/Madrid')->toDateString());
    }

    private static function when(Deposit $deposit, ?int $cents, ?Carbon $day): ?string
    {
        return ($cents ?? 0) === 0 || $deposit->anulado_at !== null ? null : ($day === null ? __('traspasos_arras.lista.falta') : __('traspasos_arras.lista.hecho', ['fecha' => $day->format('d/m/Y')]));
    }

    private function adjusts(): bool
    {
        return self::may(TransferAccess::ADJUST);
    }

    /** @return array<string, mixed> App\Transfers\Deposits::situation() */
    private function now(): array
    {
        return Deposits::situation($this->transfer());
    }

    /** The state of the transfer has changed, and the form of the first tab still holds the former one: the file is opened again, on this tab. */
    private function reopen(): void
    {
        $this->redirect(TransferResource::getUrl('edit', ['record' => $this->transfer(), 'relation' => (string) array_search(self::class, TransferResource::getRelations(), true)]));
    }
}
