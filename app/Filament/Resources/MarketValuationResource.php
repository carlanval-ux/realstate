<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\MunicipalityField;
use App\Filament\Resources\MarketValuationResource\Pages\CreateMarketValuation;
use App\Filament\Resources\MarketValuationResource\Pages\EditMarketValuation;
use App\Filament\Resources\MarketValuationResource\Pages\ListMarketValuations;
use App\Filament\Resources\MarketValuationResource\Pages\ViewMarketValuation;
use App\Valuations\Catastro;
use App\Valuations\CatastroUnavailable;
use App\Valuations\MarketSurvey;
use App\Valuations\MarketValuation;
use App\Valuations\MarketValuationAgent;
use App\Valuations\ValuationAccess;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;

/**
 * «Valoraciones › Manuales»: the «valoración ajustada a mercado». Started from scratch (the same first data as the
 * automatic one: address with Google Places and the INE municipality, Catastro, surfaces) or from an automatic one
 * («Pasar a valoración manual»); then the full survey of the paper sheet (tabs), the AI proposal and the auditor's
 * final figures, with every change against the AI logged, and the PDF «Propuesta de valoración ajustada a mercado».
 * Same visibility as the automatic ones (ValuationAccess): «valoraciones.ver» sees, «valoraciones.gestionar» works.
 */
final class MarketValuationResource extends Resource
{
    protected static ?string $model = MarketValuation::class;

    protected static ?string $slug = 'valoraciones-manuales';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-clipboard-document-check';

    protected static ?int $navigationSort = 20;

    protected static ?string $recordTitleAttribute = 'reference';

    public static function isScopedToTenant(): bool
    {
        return false;
    }

    public static function getNavigationGroup(): ?string
    {
        return __('clarto.valoraciones.grupo');
    }

    public static function getNavigationLabel(): string
    {
        return __('clarto.valoraciones.manuales.menu');
    }

    public static function getModelLabel(): string
    {
        return __('clarto.valoraciones.manuales.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('clarto.valoraciones.manuales.plural');
    }

    public static function canViewAny(): bool
    {
        return auth()->check();
    }

    public static function canCreate(): bool
    {
        return ValuationAccess::allows(auth()->user(), Filament::getTenant()?->getKey(), ValuationAccess::MANAGE);
    }

    public static function canView(Model $record): bool
    {
        return $record instanceof MarketValuation && ValuationAccess::allows(auth()->user(), $record->team_id);
    }

    public static function canEdit(Model $record): bool
    {
        return $record instanceof MarketValuation && $record->canBeManagedBy(auth()->user());
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()->with(['sourceRequest', 'auditor'])->visibleTo(auth()->user());
        $tenant = Filament::getTenant();

        return $tenant === null ? $query : $query->where('team_id', $tenant->getKey());
    }

    public static function getPages(): array
    {
        return [
            'index' => ListMarketValuations::route('/'),
            'create' => CreateMarketValuation::route('/nueva'),
            'view' => ViewMarketValuation::route('/{record}'),
            'edit' => EditMarketValuation::route('/{record}/editar'),
        ];
    }

    public static function table(Table $table): Table
    {
        $eur = fn ($v): string => blank($v) ? '—' : number_format((float) $v, 0, ',', '.').' €';

        return $table
            ->columns([
                TextColumn::make('reference')->label('Referencia')->searchable()->sortable(),
                TextColumn::make('created_at')->label('Fecha')->dateTime('d/m/Y')->sortable(),
                TextColumn::make('direccion')->label('Dirección')->state(fn (MarketValuation $record): string => $record->address().' · '.$record->municipality())->limit(50)->wrap(),
                TextColumn::make('operation')->label('Operación')->badge()->formatStateUsing(fn (string $state): string => $state === 'alquiler' ? 'Alquiler' : 'Venta'),
                TextColumn::make('status')->label('Estado')->badge()->formatStateUsing(fn (string $state): string => MarketValuation::STATUSES[$state] ?? $state)
                    ->color(fn (string $state): string => ['propuesta' => 'warning', 'cerrada' => 'success'][$state] ?? 'gray'),
                TextColumn::make('origen')->label('Origen')->state(fn (MarketValuation $record): string => $record->sourceRequest?->reference ?? 'Desde cero'),
                TextColumn::make('ai_proposal.valor_recomendado')->label('Propuesta IA')->formatStateUsing(fn ($state): string => $eur($state)),
                TextColumn::make('final.precio')->label('Precio final')->formatStateUsing(fn ($state): string => $eur($state))->weight('bold'),
                TextColumn::make('auditor.name')->label('Auditor')->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('status')->label('Estado')->options(MarketValuation::STATUSES),
                SelectFilter::make('operation')->label('Operación')->options(['venta' => 'Venta', 'alquiler' => 'Alquiler']),
            ])
            ->recordActions([ViewAction::make(), EditAction::make()])
            ->defaultSort('created_at', 'desc');
    }

    /** Create: the first data, as the automatic valuation asks for them. The survey follows on the edit page. */
    public static function createSchema(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Inmueble')->description('Los mismos primeros datos que la valoración automática. Después completarás el peritaje.')->columnSpanFull()->schema([
                ...self::propertyFields(),
                Group::make()->statePath('survey')->columns(3)->schema([
                    TextInput::make('superficie_construida_m2')->label('Superficie construida (m²)')->numeric()->minValue(10)->maxValue(5000),
                    TextInput::make('superficie_util_m2')->label('Superficie útil (m²)')->numeric()->minValue(10)->maxValue(5000),
                    TextInput::make('ano_construccion')->label('Año de construcción')->numeric()->minValue(1700)->maxValue((int) date('Y') + 3),
                ]),
            ]),
        ]);
    }

    public static function form(Schema $schema): Schema
    {
        $survey = fn (array $components, int $columns = 3): Group => Group::make()->statePath('survey')->columns($columns)->schema($components);
        $num = fn (string $key): TextInput => TextInput::make($key)->label(MarketSurvey::NUMBERS[$key][0].(MarketSurvey::NUMBERS[$key][1] !== '' ? ' ('.MarketSurvey::NUMBERS[$key][1].')' : ''))
            ->numeric()->minValue(0)->maxValue(str_ends_with($key, '_eur') ? 50000000 : 100000);
        $sel = fn (string $key): ToggleButtons => ToggleButtons::make($key)->label(MarketSurvey::SELECTS[$key][0])->options(MarketSurvey::SELECTS[$key][1])->inline();
        $multi = fn (string $key, int $cols = 4): CheckboxList => CheckboxList::make($key)->label(MarketSurvey::CHOICES[$key][0])->options(MarketSurvey::CHOICES[$key][1])->columns($cols);
        $text = fn (string $key): TextInput => TextInput::make($key)->label(MarketSurvey::TEXTS[$key])->maxLength(300);

        return $schema->components([Tabs::make('peritaje')->columnSpanFull()->persistTabInQueryString()->tabs([
            Tab::make('Inmueble')->icon('heroicon-m-home')->schema([
                ...self::propertyFields(),
                $survey([$sel('llaves'), $sel('habitado'), $sel('conservacion'),
                    Textarea::make('descripcion')->label('Descripción')->rows(3)->maxLength(2000)->columnSpanFull(),
                    TextInput::make('orientacion_vistas')->label('Orientación y vistas')->maxLength(300)->columnSpanFull()]),
            ]),
            Tab::make('Edificio y superficies')->icon('heroicon-m-building-office')->schema([
                $survey([$num('plantas_edificio'), $num('vecinos'), $num('ano_construccion'), $sel('vpo'), $num('area_exterior_m2'), $sel('ascensor')]),
                $survey([$num('superficie_util_m2'), $num('superficie_construida_m2'), $num('terraza_m2'), $text('terraza_ubicacion'),
                    Toggle::make('exterior')->label('Vivienda exterior')->inline(false)]),
            ]),
            Tab::make('Distribución')->icon('heroicon-m-squares-2x2')->schema([$survey([
                Fieldset::make('Dormitorios')->columns(4)->schema([$num('dorm_dobles_ext'), $num('dorm_dobles_int'), $num('dorm_ind_ext'), $num('dorm_ind_int')])->columnSpanFull(),
                Fieldset::make('Baños y aseos')->columns(4)->schema([$num('banos_ext'), $num('banos_int'), $num('aseos_ext'), $num('aseos_int')])->columnSpanFull(),
                ToggleButtons::make('cocina_tipo')->label('Cocina')->options(MarketSurvey::KITCHEN)->inline(), $sel('salon'),
                $num('armarios'), $text('armarios_ubicacion'),
            ])]),
            Tab::make('Calidades y extras')->icon('heroicon-m-sparkles')->schema([$survey([
                $sel('climatizacion'),
                $multi('climatizacion_tipos', 5)->columnSpanFull()->visible(fn (Get $get): bool => $get('climatizacion') === 'si'),
                $multi('puertas', 3)->columnSpanFull(), $multi('ventanas')->columnSpanFull(), $multi('puerta_principal', 3)->columnSpanFull(), $multi('suelo')->columnSpanFull(),
                $sel('amueblado'),
                $sel('reforma'), $num('ano_reforma')->visible(fn (Get $get): bool => $get('reforma') === 'si'),
                Textarea::make('reforma_detalles')->label('Detalles de la reforma')->rows(2)->maxLength(1000)->columnSpanFull()->visible(fn (Get $get): bool => $get('reforma') === 'si'),
                Toggle::make('garaje')->label('Garaje')->inline(false)->live(), $text('plaza_garaje')->visible(fn (Get $get): bool => (bool) $get('garaje')),
                $sel('trastero'), $num('trastero_m2')->visible(fn (Get $get): bool => $get('trastero') === 'si'),
                $sel('piscina'),
            ])]),
            Tab::make('Gastos y documentación')->icon('heroicon-m-document-text')->schema([$survey([
                $num('comunidad_eur'), $num('ibi_eur'), $num('derrama_eur'), $text('ite'),
                $sel('hipoteca'), $num('deuda_hipoteca_eur')->visible(fn (Get $get): bool => $get('hipoteca') === 'si'),
                $sel('escritura'), $sel('cedula'), Select::make('cee')->label(MarketSurvey::SELECTS['cee'][0])->options(MarketSurvey::SELECTS['cee'][1]),
            ])]),
            Tab::make('Propietarios y venta')->icon('heroicon-m-user-group')->schema([
                Text::make('Datos personales: no se envían a la IA ni salen en el documento del cliente.'),
                Group::make()->statePath('owners')->columns(2)->schema([
                    TextInput::make('titular_1_nombre')->label('Propietario/a 1')->maxLength(150), TextInput::make('titular_1_dni')->label('DNI/NIE')->maxLength(15),
                    TextInput::make('titular_2_nombre')->label('Propietario/a 2')->maxLength(150), TextInput::make('titular_2_dni')->label('DNI/NIE')->maxLength(15),
                ]),
                $survey([$text('motivo_venta'), $num('expectativa_precio_eur'), $text('proxima_cita'), $sel('vende_para_comprar'),
                    $text('que_compra')->visible(fn (Get $get): bool => $get('vende_para_comprar') === 'si')]),
            ]),
            Tab::make('Estudio financiero')->icon('heroicon-m-banknotes')->schema([
                Text::make('Datos personales: no se envían a la IA ni salen en el documento del cliente.'),
                Group::make()->statePath('finances')->columns(2)->schema([
                    ToggleButtons::make('contrato')->label('Contrato')->options(['indefinido' => 'Indefinido', 'temporal' => 'Temporal', 'autonomo' => 'Autónomo'])->inline(),
                    TextInput::make('antiguedad')->label('Tiempo en el puesto')->maxLength(100),
                    Textarea::make('sueldos')->label('Sueldo(s) y pagas')->rows(2)->maxLength(1000),
                    Textarea::make('creditos')->label('Créditos')->rows(2)->maxLength(1000),
                    TextInput::make('ahorros_eur')->label('Ahorros (€)')->numeric()->minValue(0),
                ]),
            ]),
            Tab::make('Testigos')->icon('heroicon-m-map-pin')->schema([
                Text::make('Inmuebles comparables de la zona (anuncios u operaciones cerradas) que la IA debe tener en cuenta. Los datos estadísticos de la zona se añaden solos.'),
                $survey([Repeater::make('testigos')->hiddenLabel()->columns(5)->defaultItems(0)->maxItems(12)->addActionLabel('Añadir testigo')->columnSpanFull()->schema([
                    TextInput::make('precio_eur')->label('Precio (€)')->numeric()->required()->minValue(1000),
                    TextInput::make('superficie_m2')->label('Superficie (m²)')->numeric()->required()->minValue(10),
                    Select::make('tipo_precio')->label('Tipo')->options(['oferta' => 'Anuncio (oferta)', 'cierre' => 'Operación cerrada'])->default('oferta')->required(),
                    TextInput::make('nota')->label('Ubicación y características')->maxLength(300)->columnSpan(2),
                ])]),
            ]),
            Tab::make('Valoración')->icon('heroicon-m-calculator')->schema(self::valuationFields()),
        ])]);
    }

    /**
     * Address with Google Places, the INE municipality and Catastro (search, choose the unit when there are several).
     *
     * @return list<\Filament\Schemas\Components\Component|\Filament\Forms\Components\Field>
     */
    public static function propertyFields(): array
    {
        return [
            Grid::make(3)->schema([
                ToggleButtons::make('operation')->label('Operación')->options(['venta' => 'Venta', 'alquiler' => 'Alquiler'])->default('venta')->inline()->required(),
            ]),
            Hidden::make('catastro'),
            Group::make()->statePath('property')->columns(6)->schema([
                Select::make('tipo')->label('Tipo')->options(MarketSurvey::TYPES)->default('piso')->required()->columnSpan(2),
                MunicipalityField::places(TextInput::make('direccion_confirmada')->label('Dirección (calle y número)')->required()->maxLength(200)->columnSpan(4),
                    ['cp' => 'codigo_postal', 'ine' => 'municipio_ine']),
                TextInput::make('codigo_postal')->label('Código postal')->length(5)->columnSpan(1),
                MunicipalityField::make('municipio_ine', 'municipio', 'codigo_postal', 'provincia')->label('Municipio (INE)')->required()->columnSpan(3),
                MunicipalityField::name('municipio', 'municipio_ine', 'codigo_postal'),
                Hidden::make('provincia'),
                TextInput::make('planta')->label('Planta')->maxLength(10)->columnSpan(1),
                TextInput::make('puerta')->label('Puerta')->maxLength(10)->columnSpan(1),
                TextInput::make('rc')->label('Referencia catastral')->maxLength(20)->columnSpan(4)
                    ->suffixAction(Action::make('buscar_catastro')->label('Buscar en Catastro')->icon('heroicon-m-magnifying-glass')
                        ->action(fn (Get $get, Set $set) => self::searchCatastro($get, $set))),
                Hidden::make('catastro_candidatos')->dehydrated(false),
                Radio::make('catastro_elegido')->label('Varios inmuebles en esa dirección: elige el que valoras')->dehydrated(false)->live()->columnSpanFull()
                    ->options(fn (Get $get): array => collect((array) $get('catastro_candidatos'))->mapWithKeys(fn (array $c): array => [$c['rc'] => trim(
                        ($c['planta'] ? 'Planta '.$c['planta'].' ' : '').($c['puerta'] ? 'puerta '.$c['puerta'].' ' : '').'· '.($c['uso'] ?? '').' · '
                        .(isset($c['superficie_construida_m2']) ? number_format((float) $c['superficie_construida_m2'], 0, ',', '.').' m² · ' : '').$c['rc'])])->all())
                    ->visible(fn (Get $get): bool => count((array) $get('catastro_candidatos')) > 1)
                    ->afterStateUpdated(function (?string $state, Get $get, Set $set): void {
                        $candidate = collect((array) $get('catastro_candidatos'))->firstWhere('rc', $state);
                        if ($candidate !== null) {
                            self::applyCatastro($candidate, $get, $set);
                        }
                    }),
                Text::make(fn (Get $get): HtmlString => new HtmlString(filled($get('../catastro.rc'))
                    ? '<span class="text-sm">Catastro: <strong>'.e((string) $get('../catastro.direccion')).'</strong> · '.e((string) ($get('../catastro.uso') ?? '')).' · '
                        .e(number_format((float) $get('../catastro.superficie_construida_m2'), 0, ',', '.')).' m² construidos con comunes · año '.e((string) ($get('../catastro.ano_construccion') ?? '—')).'</span>'
                    : '<span class="text-sm text-gray-500">Sin datos de Catastro todavía: escribe la dirección y pulsa la lupa de «Referencia catastral».</span>'))->columnSpanFull(),
            ]),
        ];
    }

    private static function searchCatastro(Get $get, Set $set): void
    {
        $address = trim((string) $get('direccion_confirmada').(filled($get('planta')) ? ' planta '.$get('planta') : '').(filled($get('puerta')) ? ' puerta '.$get('puerta') : ''));
        $catastro = app(Catastro::class);
        $answer = filled($get('rc')) && strlen((string) $get('rc')) === 20
            ? $catastro->byReference((string) $get('rc'))
            : $catastro->search($address, $get('municipio'), $get('provincia'), $get('municipio_ine'));
        $candidates = (array) ($answer['candidatos'] ?? []);
        $set('catastro_candidatos', $candidates);
        if (count($candidates) === 1) {
            self::applyCatastro($candidates[0], $get, $set);
            Notification::make()->title('Inmueble encontrado en Catastro')->body($candidates[0]['direccion'] ?? null)->success()->send();

            return;
        }
        Notification::make()->title(count($candidates) > 1 ? count($candidates).' inmuebles en esa dirección: elige el tuyo en la lista.' : ($answer['mensaje'] ?? 'No se ha encontrado en Catastro.'))
            ->{count($candidates) > 1 ? 'info' : 'warning'}()->send();
    }

    /** @param array<string, mixed> $candidate */
    private static function applyCatastro(array $candidate, Get $get, Set $set): void
    {
        if (($candidate['desglose'] ?? false) || ! isset($candidate['ano_construccion'])) {
            try {
                $candidate = app(Catastro::class)->detail((string) $candidate['rc']) ?? $candidate;
            } catch (CatastroUnavailable) {
                // keep the candidate: surfaces without the breakdown
            }
        }
        unset($candidate['fuente']);
        $set('../catastro', [...$candidate, 'consultado' => now()->toIso8601String()]);
        $set('rc', $candidate['rc']);
        foreach (['planta' => 'planta', 'puerta' => 'puerta', 'codigo_postal' => 'codigo_postal'] as $from => $to) {
            if (blank($get($to)) && filled($candidate[$from] ?? null)) {
                $set($to, $candidate[$from]);
            }
        }
        if (blank($get('municipio_ine')) && filled($candidate['municipio_ine'] ?? null)) {
            $set('municipio_ine', $candidate['municipio_ine']);
            $set('municipio', $candidate['municipio'] ?? null);
        }
        if (blank($get('../survey.ano_construccion')) && filled($candidate['ano_construccion'] ?? null)) {
            $set('../survey.ano_construccion', $candidate['ano_construccion']);
        }
    }

    /**
     * «Valoración» tab: the AI proposal (read only) and the auditor's figures (editable, statePath final).
     *
     * @return list<\Filament\Schemas\Components\Component>
     */
    public static function valuationFields(): array
    {
        $eur = fn ($v): string => blank($v) ? '—' : number_format((float) $v, 0, ',', '.').' €';

        return [
            Section::make('Valoración automática de partida')->collapsed()->schema([
                Text::make(fn (?MarketValuation $record): HtmlString => self::baselineHtml($record)),
            ]),
            Section::make('Propuesta de la IA')->collapsible()->schema([
                Text::make(fn (?MarketValuation $record): HtmlString => self::proposalHtml($record)),
            ]),
            Section::make('Valoración del auditor')->description('Parte de la propuesta de la IA: cambia lo que no sea correcto y fija el precio acorde a la oferta. Cada cambio queda registrado frente a lo que propuso la IA.')
                ->schema([Group::make()->statePath('final')->columns(3)->schema([
                    TextInput::make('eur_m2_base')->label('€/m² de partida')->numeric()->minValue(1)->live(onBlur: true),
                    TextInput::make('superficie_m2')->label('Superficie de cálculo (m²)')->numeric()->minValue(10)->live(onBlur: true),
                    Select::make('confianza')->label('Confianza')->options(['alta' => 'Alta', 'media' => 'Media', 'baja' => 'Baja']),
                    Repeater::make('ajustes')->label('Ajustes por característica')->columns(6)->defaultItems(0)->columnSpanFull()->live(onBlur: true)->addActionLabel('Añadir ajuste')->schema([
                        TextInput::make('caracteristica')->label('Característica')->required()->maxLength(80)->columnSpan(2),
                        TextInput::make('porcentaje')->label('%')->numeric()->minValue(-50)->maxValue(50)->live(onBlur: true),
                        TextInput::make('importe')->label('Importe fijo (€)')->numeric()->live(onBlur: true),
                        TextInput::make('justificacion')->label('Justificación')->maxLength(400)->columnSpan(2),
                    ]),
                    Text::make(fn (Get $get): HtmlString => new HtmlString('<span class="text-sm">Valor que resulta de la partida y los ajustes: <strong>'
                        .e($eur(self::computed((array) $get('ajustes'), (float) $get('eur_m2_base'), (float) $get('superficie_m2')))).'</strong> (orientativo; el precio final lo decides tú)</span>'))->columnSpanFull(),
                    TextInput::make('minimo')->label('Horquilla mínima (€)')->numeric()->minValue(1000),
                    TextInput::make('precio')->label('Precio final (€)')->numeric()->minValue(1000)->helperText('Obligatorio para cerrar y generar el documento.'),
                    TextInput::make('maximo')->label('Horquilla máxima (€)')->numeric()->minValue(1000),
                    Textarea::make('resumen')->label('Resumen para el cliente (sale en el documento)')->rows(4)->maxLength(1500)->columnSpanFull(),
                ])]),
            Section::make('Historial de cambios')->collapsed()->schema([
                Text::make(fn (?MarketValuation $record): HtmlString => self::changesHtml($record)),
            ]),
        ];
    }

    /** Partida × m² × (1 + Σ%) + fixed amounts, rounded to thousands; null without partida or surface. */
    public static function computed(array $adjustments, float $eurM2, float $m2): ?int
    {
        if ($eurM2 <= 0 || $m2 <= 0) {
            return null;
        }
        $start = $eurM2 * $m2;
        $sum = collect($adjustments)->sum(fn ($a): float => is_numeric($a['porcentaje'] ?? null) ? $start * (float) $a['porcentaje'] / 100 : (float) ($a['importe'] ?? 0));

        return (int) round($start + $sum, -3);
    }

    public static function proposalHtml(?MarketValuation $record): HtmlString
    {
        $p = (array) $record?->ai_proposal;
        if ($p === []) {
            return new HtmlString('<p class="text-sm">Todavía no hay propuesta. Completa el peritaje y pulsa «Pedir propuesta a la IA» (arriba).</p>');
        }
        $eur = fn ($v): string => number_format((float) $v, 0, ',', '.').' €';
        $rows = collect((array) ($p['ajustes'] ?? []))->map(fn (array $a): string => '<tr class="border-b"><td class="py-1 pr-3">'.e($a['caracteristica']).'</td><td class="py-1 pr-3 text-right">'
            .e(sprintf('%+.1f %%', (float) $a['porcentaje'])).'</td><td class="py-1 pr-3 text-right">'.e($eur($a['importe'])).'</td><td class="py-1">'.e($a['justificacion']).'</td></tr>')->implode('');
        $comparables = collect((array) ($p['comparables_usados'] ?? []))->map(fn (array $c): string => '<li>'.e($c['referencia'].' · '.number_format((float) $c['eur_m2'], 0, ',', '.').' €/m² · '.($c['nota'] ?? '').' — '.$c['motivo']).'</li>')->implode('');
        $warnings = collect((array) ($p['advertencias'] ?? []))->map(fn (string $w): string => '<li>'.e($w).'</li>')->implode('');

        return new HtmlString('<div class="text-sm space-y-2">'
            .'<p><span class="text-2xl font-bold">'.e($eur($p['valor_recomendado'])).'</span> · horquilla '.e($eur($p['horquilla']['min']).' – '.$eur($p['horquilla']['max']))
            .' · '.e(number_format((float) $p['eur_m2'], 0, ',', '.')).' €/m² · confianza <strong>'.e($p['confianza']).'</strong>'.(filled($p['confianza_motivo'] ?? null) ? ' ('.e($p['confianza_motivo']).')' : '').'</p>'
            .'<p>Partida: '.e(number_format((float) $p['eur_m2_partida'], 0, ',', '.')).' €/m² × '.e((string) $p['superficie_base_m2']).' m²</p>'
            .($rows !== '' ? '<table class="w-full"><thead><tr class="border-b text-left"><th>Característica</th><th class="text-right">%</th><th class="text-right">Importe</th><th>Justificación</th></tr></thead><tbody>'.$rows.'</tbody></table>' : '')
            .($comparables !== '' ? '<p><strong>Comparables usados</strong></p><ul class="list-disc ps-5">'.$comparables.'</ul>' : '<p>Sin comparables citados.</p>')
            .($warnings !== '' ? '<p><strong>Advertencias</strong></p><ul class="list-disc ps-5" style="color:#b45309">'.$warnings.'</ul>' : '')
            .'<p><em>'.e((string) $p['resumen']).'</em></p>'
            .'<p class="text-gray-500">Modelo '.e((string) $record->ai_model).' · '.e((string) $record->ai_at?->timezone('Europe/Madrid')->format('d/m/Y H:i')).'</p></div>');
    }

    public static function baselineHtml(?MarketValuation $record): HtmlString
    {
        $b = (array) $record?->baseline;
        $eur = fn ($v): string => number_format((float) $v, 0, ',', '.').' €';
        $origin = $record?->sourceRequest !== null ? 'Resultado de la valoración automática '.$record->sourceRequest->reference : 'Estimador de CLARTO con los datos de esta valoración';

        return new HtmlString(match ($b['estado'] ?? null) {
            'estimada' => '<p class="text-sm">'.e($origin).': <strong>'.e($eur($b['precio_central'])).'</strong> ('.e($eur($b['intervalo']['min'] ?? 0).' – '.$eur($b['intervalo']['max'] ?? 0))
                .') · '.e(number_format((float) ($b['eur_m2'] ?? 0), 0, ',', '.')).' €/m² · fiabilidad '.e((string) ($b['suficiencia'] ?? '—'))
                .(filled($b['calculo']['base_fuente'] ?? null) ? ' · referencia de zona: '.e($b['calculo']['base_eur_m2'].' €/m², '.$b['calculo']['base_fuente'].' ('.$b['calculo']['base_ambito'].', '.$b['calculo']['base_periodo'].')') : '').'</p>',
            null => '<p class="text-sm">Sin valoración automática todavía: se calcula al pedir la propuesta a la IA.</p>',
            default => '<p class="text-sm">'.e($origin).': sin cifra automática ('.e((string) ($b['motivo'] ?? $b['estado'])).'). La IA trabajará con el peritaje y los testigos.</p>',
        });
    }

    public static function changesHtml(?MarketValuation $record): HtmlString
    {
        $show = fn ($v): string => is_array($v) ? count($v).' ajustes' : (is_numeric($v) ? number_format((float) $v, 0, ',', '.') : mb_strimwidth((string) ($v ?? '—'), 0, 80, '…'));
        $rows = collect(array_reverse((array) $record?->historial))->map(fn (array $c): string => '<tr class="border-b"><td class="py-1 pr-3">'
            .e(\Illuminate\Support\Carbon::parse($c['fecha'])->timezone('Europe/Madrid')->format('d/m/Y H:i')).'</td><td class="py-1 pr-3">'.e((string) $c['usuario']).'</td><td class="py-1 pr-3">'
            .e((string) ($c['etiqueta'] ?? $c['campo'])).'</td><td class="py-1 pr-3">'.e($show($c['ia'])).'</td><td class="py-1 pr-3">'.e($show($c['antes'])).'</td><td class="py-1">'.e($show($c['despues'])).'</td></tr>')->implode('');

        return new HtmlString($rows === '' ? '<p class="text-sm">Sin cambios todavía.</p>'
            : '<table class="w-full text-sm"><thead><tr class="border-b text-left"><th>Fecha</th><th>Quién</th><th>Campo</th><th>Propuesta IA</th><th>Antes</th><th>Después</th></tr></thead><tbody>'.$rows.'</tbody></table>');
    }

    /**
     * «Pedir propuesta a la IA»: the agent with the saved survey; the result and the baseline are stored, and the auditor's
     * figures start from it when they are still empty (never overwritten).
     */
    public static function askAi(MarketValuation $record): void
    {
        abort_unless($record->canBeManagedBy(auth()->user()), 403);
        if (($missing = \App\Ai\AiClient::forReading()->missingConfiguration()) !== null) {
            Notification::make()->title('Falta configurar la IA')->body($missing.' Configúrala en «Proveedores externos».')->warning()->send();

            return;
        }
        try {
            // From an automatic request: its result as the client got it. From scratch: recomputed with the survey as it is now.
            if ($record->source_request_id === null || $record->baseline === null) {
                $record->baseline = MarketValuationAgent::baseline($record->subject());
            }
            $answer = (new MarketValuationAgent)->propose($record);
        } catch (\App\Ai\AiUnavailable $e) {
            Notification::make()->title('No se ha podido obtener la propuesta')->body($e->getMessage())->danger()->persistent()->send();

            return;
        }
        $record->forceFill([
            'ai_proposal' => $answer['proposal'], 'ai_model' => $answer['model'], 'ai_at' => now(),
            'status' => $record->status === 'cerrada' ? 'cerrada' : 'propuesta', 'auditor_id' => $record->auditor_id ?? auth()->id(),
        ]);
        if (blank($record->final['precio'] ?? null)) {
            $record->final = MarketValuation::finalFromProposal($answer['proposal']);
        }
        $record->save();
        Notification::make()->title('Propuesta de la IA: '.number_format((float) $answer['proposal']['valor_recomendado'], 0, ',', '.').' €')
            ->body('Revísala en la pestaña «Valoración» y ajusta lo que no sea correcto.')->success()->send();
    }

    /** «Cerrar y generar documento»: needs a coherent final price; the PDF is generated from the auditor's figures. */
    public static function closeError(MarketValuation $record): ?string
    {
        $f = (array) $record->final;
        $price = (float) ($f['precio'] ?? 0);
        $min = (float) ($f['minimo'] ?? 0);
        $max = (float) ($f['maximo'] ?? 0);

        return match (true) {
            $price <= 0 => 'Falta el precio final (pestaña «Valoración»).',
            $min <= 0 || $max <= 0 || $min > $price || $price > $max => 'La horquilla debe contener el precio final (mínimo ≤ precio ≤ máximo).',
            default => null,
        };
    }
}
