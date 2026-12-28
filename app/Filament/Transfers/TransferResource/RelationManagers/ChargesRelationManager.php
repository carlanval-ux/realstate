<?php

declare(strict_types=1);

namespace App\Filament\Transfers\TransferResource\RelationManagers;

use App\Albaranes\Albaran;
use App\Filament\Resources\AlbaranResource;
use App\Filament\Transfers\Figures;
use App\Filament\Transfers\InTransferFile;
use App\Filament\Transfers\QuoteForm;
use App\Filament\Transfers\TransferResource;
use App\Intelligence\Analytics\Finance\Money;
use App\Transfers\Charges;
use App\Transfers\Fees\TariffRules;
use App\Transfers\Models\Charge;
use App\Transfers\Models\Payment;
use App\Transfers\TransferAccess;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/** What is to be billed for a transfer, its albaranes and what has come in: a record of it (App\Transfers\Charges). */
final class ChargesRelationManager extends RelationManager
{
    use InTransferFile;

    private const TEXTS = 'traspasos_cobros';

    protected static string $relationship = 'charges';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return TransferResource::canView($ownerRecord) && self::may(TransferAccess::BILLING);
    }

    /** The summary, with what may be done now and what has come in, over the table of what is marked. */
    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Html::make(fn (): View => view('traspasos::cobros', [
                'cuentas' => Charges::summary($this->transfer()), 'apuntes' => $this->transfer()->payments()->with('quote')->latest('fecha')->latest('id')->get(), 'albaranes' => $this->notes(),
            ])),
            EmbeddedTable::make(),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['albaran.lines', 'quote']))
            ->heading(__('traspasos_cobros.lista.titulo'))
            ->defaultSort('id', 'desc')
            ->stackedOnMobile()
            ->columns([
                TextColumn::make('hito')->label(__('traspasos_cobros.lista.hito'))->wrap()
                    ->state(fn (Charge $record): string => $record->concepto === 'fijo' ? __('traspasos_cobros.conceptos.fijo') : Str::ucfirst($record->hito))
                    ->description(fn (Charge $record): string => implode(' · ', array_filter([$record->concepto === 'fijo' ? null : __('traspasos_cobros.conceptos.'.$record->concepto), $record->quote?->referencia, $record->anulado_motivo]))),
                TextColumn::make('rol')->label(__('traspasos_cobros.lista.pagador'))->formatStateUsing(fn (string $state): string => __('traspasos_participantes.roles.'.$state)),
                TextColumn::make('importe')->label(__('traspasos_cobros.lista.importe'))->state(fn (Charge $record): string => Figures::euros($record->base_cents + $record->iva_cents))->alignEnd()
                    ->description(fn (Charge $record): string => __('traspasos_arras.lista.desglose', ['base' => Figures::euros($record->base_cents), 'iva' => Figures::euros($record->iva_cents)])),
                TextColumn::make('alcanzado_el')->label(__('traspasos_cobros.lista.fecha'))->date('d/m/Y'),
                TextColumn::make('albaran')->label(__('traspasos_cobros.lista.albaran'))->wrap()
                    ->state(fn (Charge $record): string => $record->albaran->number ?? __('traspasos_cobros.albaranes.'.self::without($record)))
                    ->description(fn (Charge $record): ?string => self::noted($record))
                    ->url(fn (Charge $record): ?string => $record->albaran !== null && $this->notes() ? AlbaranResource::getUrl('edit', ['record' => $record->albaran]) : null),
            ])
            ->recordActions([ActionGroup::make([$this->prepare(), $this->annul()])])
            ->emptyStateIcon('heroicon-o-banknotes')
            ->emptyStateHeading(__('traspasos_cobros.vacio.titulo'))
            ->emptyStateDescription(__('traspasos_cobros.vacio.ayuda'));
    }

    /** From the summary, with «paso»: the «marca» of what is marked. */
    public function alcanzarAction(): Action
    {
        return $this->step('alcanzar', 'heroicon-m-flag')
            ->modalDescription(function (array $arguments): string {
                $step = array_find(Charges::summary($this->transfer())['pasos'], fn (array $one): bool => $one['marca'] === ($arguments['paso'] ?? null));

                return $step === null ? __('traspasos_cobros.motivos.ha_cambiado') : __('traspasos_cobros.ayudas.'.($step['base'] < 0 ? 'abono' : 'alcanzar'), ['hito' => $step['concepto'] === 'fijo' && $step['orden'] === 1 ? __('traspasos_cobros.conceptos.fijo') : $step['hito'],
                    'importe' => Figures::euros($step['base'] + $step['iva']), 'base' => Figures::euros($step['base']), 'iva' => Figures::euros($step['iva'])]);
            })
            ->schema([self::day()->label(__('traspasos_cobros.campos.alcanzado_el'))])
            ->action(function (array $arguments, array $data): void {
                self::orSay(fn (): Charge => Charges::reach($this->transfer(), self::person(), self::said($arguments, 'paso'), (string) $data['fecha']));
                self::done('alcanzar', self::TEXTS);
            });
    }

    /** From the summary, with «cuenta»: one of «lineas». */
    public function cobrarAction(): Action
    {
        return $this->move('cobrar', 'heroicon-m-arrow-down-tray', 'pendiente', Charges::collect(...));
    }

    /** From the summary, with «cuenta» as well. */
    public function devolverAction(): Action
    {
        return $this->move('devolver', 'heroicon-m-arrow-uturn-left', 'devolver', Charges::refund(...));
    }

    /** From the list of what has come in, with «apunte»: its number. */
    public function anularApunteAction(): Action
    {
        return $this->step('anularApunte', 'heroicon-m-x-circle')->color('danger')
            ->schema([QuoteForm::reason()->helperText(null)])
            ->action(function (array $arguments, array $data): void {
                self::orSay(fn (): Payment => Charges::annulPayment($this->transfer()->payments()->findOrFail((int) self::said($arguments, 'apunte')), self::person(), (string) $data['motivo']));
                self::done('anularApunte', self::TEXTS);
            });
    }

    private function move(string $name, string $icon, string $usual, Closure $write): Action
    {
        return $this->step($name, $icon)
            ->schema([
                TextInput::make('importe')->label(__('traspasos_cobros.campos.importe'))->inputMode('decimal')->suffix('€')->maxLength(20)->autocomplete(false)->required()
                    ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                        TariffRules::isAmount(Figures::amount($value)) || $fail(__('traspasos_arras.motivos.importe_no_valido'));
                    }),
                self::day()->label(__('traspasos_cobros.campos.'.$name)),
                Textarea::make('nota')->label(__('traspasos_cobros.campos.nota'))->rows(2)->maxLength(1000),
                Hidden::make('marca'),
            ])
            ->fillForm(function (array $arguments) use ($usual): array {
                $summary = Charges::summary($this->transfer());
                $cents = $summary['lineas'][self::said($arguments, 'cuenta')][$usual] ?? 0;

                return ['importe' => $cents > 0 ? Figures::shown(Money::fromCents($cents)->toString()) : null, 'fecha' => now('Europe/Madrid')->toDateString(), 'marca' => $summary['marca']];
            })
            ->action(function (array $arguments, array $data) use ($name, $write): void {
                self::orSay(fn (): Payment => $write($this->transfer(), self::person(), self::said($arguments, 'cuenta'), (string) Figures::amount($data['importe']), (string) $data['fecha'], $data['nota'] ?? null, (string) $data['marca']));
                self::done($name, self::TEXTS);
            });
    }

    private function prepare(): Action
    {
        return $this->step('preparar', 'heroicon-m-clipboard-document-list')->requiresConfirmation()
            ->visible(fn (Charge $record): bool => $this->notes() && $record->anulado_at === null && $record->base_cents > 0 && $record->albaran === null)
            ->modalSubmitActionLabel(__('traspasos_cobros.acciones.preparar'))
            ->action(function (Charge $record): void {
                self::orSay(fn (): Albaran => Charges::prepare($record, self::person()));
                self::done('preparar', self::TEXTS);
            });
    }

    private function annul(): Action
    {
        return $this->step('anular', 'heroicon-m-x-circle')->color('danger')
            ->visible(fn (Charge $record): bool => self::may(TransferAccess::BILLING) && $record->anulado_at === null)
            ->schema([QuoteForm::reason()->helperText(null)])
            ->action(function (Charge $record, array $data): void {
                self::orSay(fn (): Charge => Charges::annul($record, self::person(), (string) $data['motivo']));
                self::done('anular', self::TEXTS);
            });
    }

    private function step(string $name, string $icon): Action
    {
        return Action::make($name)->label(__('traspasos_cobros.acciones.'.$name))->modalSubmitActionLabel(__('traspasos_cobros.acciones.confirmar'))->icon($icon)->color('gray')
            ->visible(fn (): bool => self::may(TransferAccess::BILLING))->modalDescription(__('traspasos_cobros.ayudas.'.$name));
    }

    /** Whether who is looking may make albaranes and open them. */
    private function notes(): bool
    {
        return Charges::mayNote(self::person(), self::team());
    }

    /** Why it has no albarán. */
    private static function without(Charge $charge): string
    {
        return match (true) {
            $charge->anulado_at !== null => 'anulado',
            $charge->base_cents <= 0 => 'abono',
            $charge->albaran_id !== null => 'borrado',
            default => 'ninguno',
        };
    }

    /** How its albarán stands, as it says itself, and whether it still is for the same amount. */
    private static function noted(Charge $charge): ?string
    {
        $note = $charge->albaran;

        if ($note === null) {
            return null;
        }
        $totals = array_map(fn (float $amount): int => (int) round($amount * 100), $note->totals());

        return implode(' · ', array_filter([
            $note->statusLabel(),
            blank($note->invoice_number) ? null : __('traspasos_cobros.albaranes.factura', ['numero' => $note->invoice_number]),
            [$totals['base'], $totals['vat']] === [$charge->base_cents, $charge->iva_cents] ? null : __('traspasos_cobros.albaranes.distinto'),
        ]));
    }

    private static function day(): DatePicker
    {
        return DatePicker::make('fecha')->required()->default(fn (): string => now('Europe/Madrid')->toDateString())->maxDate(fn (): string => now('Europe/Madrid')->toDateString());
    }

    /**
     * What a button of the summary says of itself. It comes from the browser: App\Transfers\Charges looks for it again.
     *
     * @param  array<string, mixed>  $arguments
     */
    private static function said(array $arguments, string $key): string
    {
        $value = $arguments[$key] ?? '';

        return is_string($value) || is_int($value) ? (string) $value : '';
    }
}
