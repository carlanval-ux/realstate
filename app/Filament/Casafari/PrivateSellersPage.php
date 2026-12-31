<?php

declare(strict_types=1);

namespace App\Filament\Casafari;

use App\Casafari\Models\Lead;
use App\Casafari\Period;
use App\Casafari\PrivateSellers;
use App\Filament\Intelligence\StudyReport;
use App\Intelligence\IntelligenceAccess;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\View as SchemaView;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\IconPosition;
use Filament\Support\Enums\TextSize;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Livewire\Attributes\Url;

/** «CASAFARI › Particulares»: homes their owners advertise, one by one, with who calls and what came of it. */
final class PrivateSellersPage extends Page implements HasTable
{
    use InCasafariMenu;
    use InteractsWithTable;
    use LogsCalls;
    use PicksPeriod;

    /** Always in sight above the table; the others, folded. */
    private const MAIN_FILTERS = ['operacion', 'ciudad', 'precio', 'publicado'];

    /** @var array<string, mixed>|null in the address, so that the dashboard's task opens it filtered */
    #[Url(as: 'filters')]
    public ?array $tableFilters = null;

    /** The card whose chart is seen. */
    #[Url]
    public string $medida = 'publicados';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-phone-arrow-up-right';

    protected static ?int $navigationSort = 10;

    protected static ?string $slug = 'inteligencia/casafari/particulares';

    public static function getNavigationLabel(): string
    {
        return __('casafari.particulares.menu');
    }

    public function getTitle(): string
    {
        return __('casafari.particulares.titulo');
    }

    public static function canAccess(): bool
    {
        return self::may(IntelligenceAccess::RADAR);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('zonas')->label(__('casafari.zonas.menu'))->icon('heroicon-m-map-pin')->color('gray')
                ->visible(fn (): bool => ZonesPage::canAccess())->url(fn (): string => ZonesPage::getUrl()),
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            $this->missingKey(),
            Section::make(__('casafari.particulares.aviso_titulo'))->icon('heroicon-o-exclamation-triangle')->iconColor('warning')->compact()->collapsed()->schema([Text::make(__('casafari.particulares.aviso'))]),
            // Before the tabs: otherwise the table draws the windows inside its own tab, and from the other they are not seen.
            SchemaView::make('filament-actions::components.modals'),
            Tabs::make('particulares')->persistTabInQueryString('vista')->tabs([
                Tab::make(__('casafari.particulares.anuncios'))->id('anuncios')->icon('heroicon-m-list-bullet')->schema([EmbeddedTable::make(), Text::make(__('casafari_api.fuente_localidad'))->color('neutral')->size(TextSize::ExtraSmall)]),
                Tab::make(__('casafari.particulares.graficas'))->id('graficas')->icon('heroicon-m-chart-bar')->schema([Html::make(fn (): View => view('casafari::particulares', $this->figures()))]),
            ]),
        ]);
    }

    /** The adverts published in a time, what has come of them, and where they are. @return array<string, mixed> */
    private function figures(): array
    {
        $t = fn (string $key): string => __('casafari.particulares.'.$key);
        $period = $this->period();
        $before = $period->previous();
        $adverts = fn (Period $in): Collection => Lead::query()->where('team_id', Filament::getTenant()?->getKey())->whereNull('duplicado_de')->inCoverage(Filament::getTenant()?->getKey())->whereBetween('visto_en', [$in->from->toDateString(), $in->to->toDateString().' 23:59:59'])
            ->toBase()->get(['visto_en', 'ciudad', 'portal', 'estado', 'telefono_hash', 'contactado_en']);
        [$now, $old] = [$adverts($period), $adverts($before)];
        $kinds = [
            'publicados' => fn (object $lead): bool => true, 'con_telefono' => fn (object $lead): bool => $lead->telefono_hash !== null, 'llamados' => fn (object $lead): bool => $lead->contactado_en !== null,
            'con_cita' => fn (object $lead): bool => in_array($lead->estado, ['cita', 'captado'], true), 'captados' => fn (object $lead): bool => $lead->estado === 'captado',
        ];
        $series = fn (Period $in, Collection $leads): array => $in->fill($leads->map(fn (object $lead): array => [$lead->visto_en, 1]));
        $measure = isset($kinds[$this->medida]) ? $this->medida : 'publicados';
        $by = fn (Collection $leads, string $column, callable $name): array => $leads->groupBy(fn (object $lead): string => $name($lead->{$column}))->map(fn (Collection $some, string $label): array => [$label, $some->count()])->sortByDesc(1)->values()->take(8)->all();
        $chosen = $now->filter($kinds[$measure]);

        return [
            'period' => $period, 'measure' => $measure,
            'cards' => array_map(fn (string $key): array => ['clave' => $key, 'etiqueta' => $t('tarjetas.'.$key), 'valor' => $now->filter($kinds[$key])->count(), 'serie' => $series($period, $now->filter($kinds[$key])),
                'cambio' => Period::change($now->filter($kinds[$key])->count(), $old->filter($kinds[$key])->count())], array_keys($kinds)),
            'chart' => ['titulo' => $t('tarjetas.'.$measure).' · '.$t('por_publicacion'), 'valores' => $series($period, $chosen), 'antes' => $series($before, $old->filter($kinds[$measure]))],
            'cuts' => [$t('por_localidad') => $by($chosen, 'ciudad', fn (?string $town): string => $town ?? $t('sin_localidad')), $t('por_portal') => $by($chosen, 'portal', fn (?string $portal): string => Lead::portalName($portal) ?? '—')],
        ];
    }

    public function table(Table $table): Table
    {
        $t = fn (string $key, array $r = []): string => __('casafari.particulares.'.$key, $r);
        $team = Filament::getTenant()?->getKey();
        $staff = self::staff(...);
        $states = self::states();

        return $table
            ->query(fn (): Builder => Lead::query()->where('team_id', $team)->with(['asignado', 'zone'])
                ->select('clarto_casafari_leads.*')
                ->selectRaw('(select count(*) from clarto_casafari_leads as otros where otros.team_id = clarto_casafari_leads.team_id and otros.telefono_hash = clarto_casafari_leads.telefono_hash) as mismo_telefono'))
            ->columns([
                TextColumn::make('visto_en')->label($t('visto'))->date('d/m/y')->sortable()->visibleFrom('2xl'),
                TextColumn::make('titulo')->label($t('anuncio'))->wrap()->limit(90)->searchable()->placeholder($t('ver'))->weight(FontWeight::Medium)
                    ->url(fn (Lead $record): string => (string) $record->url, true)
                    ->description(fn (Lead $record): string => implode(' · ', array_filter([__('casafari.operaciones.'.$record->operacion), $record->superficie ? number_format($record->superficie, 0, ',', '.').' m²' : null,
                        ...array_map(fn (string $signal): string => __('casafari_captacion.senales.'.$signal), array_filter(explode(',', (string) $record->senales))),
                        $record->retirado_en ? __('casafari_captacion.retirado', ['fecha' => $record->retirado_en->format('d/m/Y')]) : null, $record->duplicado_de ? __('casafari_captacion.repetido') : null]))),
                TextColumn::make('portal')->label(__('casafari_captacion.filtros.portal'))->state(fn (Lead $record): string => Lead::portalName($record->portal) ?? $t('ver'))->sortable()
                    ->color('primary')->icon('heroicon-m-arrow-top-right-on-square')->iconPosition(IconPosition::After)->tooltip($t('ver'))->url(fn (Lead $record): string => (string) $record->url, true)->visibleFrom('2xl'),
                TextColumn::make('ciudad')->label($t('ciudad'))->wrap()->state(fn (Lead $record): ?string => $record->place())->description(fn (Lead $record): ?string => implode(' · ', array_filter([$record->lugar, $record->cp])) ?: null)->placeholder($t('sin_localidad'))->searchable(['ciudad', 'lugar'])->sortable()->visibleFrom('2xl'),
                TextColumn::make('precio_y_sitio')->label($t('precio'))->state(fn (Lead $record): string => $record->precio === null ? '—' : str_replace(' ', "\u{A0}", StudyReport::euros($record->precio)))->sortable(['precio'])->hiddenFrom('2xl')
                    ->description(fn (Lead $record): string => implode(' · ', array_filter([$record->precio_antes ? __('casafari_captacion.antes', ['precio' => StudyReport::euros($record->precio_antes)]) : null, $record->place(), Lead::portalName($record->portal), $record->visto_en?->format('d/m/y')])))->wrap(),
                TextColumn::make('precio')->label($t('precio'))->formatStateUsing(fn ($state): string => str_replace(' ', "\u{A0}", StudyReport::euros($state)))->wrap()->placeholder('—')->sortable()
                    ->description(fn (Lead $record): ?string => $record->precio_antes ? __('casafari_captacion.antes', ['precio' => StudyReport::euros($record->precio_antes)]) : null)->visibleFrom('2xl'),
                TextColumn::make('superficie')->label('m²')->numeric(0)->placeholder('—')->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('dormitorios')->label($t('dormitorios'))->placeholder('—')->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('telefono')->label($t('telefono'))->formatStateUsing(fn (string $state): string => str_replace(' ', "\u{A0}", $state))->wrap()->placeholder($t('sin_telefono'))->copyable()
                    ->url(fn (Lead $record): ?string => ($n = preg_replace('/[^\d+]/', '', (string) $record->telefono)) ? 'tel:'.$n : null)
                    ->description(fn (Lead $record): ?string => implode(' · ', array_filter([$record->nombre, $record->mismo_telefono > 1 ? $t('mismo_telefono', ['n' => $record->mismo_telefono]) : null])) ?: null),
                TextColumn::make('estado')->label($t('estado'))->badge()->wrap()->formatStateUsing(fn (string $state): string => $states[$state] ?? $state)
                    ->color(fn (string $state): string => ['nuevo' => 'info', 'no_contesta' => 'warning', 'cita' => 'success', 'captado' => 'success', 'contactado' => 'primary'][$state] ?? 'gray')
                    ->description(fn (Lead $record): ?string => implode(' · ', array_filter([$record->asignado ? $t('asignado').': '.$record->asignado->name : null, $record->motivo ? __('casafari.motivos.'.$record->motivo) : null,
                        $record->volver_en ? $t('volver_el', ['fecha' => $record->volver_en->format('d/m/Y')]) : null, $record->contactado_en?->timezone('Europe/Madrid')->format('d/m/Y H:i')])) ?: null),
                TextColumn::make('asignado.name')->label($t('asignado'))->wrap()->wrapHeader()->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('nota')->label($t('nota'))->wrap()->limit(80)->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filtersLayout(FiltersLayout::AboveContent)->filtersFormColumns(['default' => 2, 'md' => 3, 'xl' => 6])->deferFilters(false)
            ->filtersFormSchema(fn (array $filters): array => [
                ...array_values(array_intersect_key($filters, array_flip(self::MAIN_FILTERS))),
                Section::make($t('mas_filtros'))->compact()->collapsed()->columnSpanFull()->columns(['default' => 1, 'md' => 2, 'lg' => 3])
                    ->schema(array_values(array_diff_key($filters, array_flip(self::MAIN_FILTERS)))),
            ])
            ->filters([
                ...self::leadFilters(),
                ...self::sortingFilters(),
                TernaryFilter::make('cobertura')->label(__('casafari_captacion.filtros.cobertura'))->placeholder(__('casafari_captacion.filtros.cobertura_dentro'))
                    ->trueLabel(__('casafari_captacion.filtros.cobertura_todos'))->falseLabel(__('casafari_captacion.filtros.cobertura_fuera'))
                    ->queries(true: fn (Builder $q) => $q, false: fn (Builder $q) => $q->inCoverage($team, false),
                        // An area chosen by name is seen whole, in use or not.
                        blank: fn (Builder $q) => filled($this->getTableFilterState('zona_comercial')['values'] ?? null) ? $q : $q->inCoverage($team)),
                SelectFilter::make('estado')->label($t('estado'))->multiple()->options($states)->placeholder($t('sin_descartados'))
                    ->query(fn (Builder $query, array $data): Builder => match (true) {
                        filled($data['values'] ?? null) => $query->whereIn('estado', $data['values']),
                        filled($this->getTableFilterState('motivo')['values'] ?? null) => $query,
                        default => $query->where('estado', '!=', 'descartado'),
                    }),
                SelectFilter::make('motivo')->label($t('motivo'))->multiple()->options(self::reasons()),
                Filter::make('volver')->label($t('volver_filtro'))->query(fn (Builder $query) => $query->whereNotNull('volver_en')),
                SelectFilter::make('asignado_id')->label($t('asignado'))->options($staff),
                TernaryFilter::make('con_telefono')->label($t('con_telefono'))
                    ->queries(true: fn (Builder $q) => $q->whereNotNull('telefono_hash'), false: fn (Builder $q) => $q->whereNull('telefono_hash')),
            ])
            ->recordActions([
                self::logCall()->iconButton()->tooltip($t('llamada')),
                ActionGroup::make([
                    Action::make('asignar')->label($t('asignar'))->icon('heroicon-m-user-plus')
                        ->fillForm(fn (Lead $record): array => ['asignado_id' => $record->asignado_id])
                        ->schema([Select::make('asignado_id')->label($t('asignado'))->options($staff)])
                        ->action(fn (Lead $record, array $data) => $record->forceFill(['asignado_id' => $data['asignado_id'] ?? null])->save()),
                    $this->paidAction('informe', 'anuncio', [Toggle::make('valoracion')->label(__('casafari.informes.con_valoracion'))->default(true)->live()],
                        fn (Lead $record): array => ['enlace' => (string) $record->url])->label($t('informe'))->icon('heroicon-m-document-chart-bar'),
                    Action::make('oposicion')->label($t('oposicion'))->icon('heroicon-m-no-symbol')->color('danger')->requiresConfirmation()
                        ->modalDescription($t('oposicion_ayuda'))
                        ->action(function (Lead $record): void {
                            PrivateSellers::object($record);
                            Notification::make()->success()->title(__('casafari.particulares.oposicion_hecha'))->body(__('casafari.particulares.oposicion_avisar'))->persistent()->send();
                        }),
                ]),
            ])
            ->toolbarActions(self::manyAtOnce())
            ->emptyStateHeading($t('vacio'))->emptyStateDescription($t('vacio_ayuda'))
            ->defaultSort(fn (Builder $query) => $query->orderByDesc('visto_en')->orderByDesc('id'))->stackedOnMobile();
    }
}
