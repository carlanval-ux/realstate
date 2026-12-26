<?php

declare(strict_types=1);

namespace App\Filament\Casafari;

use App\Casafari\Casafari;
use App\Casafari\DailyReport;
use App\Casafari\Models\Area;
use App\Casafari\Models\Call;
use App\Casafari\Models\Feed;
use App\Casafari\Models\Lead;
use App\Casafari\Models\Zone;
use App\Casafari\PrivateSellers;
use App\Casafari\Spending;
use App\Casafari\Territory;
use App\Intelligence\IntelligenceAccess;
use App\Owners\SpanishIds;
use App\Valuations\Municipalities;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\Livewire;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\View as SchemaView;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * «CASAFARI › Captación automática»: what is asked of CASAFARI and is paid for (searches and alerts), apart from CLARTO's
 * own commercial areas, which cost nothing. Administrators only: it spends.
 */
final class ZonesPage extends Page implements HasTable
{
    use InCasafariMenu;
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-map';

    protected static ?int $navigationSort = 30;

    protected static ?string $slug = 'inteligencia/casafari/zonas';

    public static function getNavigationLabel(): string
    {
        return __('casafari.zonas.menu');
    }

    public function getTitle(): string
    {
        return __('casafari.zonas.titulo');
    }

    public static function canAccess(): bool
    {
        return self::may(IntelligenceAccess::RADAR) && Casafari::mayRun(auth()->user(), Filament::getTenant()?->getKey());
    }

    public function content(Schema $schema): Schema
    {
        $t = fn (string $key): string => __('casafari_captacion.pestanas.'.$key);
        $on = self::zones()->where('diaria', true)->count();
        $feeds = Feed::query()->where('team_id', Filament::getTenant()?->getKey())->whereNotNull('feed_id')->count();

        return $schema->gap(false)->components([
            $this->missingKey()->extraAttributes(['style' => 'margin-bottom: 1.5rem']),
            // Before the tabs: otherwise the table draws the windows inside its own tab, and from the others they are not seen.
            SchemaView::make('filament-actions::components.modals'),
            Tabs::make('captacion')->persistTabInQueryString('vista')->tabs([
                Tab::make($t('resumen'))->id('resumen')->icon('heroicon-m-map')->schema([Html::make(fn (): View => view('casafari::captacion', self::summary()))]),
                Tab::make($t('busquedas'))->id('busquedas')->icon('heroicon-m-magnifying-glass')->badge($on ?: null)->schema([EmbeddedTable::make()]),
                Tab::make($t('zonas'))->id('zonas')->icon('heroicon-m-map-pin')->schema([Livewire::make(AreasTable::class)->key('clarto-casafari-areas')]),
                Tab::make($t('alertas'))->id('alertas')->icon('heroicon-m-bell-alert')->badge($feeds ?: null)->schema([Livewire::make(AlertsTable::class)->key('clarto-casafari-alertas')]),
            ]),
        ]);
    }

    public function mount(): void
    {
        Area::createDefaults((int) Filament::getTenant()?->getKey());
    }

    /**
     * What the first tab says: figures, each town's state for the map and each area's coverage.
     *
     * @return array{cards: list<array{0: string, 1: string, 2: string}>, towns: array<string, array{estado: string, texto: string}>, areas: list<array<string, mixed>>}
     */
    private static function summary(): array
    {
        $t = fn (string $key, array $r = []): string => __('casafari_captacion.resumen.'.$key, $r);
        $team = Filament::getTenant()?->getKey();
        $all = self::zones()->get();
        $on = $all->where('diaria', true);
        $next = $on->map(PrivateSellers::nextRun(...))->filter()->min();
        $month = Spending::start('mensual')->utc();
        $leads = fn (): Builder => Lead::query()->where('team_id', $team)->where('created_at', '>=', $month);
        $calls = Call::query()->where('team_id', $team)->where('created_at', '>=', $month);
        $balance = Spending::balance();
        $limit = Spending::limit();
        $number = fn (int $n): string => number_format($n, 0, ',', '.');
        $perTown = $leads()->whereNull('duplicado_de')->whereNotNull('ine')->selectRaw('ine, count(*) as n')->groupBy('ine')->pluck('n', 'ine');

        $towns = $areas = [];
        foreach (Area::query()->where('team_id', $team)->orderByDesc('activa')->orderBy('id')->get() as $area) {
            $covered = 0;
            foreach ($area->municipios as $ine) {
                $covered += ($auto = $on->contains(fn (Zone $zone): bool => Territory::covers($zone, $ine) === true)) ? 1 : 0;
                $state = match (true) {
                    $auto => 'auto',
                    $all->contains(fn (Zone $zone): bool => Territory::covers($zone, $ine) === true) => 'parada',
                    $area->activa => 'sin',
                    default => 'futura',
                };
                $towns[$ine] ??= ['estado' => $state, 'texto' => implode(' · ', [Municipalities::name($ine) ?? $ine, $area->nombre, $t('leyenda.'.$state), trans_choice('casafari_captacion.resumen.anuncios', (int) ($perTown[$ine] ?? 0), ['n' => (int) ($perTown[$ine] ?? 0)])])];
            }
            $areas[] = ['nombre' => $area->nombre, 'activa' => $area->activa, 'cubiertos' => $covered, 'total' => count($area->municipios), 'anuncios' => $number((int) $perTown->only($area->municipios)->sum())];
        }
        $repeated = (int) (clone $calls)->sum('repetidos');

        return ['towns' => $towns, 'areas' => $areas, 'cards' => [
            [$t('automatizacion'), $on->isEmpty() ? $t('apagada') : $t('programadas', ['n' => $on->count()]), $next ? $t('proxima', ['fecha' => $next->translatedFormat('l j, H:i')]) : $t('sin_proxima')],
            [$t('ultima'), $all->max('buscado_en')?->copy()->timezone('Europe/Madrid')->format('d/m, H:i') ?? '—', $t('ultima_nota')],
            [$t('nuevos'), $number($leads()->whereNull('duplicado_de')->count()), $t('repetidos', ['n' => $number($repeated)])],
            [$t('gasto'), Spending::euros(Spending::spent('mensual')), $limit > 0 ? $t('tope', ['tope' => Spending::euros($limit)]) : $t('sin_tope')],
            [$t('previsto'), self::range($on->all()), $t('previsto_nota')],
            [$t('saldo'), isset($balance['quedan']) ? $t('tokens', ['n' => $number($balance['quedan'])]) : '—', $balance === null ? __('casafari.consumo.sin_respuesta') : __('casafari.consumo.plan', ['plan' => $balance['plan']])],
        ]];
    }

    /**
     * «33,60 €», or «36,96–53,76 €» while some have not been measured.
     *
     * @param  array<int, Zone>  $zones
     */
    private static function range(array $zones): string
    {
        $each = array_map(PrivateSellers::monthlyRange(...), $zones);
        [$low, $high] = [array_sum(array_column($each, 0)), array_sum(array_column($each, 1))];

        return $low === $high ? Spending::euros($low) : rtrim(Spending::euros($low), ' €').'–'.Spending::euros($high);
    }

    protected function getHeaderActions(): array
    {
        $t = fn (string $key): string => __('casafari.zonas.'.$key);

        return [
            $this->paidAction('corredor', 'corredor', [Text::make(fn (): string => collect(PrivateSellers::corridor((int) Filament::getTenant()?->getKey()))->map(fn (Zone $zone): string => $zone->nombre.': '.mb_strtolower(self::frequency($zone)))->implode(' · '))])
                ->label(__('casafari_captacion.corredor.boton'))->icon('heroicon-m-play')
                ->visible(fn (): bool => self::mayRun() && self::zones()->where('diaria', true)->whereIn('ine', array_map(strval(...), array_keys(Territory::CORRIDOR)))->count() < count(Territory::CORRIDOR)),
            Action::make('ciudades')->label($t('elegir'))->icon('heroicon-m-map-pin')->modalDescription($t('elegir_ayuda'))
                ->fillForm(fn (): array => ['ciudades' => self::zones()->whereNotNull('ine')->pluck('ine')->all(), 'operacion' => 'sale', 'dias_atras' => 7])
                ->schema([
                    Select::make('ciudades')->label($t('ciudades'))->multiple()->searchable()->options(self::towns()),
                    Select::make('operacion')->label($t('operacion_nuevas'))->placeholder($t('venta_y_alquiler'))
                        ->options(['sale' => __('casafari.operaciones.sale'), 'rent' => __('casafari.operaciones.rent')]),
                    TextInput::make('dias_atras')->label($t('dias_atras'))->integer()->minValue(1)->maxValue(89)->required(),
                ])
                ->action(function (array $data) use ($t): void {
                    $chosen = array_map(strval(...), $data['ciudades'] ?? []);
                    $known = self::zones()->whereNotNull('ine')->pluck('ine')->all();
                    $wide = self::towns()[__('casafari.zonas.provincias')] + self::towns()[__('casafari.zonas.comarcas')];
                    self::zones()->whereNotNull('ine')->whereNotIn('ine', $chosen)->whereKeyNot(Feed::placesInUse(Filament::getTenant()?->getKey()))->delete();
                    foreach (array_diff($chosen, $known) as $ine) {
                        Zone::query()->create(['team_id' => Filament::getTenant()?->getKey(), 'ine' => $ine, 'nombre' => $wide[$ine] ?? Municipalities::name($ine), 'operacion' => $data['operacion'] ?? null, 'dias_atras' => $data['dias_atras']]);
                    }
                    Notification::make()->success()->title($t('guardadas'))->send();
                }),
            Action::make('avisos')->label($t('avisos'))->icon('heroicon-m-bell-alert')->color('gray')->modalDescription($t('avisos_ayuda'))
                ->fillForm(fn (): array => ['personas' => DailyReport::recipients(Filament::getTenant()?->getKey(), andAreas: false)->modelKeys()])
                ->schema([
                    Select::make('personas')->label($t('personas'))->multiple()->searchable()->required()
                        ->options(fn (): array => DailyReport::candidates(Filament::getTenant()?->getKey())),
                ])
                ->action(function (array $data) use ($t): void {
                    $team = Filament::getTenant()?->getKey();
                    DB::transaction(function () use ($data, $team): void {
                        DB::table('clarto_casafari_recipients')->where('team_id', $team)->delete();
                        DB::table('clarto_casafari_recipients')->insert(array_map(fn (mixed $id): array => ['team_id' => $team, 'user_id' => (int) $id], array_values($data['personas'])));
                    });
                    Notification::make()->success()->title($t('avisos_guardados'))->send();
                }),
            Action::make('pausar')->label(__('casafari_captacion.pausar.boton'))->icon('heroicon-m-pause')->color('gray')->requiresConfirmation()->modalDescription(__('casafari_captacion.pausar.ayuda'))
                ->visible(fn (): bool => self::zones()->where('diaria', true)->exists())
                ->action(function (): void {
                    self::zones()->update(['diaria' => false]);
                    Notification::make()->success()->title(__('casafari_captacion.pausar.hecho'))->send();
                }),
        ];
    }

    /** @return Builder<Zone> */
    private static function zones(): Builder
    {
        return Zone::query()->where('team_id', Filament::getTenant()?->getKey());
    }

    /**
     * What is offered: the provinces, comarcas and municipalities of the Comunitat Valenciana, for now (owner, 24/12/2026).
     *
     * @return array<string, array<int|string, string>> group => INE code, or ours for a comarca => name
     */
    private static function towns(): array
    {
        $provinces = ['46', '12', '03'];
        $towns = [__('casafari.zonas.provincias') => array_combine($provinces, array_map(fn (string $p): string => __('casafari.zonas.provincia', ['nombre' => SpanishIds::PROVINCES[$p]]), $provinces)),
            __('casafari.zonas.comarcas') => array_map(fn (array $comarca): string => __('casafari.zonas.comarca', ['nombre' => $comarca[1]]), PrivateSellers::COMARCAS)];
        foreach (Municipalities::ine() as $ine => $name) {
            $province = substr((string) $ine, 0, 2);
            if (in_array($province, $provinces, true)) {
                $towns[SpanishIds::PROVINCES[$province]][(string) $ine] = $name;
            }
        }

        return $towns;
    }

    /** «Cada día laborable», «Una vez por semana: lunes» or «lunes, jueves». */
    private static function frequency(Zone $zone): string
    {
        $days = implode(', ', array_intersect_key(self::weekdays(), array_flip($zone->dias)));

        return match (count($zone->dias)) {
            5 => __('casafari.zonas.cada_dia'),
            1 => __('casafari.zonas.semanal', ['dia' => $days]),
            default => $days,
        };
    }

    /** @return array<int, string> */
    private static function weekdays(): array
    {
        return array_map(fn (int $day): string => Carbon::parse('2027-01-03')->addDays($day)->translatedFormat('l'), array_combine(range(1, 5), range(1, 5)));
    }

    /** What the towns turned on cost together. */
    private static function total(): string
    {
        $on = self::zones()->where('diaria', true)->get();

        return $on->isEmpty() ? __('casafari.zonas.ninguna_encendida') : trans_choice('casafari.zonas.total', $on->count(), ['n' => $on->count(), 'precio' => self::range($on->all())]);
    }

    public function table(Table $table): Table
    {
        $t = fn (string $key): string => __('casafari.zonas.'.$key);
        $zone = fn (Zone $record): array => ['zona_id' => $record->getKey()];
        $monthly = fn (Zone $record): Builder => Call::query()->where('zone_id', $record->getKey())->where('created_at', '>=', Spending::start('mensual')->utc());

        return $table->stackedOnMobile()
            ->description(fn (): string => $t('ayuda').' '.self::total().' '.__('casafari.zonas.avisan', ['personas' => DailyReport::recipients(Filament::getTenant()?->getKey())->pluck('name')->implode(', ')]))
            ->query(fn (): Builder => self::zones())
            ->columns([
                TextColumn::make('nombre')->label($t('lugar'))->wrap()
                    ->description(fn (Zone $record): string => $record->operacion ? __('casafari.operaciones.'.$record->operacion) : $t('venta_y_alquiler')),
                TextColumn::make('diaria')->label($t('diaria'))->badge()->formatStateUsing(fn (bool $state, Zone $record): string => $state ? self::frequency($record) : $t('apagada'))->color(fn (bool $state): string => $state ? 'success' : 'gray')
                    ->description(fn (Zone $record): ?string => ($next = PrivateSellers::nextRun($record)) ? __('casafari_captacion.resumen.proxima', ['fecha' => $next->translatedFormat('l j, H:i')]) : null)->wrap(),
                TextColumn::make('volumen')->label($t('volumen'))->wrapHeader()->state(fn (Zone $record): ?string => ($v = PrivateSellers::volume($record)) === null ? null : number_format($v, 1, ',', '.'))->placeholder($t('sin_medir')),
                TextColumn::make('coste')->label($t('coste_mes'))->wrapHeader()->state(function (Zone $record) use ($t): string {
                    $known = PrivateSellers::volume($record) !== null || Territory::estimate((string) $record->ine)[0] !== null;

                    return ($known ? '' : $t('desde').' ').self::range([$record]);
                })->description(fn (Zone $record): ?string => match (true) {
                    PrivateSellers::volume($record) === null && Territory::estimate((string) $record->ine)[0] !== null => __('casafari_captacion.estimado'),
                    $record->diaria => null,
                    default => __('casafari.zonas.si_semanal', ['frecuencia' => self::frequency($record), 'euros' => Spending::euros(PrivateSellers::monthlyTokens(PrivateSellers::volume($record), [1]))]),
                })->wrap(),
                TextColumn::make('gastado')->label(__('casafari_captacion.este_mes'))->state(fn (Zone $record): string => Spending::euros((int) $monthly($record)->sum('tokens')))
                    ->description(fn (Zone $record): string => __('casafari_captacion.balance_mes', ['nuevos' => (int) $monthly($record)->sum('nuevos'), 'repetidos' => (int) $monthly($record)->sum('repetidos')]))->wrap(),
                TextColumn::make('buscado_en')->label($t('ultima'))->wrapHeader()->dateTime('d/m, H:i', 'Europe/Madrid')->placeholder('—')
                    ->description(fn (Zone $record): ?string => $record->ultimo_resultado)->wrap(),
            ])
            ->recordActions([
                $this->paidAction('buscar', 'particulares', [], $zone)->label($t('buscar'))->icon('heroicon-m-magnifying-glass'),
                $this->paidAction('encender', 'diaria', [
                    ToggleButtons::make('dias')->label($t('dias'))->helperText($t('dias_ayuda'))->multiple()->inline()->live()->required()
                        ->options(self::weekdays())->default(fn (?Zone $record): array => $record->dias ?? [1, 2, 3, 4, 5]),
                ], $zone)->label(fn (Zone $record): string => $t($record->diaria ? 'cambiar' : 'encender'))->icon('heroicon-m-calendar-days'),
                ActionGroup::make([
                    Action::make('apagar')->label($t('apagar'))->icon('heroicon-m-pause')->color('gray')->visible(fn (Zone $record): bool => $record->diaria)
                        ->action(fn (Zone $record) => $record->forceFill(['diaria' => false])->save()),
                    Action::make('lugar')->label($t('a_mano'))->icon('heroicon-m-map-pin')->color('gray')->visible(fn (Zone $record): bool => self::mayRun() && $record->location_id === null)
                        ->schema([$this->placeField()])
                        ->action(fn (Zone $record, array $data) => $record->forceFill(['location_id' => (int) $data['location_id']])->save()),
                    Action::make('quitar')->label($t('quitar'))->icon('heroicon-m-trash')->color('danger')->requiresConfirmation()->modalDescription($t('quitar_ayuda'))
                        ->disabled(fn (Zone $record): bool => in_array($record->getKey(), Feed::placesInUse($record->team_id), true))
                        ->tooltip(fn (Action $action): ?string => $action->isDisabled() ? __('casafari_captacion.alertas.en_uso') : null)
                        ->action(fn (Zone $record) => $record->delete()),
                ]),
            ])
            ->paginated(false)
            ->emptyStateHeading($t('vacio'))->emptyStateDescription($t('elegir_ayuda'));
    }
}
