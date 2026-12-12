<?php

declare(strict_types=1);

namespace App\Filament;

use App\Models\PropertyTerms;
use App\Support\PropertyDetails;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use App\Support\Places;
use Filament\Schemas\Components\Tabs\Tab;
use Liberu\RealEstate\Properties\Models\Property;

/**
 * «Detalles» tab of the property form, grouped as the website shows them (App\Support\PropertyDetails). Every field
 * is optional: an empty detail simply does not appear on the website.
 */
final class PropertyDetailsTab
{
    public static function tab(): Tab
    {
        $sections = [];
        foreach (PropertyDetails::GROUPS as $group => $keys) {
            $sections[] = Section::make(__('catalogo.grupo.'.$group))->columns(3)->schema(array_map(self::field(...), array_keys($keys)));
        }

        // Exact location, panel only: the catalog publishes it rounded (config catalogo.precision_ubicacion).
        $maps = fn (?Property $record): ?string => $record?->latitude !== null && $record->longitude !== null
            ? 'https://www.google.com/maps?q='.$record->latitude.','.$record->longitude : null;
        $sections[] = Section::make(__('catalogo.mapa'))->description(__('catalogo.mapa_ayuda'))->columns(3)->schema([
            // The municipality in the INE's standard form (the module's «Ubicación» tab only lists the panel's cities):
            // choosing one sets that tab's city and region, creating the City under its province when the panel lacks it.
            MunicipalityField::make('city_ine', null, 'postal_code')->label(__('propietarios.municipio_ine'))->helperText(__('propietarios.municipio_ine_inmueble_ayuda'))
                ->dehydrated(false)->columnSpanFull()
                ->afterStateHydrated(fn (Select $component, ?Property $record) => $component->state($record?->city?->ine_code))
                ->afterStateUpdated(function (?string $state, Get $get, Set $set): void {
                    if (filled($state) && ($city = Places::city(null, $get('postal_code'), ine: $state)) !== null) {
                        $set('city_id', $city->getKey());
                        $set('region_id', $city->region_id);
                    }
                }),
            TextInput::make('latitude')->label(__('catalogo.latitud'))->numeric()->minValue(-90)->maxValue(90)
                ->hintAction(Action::make('ver_mapa')->label(__('catalogo.ver_mapa'))->icon('heroicon-o-map-pin')->url($maps, shouldOpenInNewTab: true)->visible(fn (?Property $record): bool => $maps($record) !== null)),
            TextInput::make('longitude')->label(__('catalogo.longitud'))->numeric()->minValue(-180)->maxValue(180),
        ]);

        $sections[] = Section::make(__('propietarios.sections.mandate_terms'))->description(__('propietarios.mandate_terms_help'))
            ->schema([Group::make()->relationship('clartoTerms')
                ->mutateRelationshipDataBeforeCreateUsing(fn (array $data): array => $data + ['team_id' => Filament::getTenant()?->getKey()])
                ->columns(4)->schema(self::termsFields())]);

        return Tab::make(__('catalogo.detalles'))->icon('heroicon-o-list-bullet')->schema($sections);
    }

    /**
     * Cadastral reference and «Renta del alquiler» of the owner's mandate (App\Models\PropertyTerms): here and in the
     * owner file's «Añadir inmueble». The amounts asked depend on the mode; the minimum cannot exceed the maximum.
     *
     * @return list<Field>
     */
    public static function termsFields(): array
    {
        $mode = fn (Get $get): ?string => $get('rent_mode');
        $euros = fn (string $name, string $label, string $for): TextInput => TextInput::make($name)->label(__($label))->numeric()->minValue(0)->maxValue(99999999)->suffix('€')
            ->required(fn (Get $get): bool => $mode($get) === $for)->visible(fn (Get $get): bool => $mode($get) === $for);

        return [
            TextInput::make('cadastral_reference')->label(__('propietarios.fields.cadastral_reference'))->maxLength(30)->placeholder('9872023VH5797S0001WX')
                ->helperText(__('propietarios.cadastral_reference_help'))
                ->dehydrateStateUsing(fn (?string $state): ?string => filled($state) ? PropertyTerms::normalizeCadastral($state) : null)
                ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                    if (filled($value) && ! PropertyTerms::isValidCadastral((string) $value)) {
                        $fail(__('propietarios.validation.cadastral_reference'));
                    }
                })->columnSpan(2),
            Select::make('rent_mode')->label(__('propietarios.fields.rent_mode'))->live()
                ->options(array_combine(PropertyTerms::RENT_MODES, array_map(fn (string $m): string => __('propietarios.rent_modes.'.$m), PropertyTerms::RENT_MODES)))
                ->helperText(__('propietarios.rent_mode_help'))->columnSpan(2),
            $euros('rent_fixed', 'propietarios.fields.rent_fixed', 'fija'),
            $euros('rent_min', 'propietarios.fields.rent_min', 'negociable')
                ->rule(fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                    if (is_numeric($value) && is_numeric($get('rent_max')) && (float) $value > (float) $get('rent_max')) {
                        $fail(__('propietarios.validation.rent_range'));
                    }
                }),
            $euros('rent_max', 'propietarios.fields.rent_max', 'negociable'),
            TextInput::make('expenses_included')->label(__('propietarios.fields.expenses_included'))->maxLength(500)->columnSpanFull(),
        ];
    }

    private static function field(string $key): Field
    {
        [$kind, , $path] = PropertyDetails::all()[$key];
        $label = PropertyDetails::label($key);

        return match ($kind) {
            'one' => Select::make($path)->label($label)->options(PropertyDetails::options($key))->searchable($key === 'planta'),
            'many' => Select::make($path)->label($label)->options(PropertyDetails::options($key))->multiple(),
            'letter' => Select::make($path)->label($label)->options(array_combine(array_keys(PropertyDetails::LETTER_COLORS), array_keys(PropertyDetails::LETTER_COLORS))),
            'year' => TextInput::make($path)->label($label)->integer()->minValue(Property::EARLIEST_YEAR_BUILT)->maxValue(Property::latestYearBuilt()),
            'int' => TextInput::make($path)->label($label)->integer()->minValue(0)->maxValue(999),
            default => TextInput::make($path)->label($label)->numeric()->minValue(0)
                ->suffix(match ($kind) { 'm2' => 'm²', 'kwh' => 'kWh/m² año', 'eur_mes' => '€/mes', 'eur_anio' => '€/año', default => 'kg CO₂/m² año' }),
        };
    }
}
