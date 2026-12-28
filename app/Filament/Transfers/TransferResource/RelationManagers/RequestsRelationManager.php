<?php

declare(strict_types=1);

namespace App\Filament\Transfers\TransferResource\RelationManagers;

use App\Documents\RecordDocument;
use App\Filament\Documents\RecordFiles;
use App\Filament\Transfers\InTransferFile;
use App\Modules\ClartoModules;
use App\Transfers\Models\DocumentRequest;
use App\Transfers\Models\Person;
use App\Transfers\Requests;
use App\Transfers\TransferAccess;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Component;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * The documents the transfer needs, by category, how each one stands and its files. Whoever does not have FINANCE is told
 * that there are reserved ones, and nothing else; they may hand them in (App\Transfers\Requests).
 */
final class RequestsRelationManager extends RelationManager
{
    use InTransferFile;

    private const TEXTS = 'traspasos_documentacion';

    protected static string $relationship = 'requests';

    public function table(Table $table): Table
    {
        // Asked once in each request, not once for each row.
        $review = self::may(TransferAccess::REVIEW);
        $uploads = ClartoModules::enabled(ClartoModules::DOCUMENTOS);

        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => Requests::limit($query, auth()->user(), self::team())->with(['files', 'person.party']))
            ->description(fn (): string => $this->summary($uploads))
            ->defaultGroup(Group::make('categoria')->titlePrefixedWithLabel(false)->getTitleFromRecordUsing(fn (DocumentRequest $record): string => self::category($record->categoria)))
            ->defaultSort('id')
            ->paginated(false)
            ->stackedOnMobile()
            ->columns([
                TextColumn::make('nombre')->label(self::text('campos.documento'))->state(fn (DocumentRequest $record): string => $record->label())->wrap()
                    ->description(fn (DocumentRequest $record): string => $record->person?->label() ?? self::text('partes.'.$record->parte)),
                TextColumn::make('estado')->label(self::text('campos.estado'))->badge()->state(fn (DocumentRequest $record): string => $record->state())
                    ->formatStateUsing(fn (string $state): string => self::text('estados.'.$state))->color(fn (string $state): string => self::color($state)),
                TextColumn::make('nota')->label(self::text('campos.motivo'))->placeholder('—')->wrap(),
                TextColumn::make('pedido_el')->label(self::text('campos.pedido_el'))->date('d/m/Y')->placeholder('—'),
                TextColumn::make('caduca_el')->label(self::text('campos.caduca_el'))->date('d/m/Y')->placeholder('—'),
                TextColumn::make('archivos')->label(self::text('campos.archivos'))->placeholder('—')->listWithLineBreaks()->wrap()
                    ->state(fn (DocumentRequest $record): array => $record->files->all())
                    ->formatStateUsing(fn (RecordDocument $state): string => $state->original_name ?? $state->title)
                    ->url(fn (?RecordDocument $state): ?string => $state?->downloadUrl(), shouldOpenInNewTab: true),
            ])
            ->headerActions([
                Action::make('preparar')->label(self::text('acciones.preparar'))->icon('heroicon-m-clipboard-document-list')
                    ->action(function (): void {
                        $added = self::orSay(fn (): int => Requests::prepare($this->transfer(), self::person()));
                        self::done($added > 0 ? 'lista' : 'lista_completa', self::TEXTS);
                    }),
                Action::make('anadir')->label(self::text('acciones.anadir'))->modalSubmitActionLabel(self::text('acciones.anadir'))->icon('heroicon-m-plus')->color('gray')
                    ->schema([
                        TextInput::make('nombre')->label(self::text('campos.documento'))->required()->maxLength(200),
                        Select::make('categoria')->label(self::text('campos.categoria'))->required()
                            ->options(fn (): array => self::options(Requests::categories(auth()->user(), self::team()), self::category(...))),
                        Select::make('parte')->label(self::text('campos.parte'))->required()->default('vendedor')
                            ->options(self::options(DocumentRequest::SIDES, fn (string $side): string => self::text('partes.'.$side))),
                        Select::make('person_id')->label(self::text('campos.person_id'))
                            ->options(fn (): array => $this->transfer()->people()->with('party')->get()->mapWithKeys(fn (Person $person): array => [$person->getKey() => $person->label()])->all()),
                    ])
                    ->action(function (array $data): void {
                        self::orSay(fn (): DocumentRequest => Requests::add($this->transfer(), self::person(), $data));
                        self::done('anadido', self::TEXTS);
                    }),
                Action::make('reservada')->label(self::text('acciones.reservada'))->modalSubmitActionLabel(self::text('acciones.subir'))->icon('heroicon-m-lock-closed')->color('gray')
                    ->visible(fn (): bool => $uploads && ! self::may(TransferAccess::FINANCE))
                    ->modalDescription(self::text('ayudas.reservada'))
                    ->schema([
                        Select::make('clave')->label(self::text('campos.documento'))->required()
                            ->options(self::reserved()),
                        ...$this->upload(),
                    ])
                    ->action(fn (array $data) => $this->receive($data['clave'], $data)),
            ])
            ->recordActions([
                Action::make('subir')->label(self::text('acciones.subir'))->modalSubmitActionLabel(self::text('acciones.subir'))->icon('heroicon-m-arrow-up-tray')
                    ->visible($uploads)
                    ->schema($this->upload())
                    ->action(fn (DocumentRequest $record, array $data) => $this->receive($record, $data)),
                ActionGroup::make([
                    self::step('solicitado', 'heroicon-m-paper-airplane'),
                    self::step('en_revision', 'heroicon-m-magnifying-glass', $review),
                    self::step('validado', 'heroicon-m-check', $review, [
                        DatePicker::make('caduca_el')->label(self::text('campos.caduca_el'))->format('Y-m-d')->helperText(self::text('ayudas.caducidad_validar')),
                    ])->fillForm(fn (DocumentRequest $record): array => ['caduca_el' => $record->caduca_el?->toDateString()]),
                    self::step('incompleto', 'heroicon-m-exclamation-triangle', $review, [Textarea::make('motivo')->label(self::text('campos.falta'))->required()->maxLength(2000)]),
                    self::step('no_aplicable', 'heroicon-m-no-symbol', $review, [Textarea::make('motivo')->label(self::text('campos.motivo'))->maxLength(2000)]),
                    self::step('pendiente', 'heroicon-m-arrow-uturn-left', $review),
                    Action::make('quitar')->label(self::text('acciones.quitar'))->icon('heroicon-m-trash')->color('danger')
                        ->visible(fn (DocumentRequest $record): bool => $review && $record->files->isNotEmpty())
                        ->requiresConfirmation()->modalDescription(self::text('ayudas.quitar'))->modalSubmitActionLabel(self::text('acciones.borrar'))
                        ->schema([
                            Select::make('archivo')->label(self::text('campos.archivo'))->required()
                                ->options(fn (DocumentRequest $record): array => $record->files->mapWithKeys(fn (RecordDocument $file): array => [$file->getKey() => $file->original_name ?? $file->title])->all())
                                ->default(fn (DocumentRequest $record): ?int => $record->files->count() === 1 ? $record->files->first()->getKey() : null),
                            Textarea::make('motivo')->label(self::text('campos.motivo'))->required()->maxLength(2000)->helperText(self::text('ayudas.motivo_quitar')),
                        ])
                        ->action(function (DocumentRequest $record, array $data): void {
                            self::orSay(fn () => Requests::remove($record, self::person(), $data['archivo'], $data['motivo']));
                            self::done('quitado', self::TEXTS);
                        }),
                ]),
            ])
            ->emptyStateIcon('heroicon-o-document-text')
            ->emptyStateHeading(self::text('vacio.titulo'))
            ->emptyStateDescription(self::text('vacio.ayuda'));
    }

    /**
     * Takes a request to one of App\Transfers\Requests::STEPS.
     *
     * @param  list<Component>  $schema
     */
    private static function step(string $state, string $icon, bool $allowed = true, array $schema = []): Action
    {
        return Action::make($state)->label(self::text('acciones.'.$state))->modalSubmitActionLabel(self::text('acciones.'.$state))->icon($icon)
            ->visible(fn (DocumentRequest $record): bool => $allowed && Requests::follows($record, $state))
            ->schema($schema)
            ->action(function (DocumentRequest $record, array $data) use ($state): void {
                self::orSay(fn () => Requests::move($record, self::person(), $state, $data['motivo'] ?? null, $data['caduca_el'] ?? null));
                self::done('estado', self::TEXTS);
            });
    }

    /** @return list<Component> */
    private function upload(): array
    {
        return [
            RecordFiles::upload('archivos', self::team())->label(self::text('campos.archivos'))->multiple()->maxFiles(10)->storeFileNamesIn('nombres'),
            DatePicker::make('caduca_el')->label(self::text('campos.caduca_el'))->format('Y-m-d')->helperText(self::text('ayudas.caduca_el')),
        ];
    }

    /** @param  array<string, mixed>  $data  of upload() */
    private function receive(DocumentRequest|string $request, array $data): void
    {
        $files = [];
        foreach ($data['archivos'] as $path) {
            $files[$path] = $data['nombres'][$path] ?? null;
        }
        self::orSay(fn () => Requests::receive($this->transfer(), self::person(), $request, $files, $data['caduca_el'] ?? null));
        self::done('recibido', self::TEXTS);
    }

    /** What is still missing in each category and what this person has to know about the rest. */
    private function summary(bool $uploads): string
    {
        $transfer = $this->transfer();
        $missing = Requests::missing($transfer, auth()->user());
        $any = Requests::limit($transfer->requests()->getQuery(), auth()->user(), self::team())->exists();
        $list = implode(' · ', array_map(fn (string $category, int $count): string => self::category($category).': '.$count, array_keys($missing), $missing));

        return implode(' ', array_filter([
            $missing !== [] ? self::text('resumen.falta', ['lista' => $list]) : ($any ? self::text('resumen.completo') : null),
            ! self::may(TransferAccess::FINANCE) && $transfer->requests()->whereIn('categoria', DocumentRequest::RESERVED)->exists() ? self::text('resumen.reservada') : null,
            $uploads ? null : self::text('resumen.apagado'),
        ]));
    }

    /** @return array<string, array<string, string>> what is usually asked for of the reserved categories: the list, not what this transfer has */
    private static function reserved(): array
    {
        return collect(trans(self::TEXTS.'.lista'))->only(DocumentRequest::RESERVED)->mapWithKeys(fn (array $group): array => [$group['nombre'] => $group['documentos']])->all();
    }

    /**
     * @param  list<string>  $keys
     * @param  callable(string): string  $name
     * @return array<string, string>
     */
    private static function options(array $keys, callable $name): array
    {
        return array_combine($keys, array_map($name, $keys));
    }

    private static function category(string $category): string
    {
        return self::text('lista.'.$category.'.nombre');
    }

    /** @param  array<string, string>  $replace */
    private static function text(string $key, array $replace = []): string
    {
        return __(self::TEXTS.'.'.$key, $replace);
    }

    private static function color(string $state): string
    {
        return match ($state) {
            'validado' => 'success',
            'recibido', 'en_revision' => 'info',
            'incompleto' => 'warning',
            'caducado' => 'danger',
            default => 'gray',
        };
    }
}
