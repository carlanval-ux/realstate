<?php

declare(strict_types=1);

namespace App\Filament\Transfers\TransferResource\RelationManagers;

use App\Filament\Transfers\Figures;
use App\Filament\Transfers\InTransferFile;
use App\Filament\Transfers\QuoteForm;
use App\Filament\Transfers\TransferResource;
use App\Intelligence\Analytics\Finance\Money;
use App\Owners\Responsible;
use App\Transfers\Documents;
use App\Transfers\Fees\Calculator;
use App\Transfers\Fees\TariffRules;
use App\Transfers\Models\DocumentRequest;
use App\Transfers\Models\Finding;
use App\Transfers\Models\Quote;
use App\Transfers\Models\Report;
use App\Transfers\Models\Review;
use App\Transfers\Quotes;
use App\Transfers\Requests;
use App\Transfers\Reviews;
use App\Transfers\TransferAccess;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Exceptions\Halt;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The independent review of the business: the findings of one review, with how it stands and what was handed over above them (App\Transfers\Reviews). */
final class ReviewRelationManager extends RelationManager
{
    use InTransferFile;

    private const TEXTS = 'traspasos_revision';

    protected static string $relationship = 'reviews';

    /** The one on screen: it stays the same until another is chosen or opened, so that nothing is done to one nobody was looking at. It is always looked for among those of the transfer. */
    public ?int $revision = null;

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return TransferResource::canView($ownerRecord) && self::may(TransferAccess::DILIGENCE);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([Html::make(fn (): ?View => $this->head()), EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        // Asked once in each request, not once for each row.
        $known = Requests::categories(auth()->user(), self::team());

        return $table
            ->query(fn (): Builder => Finding::query()->where('review_id', $this->review()?->getKey() ?? 0)->with(['review', 'request', 'responsable']))
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->orderByRaw("case when estado = 'descartado' then 1 else 0 end")
                ->orderByRaw('case riesgo '.str_repeat('when ? then ? ', count(Finding::RISKS)).'end', array_merge(...array_map(fn (int $i, string $risk): array => [$risk, $i], array_keys(Finding::RISKS), Finding::RISKS)))->orderBy('id'))
            ->paginated(false)
            ->stackedOnMobile()
            ->columns([
                TextColumn::make('riesgo')->label(self::text('campos.riesgo'))->badge()->formatStateUsing(fn (string $state): string => self::text('riesgos.'.$state))
                    ->color(fn (string $state): string => ['critico' => 'danger', 'alto' => 'warning', 'moderado' => 'info'][$state] ?? 'gray'),
                TextColumn::make('descripcion')->label(self::text('campos.hallazgo'))->weight('semibold')->wrap()->lineClamp(4)->extraAttributes(['style' => 'min-width: min(100%, 18rem)'])
                    ->description(fn (Finding $record): string => implode(' · ', array_filter([__('traspasos.areas.'.$record->categoria), $record->recomendacion]))),
                TextColumn::make('impacto_cents')->label(self::text('campos.impacto'))->formatStateUsing(fn (int $state): string => Figures::euros($state))->placeholder('—')->alignEnd(),
                TextColumn::make('documento')->label(self::text('campos.request_id'))->placeholder('—')->wrap()
                    ->state(fn (Finding $record): ?string => $record->request === null ? null : (in_array($record->request->categoria, $known, true) ? $record->request->label() : self::text('documento_reservado'))),
                TextColumn::make('responsable.name')->label(self::text('campos.responsable_id'))->placeholder('—')->wrap()
                    ->description(fn (Finding $record): ?string => $record->limite_el === null ? null : self::text('campos.limite_el').': '.$record->limite_el->format('d/m/Y')),
                TextColumn::make('estado')->label(self::text('campos.estado'))->badge()->formatStateUsing(fn (string $state): string => self::text('situaciones.'.$state))
                    ->color(fn (string $state): string => ['abierto' => 'warning', 'en_tramite' => 'info', 'resuelto' => 'success'][$state] ?? 'gray')
                    ->description(fn (Finding $record): ?string => $record->motivo)->wrap(),
            ])
            ->headerActions([
                $this->open(),
                $this->step('anadir', 'heroicon-m-plus')->color('primary')->modalWidth('3xl')->modalSubmitActionLabel(self::text('acciones.guardar'))
                    ->visible(fn (): bool => $this->isOpen())
                    ->schema(fn (): array => $this->fields())
                    ->action(fn (array $data) => $this->keep($data)),
                ActionGroup::make([
                    $this->conclude(), $this->preview(), ...array_map($this->deliver(...), Documents::REVIEW),
                    $this->step('cancelar', 'heroicon-m-x-circle')->color('danger')->modalDescription(self::text('ayudas.cancelar'))
                        ->visible(fn (): bool => $this->isOpen())
                        ->schema([QuoteForm::reason()->helperText(null), $this->mark()])
                        ->action(function (array $data): void {
                            self::orSay(fn (): Review => Reviews::cancel($this->current(), self::person(), (string) $data['motivo'], (string) $data['marca']));
                            self::done('cancelar', self::TEXTS);
                        }),
                    $this->step('reabrir', 'heroicon-m-arrow-uturn-left')->modalDescription(self::text('ayudas.reabrir'))
                        ->visible(fn (): bool => $this->review()?->estado === 'informe_entregado')
                        ->schema([QuoteForm::reason()->helperText(null), $this->mark()])
                        ->action(function (array $data): void {
                            self::orSay(fn (): Review => Reviews::reopen($this->current(), self::person(), (string) $data['motivo'], (string) $data['marca']));
                            self::done('reabrir', self::TEXTS);
                        }),
                ])->label(self::text('acciones.mas'))->dropdownWidth(Width::ExtraSmall)->icon('heroicon-m-ellipsis-vertical')->color('gray')->button(),
            ])
            ->recordActions([
                $this->step('editar', 'heroicon-m-pencil-square')->modalWidth('3xl')->modalSubmitActionLabel(self::text('acciones.guardar'))
                    ->visible(fn (Finding $record): bool => self::changes($record))
                    ->schema(fn (Finding $record): array => $this->fields($record))
                    ->fillForm(fn (Finding $record): array => [...self::filled($record), 'marca' => Reviews::mark($record)])
                    ->action(fn (Finding $record, array $data) => $this->keep($data, $record)),
                $this->step('ver', 'heroicon-m-eye')->modalWidth('3xl')->modalSubmitAction(false)->modalCancelActionLabel(self::text('acciones.cerrar'))
                    ->visible(fn (Finding $record): bool => ! self::changes($record))
                    ->schema(fn (Finding $record): array => $this->fields($record))->disabledSchema()
                    ->fillForm(fn (Finding $record): array => self::filled($record)),
                $this->step('descartar', 'heroicon-m-no-symbol')->modalDescription(self::text('ayudas.descartar'))
                    ->visible(fn (Finding $record): bool => self::changes($record))
                    ->schema([QuoteForm::reason()->helperText(null), Hidden::make('marca')->default(fn (Finding $record): string => Reviews::mark($record))])
                    ->action(function (Finding $record, array $data): void {
                        self::orSay(fn (): Finding => Reviews::dismiss($record, self::person(), (string) $data['motivo'], (string) $data['marca']));
                        self::done('descartar', self::TEXTS);
                    }),
            ])
            ->emptyStateIcon('heroicon-o-magnifying-glass')
            ->emptyStateHeading(fn (): string => self::text('vacio.'.$this->empty()))
            ->emptyStateDescription(fn (): string => self::text('vacio.'.$this->empty().'_ayuda'));
    }

    /** A paper that was handed over, as it was. */
    public function descargar(int $entrega): ?StreamedResponse
    {
        $report = Report::query()->whereIn('review_id', $this->transfer()->reviews()->select('id'))->findOrFail($entrega);
        try {
            return self::sent(self::orSay(fn (): array => Reviews::download($report, self::person())));
        } catch (Halt) {
            return null;
        }
    }

    private function open(): Action
    {
        return $this->step('abrir', 'heroicon-m-magnifying-glass')->color('primary')->modalDescription(self::text('ayudas.abrir'))
            ->visible(fn (): bool => $this->openable()->isNotEmpty())
            ->schema([
                Select::make('quote_id')->label(self::text('campos.quote_id'))->required()->live()
                    ->options(fn (): array => $this->openable()->mapWithKeys(fn (Quote $quote): array => [$quote->getKey() => implode(' · ', array_filter([$quote->referencia, $quote->resultado['revision']['nombre'] ?? null]))])->all())
                    ->default(fn (): ?int => $this->openable()->first()?->getKey())
                    ->afterStateUpdated(fn (mixed $state, Set $set): mixed => $set('plazo_el', self::due($this->openable()->find($state)))),
                Select::make('encargado_id')->label(self::text('campos.encargado_id'))->helperText(self::text('ayudas.encargado_id'))->options(fn (): array => Responsible::options(self::team()))->searchable(),
                DatePicker::make('plazo_el')->label(self::text('campos.plazo_el'))->helperText(self::text('ayudas.plazo_el'))->format('Y-m-d')->default(fn (): ?string => self::due($this->openable()->first())),
                Group::make(QuoteForm::conflict())->visible(fn (Get $get): bool => ($quote = $this->openable()->find($get('quote_id'))) !== null && Quotes::lacksConflictCheck($quote)),
            ])
            ->action(function (array $data): void {
                $this->revision = self::orSay(fn (): Review => Reviews::open($this->transfer(), self::person(), $data))->getKey();
                self::done('abrir', self::TEXTS);
            });
    }

    private function conclude(): Action
    {
        return $this->step('conclusiones', 'heroicon-m-document-text')->modalWidth('3xl')->modalSubmitActionLabel(self::text('acciones.guardar'))
            ->visible(fn (): bool => $this->isOpen())
            ->schema([
                Textarea::make('conclusiones')->label(self::text('campos.conclusiones'))->helperText(self::text('ayudas.conclusiones'))->rows(10)->maxLength(8000)->default(fn (): ?string => $this->review()?->conclusiones),
                $this->mark(),
            ])
            ->action(function (array $data): void {
                self::orSay(fn (): Review => Reviews::conclude($this->current(), self::person(), $data['conclusiones'] ?? null, (string) $data['marca']));
                self::done('conclusiones', self::TEXTS);
            });
    }

    private function preview(): Action
    {
        return $this->step('previsualizar', 'heroicon-m-eye')->modalDescription(self::text('ayudas.previsualizar'))->modalSubmitActionLabel(self::text('acciones.descargar'))
            ->visible(fn (): bool => $this->isOpen())
            ->schema([Radio::make('tipo')->label(self::text('campos.documento'))->required()->default(Documents::REVIEW[0])
                ->options(array_combine(Documents::REVIEW, array_map(fn (string $tipo): string => __('traspasos_documentos.tipos.'.$tipo), Documents::REVIEW)))])
            ->action(fn (array $data): StreamedResponse => self::sent(self::orSay(fn (): array => Reviews::preview($this->current(), self::person(), (string) $data['tipo']))));
    }

    private function deliver(string $tipo): Action
    {
        return $this->step($tipo, 'heroicon-m-document-check')->requiresConfirmation()->modalDescription(self::text('ayudas.'.$tipo))
            ->visible(fn (): bool => $this->isOpen())
            ->schema([Hidden::make('marca')->default(fn (): string => Reviews::seal($this->current()))])
            ->action(function (array $data) use ($tipo): void {
                self::orSay(fn (): Report => Reviews::deliver($this->current(), self::person(), $tipo, (string) $data['marca']));
                self::done('entregar', self::TEXTS);
            });
    }

    /** The review as it was when the form was opened. */
    private function mark(): Hidden
    {
        return Hidden::make('marca')->default(fn (): string => Reviews::mark($this->current()));
    }

    private function step(string $name, string $icon): Action
    {
        return Action::make($name)->label(self::text('acciones.'.$name))->modalSubmitActionLabel(self::text('acciones.'.$name))->icon($icon)->color('gray');
    }

    /** @return list<Component> what is asked for of a finding */
    private function fields(?Finding $finding = null): array
    {
        $area = fn (string $name, string $help): Textarea => Textarea::make($name)->label(self::text('campos.'.$name))->helperText(self::text('ayudas.'.$help))->rows(3)->maxLength(5000);

        return [
            Grid::make(['default' => 1, 'sm' => 2])->schema([
                Select::make('categoria')->label(self::text('campos.categoria'))->required()->options(self::options(Calculator::AREAS, 'traspasos.areas.')),
                Select::make('riesgo')->label(self::text('campos.riesgo'))->required()->default('sin_verificar')->selectablePlaceholder(false)->options(self::options(Finding::RISKS, self::TEXTS.'.riesgos.')),
            ]),
            $area('descripcion', 'sale')->required(),
            $area('recomendacion', 'sale'),
            $area('evidencia', 'interno'),
            Grid::make(['default' => 1, 'sm' => 2])->schema([
                TextInput::make('impacto')->label(self::text('campos.impacto'))->helperText(self::text('ayudas.impacto'))->inputMode('decimal')->suffix('€')->maxLength(20)->autocomplete(false)
                    ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                        blank($value) || TariffRules::isAmount(Figures::amount($value)) || $fail(self::text('motivos.importe_no_valido'));
                    }),
                Select::make('request_id')->label(self::text('campos.request_id'))->helperText(self::text('ayudas.interno'))->options(fn (): array => $this->documents($finding))->searchable(),
                Select::make('responsable_id')->label(self::text('campos.responsable_id'))->helperText(self::text('ayudas.interno'))->searchable()
                    ->options(fn (): array => Responsible::options(self::team()) + ($finding?->responsable === null ? [] : [$finding->responsable_id => $finding->responsable->name])),
                DatePicker::make('limite_el')->label(self::text('campos.limite_el'))->helperText(self::text('ayudas.interno'))->format('Y-m-d'),
                Select::make('estado')->label(self::text('campos.estado'))->required()->default('abierto')->selectablePlaceholder(false)
                    ->options(self::options($finding?->estado === 'descartado' ? Finding::STATES : Reviews::steps(), self::TEXTS.'.situaciones.')),
            ]),
            Hidden::make('marca'),
        ];
    }

    /** @return array<int, string> the documents this person may know of and, without its name, the one the finding already has */
    private function documents(?Finding $finding): array
    {
        $transfer = $this->transfer();
        $options = Requests::limit($transfer->requests()->getQuery(), auth()->user(), self::team())->orderBy('id')->get()->mapWithKeys(fn (DocumentRequest $request): array => [$request->getKey() => $request->label()])->all();

        return $options + ($finding?->request_id === null ? [] : [$finding->request_id => self::text('documento_reservado')]);
    }

    /** @return array<string, mixed> */
    private static function filled(Finding $finding): array
    {
        return [...$finding->only(['categoria', 'riesgo', 'descripcion', 'recomendacion', 'evidencia', 'request_id', 'responsable_id', 'estado']),
            'impacto' => $finding->impacto_cents === null ? null : Figures::shown(Money::fromCents($finding->impacto_cents)->toString()), 'limite_el' => $finding->limite_el?->toDateString()];
    }

    /** @param  array<string, mixed>  $data  of fields() */
    private function keep(array $data, ?Finding $finding = null): void
    {
        self::orSay(fn (): Finding => Reviews::saveFinding($this->current(), self::person(), [...$data, 'impacto' => Figures::amount($data['impacto'] ?? null)], $finding, $data['marca'] ?? null));
        self::done('guardar', self::TEXTS);
    }

    private function head(): ?View
    {
        $review = $this->review();
        if ($review === null) {
            return null;
        }
        $quote = Reviews::quote($review);

        return view('traspasos::revision', [
            'revision' => $review, 'revisiones' => $this->reviews(), 'presupuesto' => $quote ?? $review->quote, 'cliente' => (Reviews::client($review) ?? Reviews::openedFor($review))?->cliente['nombre'] ?? null,
            'aviso' => $quote !== null || $review->estado === 'cancelada' ? null : ($review->estado === 'informe_entregado' ? 'contrato_cambiado_entregado' : 'contrato_cambiado'),
            'resumen' => Reviews::summary($review, self::person()), 'entregas' => $review->reports()->orderByDesc('id')->get(),
        ]);
    }

    /** @return Collection<int, Review> the latest first */
    private function reviews(): Collection
    {
        return $this->transfer()->reviews()->with(['encargado', 'quote.payers'])->orderByDesc('id')->get();
    }

    /** The one chosen or, without one, the latest that has not been called off. */
    private function review(): ?Review
    {
        $all = $this->reviews();

        $review = $all->firstWhere('id', $this->revision) ?? $all->firstWhere('estado', '!=', 'cancelada') ?? $all->first();
        $this->revision = $review?->getKey();

        return $review;
    }

    private function current(): Review
    {
        return $this->review() ?? abort(404);
    }

    private function isOpen(): bool
    {
        return self::isLive($this->review());
    }

    private static function isLive(?Review $review): bool
    {
        return in_array($review?->estado, Reviews::OPEN, true);
    }

    private static function changes(Finding $finding): bool
    {
        return $finding->estado !== 'descartado' && self::isLive($finding->review);
    }

    /** @return Collection<int, Quote> */
    private function openable(): Collection
    {
        return Reviews::openable($this->transfer(), self::person());
    }

    /** Why there is nothing in the list. */
    private function empty(): string
    {
        return $this->review() !== null ? ($this->isOpen() ? 'sin_hallazgos' : 'cerrada') : ($this->openable()->isEmpty() ? 'sin_presupuesto' : 'sin_abrir');
    }

    /** The last day by the quote, when it says how many: it is typed by hand there. */
    private static function due(?Quote $quote): ?string
    {
        $days = trim((string) ($quote?->entrada['revision']['plazo_dias'] ?? ''));

        return preg_match('/^\d{1,3}$/D', $days) === 1 ? now('Europe/Madrid')->addDays((int) $days)->toDateString() : null;
    }

    /** @param  array{nombre: string, pdf: string}  $made */
    private static function sent(array $made): StreamedResponse
    {
        return response()->streamDownload(function () use ($made): void {
            echo $made['pdf'];
        }, $made['nombre'], ['Content-Type' => 'application/pdf']);
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, string>
     */
    private static function options(array $keys, string $texts): array
    {
        return array_combine($keys, array_map(fn (string $key): string => __($texts.$key), $keys));
    }

    private static function text(string $key): string
    {
        return __(self::TEXTS.'.'.$key);
    }
}
