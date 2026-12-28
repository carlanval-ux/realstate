<?php

declare(strict_types=1);

namespace App\Filament\Transfers\TransferResource\RelationManagers;

use App\Filament\Transfers\InTransferFile;
use App\Transfers\Leads;
use App\Transfers\Models\Lead;
use App\Transfers\Models\Person;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** Other services of CLARTO that those who take part may want, and whether they agreed to be passed on (App\Transfers\Leads). */
final class LeadsRelationManager extends RelationManager
{
    use InTransferFile;

    protected static string $relationship = 'leads';

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('party'))
            ->defaultSort('id', 'desc')
            ->stackedOnMobile()
            ->description(self::text('avisos.solo_registro'))
            ->columns([
                TextColumn::make('servicio')->label(self::text('campos.servicio'))->formatStateUsing(fn (string $state): string => self::text('servicios.'.$state))->weight('semibold')->wrap()
                    ->description(fn (Lead $record): string => $record->name()),
                TextColumn::make('estado')->label(self::text('campos.estado'))->badge()->formatStateUsing(fn (string $state): string => self::text('estados.'.$state))
                    ->color(fn (string $state): string => ['interesado' => 'info', 'derivada' => 'warning', 'ganada' => 'success'][$state] ?? 'gray')
                    ->description(fn (Lead $record): ?string => $record->motivo)->wrap(),
                TextColumn::make('consentimiento')->label(self::text('campos.consentimiento'))->formatStateUsing(fn (string $state): string => self::text('formas.'.$state))->placeholder(self::text('sin_consentimiento'))
                    ->description(fn (Lead $record): ?string => $record->consentimiento_el?->format('d/m/Y')),
                TextColumn::make('nota')->label(__('traspasos.campos.nota'))->placeholder('—')->wrap()->lineClamp(4)->extraAttributes(['style' => 'min-width: min(100%, 14rem)']),
            ])
            ->headerActions([
                Action::make('anadir')->label(self::text('acciones.anadir'))->modalSubmitActionLabel(self::text('acciones.anadir'))->icon('heroicon-m-plus')->modalWidth(Width::Large)
                    ->visible(fn (): bool => $this->contacts() !== [])
                    ->schema([
                        Select::make('party_id')->label(self::text('campos.party_id'))->options(fn (): array => $this->contacts())->required(),
                        Select::make('servicio')->label(self::text('campos.servicio'))->options(self::choices('servicios', Lead::SERVICES))->required(),
                        ...self::fields(),
                    ])
                    ->action(function (array $data): void {
                        self::orSay(fn (): Lead => Leads::save($this->transfer(), self::person(), $data));
                        self::done('anadir', 'traspasos_servicios');
                    }),
            ])
            ->recordActions([
                ActionGroup::make([
                    Action::make('cambiar')->label(self::text('acciones.cambiar'))->modalHeading(fn (Lead $record): string => $record->label())->modalSubmitActionLabel(self::text('acciones.guardar'))
                        ->icon('heroicon-m-pencil-square')->modalWidth(Width::Large)
                        ->fillForm(fn (Lead $record): array => [...$record->only(['estado', 'consentimiento', 'nota', 'motivo']), 'consentimiento_el' => $record->consentimiento_el?->toDateString(), 'marca' => $record->mark()])
                        ->schema([...self::fields(), Hidden::make('marca')])
                        ->action(function (array $data, Lead $record): void {
                            self::orSay(fn (): Lead => Leads::save($this->transfer(), self::person(), $data, $record, (string) $data['marca']));
                            self::done('cambiar', 'traspasos_servicios');
                        }),
                    Action::make('retirar')->label(self::text('acciones.retirar'))->icon('heroicon-m-hand-raised')->color('danger')
                        ->visible(fn (Lead $record): bool => $record->consentimiento !== null)
                        ->requiresConfirmation()->modalHeading(fn (Lead $record): string => self::text('acciones.retirar').': '.$record->label())->modalDescription(self::text('ayudas.retirar'))
                        ->schema([Hidden::make('marca')->default(fn (Lead $record): string => $record->mark())])
                        ->action(function (array $data, Lead $record): void {
                            self::orSay(fn (): Lead => Leads::withdraw($this->transfer(), self::person(), $record, (string) $data['marca']));
                            self::done('retirar', 'traspasos_servicios');
                        }),
                ]),
            ])
            ->emptyStateIcon('heroicon-o-sparkles')
            ->emptyStateHeading(self::text('vacio'))
            ->emptyStateDescription(fn (): string => self::text($this->contacts() === [] ? 'vacio_sin_participantes' : 'vacio_ayuda'));
    }

    /** @return list<Component> */
    private static function fields(): array
    {
        return [
            Select::make('estado')->label(self::text('campos.estado'))->options(self::choices('estados', Lead::STATES))->default('propuesta')->required()->live()->selectablePlaceholder(false),
            Textarea::make('motivo')->label(self::text('campos.motivo'))->rows(2)->maxLength(500)->required()->visible(fn (Get $get): bool => $get('estado') === 'perdida'),
            Select::make('consentimiento')->label(self::text('campos.consentimiento'))->helperText(self::text('ayudas.consentimiento'))->placeholder(self::text('sin_consentimiento'))
                ->options(self::choices('formas', Lead::WAYS))->required(fn (Get $get): bool => $get('estado') === 'derivada')->live(),
            DatePicker::make('consentimiento_el')->label(self::text('campos.consentimiento_el'))->maxDate(now('Europe/Madrid')->toDateString())->required()->visible(fn (Get $get): bool => filled($get('consentimiento'))),
            Textarea::make('nota')->label(__('traspasos.campos.nota'))->helperText(self::text('ayudas.nota'))->rows(2)->maxLength(1000),
        ];
    }

    /** @return array<int, string> those who take part, each once */
    private function contacts(): array
    {
        return $this->transfer()->people()->whereHas('party')->with('party')->get()->mapWithKeys(fn (Person $one): array => [$one->party_id => $one->name()])->all();
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, string>
     */
    private static function choices(string $group, array $keys): array
    {
        return array_combine($keys, array_map(fn (string $key): string => self::text($group.'.'.$key), $keys));
    }

    private static function text(string $key): string
    {
        return (string) __('traspasos_servicios.'.$key);
    }
}
