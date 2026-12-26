<?php

declare(strict_types=1);

namespace App\Filament\Capture;

use App\Capture\CaptureAccess;
use App\Casafari\Models\Area;
use App\Casafari\Models\Zone;
use App\Casafari\PrivateSellers;
use App\Casafari\Territory;
use App\Filament\Casafari\ZonesPage;
use BackedEnum;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;

/**
 * «Zonas y frecuencias»: which commercial areas are worked and at what hours people are written to. CASAFARI's searches
 * are only shown: they are changed in their own screen, the one that says what they cost.
 */
final class AreasPage extends Page
{
    use InCapture;
    use SavesSettings;

    private const GROUP = 'mensaje';

    private const NEEDS = [CaptureAccess::OPERATE, CaptureAccess::CONFIGURE];

    private const KEYS = ['zonas', 'dias', 'ventanas', 'seguimiento_dias', 'limite_diario'];

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-map-pin';

    protected static ?int $navigationSort = 13;

    protected static ?string $slug = 'zonas';

    protected function toSettings(array $data): array
    {
        return ['zonas' => array_values(array_intersect(self::numbers($data['zonas'] ?? []), array_keys(self::areas()))), 'dias' => self::numbers($data['dias']), 'ventanas' => self::windows($data['ventanas']),
            'seguimiento_dias' => (int) $data['seguimiento_dias'], 'limite_diario' => (int) $data['limite_diario']];
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->disabled(self::locked())->columns(['default' => 1, 'xl' => 3])->components([
            Section::make(__('captacion.zonas.comerciales'))->description(__('captacion.zonas.comerciales_ayuda'))->compact()->schema([
                CheckboxList::make('zonas')->label(__('captacion.campos.zonas'))->options(fn (): array => self::areas())->helperText(__('captacion.zonas.ninguna_es_todas'))->columns(['default' => 1, 'sm' => 2, 'xl' => 1]),
            ]),
            Section::make(__('captacion.zonas.horario'))->description(__('captacion.zonas.horario_ayuda'))->compact()->columnSpan(['xl' => 2])->columns(['default' => 1, 'md' => 2])->schema([
                self::daysField()->columnSpanFull(), self::hoursField()->columnSpanFull(),
                TextInput::make('limite_diario')->label(__('captacion.campos.limite_diario'))->helperText(__('captacion.campos.limite_ayuda'))->integer()->minValue(1)->maxValue(200)->required(),
                TextInput::make('seguimiento_dias')->label(__('captacion.campos.seguimiento_dias'))->helperText(__('captacion.zonas.seguimiento_ayuda'))->integer()->minValue(1)->maxValue(30)->required(),
            ]),
        ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            self::formBox(),
            Section::make(__('captacion.zonas.busquedas'))->description(__('captacion.zonas.busquedas_ayuda'))->compact()->collapsible()->schema([Html::make(fn (): View => view('captacion::busquedas', ['zones' => self::searches(), 'areas' => self::coverage(), 'link' => ZonesPage::canAccess() ? ZonesPage::getUrl(['vista' => 'busquedas']) : null]))]),
        ]);
    }

    /** @return Collection<int, array{nombre: string, diaria: bool, dias: string, proxima: string}> */
    private static function searches(): Collection
    {
        return Zone::query()->where('team_id', self::team())->orderByDesc('diaria')->orderBy('nombre')->get()->toBase()->map(fn (Zone $zone): array => ['nombre' => $zone->nombre, 'diaria' => (bool) $zone->diaria,
            'dias' => collect((array) $zone->dias)->map(fn ($day): string => mb_strtolower(mb_substr(self::weekdays()[(int) $day] ?? '', 0, 3)))->implode(', '), 'proxima' => $zone->diaria ? self::moment(PrivateSellers::nextRun($zone)) : '—']);
    }

    /** @return Collection<int, array{nombre: string, activa: bool, n: int, total: int}> how many towns of each area a programmed search brings */
    private static function coverage(): Collection
    {
        $on = Zone::query()->where('team_id', self::team())->where('diaria', true)->get();

        return Area::query()->where('team_id', self::team())->orderByDesc('activa')->orderBy('id')->get()->toBase()->map(fn (Area $area): array => ['nombre' => $area->nombre, 'activa' => $area->activa, 'total' => count($area->municipios),
            'n' => count(array_filter($area->municipios, fn (string $ine): bool => $on->contains(fn (Zone $zone): bool => Territory::covers($zone, $ine) === true)))]);
    }
}
