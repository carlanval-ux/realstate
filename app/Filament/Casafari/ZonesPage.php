<?php

declare(strict_types=1);

namespace App\Filament\Casafari;

use App\Casafari\Casafari;
use App\Casafari\DailyReport;
use App\Casafari\Models\Zone;
use App\Casafari\PrivateSellers;
use App\Casafari\Spending;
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
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** «CASAFARI › Zonas»: where private sellers are looked for, how often and who is told. Administrators only: it spends. */
final class ZonesPage extends Page implements HasTable
{
    use InCasafariMenu;
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-map-pin';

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
        return $schema->components([$this->missingKey(), EmbeddedTable::make()]);
    }

    protected function getHeaderActions(): array
    {
        $t = fn (string $key): string => __('casafari.zonas.'.$key);

        return [
            Action::make('ciudades')->label($t('elegir'))->icon('heroicon-m-map-pin')->modalDescription($t('elegir_ayuda'))
                ->fillForm(fn (): array => ['ciudades' => self::zones()->whereNotNull('ine')->pluck('ine')->all(), 'dias_atras' => 7])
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
                    self::zones()->whereNotNull('ine')->whereNotIn('ine', $chosen)->delete();
                    foreach (array_diff($chosen, $known) as $ine) {
                        Zone::query()->create(['team_id' => Filament::getTenant()?->getKey(), 'ine' => $ine, 'nombre' => $wide[$ine] ?? Municipalities::name($ine), 'operacion' => $data['operacion'] ?? null, 'dias_atras' => $data['dias_atras']]);
                    }
                    Notification::make()->success()->title($t('guardadas'))->send();
                }),
            Action::make('avisos')->label($t('avisos'))->icon('heroicon-m-bell-alert')->color('gray')->modalDescription($t('avisos_ayuda'))
                ->fillForm(fn (): array => ['personas' => DailyReport::recipients(Filament::getTenant()?->getKey())->modelKeys()])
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
                }),        ];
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
        $tokens = $on->sum(fn (Zone $zone): int => PrivateSellers::monthlyTokens(PrivateSellers::volume($zone), $zone->dias));

        return $on->isEmpty() ? __('casafari.zonas.ninguna_encendida') : trans_choice('casafari.zonas.total', $on->count(), ['n' => $on->count(), 'precio' => Spending::price($tokens, $tokens)]);
    }

    public function table(Table $table): Table
    {
        $t = fn (string $key): string => __('casafari.zonas.'.$key);
        $zone = fn (Zone $record): array => ['zona_id' => $record->getKey()];

        return $table
            ->description(fn (): string => $t('ayuda').' '.self::total().' '.__('casafari.zonas.avisan', ['personas' => DailyReport::recipients(Filament::getTenant()?->getKey())->pluck('name')->implode(', ')]))
            ->query(fn (): Builder => self::zones())
            ->columns([
                TextColumn::make('nombre')->label($t('lugar'))->wrap()
                    ->description(fn (Zone $record): string => $record->operacion ? __('casafari.operaciones.'.$record->operacion) : $t('venta_y_alquiler')),
                TextColumn::make('diaria')->label($t('diaria'))->badge()->formatStateUsing(fn (bool $state, Zone $record): string => $state ? self::frequency($record) : $t('apagada'))->color(fn (bool $state): string => $state ? 'success' : 'gray'),
                TextColumn::make('volumen')->label($t('volumen'))->state(fn (Zone $record): ?string => ($v = PrivateSellers::volume($record)) === null ? null : number_format($v, 1, ',', '.'))->placeholder($t('sin_medir')),
                TextColumn::make('coste')->label($t('coste_mes'))->state(function (Zone $record) use ($t): string {
                    $tokens = PrivateSellers::monthlyTokens($volume = PrivateSellers::volume($record), $record->dias);

                    return ($volume === null ? $t('desde').' ' : '').Spending::price($tokens, $tokens);
                })->description(fn (Zone $record): ?string => $record->diaria ? null : __('casafari.zonas.si_semanal', ['frecuencia' => self::frequency($record), 'euros' => Spending::euros(PrivateSellers::monthlyTokens(PrivateSellers::volume($record), [1]))]))->wrap(),
                TextColumn::make('buscado_en')->label($t('ultima'))->dateTime('d/m/Y H:i', 'Europe/Madrid')->placeholder('—')
                    ->description(fn (Zone $record): ?string => $record->ultimo_resultado)->wrap(),
            ])
            ->recordActions([
                $this->paidAction('buscar', 'particulares', [], $zone)->label($t('buscar'))->icon('heroicon-m-magnifying-glass'),
                $this->paidAction('encender', 'diaria', [
                    ToggleButtons::make('dias')->label($t('dias'))->helperText($t('dias_ayuda'))->multiple()->inline()->live()->required()
                        ->options(self::weekdays())->default(fn (?Zone $record): array => $record->dias ?? [1, 2, 3, 4, 5]),
                ], $zone)->label(fn (Zone $record): string => $t($record->diaria ? 'cambiar' : 'encender'))->icon('heroicon-m-calendar-days'),
                Action::make('apagar')->label($t('apagar'))->icon('heroicon-m-pause')->color('gray')->visible(fn (Zone $record): bool => $record->diaria)
                    ->action(fn (Zone $record) => $record->forceFill(['diaria' => false])->save()),
                ActionGroup::make([
                    Action::make('lugar')->label($t('a_mano'))->icon('heroicon-m-map-pin')->color('gray')->visible(fn (Zone $record): bool => self::mayRun() && $record->location_id === null)
                        ->schema([$this->placeField()])
                        ->action(fn (Zone $record, array $data) => $record->forceFill(['location_id' => (int) $data['location_id']])->save()),
                    Action::make('quitar')->label($t('quitar'))->icon('heroicon-m-trash')->color('danger')->requiresConfirmation()->modalDescription($t('quitar_ayuda'))
                        ->action(fn (Zone $record) => $record->delete()),
                ]),
            ])
            ->paginated(false)
            ->emptyStateHeading($t('vacio'))->emptyStateDescription($t('elegir_ayuda'));
    }
}
