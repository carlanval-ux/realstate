<?php

declare(strict_types=1);

namespace App\Filament\Casafari;

use App\Casafari\Answer;
use App\Casafari\Casafari;
use App\Casafari\CasafariException;
use App\Casafari\Tools;
use App\Filament\MunicipalityField;
use App\Models\User;
use App\Valuations\InHouseEstimator;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\Facades\Http;

/** The form of any of CASAFARI's tools, from its definition: what matters first, the rest folded. */
final class ToolForm
{
    /** Filled in by the panel: the country, the language, the page… */
    private const HIDDEN = ['country', 'country_code', 'lang', 'cursor', 'offset', 'alias', 'media_type', 'filename', 'check', 'pins_only', 'stated_only', 'own_stores_away_m'];

    private const LONG = ['brief', 'question', 'change', 'meaning', 'about'];

    /** The order inside a place: what anybody can write, first. */
    private const EASIEST = ['location_ids', 'circle', 'target_point', 'distance', 'address', 'cadastral_reference', 'coordinates'];

    /** @return list<Component> */
    public static function fields(string $key): array
    {
        $tool = Tools::get($key);
        $schema = $tool['schema'];
        $required = $schema['required'] ?? [];
        $shown = array_values(array_unique([...$tool['first'], ...array_values(array_diff($required, self::HIDDEN))]));
        $build = fn (string $field): Component => self::component($field, $field, $schema['properties'][$field], in_array($field, $required, true));
        $more = array_values(array_diff(array_keys($schema['properties']), $shown, self::HIDDEN));

        return [
            Section::make()->compact()->columns(['default' => 1, 'sm' => 2])->schema([
                ...(in_array('lat', $shown, true) ? [self::finder('direccion_punto', 'lat', 'lon')] : []),
                ...array_map($build, array_values(array_diff($shown, self::HIDDEN))),
            ]),
            ...($more === [] ? [] : [Section::make(__('casafari_api.mas'))->compact()->collapsed()->columns(['default' => 1, 'sm' => 2])->schema(array_map($build, $more))]),
        ];
    }

    /**
     * What the form starts with: what is asked for nearly always, and what came written in the link.
     *
     * @param  array<string, mixed>  $written
     * @return array<string, mixed>
     */
    public static function start(string $key, array $written, ?User $user): array
    {
        $usual = [
            'business_type' => 'sale', 'operation' => 'sale', 'type_group' => 'apartment', 'data_point' => 'avg_price_psqm', 'date_interval' => 'month',
            'date_range' => ['min' => now()->subYear()->startOfMonth()->toDateString(), 'max' => now()->toDateString()], 'since' => now()->subMonth()->toDateString(),
            'comparables_count' => 10, 'comparables_types' => ['apartment', 'studio', 'duplex', 'penthouse'], 'type' => 'flat', 'expand' => ['listings', 'history'], 'operations' => ['delta_pct', 'mean', 'min', 'max'],
            'agent' => ['first_name' => str((string) $user?->name)->before(' ')->toString(), 'last_name' => str((string) $user?->name)->after(' ')->toString(), 'email' => $user?->email],
            'company' => ['name' => 'CLARTO Solutions'], 'language' => 'es', 'brand_color' => '#108474',
        ];
        $known = Tools::get($key)['schema']['properties'];
        $start = [];
        foreach ($known as $field => $node) {
            $start[$field] = $usual[$field] ?? $node['default'] ?? null;
            if (isset($node['enum']) && ! in_array($start[$field], $node['enum'], true)) {
                $start[$field] = $node['default'] ?? null;
            }
        }
        if (isset($known['segment'])) {
            $start['segment'] = array_intersect_key($usual, $known['segment']['properties']);
        }

        return array_replace(array_filter($start, fn (mixed $v): bool => $v !== null), array_intersect_key($written, $known));
    }

    /** @param array<string, mixed> $node */
    private static function component(string $path, string $name, array $node, bool $required): Component
    {
        // CASAFARI wants metres in some tools and kilometres in others, under the same name.
        $label = $name === 'distance' ? __('casafari_api.distancia_'.(($node['maximum'] ?? 0) > 50 ? 'm' : 'km')) : Answer::label($name);
        if ($name === 'content_base64') {
            return FileUpload::make($path)->label($label)->disk('local')->directory(Tools::FILES)->visibility('private')->maxSize(10240)->required()->columnSpanFull()
                ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png', 'image/webp', 'image/heic', 'text/plain', 'application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/vnd.openxmlformats-officedocument.presentationml.presentation']);
        }
        if (in_array($name, ['location_id', 'location_ids'], true)) {
            return self::place($path, $node['type'] === 'array')->label(__('casafari_api.campos.'.$name))->required($required)->columnSpanFull();
        }
        if (Tools::isPoints($node) || ($node['type'] === 'array' && Tools::isPoints($node['items']))) {
            return Textarea::make($path)->label($label)->helperText(__('casafari_api.puntos_ayuda'))->rows(3)->required($required)->columnSpanFull();
        }
        if ($node['type'] === 'object') {
            return self::group($path, $name, $label, $node, $required);
        }
        if ($node['type'] === 'array') {
            $items = $node['items'];

            return match (true) {
                isset($items['enum']) => Select::make($path)->label($label)->multiple()->options(self::options($items['enum']))->maxItems($node['maxItems'] ?? null)->required($required),
                $items['type'] === 'object' => Repeater::make($path)->label($label)->defaultItems(0)->columns(2)->columnSpanFull()->required($required)
                    ->schema(array_map(fn (string $f): Component => self::component($f, $f, $items['properties'][$f], in_array($f, $items['required'] ?? [], true)), array_keys($items['properties']))),
                // CASAFARI does not list the values of «types» in every tool: they are the same.
                $name === 'types' => Select::make($path)->label($label)->multiple()->options(self::options(Tools::get('compartir_comision')['schema']['properties']['types']['items']['enum']))->required($required),
                default => TagsInput::make($path)->label($label)->helperText(__('casafari_api.varios_ayuda'))->required($required),
            };
        }
        if (isset($node['enum'])) {
            return Select::make($path)->label($label)->options(self::options($node['enum']))->required($required)->native();
        }
        if ($node['type'] === 'boolean') {
            return Select::make($path)->label($label)->options([1 => __('casafari_api.si'), 0 => __('casafari_api.no')])->placeholder(__('casafari_api.igual'))->native()
                ->formatStateUsing(fn (mixed $state): ?int => $state === null || $state === '' ? null : (int) filter_var($state, FILTER_VALIDATE_BOOLEAN));
        }
        if (in_array($node['type'], ['integer', 'number'], true)) {
            return TextInput::make($path)->label($label)->numeric()->step($node['type'] === 'integer' ? 1 : 'any')->minValue($node['minimum'] ?? null)->maxValue($node['maximum'] ?? null)->required($required);
        }

        return match (true) {
            (bool) ($node['date'] ?? false) => DatePicker::make($path)->label($label)->required($required),
            $name === 'brand_color' => ColorPicker::make($path)->label($label),
            in_array($name, self::LONG, true) => Textarea::make($path)->label($label)->rows(4)->maxLength($node['maxLength'] ?? 4000)->required($required)->columnSpanFull(),
            $name === 'email' => TextInput::make($path)->label($label)->email()->required($required),
            $name === 'address' => MunicipalityField::places(TextInput::make($path)->label($label)->maxLength(300)->required($required)->columnSpanFull(), ['line' => true]),
            default => TextInput::make($path)->label($label)->maxLength($node['maxLength'] ?? 500)->required($required)->columnSpan($name === 'url' ? 'full' : 1),
        };
    }

    /**
     * The parts of a field, in a frame. What is only a wrapper for CASAFARI («punto › coordenadas») gets none: frames
     * inside frames leave no room to write.
     *
     * @param  array<string, mixed>  $node
     */
    private static function group(string $path, string $name, string $label, array $node, bool $required): Component
    {
        $names = array_keys(array_diff_key($node['properties'], array_flip(self::HIDDEN)));
        $names = [...array_intersect(self::EASIEST, $names), ...array_diff($names, self::EASIEST)];
        $fields = array_map(fn (string $f): Component => self::component($path.'.'.$f, $f, $node['properties'][$f], $required && in_array($f, $node['required'] ?? [], true)), array_values($names));
        if (in_array('latitude', $names, true) && ! str_ends_with($path, 'target_point.coordinates')) {   // there the address has its own field
            array_unshift($fields, self::finder($path.'.direccion_punto', $path.'.latitude', $path.'.longitude'));
        }
        foreach (['circle' => 'solo_una', 'address' => 'solo_un_punto'] as $field => $note) {
            if (in_array($field, $names, true)) {
                array_unshift($fields, Text::make(__('casafari_api.'.$note))->columnSpanFull());
            }
        }
        $columns = ['default' => 1, 'sm' => 2];
        $wide = count($fields) > 2 || array_filter($node['properties'], fn (array $inner): bool => in_array($inner['type'], ['object', 'array'], true)) !== [];

        return in_array($name, ['target_point', 'coordinates', 'cadastral_reference'], true)
            ? Grid::make($columns)->schema($fields)->columnSpanFull()
            : Fieldset::make($label)->columns($columns)->schema($fields)->columnSpan($wide ? 'full' : 1);
    }

    /**
     * @param  list<string|int>  $values
     * @return array<string|int, string>
     */
    private static function options(array $values): array
    {
        return collect($values)->mapWithKeys(fn (string|int $v): array => [$v => Answer::word((string) $v)])->all();
    }

    /** Where the question wants a point of the map: an address is easier to write. The State's map finds it (free). */
    private static function finder(string $path, string $lat, string $lon): TextInput
    {
        return MunicipalityField::places(TextInput::make($path)->label(__('casafari_api.direccion_punto'))->helperText(fn (Get $get): string => $get($path.'_hallada') ?: __('casafari_api.direccion_punto_ayuda'))->maxLength(300)->columnSpanFull(), ['line' => true])
            ->live(onBlur: true)->afterStateUpdated(function (?string $state, Set $set) use ($path, $lat, $lon): void {
                $found = filled($state) ? self::point($state) : null;
                $set($lat, $found['lat'] ?? null);
                $set($lon, $found['lon'] ?? null);
                $set($path.'_hallada', filled($state) ? ($found !== null ? __('casafari_api.direccion_hallada', ['direccion' => $found['nombre']]) : __('casafari_api.direccion_no_hallada')) : null);
            });
    }

    /**
     * CartoCiudad (Instituto Geográfico Nacional) answers something for nearly anything: only a street number or a street
     * in the town that was written counts. It does not understand a postcode in the middle nor «Sagunt/Sagunto».
     *
     * @return array{lat: float, lon: float, nombre: string}|null
     */
    private static function point(string $address): ?array
    {
        $words = trim((string) preg_replace(['/\b\d{5}\b/', '#[^\s,/]+/#u', '/\s+/'], ['', '', ' '], $address));
        $found = rescue(fn (): mixed => Http::connectTimeout(3)->timeout(8)->acceptJson()->get('https://www.cartociudad.es/geocoder/api/geocoder/find', ['q' => $words])->json(), null, false);
        $written = InHouseEstimator::placeKey($address);
        $towns = array_filter(array_map(InHouseEstimator::placeKey(...), explode('/', (string) ($found['muni'] ?? ''))));
        $inTown = array_filter($towns, fn (string $town): bool => str_contains($written, $town)) !== [];

        return $inTown && in_array($found['type'] ?? null, ['portal', 'callejero'], true) && is_numeric($found['lat'] ?? null) && is_numeric($found['lng'] ?? null)
            ? ['lat' => (float) $found['lat'], 'lon' => (float) $found['lng'], 'nombre' => implode(', ', array_filter([mb_convert_case((string) ($found['address'] ?? ''), MB_CASE_TITLE), $found['portalNumber'] ?? null, $found['poblacion'] ?? null]))] : null;
    }

    /** A place of CASAFARI's, looked for by name (free). */
    public static function place(string $path, bool $several = false): Select
    {
        return Select::make($path)->helperText(__('casafari.zonas.lugar_ayuda'))->multiple($several)->searchable()->searchDebounce(900)
            ->getSearchResultsUsing(function (string $search): array {
                try {
                    return Casafari::places($search);
                } catch (CasafariException $e) {
                    Notification::make()->danger()->title($e->getMessage())->persistent()->send();

                    return [];
                }
            })
            ->getOptionLabelUsing(fn (mixed $value): ?string => Casafari::placeName($value))
            ->getOptionLabelsUsing(fn (array $values): array => collect($values)->mapWithKeys(fn (mixed $v): array => [$v => Casafari::placeName($v) ?? '#'.$v])->all());
    }
}
