<?php

declare(strict_types=1);

namespace App\Filament\Capture;

use App\Capture\CaptureAccess;
use App\Capture\Models\Service;
use App\Capture\Profiles;
use BackedEnum;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

/** «Perfiles de vendedores»: by what rules each advert is one or another, and which goes first when several fit. */
final class ProfilesPage extends Page
{
    use InCapture;
    use SavesSettings;

    private const GROUP = 'mensaje';

    private const NEEDS = [CaptureAccess::OPERATE, CaptureAccess::CONFIGURE];

    private const KEYS = ['perfiles', 'palabras_agencia', 'palabras_oposicion', 'anuncios_por_telefono', 'ia_clasificar'];

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-identification';

    protected static ?int $navigationSort = 12;

    protected static ?string $slug = 'perfiles';

    protected function fromSettings(array $values): array
    {
        return [...$values, 'perfiles' => collect(Profiles::ALL)->map(fn (array $default, string $key): array => Profiles::rules(self::settings(), $key))->all()];
    }

    protected function toSettings(array $data): array
    {
        $whole = fn (mixed $v): ?int => is_numeric($v) ? (int) $v : null;
        $data['perfiles'] = array_filter($data['perfiles'], is_array(...));   // the one that is never written to has nothing to fill in
        foreach ($data['perfiles'] as $key => $rules) {
            $data['perfiles'][$key] = [...Profiles::rules(self::settings(), $key), ...$rules];
            foreach (['prioridad', 'umbral', 'precio_min', 'precio_max', 'servicio_id'] as $number) {
                $data['perfiles'][$key][$number] = $whole($data['perfiles'][$key][$number]);
            }
        }

        return [...$data, 'anuncios_por_telefono' => (int) $data['anuncios_por_telefono']];
    }

    public function form(Schema $schema): Schema
    {
        $t = fn (string $key): string => __('captacion.reglas.'.$key);
        $sections = [];
        foreach (array_keys(Profiles::ALL) as $key) {
            $opposed = $key === Profiles::OPPOSED;
            $sections[] = Section::make(__('captacion.perfiles.'.$key))->description($t('que_es.'.$key))->compact()->collapsed()->columns(['default' => 1, 'sm' => 2])->statePath('perfiles.'.$key)->schema($opposed ? [] : array_values(array_filter([
                Toggle::make('activo')->label($t('activo'))->inline(false),
                TextInput::make('prioridad')->label($t('prioridad'))->helperText($t('prioridad_ayuda'))->integer()->minValue(1)->maxValue(20)->required(),
                array_key_exists('umbral', Profiles::ALL[$key]) ? TextInput::make('umbral')->label($t('umbral.'.$key))->integer()->minValue(0)->maxValue($key === 'bajada' ? 90 : 1000)->suffix($key === 'bajada' ? '%' : $t('dias'))->required() : null,
                TextInput::make('precio_min')->label($t('precio_min'))->integer()->minValue(0)->suffix('€'),
                TextInput::make('precio_max')->label($t('precio_max'))->integer()->minValue(0)->suffix('€'),
                Select::make('servicio_id')->label($t('servicio'))->options(fn (): array => Service::query()->where('team_id', self::team())->orderBy('nombre')->pluck('nombre', 'id')->all())->placeholder('—'),
                Toggle::make('revisar')->label($t('revisar'))->helperText($t('revisar_ayuda'))->inline(false),
                Toggle::make('seguimiento')->label($t('seguimiento'))->inline(false),
            ])));
        }

        return $schema->statePath('data')->disabled(self::locked())->columns(['default' => 1, 'lg' => 2])->components([
            ...$sections,
            Section::make($t('exclusiones'))->description($t('exclusiones_ayuda'))->compact()->columnSpanFull()->columns(['default' => 1, 'lg' => 2])->schema([
                TagsInput::make('palabras_oposicion')->label($t('palabras_oposicion'))->helperText($t('palabras_oposicion_ayuda'))->placeholder($t('palabra_nueva'))->required(),
                TagsInput::make('palabras_agencia')->label($t('palabras_agencia'))->helperText($t('palabras_agencia_ayuda'))->placeholder($t('palabra_nueva'))->required(),
                TextInput::make('anuncios_por_telefono')->label($t('anuncios_por_telefono'))->helperText($t('anuncios_por_telefono_ayuda'))->integer()->minValue(2)->maxValue(50)->required(),
                Toggle::make('ia_clasificar')->label($t('ia_clasificar'))->helperText($t('ia_clasificar_ayuda')),
            ]),
        ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([self::formBox()]);
    }
}
