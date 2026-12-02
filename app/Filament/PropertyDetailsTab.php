<?php

declare(strict_types=1);

namespace App\Filament;

use App\Support\PropertyDetails;
use Filament\Actions\Action;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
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
            TextInput::make('latitude')->label(__('catalogo.latitud'))->numeric()->minValue(-90)->maxValue(90)
                ->hintAction(Action::make('ver_mapa')->label(__('catalogo.ver_mapa'))->icon('heroicon-o-map-pin')->url($maps, shouldOpenInNewTab: true)->visible(fn (?Property $record): bool => $maps($record) !== null)),
            TextInput::make('longitude')->label(__('catalogo.longitud'))->numeric()->minValue(-180)->maxValue(180),
        ]);

        return Tab::make(__('catalogo.detalles'))->icon('heroicon-o-list-bullet')->schema($sections);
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
