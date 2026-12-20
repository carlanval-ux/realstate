<?php

declare(strict_types=1);

namespace App\Filament\Intelligence;

use App\Filament\Intelligence\StudyResource\Pages\CreateStudy;
use App\Filament\Intelligence\StudyResource\Pages\EditStudy;
use App\Filament\Intelligence\StudyResource\Pages\ListStudies;
use App\Filament\Intelligence\StudyResource\RelationManagers\ComparablesRelationManager;
use App\Filament\MunicipalityField;
use App\Intelligence\Data\Models\Study;
use App\Intelligence\IntelligenceAccess;
use App\Intelligence\Studies\InvestmentInputs;
use App\Intelligence\Studies\MarketArea;
use App\Intelligence\Studies\StudyFlow;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Forms\Components\ViewField;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * «Inteligencia › Estudios» (#191, #193): market studies, valuations and investment analyses of the team, one flow for
 * the three (StudyFlow). The edit page is the study's screen: its market, the property it studies (from the file),
 * the investment inputs, the result, the comparables and the history, with the actions of its state. A validated or
 * shared study is shown read-only. Same isolation as the other CLARTO resources: team_id + visibleTo().
 */
final class StudyResource extends Resource
{
    protected static ?string $model = Study::class;

    protected static ?string $slug = 'inteligencia/estudios';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-presentation-chart-line';

    protected static ?int $navigationSort = 10;

    protected static ?string $recordTitleAttribute = 'titulo';

    public static function isScopedToTenant(): bool
    {
        return false;
    }

    public static function getNavigationGroup(): ?string
    {
        return __('inteligencia.menu');
    }

    public static function getNavigationLabel(): string
    {
        return __('inteligencia_pantallas.estudios.menu');
    }

    public static function getModelLabel(): string
    {
        return __('inteligencia_pantallas.estudios.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('inteligencia_pantallas.estudios.plural');
    }

    public static function shouldRegisterNavigation(): bool
    {
        return IntelligenceAccess::menuVisible(auth()->user(), Filament::getTenant()?->getKey());
    }

    public static function canViewAny(): bool
    {
        return IntelligenceAccess::menuVisible(auth()->user(), Filament::getTenant()?->getKey());
    }

    public static function canCreate(): bool
    {
        return IntelligenceAccess::allows(auth()->user(), Filament::getTenant()?->getKey(), IntelligenceAccess::CREATE);
    }

    public static function canView(Model $record): bool
    {
        return $record instanceof Study && IntelligenceAccess::allows(auth()->user(), $record->team_id, IntelligenceAccess::VIEW);
    }

    /** The edit page is the study's screen: whoever sees it opens it; what may be changed is decided there. */
    public static function canEdit(Model $record): bool
    {
        return self::canView($record);
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    /** May this user change this study's definition now? */
    public static function editable(?Study $record): bool
    {
        return $record === null || (in_array($record->estado, StudyFlow::EDITABLE, true)
            && IntelligenceAccess::allows(auth()->user(), $record->team_id, IntelligenceAccess::CREATE));
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()->visibleTo(auth()->user());
        $tenant = Filament::getTenant();

        return $tenant === null ? $query : $query->where('team_id', $tenant->getKey());
    }

    public static function getRelations(): array
    {
        return [ComparablesRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListStudies::route('/'),
            'create' => CreateStudy::route('/nuevo'),
            'edit' => EditStudy::route('/{record}'),
        ];
    }

    public static function table(Table $table): Table
    {
        $t = fn (string $key): string => __('inteligencia_pantallas.'.$key);

        return $table
            ->columns([
                TextColumn::make('titulo')->label($t('estudios.titulo'))->searchable()->wrap()->weight('medium'),
                TextColumn::make('tipo')->label($t('estudios.tipo'))->badge()->formatStateUsing(fn (string $state): string => __('inteligencia.tipos.'.$state)),
                TextColumn::make('estado')->label($t('estudios.estado'))->badge()->formatStateUsing(fn (string $state): string => __('inteligencia.estados.'.$state))
                    ->color(fn (string $state): string => self::stateColor($state)),
                TextColumn::make('version')->label($t('estudios.version'))->formatStateUsing(fn (int $state): string => 'v'.$state)->alignCenter(),
                TextColumn::make('updated_at')->label($t('estudios.actualizado'))->dateTime('d/m/Y H:i', 'Europe/Madrid')->sortable(),
            ])
            ->filters([
                SelectFilter::make('tipo')->label($t('estudios.tipo'))->options(fn (): array => (array) __('inteligencia.tipos')),
                SelectFilter::make('estado')->label($t('estudios.estado'))->options(fn (): array => (array) __('inteligencia.estados')),
            ])
            ->emptyStateHeading($t('estudios.vacio'))
            ->emptyStateDescription($t('estudios.vacio_ayuda'))
            ->recordActions([EditAction::make()->label($t('estudios.abrir'))->icon('heroicon-m-arrow-right')])
            ->defaultSort('updated_at', 'desc');
    }

    public static function stateColor(string $state): string
    {
        return ['borrador' => 'gray', 'calculando' => 'info', 'para_revisar' => 'warning', 'validado' => 'success', 'compartido' => 'primary', 'error' => 'danger', 'datos_insuficientes' => 'danger'][$state] ?? 'gray';
    }

    /** Create: the kind, a title and, for a market study or valuation, its market. */
    public static function createSchema(Schema $schema): Schema
    {
        $t = fn (string $key): string => __('inteligencia_pantallas.'.$key);

        return $schema->components([
            self::analystSection(),
            Section::make($t('estudios.nuevo'))->description($t('estudios.nuevo_ayuda'))->columns(3)->columnSpanFull()->schema([
                ToggleButtons::make('tipo')->label($t('estudios.tipo'))->options(fn (): array => (array) __('inteligencia.tipos'))->default('mercado')->inline()->live()->required()->columnSpan(2),
                TextInput::make('titulo')->label($t('estudios.titulo'))->maxLength(200),
            ]),
            Group::make()->columnSpanFull()->visible(fn (Get $get): bool => $get('tipo') !== 'inversion')->schema(self::marketFields()),
        ]);
    }

    public static function form(Schema $schema): Schema
    {
        $t = fn (string $key): string => __('inteligencia_pantallas.'.$key);
        // The kind decides which inputs exist (not hidden ones: a hidden group with a state path would drop its data on save).
        $investment = $schema->getRecord()?->getAttribute('tipo') === 'inversion';

        return $schema->disabled(fn (?Study $record): bool => ! self::editable($record))->components([
            Text::make(fn (?Study $record) => StudyReport::status($record))->columnSpanFull(),
            Tabs::make('estudio')->columnSpanFull()->persistTabInQueryString()->tabs([
                Tab::make($t('pestanas.resultado'))->icon('heroicon-m-chart-bar')->schema([
                    Text::make(fn (?Study $record) => StudyReport::result($record)),
                    Text::make(fn (?Study $record) => StudyReport::aiExplanation($record)),
                ]),
                $investment
                    ? Tab::make($t('pestanas.inversion'))->icon('heroicon-m-banknotes')->schema([
                        TextInput::make('titulo')->label($t('estudios.titulo'))->maxLength(200),
                        ...self::investmentFields(),
                    ])
                    : Tab::make($t('pestanas.mercado'))->icon('heroicon-m-map')->schema([
                        self::analystSection()->visible(fn (?Study $record): bool => StudyResource::editable($record)),
                        TextInput::make('titulo')->label($t('estudios.titulo'))->maxLength(200),
                        ...self::marketFields(),
                    ]),
                Tab::make($t('pestanas.inmueble'))->icon('heroicon-m-home')->schema([
                    Text::make(fn (?Study $record) => StudyReport::subject($record)),
                ]),
                Tab::make($t('pestanas.historial'))->icon('heroicon-m-clock')->schema([
                    Text::make(fn (?Study $record) => StudyReport::history($record)),
                ]),
            ]),
        ]);
    }

    /**
     * «Pregunta al analista»: a question in plain words → the market below, filled in for the user to check, correct and
     * accept by creating or saving the study (AsksAnalyst on the pages). Nothing is saved until then.
     */
    public static function analystSection(): Section
    {
        $t = fn (string $key): string => __('inteligencia_pantallas.ia.'.$key);

        return Section::make($t('analista'))->description($t('analista_ayuda'))->icon('heroicon-o-sparkles')->collapsible()->columnSpanFull()->schema([
            Textarea::make('analista_pregunta')->hiddenLabel()->placeholder($t('analista_ejemplo'))->rows(2)->maxLength(1000)->dehydrated(false),
            Actions::make([
                Action::make('preguntar_analista')->label($t('proponer'))->icon('heroicon-m-sparkles')
                    ->action(fn (object $livewire) => $livewire->askAnalyst()),
            ]),
            Text::make(fn (object $livewire) => StudyReport::analystProposal($livewire->analystProposal ?? null)),
        ]);
    }

    /**
     * The market (#191): what, where (INE municipality, postcode, district, neighbourhood, address + radius or a polygon
     * on the map) and which features. The address uses Google Places, like every address of the panel.
     *
     * @return list<Component>
     */
    public static function marketFields(): array
    {
        $t = fn (string $key): string => __('inteligencia_pantallas.mercado.'.$key);
        $scope = fn (Get $get): ?string => $get('ambito');
        $is = fn (string ...$scopes): \Closure => fn (Get $get): bool => in_array($scope($get), $scopes, true);
        $inZone = fn (string ...$scopes): \Closure => fn (Get $get): bool => in_array($get('../ambito'), $scopes, true);
        $yesNo = ['si' => __('inteligencia_pantallas.si'), 'no' => __('inteligencia_pantallas.no')];

        return [Group::make()->statePath('definicion')->schema([
            Section::make($t('que'))->columns(3)->schema([
                ToggleButtons::make('operacion')->label($t('operacion'))->options(['venta' => $t('venta'), 'alquiler' => $t('alquiler')])->default('venta')->inline()->required(),
                Select::make('tipologia')->label($t('tipologia'))->placeholder($t('cualquier_tipologia'))
                    ->options(collect(MarketArea::TYPES)->mapWithKeys(fn (string $type): array => [$type => __('inteligencia_pantallas.tipologias.'.$type)])->all()),
            ]),
            Section::make($t('donde'))->description($t('donde_ayuda'))->columns(6)->schema([
                ToggleButtons::make('ambito')->label($t('ambito'))->inline()->live()->required()->columnSpanFull()
                    ->options(collect(MarketArea::SCOPES)->mapWithKeys(fn (string $s): array => [$s => $t('ambitos.'.$s)])->all())
                    ->icons(['municipio' => 'heroicon-m-building-office-2', 'codigo_postal' => 'heroicon-m-envelope', 'distrito' => 'heroicon-m-squares-2x2',
                        'barrio' => 'heroicon-m-home-modern', 'radio' => 'heroicon-m-map-pin', 'poligono' => 'heroicon-m-pencil']),
                MunicipalityField::places(TextInput::make('direccion')->label($t('direccion'))->maxLength(200)->columnSpan(6)
                    ->helperText($t('direccion_ayuda')), ['cp' => 'codigo_postal', 'ine' => 'municipio_ine']),
                TextInput::make('codigo_postal')->label($t('codigo_postal'))->length(5)->live(onBlur: true)->columnSpan(2)
                    ->required($is('codigo_postal')),
                MunicipalityField::make('municipio_ine', 'municipio', 'codigo_postal')->label($t('municipio'))->columnSpan(4)
                    ->required($is('municipio', 'distrito', 'barrio')),
                MunicipalityField::name('municipio', 'municipio_ine', 'codigo_postal'),
                TextInput::make('distrito')->label($t('distrito'))->maxLength(100)->columnSpan(3)->visible($is('distrito'))->dehydratedWhenHidden()->required($is('distrito'))
                    ->helperText($t('distrito_ayuda')),
                TextInput::make('barrio')->label($t('barrio'))->maxLength(100)->columnSpan(3)->visible($is('barrio'))->dehydratedWhenHidden()->required($is('barrio'))
                    ->helperText($t('barrio_ayuda')),
                Group::make()->statePath('zona')->columns(6)->columnSpanFull()->schema([
                    TextInput::make('radio_m')->label($t('radio'))->numeric()->minValue(50)->maxValue(MarketArea::MAX_RADIUS)->suffix('m')->live(onBlur: true)
                        ->columnSpan(2)->visible($inZone('radio'))->dehydratedWhenHidden(),
                    TextInput::make('lat')->label($t('latitud'))->numeric()->minValue(-90)->maxValue(90)->columnSpan(2)->visible($inZone('radio'))->dehydratedWhenHidden()->required($inZone('radio')),
                    TextInput::make('lng')->label($t('longitud'))->numeric()->minValue(-180)->maxValue(180)->columnSpan(2)->visible($inZone('radio'))->dehydratedWhenHidden()->required($inZone('radio')),
                ]),
                ViewField::make('zona')->hiddenLabel()->view('inteligencia::map-field')->viewData(['mode' => 'zona'])->columnSpanFull(),
            ]),
            Section::make($t('caracteristicas'))->description($t('caracteristicas_ayuda'))->columns(4)->schema([
                Group::make()->statePath('filtros')->columns(4)->columnSpanFull()->schema([
                    TextInput::make('dormitorios_min')->label($t('dormitorios_min'))->integer()->minValue(0)->maxValue(20),
                    TextInput::make('dormitorios_max')->label($t('dormitorios_max'))->integer()->minValue(0)->maxValue(20),
                    TextInput::make('banos_min')->label($t('banos_min'))->integer()->minValue(0)->maxValue(20),
                    Select::make('ascensor')->label($t('ascensor'))->options($yesNo)->placeholder($t('indiferente')),
                    TextInput::make('superficie_min')->label($t('superficie_min'))->numeric()->minValue(0)->suffix('m²'),
                    TextInput::make('superficie_max')->label($t('superficie_max'))->numeric()->minValue(0)->suffix('m²'),
                    TextInput::make('precio_max')->label($t('precio_max'))->numeric()->minValue(0)->suffix('€'),
                    DatePicker::make('desde')->label($t('desde'))->native(false)->displayFormat('d/m/Y'),
                ]),
            ]),
        ])];
    }

    /**
     * The investment inputs (block 1's engine): each with its value, its provenance (user's hypothesis, system's
     * estimate or verified datum) and its source. Nothing is filled in that the file does not hold.
     *
     * @return list<Component>
     */
    public static function investmentFields(): array
    {
        $t = fn (string $key): string => __('inteligencia_pantallas.inversion.'.$key);
        $provenances = collect(InvestmentInputs::PROVENANCES)->mapWithKeys(fn (string $p): array => [$p => $t('procedencias.'.$p)])->all();
        $row = fn (string $property): Grid => Grid::make(12)->schema([
            TextInput::make('entradas.'.InvestmentInputs::key($property).'.valor')->label(InvestmentInputs::label($property))->numeric()->columnSpan(4)
                ->suffix(match (InvestmentInputs::kind($property)) {
                    'porcentaje' => '%', 'anos' => $t('anos'), default => '€'
                })
                ->helperText(in_array($property, InvestmentInputs::OPTIONAL, true) ? $t('opcional') : null),
            Select::make('entradas.'.InvestmentInputs::key($property).'.procedencia')->label($t('procedencia'))->options($provenances)->default('hipotesis_usuario')->selectablePlaceholder(false)->columnSpan(3),
            TextInput::make('entradas.'.InvestmentInputs::key($property).'.fuente')->label($t('fuente'))->maxLength(200)->columnSpan(3)
                ->required(fn (Get $get): bool => $get('entradas.'.InvestmentInputs::key($property).'.procedencia') === 'dato_verificado'),
            DatePicker::make('entradas.'.InvestmentInputs::key($property).'.fecha')->label($t('fecha'))->native(false)->displayFormat('d/m/Y')->columnSpan(2),
        ]);
        $sections = [];
        foreach (InvestmentInputs::SECTIONS as $section => $properties) {
            $sections[] = Section::make($t('secciones.'.$section))->collapsible()->schema(array_map($row, $properties));
        }

        return [Group::make()->statePath('definicion.inversion')->schema([
            Text::make(fn () => StudyReport::engineNotice()),
            Section::make($t('operacion'))->description($t('operacion_ayuda'))->columns(3)->schema([
                ToggleButtons::make('operacion_fiscal')->label($t('operacion_fiscal'))->inline()->default('segunda_mano')
                    ->options(['segunda_mano' => $t('segunda_mano'), 'obra_nueva' => $t('obra_nueva')])->columnSpan(2),
                Toggle::make('vivienda_habitual')->label($t('vivienda_habitual'))->inline(false),
            ]),
            ...$sections,
            ...self::scenarioFields(),
            Section::make($t('objetivo'))->description($t('objetivo_ayuda'))->columns(3)->schema([
                Select::make('objetivo.metrica')->label($t('objetivo_metrica'))->live()
                    ->options(collect(InvestmentInputs::TARGETS)->mapWithKeys(fn (string $m): array => [$m => $t('metricas.'.$m)])->all()),
                TextInput::make('objetivo.valor')->label($t('objetivo_valor'))->numeric()
                    ->suffix(fn (Get $get): string => in_array($get('objetivo.metrica'), ['cash_flow_mensual', 'van'], true) ? '€' : '%'),
            ]),
        ])];
    }

    /**
     * Pessimistic and optimistic scenarios: the engine's standard values, editable per study. An empty box keeps the
     * standard value (shown as the placeholder).
     *
     * @return list<Component>
     */
    private static function scenarioFields(): array
    {
        if (! InvestmentInputs::available()) {
            return [];
        }
        $t = fn (string $key): string => __('inteligencia_pantallas.inversion.'.$key);
        $standard = InvestmentInputs::standardScenarios();
        $fields = [];
        foreach (array_keys($standard['pesimista']) as $key) {
            $suffix = in_array($key, InvestmentInputs::SCENARIO_POINTS, true) ? $t('puntos') : '%';
            foreach (['pesimista', 'optimista'] as $case) {
                $fields[] = TextInput::make("escenarios.{$case}.{$key}")->label($t('escenario_'.$case).' · '.$t('campos.'.$key))
                    ->numeric()->suffix($suffix)->placeholder($standard[$case][$key] ?? '');
            }
        }

        return [Section::make($t('escenarios'))->description($t('escenarios_ayuda'))->collapsible()->collapsed()->columns(2)->schema($fields)];
    }
}
