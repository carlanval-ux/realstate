<?php

declare(strict_types=1);

namespace App\Filament\Capture;

use App\Capture\CaptureAccess;
use App\Capture\Closers;
use App\Capture\Funnel;
use App\Capture\Models\Appointment;
use App\Capture\Models\Campaign;
use App\Capture\Models\Event;
use App\Capture\Models\Opportunity;
use App\Capture\Profiles;
use App\Owners\Responsible;
use App\Valuations\Municipalities;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\View as SchemaView;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\Indicator;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Livewire\Attributes\Session;
use Livewire\Attributes\Url;

/** «Embudo de captación»: the board, the same as a list and the appointments, with one search and its filters over the three. */
final class FunnelPage extends Page implements HasTable
{
    use InCapture;
    use InteractsWithTable;
    use OnOpportunity;

    private const GROUP = null;

    private const NEEDS = [CaptureAccess::SALES, CaptureAccess::OPERATE, CaptureAccess::CONFIGURE];

    /** The states of the board, in the five steps they make up. */
    private const PHASES = [
        'entrada' => ['detectado', 'clasificado', 'elegible'], 'permiso' => ['pendiente_permiso', 'autorizado'], 'conversacion' => ['contactado', 'conversacion', 'cualificado'],
        'cita' => ['cita', 'cita_pendiente', 'cita_cancelada'], 'cierre' => ['negociacion', 'encargo', 'captado'],
    ];

    /** Not on the board, except when looking for someone: then they are shown wherever they are. */
    private const OUT = ['fuera' => ['perdido', 'descartado', 'baja']];

    /** Cards of each step, when all of them are seen and when it is seen alone: the rest is in the list. */
    private const CARDS = 10;

    private const CARDS_ALONE = 36;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-view-columns';

    protected static ?int $navigationSort = 2;

    protected static ?string $slug = 'embudo';

    /** The only step seen, or all of them. */
    #[Url]
    public string $fase = '';

    /** @var array<string, mixed>|null in the address, so that «Resumen» opens the list filtered */
    #[Url(as: 'filters')]
    public ?array $tableFilters = null;

    /** Kept while the person goes in and out of an opportunity. Never in the address: it is somebody's name or phone. */
    #[Session]
    public string $buscar = '';

    /** @var ?list<int> what the search has found, once in each step */
    private ?array $hits = null;

    /** Whoever comes from a card of «Resumen» sees what that card counted, and not the last search. */
    public function mount(): void
    {
        if (request()->query('filters') !== null) {
            $this->buscar = '';
        }
    }

    public function updatedBuscar(): void
    {
        $this->hits = null;
        $this->fase = '';
        $this->resetPage();
        $this->deselectAllTableRecords();
    }

    public function limpiar(): void
    {
        $this->buscar = '';
        $this->updatedBuscar();
        $this->removeTableFilters();
    }

    /** @return list<string> also lit inside an opportunity, so that the strip says where one is */
    public static function getNavigationItemActiveRoutePattern(): array
    {
        return [self::getRouteName(), OpportunityPage::getRouteName()];
    }

    public function content(Schema $schema): Schema
    {
        $t = fn (string $key): string => __('captacion.embudo.'.$key);

        return $schema->components([
            self::banner(),
            // Before the tabs: otherwise the table draws the windows inside its own tab, and from the others they are not seen.
            SchemaView::make('filament-actions::components.modals'),
            Html::make(fn (): View => view('captacion::buscador', ['filtros' => $this->filtering(), 'total' => $this->looking() ? $this->found()->count() : null])),
            Section::make(__('captacion.embudo.filtros'))->icon('heroicon-m-funnel')->compact()->collapsible()->collapsed()->schema([EmbeddedSchema::make('tableFiltersForm')]),
            Tabs::make('embudo')->persistTabInQueryString('vista')->tabs([
                Tab::make($t('tablero'))->id('tablero')->icon('heroicon-m-view-columns')->schema([Html::make(fn (): View => view('captacion::tablero', $this->board()))]),
                Tab::make($t('lista'))->id('lista')->icon('heroicon-m-list-bullet')->schema([EmbeddedTable::make()]),
                Tab::make($t('citas'))->id('citas')->icon('heroicon-m-calendar-days')->schema([Html::make(fn (): View => view('captacion::citas', ['appointments' => $this->appointments(), 'withOwner' => true]))]),
            ]),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('anadir')->label(__('captacion.embudo.anadir'))->modalSubmitActionLabel(__('captacion.guardar'))->icon('heroicon-m-plus')->visible(fn (): bool => self::may(CaptureAccess::OPERATE, CaptureAccess::CONFIGURE))
                ->modalDescription(__('captacion.embudo.anadir_ayuda'))
                ->schema([
                    TextInput::make('nombre')->label(__('captacion.campos.nombre'))->required()->maxLength(120),
                    TextInput::make('telefono')->label(__('captacion.campos.telefono'))->tel()->required()->maxLength(20),
                    Select::make('ine')->label(__('captacion.campos.municipio'))->searchable()->required()
                        ->options(fn (): array => collect(Municipalities::ine())->filter(fn (string $name, int|string $ine): bool => in_array(substr((string) $ine, 0, 2), ['03', '12', '46'], true))->all()),
                    Select::make('perfil')->label(__('captacion.campos.perfil'))->options(array_diff_key(Profiles::names(), [Profiles::OPPOSED => 1]))->default('nuevo')->required(),
                    Checkbox::make('prueba')->label(__('captacion.embudo.prueba'))->helperText(__('captacion.embudo.prueba_ayuda')),
                ])
                ->action(function (array $data): void {
                    self::attempt(function () use ($data): void {
                        $on = Funnel::add(self::team(), [...$data, 'ciudad' => Municipalities::name((string) $data['ine'])], auth()->user());
                        $this->redirect(OpportunityPage::getUrl(['oportunidad' => $on->getKey()]));
                    }, __('captacion.guardado'));
                }),
        ];
    }

    public function table(Table $table): Table
    {
        $states = collect(Funnel::STATES)->mapWithKeys(fn (string $s): array => [$s => __('captacion.estados.'.$s)])->all();

        return $table
            ->query(fn (): Builder => $this->searched()->with(['lead', 'responsable', 'servicio']))
            ->columns([
                TextColumn::make('id')->label(__('captacion.campos.referencia'))->state(fn (Opportunity $record): string => $record->reference())->weight(FontWeight::Medium)->sortable()->wrap()
                    ->description(fn (Opportunity $record): string => implode(' · ', array_filter([$record->person(), $record->phone(), $record->prueba ? __('captacion.embudo.de_prueba') : null]))),
                TextColumn::make('inmueble')->label(__('captacion.campos.inmueble'))->state(fn (Opportunity $record): ?string => $record->lead?->titulo ?? $record->person())->placeholder('—')->limit(70)->wrap()
                    ->description(fn (Opportunity $record): string => implode(' · ', array_filter([$record->town(), $record->lead?->precio !== null ? number_format($record->lead->precio, 0, ',', '.').' €' : null]))),
                TextColumn::make('estado')->label(__('captacion.campos.estado'))->badge()->formatStateUsing(fn (string $state): string => $states[$state] ?? $state)->color(self::color(...))
                    ->description(fn (Opportunity $record): string => Event::why($record->motivo))->wrap()->sortable(),
                TextColumn::make('perfil')->label(__('captacion.campos.perfil'))->formatStateUsing(fn (string $state): string => __('captacion.perfiles.'.$state))->placeholder('—')->wrap()->sortable(),
                TextColumn::make('responsable.name')->label(__('captacion.campos.responsable'))->placeholder('—'),
                TextColumn::make('estado_en')->label(__('captacion.campos.desde_cuando'))->since()->sortable(),
            ])
            ->filters([
                SelectFilter::make('estado')->label(__('captacion.campos.estado'))->multiple()->options($states),
                SelectFilter::make('perfil')->label(__('captacion.campos.perfil'))->multiple()->options(Profiles::names()),
                SelectFilter::make('responsable_id')->label(__('captacion.campos.responsable'))->options(fn (): array => Responsible::options(self::team())),
                TernaryFilter::make('revision')->label(__('captacion.embudo.por_revisar')),
                TernaryFilter::make('permiso')->label(__('captacion.embudo.con_permiso'))->queries(true: fn (Builder $q) => $q->whereNotNull('permiso_en'), false: fn (Builder $q) => $q->whereNull('permiso_en')),
                SelectFilter::make('ine')->label(__('captacion.campos.municipio'))->multiple()->searchable()
                    ->options(fn (): array => self::visible()->whereNotNull('ine')->distinct()->pluck('ine')->mapWithKeys(fn (string $ine): array => [$ine => Municipalities::name($ine) ?? $ine])->sort()->all()),
                SelectFilter::make('campaign_id')->label(__('captacion.campos.campana'))->multiple()->options(fn (): array => Campaign::query()->where('team_id', self::team())->orderBy('nombre')->pluck('nombre', 'id')->all()),
                SelectFilter::make('origen')->label(__('captacion.ficha.origen'))->options(__('captacion.ficha.origenes')),
                self::range('precio', __('captacion.ficha.precio'), fn (string $end): TextInput => TextInput::make($end)->numeric()->minValue(0)->suffix('€')->live(debounce: 700),
                    fn (Builder $q, string $sign, string $value) => $q->whereHas('lead', fn (Builder $q) => $q->where('precio', $sign, (float) $value)), fn (string $value): string => number_format((float) $value, 0, ',', '.').' €'),
                self::range('entrada', __('captacion.embudo.entrada'), fn (string $end): DatePicker => DatePicker::make($end),
                    fn (Builder $q, string $sign, string $value) => $q->whereDate('created_at', $sign, $value), fn (string $value): string => rescue(fn (): string => Carbon::parse($value)->format('d/m/Y'), $value, false)),
            ], FiltersLayout::Hidden)->hiddenFilterIndicators()->filtersFormColumns(['default' => 1, 'md' => 2, 'xl' => 4])->deferFilters(false)
            ->recordUrl(fn (Opportunity $record): string => OpportunityPage::getUrl(['oportunidad' => $record->getKey()]))
            ->recordActions([Action::make('abrir')->label(__('captacion.abrir'))->icon('heroicon-m-arrow-right')->url(fn (Opportunity $record): string => OpportunityPage::getUrl(['oportunidad' => $record->getKey()]))])
            ->toolbarActions([
                BulkAction::make('asignarVarias')->label(__('captacion.acciones.asignar'))->modalSubmitActionLabel(__('captacion.guardar'))->icon('heroicon-m-user-plus')->visible(fn (): bool => self::may(CaptureAccess::OPERATE))
                    ->schema([Select::make('user_id')->label(__('captacion.campos.responsable'))->required()->searchable()->options(fn (): array => Responsible::options(self::team()))->helperText(__('captacion.acciones.asignar_ayuda'))])
                    ->action(function (Collection $records, array $data): void {
                        abort_unless(isset(Responsible::options(self::team())[(int) $data['user_id']]), 422);
                        self::attempt(fn () => $records->each(fn (Opportunity $on) => Closers::assign($on, (int) $data['user_id'])), __('captacion.acciones.asignada'));
                    })->deselectRecordsAfterCompletion(),
                BulkAction::make('descartarVarias')->label(__('captacion.acciones.descartar'))->modalSubmitActionLabel(__('captacion.acciones.descartar'))->icon('heroicon-m-archive-box-x-mark')->color('gray')->visible(fn (): bool => self::may(CaptureAccess::OPERATE))
                    ->schema([TextInput::make('motivo')->label(__('captacion.campos.motivo'))->required()->minLength(3)->maxLength(280)])
                    ->action(function (Collection $records, array $data): void {
                        $can = $records->filter(fn (Opportunity $on): bool => in_array('descartado', Funnel::options($on), true));
                        self::attempt(fn () => $can->each(fn (Opportunity $on) => Funnel::move($on, 'descartado', (string) $data['motivo'], byHand: true)), __('captacion.acciones.descartadas', ['n' => $can->count(), 'total' => $records->count()]));
                    })->deselectRecordsAfterCompletion(),
            ])
            ->emptyStateHeading(fn (): string => __($this->looking() ? 'captacion.embudo.nadie' : 'captacion.embudo.vacio'))->emptyStateDescription(fn (): string => __($this->looking() ? 'captacion.embudo.nadie_ayuda' : 'captacion.embudo.vacio_ayuda'))
            ->defaultSort('id', 'desc')->stackedOnMobile();
    }

    public static function color(string $state): string
    {
        return match ($state) {
            'autorizado', 'cualificado', 'cita', 'captado' => 'success',
            'contactado', 'conversacion', 'negociacion', 'encargo' => 'primary',
            'elegible' => 'info',
            'pendiente_permiso', 'cita_pendiente', 'cita_cancelada' => 'warning',
            'baja', 'perdido' => 'danger',
            default => 'gray',
        };
    }

    /** @return Builder<Opportunity> */
    private static function visible(): Builder
    {
        return CaptureAccess::limit(Opportunity::query(), auth()->user(), self::team());
    }

    /** From one value to another, or only one of the two. */
    private static function range(string $name, string $label, Closure $field, Closure $where, Closure $shown): Filter
    {
        $ends = ['desde' => '>=', 'hasta' => '<='];
        $called = fn (string $end): string => $label.' '.mb_strtolower(__('captacion.campos.'.$end));
        $filled = fn (array $data): array => array_filter(array_intersect_key($data, $ends), fn (mixed $value): bool => is_scalar($value) && filled($value));

        return Filter::make($name)->columns(['default' => 2])->columnSpan(['default' => 1, 'md' => 2])
            ->schema(array_map(fn (string $end) => $field($end)->label($called($end)), array_keys($ends)))
            ->query(function (Builder $query, array $data) use ($ends, $filled, $where): Builder {
                foreach ($filled($data) as $end => $value) {
                    $where($query, $ends[$end], (string) $value);
                }

                return $query;
            })
            ->indicateUsing(fn (array $data): array => array_values(array_map(fn (string $end, mixed $value): string => $called($end).' '.$shown((string) $value), array_keys($filled($data)), $filled($data))));
    }

    /** @return Builder<Opportunity> what the person may see and the search finds, before the filters */
    private function searched(): Builder
    {
        return trim($this->buscar) === '' ? self::visible() : self::visible()->whereKey($this->hits ??= Opportunity::matching(self::visible(), mb_substr($this->buscar, 0, 100)));
    }

    /** @return Builder<Opportunity> what is seen in the three tabs */
    private function found(): Builder
    {
        return $this->applyFiltersToTableQuery($this->searched());
    }

    /** @return list<string> the filters set, in words */
    private function filtering(): array
    {
        return collect($this->getTable()->getFilters())->flatMap(fn ($filter): array => $filter->getIndicators())->map(fn (Indicator $one): string => (string) $one->getLabel())->values()->all();
    }

    private function looking(): bool
    {
        return trim($this->buscar) !== '' || $this->filtering() !== [];
    }

    /** @return array{fase: string, phases: list<array{clave: string, total: int, estados: array<string, int>, tarjetas: Collection<int, Opportunity>}>} */
    private function board(): array
    {
        $totals = $this->found()->toBase()->selectRaw('estado, count(*) as n')->groupBy('estado')->pluck('n', 'estado');
        $phases = $this->looking() ? self::PHASES + self::OUT : self::PHASES;
        // What has nobody in charge yet can only be seen by whoever runs it: a salesperson's board starts where theirs does.
        if (! self::may(CaptureAccess::OPERATE, CaptureAccess::CONFIGURE) && $totals->only($phases['entrada'])->isEmpty()) {
            unset($phases['entrada']);
        }
        $alone = isset($phases[$this->fase]) ? $this->fase : '';

        return ['fase' => $alone, 'phases' => array_values(array_map(function (string $key, array $states) use ($totals, $alone): array {
            $counts = array_map(fn (string $state): int => (int) ($totals[$state] ?? 0), array_combine($states, $states));

            return ['clave' => $key, 'total' => array_sum($counts), 'estados' => $counts, 'tarjetas' => array_sum($counts) === 0 || ($alone !== '' && $alone !== $key) ? collect()
                : $this->found()->whereIn('estado', $states)->with(['lead', 'responsable'])->orderByDesc('revision')->orderByDesc('estado_en')->limit($alone === $key ? self::CARDS_ALONE : self::CARDS)->get()];
        }, array_keys($phases), $phases))];
    }

    /** @return Collection<int, Appointment> */
    private function appointments(): Collection
    {
        return Appointment::query()->where('team_id', self::team())->whereIn('opportunity_id', $this->found()->select('id'))->where('empieza_en', '>=', now()->subDays(30))
            ->with(['opportunity.lead', 'user'])->orderByRaw("case when estado = 'confirmada' then 0 else 1 end")->orderBy('empieza_en')->limit(60)->get();
    }
}
