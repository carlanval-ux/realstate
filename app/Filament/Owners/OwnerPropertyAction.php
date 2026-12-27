<?php

declare(strict_types=1);

namespace App\Filament\Owners;

use App\Filament\MunicipalityField;
use App\Filament\PropertyDetailsTab;
use App\Support\Places;
use App\Models\PropertyTerms;
use App\Owners\OwnerProfile;
use App\Support\StatusLabel;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Illuminate\Support\Facades\DB;
use Liberu\RealEstate\Instructions\Application\CreateInstruction;
use Liberu\RealEstate\Parties\Models\Party;
use Liberu\RealEstate\Properties\Application\CreateProperty;
use Liberu\RealEstate\Properties\Models\City;
use Liberu\RealEstate\Properties\Models\Property;
use Liberu\RealEstate\PropertiesFilament\Resources\PropertyResource;

/**
 * «Añadir inmueble» in the owner file's «Inmuebles» tab: the property (draft), its cadastral reference and rent (or the
 * «Configuración acuerdo de venta» of a property for sale), and
 * the mandate (Instruction, draft) that links it to the owner, so it shows in the owner's properties and in «Preparar
 * documento para firma».
 */
final class OwnerPropertyAction
{
    public static function make(): Action
    {
        return Action::make('add_property')->label(__('propietarios.add_property'))->icon('heroicon-m-plus')
            ->visible(fn (): bool => OwnerProfile::canAccess())
            ->modalHeading(__('propietarios.add_property'))->modalSubmitActionLabel(__('propietarios.add_property'))
            ->schema([
                Grid::make(4)->schema([
                    Select::make('property_type')->label(__('filament.property.fields.property_type'))->required()->default('apartment')->columnSpan(2)
                        ->options(fn (): array => collect(Property::TYPES)->mapWithKeys(fn (string $label, string $key): array => [$key => StatusLabel::propertyType($key, $label)])->all()),
                    Select::make('deal_type')->label(__('filament.property.fields.deal_type'))->required()->default('rent')->columnSpan(2)->live()
                        ->options(['rent' => __('filament.property.deal_types.rent'), 'sale' => __('filament.property.deal_types.sale')]),
                    MunicipalityField::places(TextInput::make('address')->label(__('propietarios.cols.address'))->required()->maxLength(255)->columnSpan(4)
                        ->placeholder(__('propietarios.add_property_address_example')), ['cp' => 'postal_code', 'ine' => 'city_ine']),
                    TextInput::make('postal_code')->label(__('propietarios.fields.postal_code'))->maxLength(5)
                        ->rule('regex:/^\d{5}$/')->validationMessages(['regex' => __('propietarios.validation.postal_code')]),
                    // Any municipality of the INE's list: the panel's City is found or created on save (Places::city).
                    MunicipalityField::make('city_ine', null, 'postal_code')->label(__('filament.property.fields.city_id'))->columnSpan(3),
                    ...PropertyDetailsTab::termsFields(),
                ]),
            ])
            ->action(function (array $data, Party $record): void {
                $property = self::create($record, $data, (int) auth()->id());
                $edit = rescue(fn () => PropertyResource::getUrl('edit', ['record' => $property]), null, false);
                Notification::make()->success()->title(__('propietarios.property_added', ['reference' => $property->reference()]))
                    ->actions($edit ? [Action::make('open')->label(__('propietarios.open_property'))->url($edit)] : [])->send();
            });
    }

    /**
     * The property, its terms and the mandate, in one transaction.
     *
     * @param  array<string, mixed>  $data
     */
    public static function create(Party $owner, array $data, int $actorId): Property
    {
        $teamId = $owner->team_id ?? Filament::getTenant()?->getKey();

        return DB::transaction(function () use ($owner, $data, $actorId, $teamId): Property {
            $city = filled($data['city_ine'] ?? null) ? Places::city(null, $data['postal_code'] ?? null, ine: (string) $data['city_ine'])
                : (filled($data['city_id'] ?? null) ? City::query()->find($data['city_id']) : null);
            $property = app(CreateProperty::class)->handle($teamId, $actorId, [
                'address' => $data['address'], 'postal_code' => $data['postal_code'] ?? null, 'city_id' => $city?->getKey(), 'region_id' => $city?->region_id,
                'property_type' => $data['property_type'] ?? 'apartment', 'deal_type' => $data['deal_type'] ?? 'rent', 'country' => 'ES',
            ]);
            PropertyTerms::query()->create(['property_id' => $property->getKey(), 'team_id' => $teamId]
                + array_intersect_key($data, array_flip(['cadastral_reference', 'rent_mode', 'rent_fixed', 'rent_min', 'rent_max', 'rent_fee', 'expenses_included',
                    'sale_mandate', 'sale_months', 'sale_renewal', 'sale_commission_pct', 'sale_price', 'sale_penalty_pct'])));
            $subject = __(($data['deal_type'] ?? 'rent') === 'rent' ? 'propietarios.mandate_subject_rent' : 'propietarios.mandate_subject_sale', ['reference' => $property->reference()]);
            app(CreateInstruction::class)->handle($teamId, $actorId, ['property_id' => $property->getKey(), 'party_id' => $owner->getKey(), 'subject' => $subject]);

            return $property;
        });
    }
}
