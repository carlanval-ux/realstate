<?php

declare(strict_types=1);

namespace App\Filament\Transfers\TransferResource\RelationManagers;

use App\Filament\Transfers\InTransferFile;
use App\Filament\Transfers\QuoteForm;
use App\Transfers\Models\Person;
use App\Transfers\People;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Liberu\RealEstate\Parties\Application\CreateParty;
use Liberu\RealEstate\PartiesFilament\Resources\PartyResource;

/** Who takes part in the transfer, and as what. How to reach them is read from the contact, never kept here. */
final class PeopleRelationManager extends RelationManager
{
    use InTransferFile;

    protected static string $relationship = 'people';

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['party', 'represents.party']))
            ->stackedOnMobile()
            ->columns([
                TextColumn::make('party_id')->label(__('traspasos.campos.nombre'))->state(fn (Person $record): string => $record->name())->weight('semibold')->wrap(),
                TextColumn::make('rol')->label(__('traspasos_participantes.campos.rol'))->badge()->formatStateUsing(fn (string $state): string => __('traspasos_participantes.roles.'.$state)),
                TextColumn::make('representa_id')->label(__('traspasos_participantes.campos.representa_id'))->state(fn (Person $record): ?string => $record->represents?->label())->placeholder('—')->wrap(),
                TextColumn::make('party.phone')->label(__('traspasos.campos.telefono'))->placeholder('—')
                    ->url(fn (Person $record): ?string => ($number = preg_replace('/[^\d+]/', '', (string) $record->party?->getAttribute('phone'))) ? 'tel:'.$number : null),
                TextColumn::make('party.email')->label(__('traspasos.campos.email'))->placeholder('—')->wrap()
                    ->url(fn (Person $record): ?string => filled($email = $record->party?->getAttribute('email')) ? 'mailto:'.$email : null),
                TextColumn::make('nota')->label(__('traspasos.campos.nota'))->placeholder('—')->wrap(),
            ])
            ->headerActions([
                Action::make('anadir')->label(__('traspasos_participantes.acciones.anadir'))->modalSubmitActionLabel(__('traspasos_participantes.acciones.anadir'))->icon('heroicon-m-user-plus')
                    ->modalWidth(Width::Large)
                    ->schema([$this->contact(), ...$this->fields()])
                    ->action(function (array $data): void {
                        self::orSay(fn (): Person => People::save($this->transfer(), self::person(), $data));
                        self::done('anadir', 'traspasos_participantes');
                    }),
            ])
            ->recordActions([
                Action::make('cambiar')->label(__('traspasos_participantes.acciones.cambiar'))->modalHeading(fn (Person $record): string => $record->name())->icon('heroicon-m-pencil-square')
                    ->modalSubmitActionLabel(__('traspasos_participantes.acciones.guardar'))->modalWidth(Width::Large)
                    ->fillForm(fn (Person $record): array => $record->only(['rol', 'representa_id', 'nota']))
                    ->schema(fn (Person $record): array => $this->fields($record))
                    ->action(function (array $data, Person $record): void {
                        self::orSay(fn (): Person => People::save($this->transfer(), self::person(), $data, $record));
                        self::done('cambiar', 'traspasos_participantes');
                    }),
                Action::make('quitar')->label(__('traspasos_participantes.acciones.quitar'))->icon('heroicon-m-user-minus')->color('danger')
                    ->requiresConfirmation()->modalHeading(fn (Person $record): string => __('traspasos_participantes.quitar', ['nombre' => $record->label()]))
                    ->modalDescription(__('traspasos_participantes.ayudas.quitar'))
                    // Asked again when it is sent: somebody may have come to represent them meanwhile.
                    ->schema(fn (Person $record): array => ($warning = People::warning($this->people(), $record)) === null ? []
                        : [Checkbox::make('enterado')->label(__('traspasos_participantes.campos.enterado'))->helperText($warning)->accepted()])
                    ->action(function (array $data, Person $record): void {
                        self::orSay(fn () => People::remove($this->transfer(), self::person(), $record, (bool) ($data['enterado'] ?? false)));
                        self::done('quitar', 'traspasos_participantes');
                    }),
            ])
            ->emptyStateIcon('heroicon-o-user-group')
            ->emptyStateHeading(__('traspasos_participantes.vacio'))
            ->emptyStateDescription(__('traspasos_participantes.vacio_ayuda'));
    }

    /** Somebody of the CRM or, for whoever may add contacts in the panel, a new one with that same form. */
    private function contact(): Select
    {
        return QuoteForm::contact()->required()->live()
            ->helperText(fn (): string => __('traspasos_participantes.ayudas.'.(PartyResource::canCreate() ? 'contacto' : 'contacto_sin_alta')))
            ->createOptionForm(fn (Schema $schema): Schema => PartyResource::form($schema))
            ->createOptionModalHeading(__('traspasos_participantes.acciones.contacto_nuevo'))
            ->createOptionAction(fn (Action $action): Action => $action->label(__('traspasos_participantes.acciones.contacto_nuevo'))->visible(fn (): bool => PartyResource::canCreate()))
            ->createOptionUsing(function (array $data): int {
                abort_unless(PartyResource::canCreate(), 403);

                return (int) app(CreateParty::class)->handle(self::team(), self::person()->getKey(), $data)->getKey();
            });
    }

    /** @return list<Select|Textarea> */
    private function fields(?Person $person = null): array
    {
        return [
            Select::make('rol')->label(__('traspasos_participantes.campos.rol'))->required()
                ->options(array_combine(Person::ROLES, array_map(fn (string $role): string => __('traspasos_participantes.roles.'.$role), Person::ROLES))),
            Select::make('representa_id')->label(__('traspasos_participantes.campos.representa_id'))->helperText(__('traspasos_participantes.ayudas.representa_id'))
                ->placeholder(__('traspasos_participantes.nadie'))
                ->options(fn (Get $get): array => People::representable($this->people(), $person->party_id ?? ((int) $get('party_id') ?: null))
                    ->mapWithKeys(fn (Person $one): array => [$one->getKey() => $one->label()])->all()),
            Textarea::make('nota')->label(__('traspasos.campos.nota'))->helperText(__('traspasos_participantes.ayudas.nota'))->rows(2)->maxLength(1000),
        ];
    }

    /** @return Collection<int, Person> */
    private function people(): Collection
    {
        return $this->transfer()->people()->with('party')->get();
    }
}
