<?php

declare(strict_types=1);

namespace App\Filament;

use App\Filament\Intelligence\IntelligenceSection;
use App\Models\PropertyTerms;
use App\Support\PropertyDetails;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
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
            $sections[] = Section::make(PropertyDetails::groupLabel($group, app()->getLocale()))->columns(3)->schema(array_map(self::field(...), array_keys($keys)));
        }

        // Exact location, panel only: the catalog publishes it rounded (config catalogo.precision_ubicacion).
        $maps = fn (?Property $record): ?string => $record?->latitude !== null && $record->longitude !== null
            ? 'https://www.google.com/maps?q='.$record->latitude.','.$record->longitude : null;
        $sections[] = Section::make(__('catalogo.mapa'))->description(__('catalogo.mapa_ayuda'))->columns(3)->schema([
            TextInput::make('latitude')->label(__('catalogo.latitud'))->numeric()->minValue(-90)->maxValue(90)
                ->hintAction(Action::make('ver_mapa')->label(__('catalogo.ver_mapa'))->icon('heroicon-o-map-pin')->url($maps, shouldOpenInNewTab: true)->visible(fn (?Property $record): bool => $maps($record) !== null)),
            TextInput::make('longitude')->label(__('catalogo.longitud'))->numeric()->minValue(-180)->maxValue(180),
        ]);

        $sections[] = Section::make(__('propietarios.sections.mandate_terms'))->description(__('propietarios.mandate_terms_help'))
            ->schema([Group::make()->relationship('clartoTerms')
                ->mutateRelationshipDataBeforeCreateUsing(fn (array $data): array => $data + ['team_id' => Filament::getTenant()?->getKey()])
                ->columns(4)->schema(self::termsFields('../', building: true))]);
        $sections[] = DealClosingSection::section();   // «Cierre de la operación»: arras, escritura o contrato, precio final y honorarios
        $sections[] = IntelligenceSection::section();  // «Inteligencia»: valorar, estudio de mercado y análisis de inversión desde la ficha

        return Tab::make(__('catalogo.detalles'))->icon('heroicon-o-list-bullet')->schema($sections);
    }

    /**
     * Address of the module's «Ubicación» tab (hooked in PropertyResource): one line with Google Places, which fills the
     * postcode and the INE municipality; the municipality in the INE's standard form sets that tab's city and region
     * (the module's own selector only lists the panel's cities), creating the City under its province when missing.
     *
     * @return list<Field>
     */
    public static function location(): array
    {
        return [
            MunicipalityField::places(TextInput::make('address')->label(__('filament.property.fields.address'))->required()->maxLength(255)->columnSpanFull(),
                ['cp' => 'postal_code', 'ine' => 'city_ine']),
            MunicipalityField::city('city_id', 'postal_code', 'region_id')->columnSpanFull(),
        ];
    }

    /**
     * Cadastral reference, and «Renta del alquiler» or «Configuración acuerdo de venta» (property for sale) of the owner's
     * mandate (App\Models\PropertyTerms): here and in the owner file's «Añadir inmueble». The rent amounts asked depend on
     * the mode; the minimum cannot exceed the maximum. The sale commission amount is shown, never stored.
     * The reference carries the Catastro actions (App\Filament\CatastroActions); $root reaches the address from it.
     *
     * @param  bool  $building  the form has built area and year (the property file)
     * @return list<Field|Component>
     */
    public static function termsFields(string $root = '', bool $building = false): array
    {
        $sale = fn (Get $get): bool => (($d = $get($root.'deal_type')) instanceof \BackedEnum ? $d->value : $d) === 'sale';
        $mode = fn (Get $get): ?string => $sale($get) ? null : $get('rent_mode');
        $euros = fn (string $name, string $label, string $for): TextInput => TextInput::make($name)->label(__($label))->numeric()->minValue(0)->maxValue(99999999)->suffix('€')
            ->required(fn (Get $get): bool => $mode($get) === $for)->visible(fn (Get $get): bool => $mode($get) === $for);

        return [
            TextInput::make('cadastral_reference')->label(__('propietarios.fields.cadastral_reference'))->maxLength(30)->placeholder('9872023VH5797S0001WX')
                ->helperText(__('propietarios.cadastral_reference_help'))->hintActions(CatastroActions::actions($root, $building))
                ->dehydrateStateUsing(fn (?string $state): ?string => filled($state) ? PropertyTerms::normalizeCadastral($state) : null)
                ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                    if (filled($value) && ! PropertyTerms::isValidCadastral((string) $value)) {
                        $fail(__('propietarios.validation.cadastral_reference'));
                    }
                })->columnSpan(2),
            Select::make('rent_mode')->label(__('propietarios.fields.rent_mode'))->live()->visible(fn (Get $get): bool => ! $sale($get))
                ->options(array_combine(PropertyTerms::RENT_MODES, array_map(fn (string $m): string => __('propietarios.rent_modes.'.$m), PropertyTerms::RENT_MODES)))
                ->helperText(__('propietarios.rent_mode_help'))->columnSpan(2),
            $euros('rent_fixed', 'propietarios.fields.rent_fixed', 'fija')->live(onBlur: true),
            $euros('rent_min', 'propietarios.fields.rent_min', 'negociable')
                ->rule(fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                    if (is_numeric($value) && is_numeric($get('rent_max')) && (float) $value > (float) $get('rent_max')) {
                        $fail(__('propietarios.validation.rent_range'));
                    }
                }),
            $euros('rent_max', 'propietarios.fields.rent_max', 'negociable'),
            // Empty = one month of the fixed rent (shown as the placeholder); an amount only when this mandate differs.
            TextInput::make('rent_fee')->label(__('propietarios.fields.rent_fee'))->numeric()->minValue(0)->maxValue(99999999)->suffix('€')
                ->placeholder(fn (Get $get): string => $mode($get) === 'fija' && is_numeric($get('rent_fixed'))
                    ? __('propietarios.rent_fee_auto', ['amount' => number_format((float) $get('rent_fixed'), 2, ',', '.')]) : __('propietarios.rent_fee_month'))
                ->helperText(__('propietarios.rent_fee_help'))->visible(fn (Get $get): bool => ! $sale($get))->columnSpan(2),
            TextInput::make('expenses_included')->label(__('propietarios.fields.expenses_included'))->maxLength(500)->columnSpanFull()->visible(fn (Get $get): bool => ! $sale($get)),
            Fieldset::make(__('propietarios.sale_settings'))->columns(3)->columnSpanFull()->visible($sale)->schema([
                Select::make('sale_mandate')->label(__('propietarios.fields.sale_mandate'))->live()
                    ->options(array_combine(PropertyTerms::SALE_MANDATES, array_map(fn (string $m): string => __('propietarios.sale_mandates.'.$m), PropertyTerms::SALE_MANDATES))),
                TextInput::make('sale_months')->label(__('propietarios.fields.sale_months'))->helperText(__('propietarios.sale_months_help'))->integer()->minValue(0)->maxValue(60)->suffix(__('propietarios.months')),
                Select::make('sale_renewal')->label(__('propietarios.fields.sale_renewal'))
                    ->options(array_combine(PropertyTerms::SALE_RENEWALS, array_map(fn (string $r): string => __('propietarios.sale_renewals.'.$r), PropertyTerms::SALE_RENEWALS))),
                TextInput::make('sale_price')->label(__('propietarios.fields.sale_price'))->numeric()->minValue(0)->maxValue(9999999999)->suffix('€')->live(onBlur: true),
                TextInput::make('sale_commission_pct')->label(__('propietarios.fields.sale_commission_pct'))->numeric()->minValue(0)->maxValue(100)->suffix('%')->live(onBlur: true),
                TextInput::make('sale_penalty_pct')->label(__('propietarios.fields.sale_penalty_pct'))->helperText(__('propietarios.sale_penalty_help'))->numeric()->minValue(0)->maxValue(10)->suffix('%')->visible(fn (Get $get): bool => $get('sale_mandate') === 'exclusiva'),
                TextEntry::make('sale_commission_amount')->label(__('propietarios.fields.sale_commission_amount'))
                    ->state(fn (Get $get): string => is_numeric($get('sale_price')) && is_numeric($get('sale_commission_pct'))
                        ? number_format((float) $get('sale_price') * (float) $get('sale_commission_pct') / 100, 2, ',', '.').' €' : '—'),
            ]),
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
