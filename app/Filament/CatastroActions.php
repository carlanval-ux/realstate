<?php

declare(strict_types=1);

namespace App\Filament;

use App\Valuations\Catastro;
use App\Valuations\CatastroUnavailable;
use App\Valuations\Municipalities;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\Str;

/**
 * Catastro inside the panel, on the cadastral reference of the property file and of the client file's «Añadir
 * inmueble» (PropertyDetailsTab::termsFields), as /alta's «Buscar mi referencia» does for owners:
 *
 *  - «Buscar referencia catastral»: address, postcode and INE municipality → the building's dwellings (staircase, floor,
 *    door, reference); the one chosen goes into the field.
 *  - «Traer datos del Catastro»: reference → Catastro's address, postcode, municipality and, in the property file, built
 *    area and year. What was empty is ticked; what already holds something else is only replaced when ticked.
 *
 * From the server (App\Valuations\Catastro, its cache and CATASTRO_URL, the VPS's Cloudflare relay). $root reaches the
 * address from the reference's container: '../' in the property file (the reference lives in the clartoTerms group).
 */
final class CatastroActions
{
    /** Catastro's street types, as a person writes them. */
    private const STREET_TYPES = ['CL' => 'Calle', 'AV' => 'Avenida', 'PZ' => 'Plaza', 'PS' => 'Paseo', 'CM' => 'Camino', 'RD' => 'Ronda', 'TR' => 'Travesía',
        'GV' => 'Gran Vía', 'UR' => 'Urbanización', 'PJ' => 'Pasaje', 'CR' => 'Carretera', 'PG' => 'Polígono', 'BO' => 'Barrio', 'PD' => 'Partida', 'PR' => 'Prolongación'];

    /** @return list<Action> */
    public static function actions(string $root = '', bool $building = false): array
    {
        return [self::find($root), self::fill($root, $building)];
    }

    public static function find(string $root = ''): Action
    {
        return Action::make('buscar_rc')->label(__('propietarios.catastro_panel.buscar'))->icon('heroicon-m-magnifying-glass')
            ->modalHeading(__('propietarios.catastro_panel.buscar'))->modalSubmitActionLabel(__('propietarios.catastro_panel.poner_rc'))->modalWidth('lg')
            ->beforeFormFilled(function (Action $action, Get $get) use ($root): void {
                $result = self::search($get, $root);
                if (! in_array($result['estado'], ['ok', 'varias'], true)) {
                    Notification::make()->warning()->title($result['mensaje'])->send();
                    $action->cancel();
                }
            })
            ->schema(fn (Get $get): array => [
                Select::make('rc')->label(__('propietarios.catastro_panel.vivienda'))->required()->searchable()
                    ->helperText(__('propietarios.catastro_panel.vivienda_ayuda'))
                    ->options(collect(self::search($get, $root)['candidatos'] ?? [])->mapWithKeys(fn (array $c): array => [(string) $c['rc'] => self::unit($c).' — '.$c['rc']])->all()),
            ])
            ->action(function (array $data, Set $set): void {
                $set('cadastral_reference', $data['rc']);
                Notification::make()->success()->title(__('propietarios.catastro_panel.rc_puesta', ['rc' => $data['rc']]))->send();
            });
    }

    public static function fill(string $root = '', bool $building = false): Action
    {
        $fields = fn (Get $get): array => self::fields($get, $root, $building);

        return Action::make('traer_catastro')->label(__('propietarios.catastro_panel.traer'))->icon('heroicon-m-arrow-down-tray')
            ->modalHeading(__('propietarios.catastro_panel.traer'))->modalSubmitActionLabel(__('propietarios.catastro_panel.poner_datos'))->modalWidth('2xl')
            ->beforeFormFilled(function (Action $action, Get $get) use ($root, $building): void {
                $found = self::dwelling($get('cadastral_reference'));
                if (is_string($found)) {
                    Notification::make()->warning()->title($found)->send();
                    $action->cancel();
                }
                if (self::fields($get, $root, $building) === []) {
                    Notification::make()->title(__('propietarios.catastro_panel.nada_nuevo'))->send();
                    $action->cancel();
                }
            })
            ->fillForm(fn (Get $get): array => ['campos' => array_keys(array_filter($fields($get), fn (array $f): bool => $f['empty']))])
            ->schema(fn (Get $get): array => array_values(array_filter([
                ($use = self::dwelling($get('cadastral_reference'))['uso'] ?? null) ? Text::make(__('propietarios.catastro_panel.uso', ['uso' => $use])) : null,
                CheckboxList::make('campos')->label(__('propietarios.catastro_panel.campos'))->helperText(__('propietarios.catastro_panel.campos_ayuda'))
                    ->options(array_map(fn (array $f): string => $f['label'], $fields($get))),
            ])))
            ->action(function (array $data, Get $get, Set $set) use ($root, $fields): void {
                $chosen = array_intersect_key($fields($get), array_flip((array) ($data['campos'] ?? [])));
                foreach ($chosen as $path => $f) {
                    // The INE municipality sets the property's city and region (MunicipalityField::city).
                    $set($root.$path, $f['value'], shouldCallUpdatedHooks: $path === 'city_ine');
                }
                Notification::make()->success()->title(trans_choice('propietarios.catastro_panel.datos_puestos', count($chosen), ['n' => count($chosen)]))->send();
            });
    }

    /** «Escalera 1 · Planta 1 · Puerta 2» (the address when the reference is the whole building). */
    public static function unit(array $candidate): string
    {
        return implode(' · ', array_filter(array_map(
            fn (string $part): ?string => filled($candidate[$part] ?? null) ? __('propietarios.formulario.buscar_rc.'.$part, ['v' => ltrim((string) $candidate[$part], '0') ?: '0']) : null,
            ['escalera', 'planta', 'puerta'],
        ))) ?: (string) ($candidate['direccion'] ?? '');
    }

    /** «CL SAN PEDRO 46, Esc 1, Pl 01, Pt 02» → «Calle San Pedro, 46, Escalera 1, Planta 1, Puerta 2». */
    public static function address(array $candidate): string
    {
        $words = explode(' ', trim(Str::before((string) $candidate['direccion'], ',')));
        $type = self::STREET_TYPES[$words[0] ?? ''] ?? null;
        $type !== null && array_shift($words);
        $number = $words !== [] && preg_match('/^\d+[A-Z]?$/', (string) end($words)) ? array_pop($words) : null;
        $name = preg_replace_callback('/\b(De|Del|La|Las|Los|El|Les|Els|Dels)\b/u', fn (array $m): string => mb_strtolower($m[1]), Str::title(mb_strtolower(implode(' ', $words))));
        $unit = self::unit($candidate) === (string) $candidate['direccion'] ? null : str_replace(' · ', ', ', self::unit($candidate));

        return implode(', ', array_filter([trim(($type ?? '').' '.Str::ucfirst((string) $name)), $number, $unit]));
    }

    /** @return array{estado: string, candidatos?: list<array<string, mixed>>, mensaje: string} */
    private static function search(Get $get, string $root): array
    {
        $address = trim((string) $get($root.'address'));
        $ine = (string) $get($root.'city_ine');
        if ($address === '' || Municipalities::name($ine) === null) {
            return ['estado' => 'falta', 'mensaje' => __('propietarios.catastro_panel.falta_direccion')];
        }
        $postcode = preg_match('/^\d{5}$/', (string) $get($root.'postal_code')) ? (string) $get($root.'postal_code') : null;
        $result = app(Catastro::class)->search($address, Municipalities::name($ine), $postcode, $ine);

        return ['mensaje' => self::problem($result)] + $result;
    }

    /** @return array<string, mixed>|string the dwelling of a 20-character reference, or why there is none */
    private static function dwelling(mixed $rc): array|string
    {
        $rc = Str::upper((string) preg_replace('/\s+/', '', (string) $rc));
        if (strlen($rc) !== 20) {
            return __('propietarios.catastro_panel.falta_rc');
        }
        try {
            return app(Catastro::class)->detail($rc) ?? __('clarto.valoraciones.catastro.rc_no_encontrada');
        } catch (CatastroUnavailable) {
            return __('propietarios.catastro_panel.no_disponible');
        }
    }

    /**
     * What Catastro has for the form's fields: path (relative to $root) => label «Dirección: actual → Catastro», value,
     * and whether the form had it empty. Fields already holding Catastro's value are left out.
     *
     * @return array<string, array{label: string, value: mixed, empty: bool}>
     */
    private static function fields(Get $get, string $root, bool $building): array
    {
        $found = self::dwelling($get('cadastral_reference'));
        if (is_string($found)) {
            return [];
        }
        $values = array_filter([
            'address' => self::address($found),
            'postal_code' => $found['codigo_postal'] ?? null,
            'city_ine' => $found['municipio_ine'] ?? null,
            'area_sqft' => $building ? $found['superficie_construida_m2'] ?? null : null,
            'year_built' => $building ? $found['ano_construccion'] ?? null : null,
        ], fn (mixed $v): bool => filled($v));
        $show = fn (string $path, mixed $value): string => match (true) {
            blank($value) => __('proveedores.vacio'),
            $path === 'city_ine' => (string) (Municipalities::name((string) $value) ?? $value),
            $path === 'area_sqft' => rtrim(rtrim(number_format((float) $value, 2, ',', '.'), '0'), ',').' m²',
            default => (string) $value,
        };

        $out = [];
        foreach ($values as $path => $value) {
            $current = $get($root.$path);
            if ((string) $current === (string) $value || ($path === 'area_sqft' && is_numeric($current) && (float) $current === (float) $value)) {
                continue;
            }
            $out[$path] = ['label' => __('propietarios.catastro_panel.campo.'.$path).': '.$show($path, $current).' → '.$show($path, $value), 'value' => $value, 'empty' => blank($current)];
        }

        return $out;
    }

    /** @param array<string, mixed> $result */
    private static function problem(array $result): string
    {
        return match (true) {
            in_array($result['estado'], ['ok', 'varias'], true) => '',
            $result['estado'] === 'catastro_no_disponible' => __('propietarios.catastro_panel.no_disponible'),
            ($result['motivo'] ?? null) === 'catastro_foral' => __('propietarios.catastro_panel.foral'),
            default => (string) ($result['mensaje'] ?? __('propietarios.catastro_panel.no_encontrada')),
        };
    }
}
