<?php

declare(strict_types=1);

namespace App\Filament\Intelligence;

use App\Filament\MunicipalityField;
use App\Intelligence\Data\Dedup\DuplicateScore;
use App\Intelligence\Data\Dedup\PropertyLink;
use App\Intelligence\Data\Dedup\PropertyLinks;
use App\Intelligence\Data\Models\Listing;
use App\Intelligence\Data\Models\Transaction;
use App\Intelligence\Data\Providers\MviImport;
use App\Intelligence\IntelligenceAccess;
use App\Intelligence\Studies\ManualComparables;
use App\Intelligence\Studies\MarketArea;
use App\Intelligence\Studies\StudyFlow;
use BackedEnum;
use Carbon\CarbonImmutable;
use DomainException;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Forms\Components\ViewField;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * «Inteligencia › Comparables» (#188): the offers and closings the team typed by hand while no provider is contracted.
 * A quick form (price, surface, date, source and link are enough; the rest helps the match) warns of a possible
 * duplicate before saving. They are «observado manual», belong to the team and feed every study of the team.
 */
final class ComparablesPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-clipboard-document-list';

    protected static ?int $navigationSort = 20;

    protected static ?string $slug = 'inteligencia/comparables';

    /** «oferta» or «cierre»: which of the two tables is shown. */
    public string $vista = 'oferta';

    /** What the next comparable of a batch keeps: same source, day, place and kind of home. */
    private const SHARED = ['operacion', 'tipologia', 'superficie_tipo', 'fuente_tipo', 'fuente', 'consultado_en', 'evidencia',
        'codigo_postal', 'municipio_ine', 'municipio', 'distrito', 'barrio'];

    public static function getNavigationGroup(): ?string
    {
        return __('inteligencia.menu');
    }

    public static function getNavigationLabel(): string
    {
        return __('inteligencia_pantallas.comparables.menu');
    }

    public function getTitle(): string
    {
        return __('inteligencia_pantallas.comparables.menu');
    }

    public static function canAccess(): bool
    {
        return IntelligenceAccess::menuVisible(auth()->user(), Filament::getTenant()?->getKey());
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Text::make(__('inteligencia_pantallas.comparables.ayuda')),
            EmbeddedTable::make(),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->addAction('oferta')->icon('heroicon-m-tag'),
            $this->addAction('cierre')->icon('heroicon-m-key')->color('success'),
            $this->pasteAction(),
            $this->mviAction(),
        ];
    }

    public function table(Table $table): Table
    {
        $t = fn (string $key): string => __('inteligencia_pantallas.comparables.'.$key);
        $offers = $this->vista !== 'cierre';
        $surface = fn (Model $r): ?float => (float) ($r->superficie_construida ?? $r->superficie_util ?? 0) ?: null;

        return $table
            ->query(fn (): Builder => ($offers ? Listing::query() : Transaction::query())
                ->where('team_id', Filament::getTenant()?->getKey())
                ->where(fn (Builder $q) => $q->where('atributos->alta', 'manual')->when(! $offers, fn (Builder $q) => $q->orWhere('atributos->cita', MviImport::CITATION))))
            ->headerActions([
                Action::make('ver_ofertas')->label($t('ofertas'))->color($offers ? 'primary' : 'gray')->action(fn () => $this->show('oferta')),
                Action::make('ver_cierres')->label($t('cierres'))->color($offers ? 'gray' : 'primary')->action(fn () => $this->show('cierre')),
            ])
            ->columns([
                TextColumn::make($offers ? 'publicado_en' : 'fecha_cierre')->label($t('fecha'))->date('d/m/Y')->sortable(),
                TextColumn::make('precio')->label($t('precio'))->formatStateUsing(fn ($state): string => StudyReport::euros($state))->sortable(),
                TextColumn::make('superficie')->label($t('superficie'))
                    ->state(fn (Model $r): string => ($s = $surface($r)) ? number_format($s, 0, ',', '.').' m²'.($r->superficie_construida === null ? ' ('.$t('util').')' : '') : '—'),
                TextColumn::make('eur_m2')->label('€/m²')
                    ->state(fn (Model $r): string => ($s = $surface($r)) ? number_format((float) $r->precio / $s, 0, ',', '.').' €/m²' : '—'),
                TextColumn::make('tipologia')->label($t('tipologia'))->placeholder('—')
                    ->formatStateUsing(fn (?string $state): string => $state ? __('inteligencia_pantallas.tipologias.'.$state) : '—'),
                TextColumn::make('lugar')->label($t('lugar'))->wrap()
                    ->state(fn (Model $r): string => implode(' · ', array_filter([
                        $r->getAttribute('direccion') ?? data_get($r->atributos, 'direccion'),
                        $r->getAttribute('barrio') ?? data_get($r->atributos, 'barrio'),
                        $r->codigo_postal,
                    ])) ?: '—'),
                TextColumn::make('fuente')->label($t('fuente'))->html()
                    ->state(fn (Model $r): HtmlString => new HtmlString(e((string) (data_get($r->atributos, 'fuente') ?? data_get($r->atributos, 'cita', '—')))
                        .(is_string($l = data_get($r->atributos, 'enlace')) && preg_match('#^https?://#i', $l)
                            ? ' · <a href="'.e($l).'" target="_blank" rel="noopener noreferrer" class="text-primary-600 underline">'.e($t('ver')).'</a>' : ''))),
                TextColumn::make('consultado')->label($t('consultado_col'))->placeholder('—')
                    ->state(fn (Model $r): ?string => ($d = data_get($r->atributos, 'consultado_en') ?? data_get($r->atributos, 'fecha_consulta')) ? date('d/m/Y', strtotime((string) $d)) : null),
                TextColumn::make('evidencia')->label($t('evidencia_col'))->visible(! $offers)
                    ->formatStateUsing(fn (?string $state): string => $state ? $t('evidencias.'.$state) : '—'),
                TextColumn::make('procedencia')->label($t('procedencia'))->html()
                    ->state(fn (Model $r): HtmlString => new HtmlString(StudyReport::provenanceBadge((string) ($r->procedencia?->value ?? 'observado')))),
                TextColumn::make('duplicado')->label(__('inteligencia_duplicados.columna'))->html()->wrap()
                    ->state(fn (Model $r): HtmlString => self::duplicateState($r)),
            ])
            ->recordActions([
                $this->duplicateAction(),
                Action::make('borrar')->label($t('borrar'))->icon('heroicon-m-trash')->color('danger')->requiresConfirmation()
                    ->modalDescription($t('borrar_ayuda'))
                    ->visible(fn (Model $record): bool => ManualComparables::canDelete($record, auth()->user()))
                    ->action(function (Model $record): void {
                        if (ManualComparables::canDelete($record, auth()->user())) {
                            $record->delete();
                            Notification::make()->success()->title($this->t('borrado'))->send();
                        }
                    }),
            ])
            ->emptyStateHeading($offers ? $t('vacio_ofertas') : $t('vacio_cierres'))
            ->emptyStateDescription($t('vacio_manual'))
            ->defaultSort('id', 'desc');
    }

    /** «= oferta 12 (unido)» / «¿= cierre 7? (posible, 62 puntos)» for each pair of the record. */
    private static function duplicateState(Model $record): HtmlString
    {
        $key = self::key($record);
        $links = PropertyLinks::linksOf((string) Filament::getTenant()?->getKey(), $key)->where('estado', '!=', PropertyLinks::SEPARATED);

        return new HtmlString($links->map(fn (PropertyLink $l): string => '<span style="color:'.($l->estado === PropertyLinks::JOINED ? '#16a34a' : '#d97706').'">'
            .e(__('inteligencia_duplicados.'.$l->estado, ['registro' => StudyReport::comparableNames($l->other($key)), 'puntos' => $l->puntuacion])).'</span>')->implode('<br>') ?: '—');
    }

    private static function key(Model $record): string
    {
        return ($record instanceof Listing ? 'listing:' : 'transaction:').$record->getKey();
    }

    /**
     * «Duplicados»: the pairs of this comparable with their score and criteria; a salesperson says «es el mismo» (joins
     * it) or «no es el mismo» (undoes a join, discards a suggestion). Nothing is deleted: both records stay.
     */
    private function duplicateAction(): Action
    {
        $t = fn (string $key, array $r = []): string => __('inteligencia_duplicados.'.$key, $r);
        $team = fn (): string => (string) Filament::getTenant()?->getKey();

        return Action::make('duplicados')->label($t('revisar'))->icon('heroicon-m-square-2-stack')->color('gray')
            ->modalDescription($t('ayuda'))->modalSubmitActionLabel($t('guardar'))
            ->visible(fn (Model $record): bool => IntelligenceAccess::allows(auth()->user(), $team(), IntelligenceAccess::COMPARABLES)
                && PropertyLinks::linksOf($team(), self::key($record))->isNotEmpty())
            ->schema(fn (Model $record): array => [
                Select::make('otro')->label($t('par'))->required()
                    ->options(PropertyLinks::linksOf($team(), self::key($record))->mapWithKeys(fn (PropertyLink $l): array => [$l->other(self::key($record)) => StudyReport::comparableNames(
                        $t($l->estado, ['registro' => $l->other(self::key($record)), 'puntos' => $l->puntuacion]).' · '.$t('origenes.'.$l->origen)
                        .' — '.DuplicateScore::explain($l->criterios).(filled($l->motivo) ? ' — «'.$l->motivo.'»' : ''))])->all()),
                ToggleButtons::make('decision')->label($t('decision'))->inline()->required()
                    ->options([PropertyLinks::JOINED => $t('es_el_mismo'), PropertyLinks::SEPARATED => $t('no_es_el_mismo')]),
                TextInput::make('motivo')->label($t('motivo'))->maxLength(255),
            ])
            ->action(function (array $data, Model $record) use ($t, $team): void {
                try {
                    $data['decision'] === PropertyLinks::JOINED
                        ? PropertyLinks::join($team(), self::key($record), (string) $data['otro'], auth()->user(), $data['motivo'] ?? null)
                        : PropertyLinks::separate($team(), self::key($record), (string) $data['otro'], auth()->user(), $data['motivo'] ?? null);
                } catch (AuthorizationException|DomainException $e) {
                    Notification::make()->danger()->title($e->getMessage())->send();

                    return;
                }
                Notification::make()->success()->title($t($data['decision'] === PropertyLinks::JOINED ? 'unido_ok' : 'separado_ok'))->body($t('recalcular'))->send();
            });
    }

    private function show(string $kind): void
    {
        $this->vista = $kind;
        $this->resetTable();
    }

    private function t(string $key): string
    {
        return __('inteligencia_pantallas.comparables.'.$key);
    }

    /** «Añadir oferta» / «Añadir cierre»: the quick form; a possible duplicate is shown before saving. */
    private function addAction(string $kind): Action
    {
        $t = fn (string $key): string => $this->t($key);
        $team = fn (): int|string|null => Filament::getTenant()?->getKey();
        $closing = $kind === 'cierre';

        return Action::make('nueva_'.$kind)->label($t('nueva_'.$kind))->modalWidth('4xl')->modalSubmitActionLabel($t('guardar'))
            ->visible(fn (): bool => IntelligenceAccess::allows(auth()->user(), $team(), IntelligenceAccess::COMPARABLES))
            ->schema([
                Section::make($t('lo_minimo'))->columns(6)->schema([
                    ToggleButtons::make('operacion')->label(__('inteligencia_pantallas.mercado.operacion'))->inline()->default('venta')->columnSpan(2)
                        ->options(['venta' => __('inteligencia_pantallas.mercado.venta'), 'alquiler' => __('inteligencia_pantallas.mercado.alquiler')]),
                    TextInput::make('precio')->label($closing ? $t('precio_cierre') : $t('precio_anuncio'))->numeric()->minValue(1)->suffix('€')->required()->columnSpan(2),
                    DatePicker::make('fecha')->label($closing ? $t('fecha_cierre') : $t('fecha_anuncio'))->native(false)->displayFormat('d/m/Y')->maxDate(now())
                        ->default(now())->required()->columnSpan(2),
                    TextInput::make('superficie')->label($t('superficie'))->numeric()->minValue(5)->maxValue(100000)->suffix('m²')->required()->live(onBlur: true)->columnSpan(2),
                    ToggleButtons::make('superficie_tipo')->label($t('superficie_tipo'))->inline()->default('construida')->columnSpan(2)
                        ->options(['construida' => $t('construida'), 'util' => Str::ucfirst($t('util'))]),
                    Select::make('tipologia')->label($t('tipologia'))->required()->default('piso')->columnSpan(2)
                        ->options(collect(MarketArea::TYPES)->mapWithKeys(fn (string $type): array => [$type => __('inteligencia_pantallas.tipologias.'.$type)])->all()),
                    ...self::sourceFields($closing),
                    TextInput::make('enlace')->label($t('enlace'))->url()->maxLength(500)->columnSpan($closing ? 3 : 6)
                        ->required(fn (Get $get): bool => $get('fuente_tipo') === 'portal'),
                    Select::make('evidencia')->label($t('evidencia_col'))->visible($closing)->required($closing)->columnSpan(3)
                        ->options(collect(ManualComparables::EVIDENCE)->mapWithKeys(fn (string $e): array => [$e => $t('evidencias.'.$e)])->all())
                        ->helperText($t('evidencia_ayuda')),
                ]),
                Section::make($t('donde'))->description($t('donde_ayuda'))->columns(6)->schema([
                    MunicipalityField::places(TextInput::make('direccion')->label(__('inteligencia_pantallas.mercado.direccion'))->maxLength(200)->columnSpan(6),
                        ['cp' => 'codigo_postal', 'ine' => 'municipio_ine']),
                    TextInput::make('codigo_postal')->label(__('inteligencia_pantallas.mercado.codigo_postal'))->length(5)->live(onBlur: true)->columnSpan(2),
                    MunicipalityField::make('municipio_ine', 'municipio', 'codigo_postal')->label(__('inteligencia_pantallas.mercado.municipio'))->columnSpan(4),
                    MunicipalityField::name('municipio', 'municipio_ine', 'codigo_postal'),
                    TextInput::make('distrito')->label(__('inteligencia_pantallas.mercado.distrito'))->maxLength(100)->columnSpan(3),
                    TextInput::make('barrio')->label(__('inteligencia_pantallas.mercado.barrio'))->maxLength(100)->columnSpan(3),
                    TextInput::make('coordenadas')->label($t('coordenadas'))->helperText($t('coordenadas_ayuda'))->maxLength(60)->live(onBlur: true)->columnSpan(6)
                        ->afterStateUpdated(function (?string $state, Set $set): void {
                            [$lat, $lng] = ManualComparables::coordinates(['coordenadas' => $state]);
                            if ($lat !== null) {
                                $set('punto.lat', $lat);
                                $set('punto.lng', $lng);
                            }
                        }),
                    Group::make()->statePath('punto')->columnSpanFull()->schema([
                        TextInput::make('lat')->hidden()->dehydratedWhenHidden(),
                        TextInput::make('lng')->hidden()->dehydratedWhenHidden(),
                    ]),
                    ViewField::make('punto')->hiddenLabel()->view('inteligencia::map-field')->viewData(['mode' => 'punto'])->columnSpanFull(),
                ]),
                Section::make($t('detalles'))->columns(6)->collapsible()->collapsed()->schema([
                    TextInput::make('referencia_catastral')->label($t('referencia_catastral'))->maxLength(20)->live(onBlur: true)->columnSpan(3),
                    TextInput::make('planta')->label($t('planta'))->maxLength(10)->live(onBlur: true)->columnSpan(1),
                    TextInput::make('dormitorios')->label($t('dormitorios'))->integer()->minValue(0)->maxValue(20)->columnSpan(1),
                    TextInput::make('banos')->label($t('banos'))->integer()->minValue(0)->maxValue(20)->columnSpan(1),
                    Select::make('ascensor')->label(__('inteligencia_pantallas.mercado.ascensor'))->columnSpan(2)
                        ->options(['si' => __('inteligencia_pantallas.si'), 'no' => __('inteligencia_pantallas.no')]),
                    Select::make('conservacion')->label($t('conservacion'))->columnSpan(2)
                        ->options(collect(ManualComparables::CONDITIONS)->mapWithKeys(fn (string $c): array => [$c => $t('conservaciones.'.$c)])->all()),
                    TextInput::make('ano_construccion')->label($t('ano_construccion'))->integer()->minValue(1700)->maxValue((int) date('Y') + 5)->columnSpan(2),
                    Textarea::make('nota')->label($t('nota'))->maxLength(500)->rows(2)->columnSpan(6),
                ]),
                Callout::make(__('inteligencia_pantallas.comparables.duplicado'))->warning()
                    ->description(fn (Get $get): HtmlString => self::duplicateWarning(self::typed($get), $team()))
                    ->visible(fn (Get $get): bool => ManualComparables::duplicates(self::typed($get), (string) $team())->isNotEmpty()),
            ])
            ->extraModalFooterActions(fn (Action $action): array => [
                $action->makeModalSubmitAction('otro', arguments: ['otro' => true])->label($t('guardar_otro')),
            ])
            ->action(function (array $data, array $arguments, Schema $schema, Action $action) use ($kind, $team, $t): void {
                try {
                    $saved = ManualComparables::create(['tipo' => $kind] + self::data($data), $team(), auth()->user());
                    rescue(fn () => PropertyLinks::refresh($team(), [self::key($saved)]), report: true);   // its duplicates show at once (#205)
                } catch (AuthorizationException|DomainException|InvalidArgumentException $e) {
                    Notification::make()->danger()->title($e->getMessage())->send();
                    $action->halt();
                }
                Notification::make()->success()->title($t('guardado'))->body($t('guardado_ayuda'))->send();
                $this->show($kind);
                if ($arguments['otro'] ?? false) {
                    // Next one of the same batch: keep what the rows share, clear the rest.
                    $kept = Arr::only($schema->getRawState(), self::SHARED);
                    $schema->fill();
                    $schema->fill([...$schema->getRawState(), ...$kept]);
                    $action->halt();
                }
            });
    }

    /**
     * Source (one of ManualComparables::SOURCES), its detail and the day it was looked up.
     *
     * @return list<Component>
     */
    private static function sourceFields(bool $closing): array
    {
        $t = fn (string $key): string => __('inteligencia_pantallas.comparables.'.$key);

        return [
            Select::make('fuente_tipo')->label($t('fuente'))->required()->live()->columnSpan(2)
                ->options(collect(ManualComparables::SOURCES)->mapWithKeys(fn (string $s): array => [$s => $t('fuentes.'.$s)])->all()),
            TextInput::make('fuente')->label($t('fuente_detalle'))->maxLength(120)->columnSpan(2)->live(onBlur: true)
                ->required(fn (Get $get): bool => $get('fuente_tipo') === 'otra')
                ->helperText($closing ? $t('fuente_cierre_ayuda') : $t('fuente_ayuda')),
            DatePicker::make('consultado_en')->label($t('consultado_en'))->native(false)->displayFormat('d/m/Y')->maxDate(now())
                ->default(now())->required()->columnSpan(2),
            Callout::make($t('solo_interno'))->key('solo_interno')->warning()->columnSpanFull()
                ->visible(fn (Get $get): bool => ManualComparables::internalOnly(['fuente_tipo' => $get('fuente_tipo'), 'fuente' => $get('fuente')])),
        ];
    }

    /**
     * «Importar MVI»: the file a person exported from a manual consultation of the MVI of the Registradores (#219),
     * imported for this team as registry closings, exactly as «php artisan clarto:inteligencia-mvi-importar» does. The
     * upload is only a vehicle: MviImport keeps the original (by its sha256) and the same file never duplicates a closing.
     */
    private function mviAction(): Action
    {
        $t = fn (string $key, array $r = []): string => __('inteligencia_pantallas.comparables.'.$key, $r);
        $team = fn (): int|string|null => Filament::getTenant()?->getKey();

        return Action::make('importar_mvi')->label($t('mvi'))->icon('heroicon-m-arrow-up-tray')->color('gray')
            ->modalDescription($t('mvi_ayuda'))->modalSubmitActionLabel($t('mvi_importar'))
            ->visible(fn (): bool => IntelligenceAccess::allows(auth()->user(), $team(), IntelligenceAccess::COMPARABLES))
            ->schema([
                FileUpload::make('fichero')->label($t('mvi_fichero'))->required()->disk('local')->directory('inteligencia/mvi/subidas')
                    ->visibility('private')->storeFileNamesIn('fichero_nombre')->maxSize(20480),
                DatePicker::make('consultado_en')->label($t('consultado_en'))->native(false)->displayFormat('d/m/Y')->maxDate(now())->default(now())->required(),
                MunicipalityField::make('municipio_ine')->label($t('mvi_municipio'))->helperText($t('mvi_municipio_ayuda')),
            ])
            ->action(function (array $data) use ($t, $team): void {
                $path = (string) $data['fichero'];
                try {
                    StudyFlow::authorize(auth()->user(), $team(), IntelligenceAccess::COMPARABLES);
                    $summary = MviImport::import((string) Storage::disk('local')->get($path), (string) ($data['fichero_nombre'] ?? basename($path)), (int) $team(),
                        auth()->id(), CarbonImmutable::parse((string) $data['consultado_en']), filled($data['municipio_ine'] ?? null) ? (string) $data['municipio_ine'] : null);
                } catch (AuthorizationException|RuntimeException|InvalidArgumentException $e) {
                    Notification::make()->danger()->title($e->getMessage())->persistent()->send();

                    return;
                } finally {
                    Storage::disk('local')->delete($path);
                }
                Notification::make()->title($t('mvi_resultado', ['importadas' => $summary['importadas'], 'repetidas' => $summary['repetidas'], 'rechazadas' => $summary['rechazadas']]))
                    ->body(collect($summary['rechazos'])->take(10)->map(fn (array $r): string => $t('mvi_fila', ['fila' => $r['fila'], 'motivo' => $r['motivo']]))->implode("\n") ?: null)
                    ->status($summary['rechazadas'] > 0 ? 'warning' : 'success')->persistent()->send();
                $this->show('cierre');
            });
    }

    /** «Pegar varios»: rows copied from a spreadsheet or a note, one comparable per line, sharing kind, source and place. */
    private function pasteAction(): Action
    {
        $t = fn (string $key): string => $this->t($key);
        $team = fn (): int|string|null => Filament::getTenant()?->getKey();

        return Action::make('pegar')->label($t('pegar'))->icon('heroicon-m-clipboard-document')->color('gray')->modalWidth('4xl')
            ->modalSubmitActionLabel($t('pegar_guardar'))
            ->visible(fn (): bool => IntelligenceAccess::allows(auth()->user(), $team(), IntelligenceAccess::COMPARABLES))
            ->schema([
                Section::make($t('pegar_comun'))->columns(6)->schema([
                    ToggleButtons::make('tipo')->label($t('tipo_col'))->inline()->default('oferta')->live()->columnSpan(2)
                        ->options(['oferta' => $t('oferta'), 'cierre' => $t('cierre')]),
                    ToggleButtons::make('operacion')->label(__('inteligencia_pantallas.mercado.operacion'))->inline()->default('venta')->columnSpan(2)
                        ->options(['venta' => __('inteligencia_pantallas.mercado.venta'), 'alquiler' => __('inteligencia_pantallas.mercado.alquiler')]),
                    Select::make('tipologia')->label($t('tipologia'))->required()->default('piso')->columnSpan(2)
                        ->options(collect(MarketArea::TYPES)->mapWithKeys(fn (string $type): array => [$type => __('inteligencia_pantallas.tipologias.'.$type)])->all()),
                    ...self::sourceFields(false),
                    ToggleButtons::make('superficie_tipo')->label($t('superficie_tipo'))->inline()->default('construida')->columnSpan(2)
                        ->options(['construida' => $t('construida'), 'util' => Str::ucfirst($t('util'))]),
                    TextInput::make('codigo_postal')->label(__('inteligencia_pantallas.mercado.codigo_postal'))->length(5)->live(onBlur: true)->columnSpan(2),
                    MunicipalityField::make('municipio_ine', 'municipio', 'codigo_postal')->label(__('inteligencia_pantallas.mercado.municipio'))->columnSpan(2),
                    MunicipalityField::name('municipio', 'municipio_ine', 'codigo_postal'),
                    Select::make('evidencia')->label($t('evidencia_col'))->columnSpan(3)
                        ->visible(fn (Get $get): bool => $get('tipo') === 'cierre')->required(fn (Get $get): bool => $get('tipo') === 'cierre')
                        ->options(collect(ManualComparables::EVIDENCE)->mapWithKeys(fn (string $e): array => [$e => $t('evidencias.'.$e)])->all()),
                ]),
                Textarea::make('filas')->label($t('pegar_filas'))->helperText($t('pegar_ayuda'))->required()->rows(10)
                    ->placeholder("245.000; 85; 12/12/2026; https://…; Carrer de Sueca 20; Russafa\n198000\t70\t15/12/2026"),
            ])
            ->action(function (array $data, Action $action) use ($t, $team): void {
                $common = Arr::except($data, ['filas']);
                $common['fecha'] = $data['tipo'] === 'cierre' ? null : ($common['consultado_en'] ?? null);   // a closing needs its own date
                $result = ManualComparables::paste((string) $data['filas'], $common, $team(), auth()->user());
                if ($result['errores'] !== []) {
                    Notification::make()->danger()->title($t('pegar_errores'))->body(implode("\n", $result['errores']))->persistent()->send();
                    $action->halt();
                }
                Notification::make()->success()->title(trans_choice('inteligencia_pantallas.comparables.pegados', $result['guardados'], ['n' => $result['guardados']]))
                    ->body($result['duplicados'] === [] ? $t('guardado_ayuda')
                        : __('inteligencia_pantallas.comparables.pegar_duplicados', ['lineas' => implode(', ', $result['duplicados'])]))
                    ->send();
                $this->show($data['tipo'] === 'cierre' ? 'cierre' : 'oferta');
            });
    }

    /**
     * The form's data with the map point flattened (ManualComparables reads lat/lng at the top).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function data(array $data): array
    {
        return array_replace($data, array_filter((array) ($data['punto'] ?? []), fn ($v): bool => $v !== null && $v !== ''));
    }

    /**
     * What the duplicate check needs, read from the form while typing.
     *
     * @return array<string, mixed>
     */
    private static function typed(Get $get): array
    {
        return self::data(['referencia_catastral' => $get('referencia_catastral'), 'superficie' => $get('superficie'), 'planta' => $get('planta'),
            'coordenadas' => $get('coordenadas'), 'punto' => ['lat' => $get('punto.lat'), 'lng' => $get('punto.lng')]]);
    }

    /** @param array<string, mixed> $data */
    private static function duplicateWarning(array $data, int|string|null $team): HtmlString
    {
        $rows = ManualComparables::duplicates($data, (string) $team)->take(5)->map(fn (Model $r): string => '<li>'.e(implode(' · ', array_filter([
            StudyReport::euros($r->precio),
            ($s = $r->superficie_construida ?? $r->superficie_util) ? number_format((float) $s, 0, ',', '.').' m²' : null,
            ($d = $r->publicado_en ?? $r->fecha_cierre) ? $d->format('d/m/Y') : null,
            data_get($r->atributos, 'fuente') ?? $r->source?->nombre,
        ]))).'</li>')->implode('');

        return new HtmlString(e(__('inteligencia_pantallas.comparables.duplicado_ayuda')).'<ul style="list-style: disc; padding-inline-start: 1.25rem">'.$rows.'</ul>');
    }
}
