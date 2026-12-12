<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Albaranes\CollectionNote;
use App\Filament\Resources\CollectionNoteResource\Pages;
use App\Owners\Responsible;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\RealEstate\Parties\Models\Party;
use Liberu\RealEstate\Properties\Models\Property;
use RuntimeException;

/**
 * «Prefactura → Notas»: expected charges of signed mandates (and hand-made ones), before the albarán.
 * Opened from the owner or the property with ?party=, ?property= to prefill a hand-made note.
 */
final class CollectionNoteResource extends Resource
{
    protected static ?string $model = CollectionNote::class;

    protected static ?string $slug = 'notas-cobro';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-banknotes';

    protected static ?int $navigationSort = 10;

    protected static ?string $recordTitleAttribute = 'number';

    public static function getModelLabel(): string
    {
        return __('albaranes.notas.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('albaranes.notas.plural');
    }

    public static function getNavigationLabel(): string
    {
        return __('albaranes.notas.plural');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('albaranes.prefactura');
    }

    public static function form(Schema $schema): Schema
    {
        $team = fn (): mixed => Filament::getTenant()?->getKey() ?? auth()->user()?->current_team_id;
        $locked = fn (?CollectionNote $record): bool => $record !== null && ! $record->isOpen();
        $f = fn (string $key): string => __('albaranes.notas.campos.'.$key);

        return $schema->components([
            Text::make(fn (?CollectionNote $record): string => (string) $record?->amount_warning)->color('warning')->columnSpanFull()
                ->visible(fn (?CollectionNote $record): bool => $record?->base_amount === null && filled($record?->amount_warning)),
            Text::make(fn (?CollectionNote $record): string => $record ? self::closedText($record) : '')->color('gray')->columnSpanFull()->visible($locked),
            Section::make()->columns(2)->disabled($locked)->schema([
                Select::make('party_id')->label($f('cliente'))->required()
                    ->relationship('party', 'name', fn (Builder $query) => $query->where('team_id', $team()))
                    ->searchable()->preload()->default(fn (): ?int => request()->integer('party') ?: null),
                Select::make('property_id')->label($f('inmueble'))
                    ->relationship('property', 'title', fn (Builder $query) => $query->where('team_id', $team()))
                    ->getOptionLabelFromRecordUsing(fn (Property $p): string => $p->reference().' · '.$p->title)
                    ->searchable()->preload()->default(fn (): ?int => request()->integer('property') ?: null),
                Select::make('payer')->label($f('pagador'))->required()->default('propiedad')
                    ->options(collect(CollectionNote::PAYERS)->mapWithKeys(fn (string $p): array => [$p => __('albaranes.notas.pagadores.'.$p)])->all()),
                DatePicker::make('issued_on')->label($f('fecha'))->required()->default(now()),
                TextInput::make('concept')->label($f('concepto'))->required()->maxLength(500)->columnSpanFull(),
                TextInput::make('base_amount')->label($f('importe'))->numeric()->minValue(0)->suffix('€')->helperText($f('importe_ayuda')),
                Select::make('vat_pct')->label($f('iva'))->options(BillingArticleResource::vatOptions())->required()->default('21.00'),
                Textarea::make('notes')->label($f('observaciones'))->rows(2)->columnSpanFull(),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        $f = fn (string $key): string => __('albaranes.notas.campos.'.$key);

        return $table
            ->columns([
                TextColumn::make('number')->label($f('numero'))->searchable()->sortable(),
                TextColumn::make('party.name')->label($f('cliente'))->searchable(),
                TextColumn::make('property_id')->label($f('inmueble'))->formatStateUsing(fn (CollectionNote $record): string => $record->property?->reference() ?? '')->placeholder('—'),
                TextColumn::make('origin')->label($f('origen'))->formatStateUsing(fn (string $state): string => __('albaranes.notas.origenes.'.$state))->toggleable(),
                TextColumn::make('payer')->label($f('pagador'))->formatStateUsing(fn (string $state): string => __('albaranes.notas.pagadores.'.$state)),
                TextColumn::make('base_amount')->label($f('importe'))->money('EUR')
                    ->placeholder(fn (): string => __('albaranes.notas.sin_importe'))->color(fn (CollectionNote $record): ?string => $record->base_amount === null ? 'warning' : null),
                TextColumn::make('total')->label($f('total'))->state(fn (CollectionNote $record): ?float => $record->total())->money('EUR')->placeholder('—'),
                TextColumn::make('issued_on')->label($f('fecha'))->date('d/m/Y')->sortable(),
                TextColumn::make('status')->label($f('estado'))->badge()
                    ->formatStateUsing(fn (string $state): string => __('albaranes.notas.estados.'.$state))
                    ->color(fn (string $state): string => CollectionNote::COLORS[$state] ?? 'gray')
                    ->tooltip(fn (CollectionNote $record): ?string => $record->status === CollectionNote::LOST ? $record->lost_reason : null),
                TextColumn::make('albaran.number')->label(__('albaranes.singular'))->placeholder('—')
                    ->url(fn (CollectionNote $record): ?string => $record->albaran_id ? AlbaranResource::getUrl('edit', ['record' => $record->albaran_id]) : null),
            ])
            ->filters([
                SelectFilter::make('status')->label($f('estado'))->default(CollectionNote::EXPECTED)
                    ->options(collect(CollectionNote::STATUSES)->mapWithKeys(fn (string $s): array => [$s => __('albaranes.notas.estados.'.$s)])->all()),
                SelectFilter::make('party_id')->label($f('cliente'))->relationship('party', 'name')->searchable(),
                SelectFilter::make('origin')->label($f('origen'))
                    ->options(collect(['alquiler', 'venta', 'manual'])->mapWithKeys(fn (string $o): array => [$o => __('albaranes.notas.origenes.'.$o)])->all()),
            ])
            ->recordActions([EditAction::make(), self::convertAction(), self::loseAction()])
            ->defaultSort('issued_on', 'desc');
    }

    /** «Pasar a albarán»: proposes the fees of «Cierre de la operación» when recorded, else the note's amount. */
    public static function convertAction(): Action
    {
        $f = fn (string $key): string => __('albaranes.notas.campos.'.$key);

        return Action::make('nota_a_albaran')->label(__('albaranes.notas.acciones.convertir'))->icon('heroicon-m-clipboard-document-list')->color('success')
            ->visible(fn (CollectionNote $record): bool => $record->isOpen())
            ->modalDescription(__('albaranes.notas.acciones.convertir_ayuda'))
            ->fillForm(fn (CollectionNote $record): array => ['concept' => $record->concept, 'amount' => $record->proposedAmount(),
                'vat_pct' => number_format((float) $record->vat_pct, 2, '.', '')])
            ->schema([
                TextInput::make('concept')->label($f('concepto'))->required()->maxLength(500),
                TextInput::make('amount')->label($f('importe'))->numeric()->required()->minValue(0.01)->suffix('€')->helperText($f('importe_propuesto')),
                Select::make('vat_pct')->label($f('iva'))->options(BillingArticleResource::vatOptions())->required(),
            ])
            ->action(function (CollectionNote $record, array $data, Action $action): void {
                try {
                    $albaran = $record->convertToAlbaran($data['concept'], (float) $data['amount'], (float) $data['vat_pct'], auth()->id());
                } catch (RuntimeException $e) {
                    Notification::make()->danger()->title($e->getMessage())->send();

                    return;
                }
                Notification::make()->success()->title(__('albaranes.notas.avisos.convertida', ['n' => $albaran->number]))->send();
                $action->redirect(AlbaranResource::getUrl('edit', ['record' => $albaran]));
            });
    }

    /** «Dar por perdida»: date and reason; the note is kept. */
    public static function loseAction(): Action
    {
        $f = fn (string $key): string => __('albaranes.notas.campos.'.$key);

        return Action::make('nota_perdida')->label(__('albaranes.notas.acciones.perder'))->icon('heroicon-m-x-circle')->color('danger')
            ->visible(fn (CollectionNote $record): bool => $record->isOpen())
            ->modalDescription(__('albaranes.notas.acciones.perder_ayuda'))
            ->schema([
                DatePicker::make('lost_on')->label($f('fecha_perdida'))->required()->default(now())->maxDate(now()),
                Textarea::make('lost_reason')->label($f('motivo'))->required()->rows(3)->maxLength(2000),
            ])
            ->action(function (CollectionNote $record, array $data): void {
                try {
                    $record->markLost(\Illuminate\Support\Carbon::parse($data['lost_on']), $data['lost_reason']);
                } catch (RuntimeException $e) {
                    Notification::make()->danger()->title($e->getMessage())->send();

                    return;
                }
                Notification::make()->success()->title(__('albaranes.notas.avisos.perdida'))->send();
            });
    }

    /** Panel notice to the client's responsible: a signed mandate's note has no amount yet. */
    public static function notifyMissingAmount(CollectionNote $note): void
    {
        $party = Party::query()->find($note->party_id);
        $user = Responsible::forParty($party, $note->team_id);
        if ($user === null) {
            return;
        }
        $url = rescue(fn () => self::getUrl('edit', ['record' => $note], panel: 'admin', tenant: Team::query()->find($note->team_id)), null, false);
        Notification::make()->warning()->icon('heroicon-o-banknotes')
            ->title(__('albaranes.notas.avisos.sin_importe_titulo', ['n' => $note->number]))
            ->body(__('albaranes.notas.avisos.sin_importe', ['cliente' => (string) $party?->name, 'motivo' => (string) $note->amount_warning]))
            ->actions($url ? [Action::make('ver')->label(__('albaranes.notas.acciones.completar'))->url($url)] : [])
            ->sendToDatabase($user);
    }

    private static function closedText(CollectionNote $note): string
    {
        return $note->status === CollectionNote::LOST
            ? __('albaranes.notas.cerrada_perdida', ['fecha' => $note->lost_on?->format('d/m/Y'), 'motivo' => (string) $note->lost_reason])
            : __('albaranes.notas.cerrada_albaran', ['n' => (string) $note->albaran?->number]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCollectionNotes::route('/'),
            'create' => Pages\CreateCollectionNote::route('/create'),
            'edit' => Pages\EditCollectionNote::route('/{record}/edit'),
        ];
    }
}
