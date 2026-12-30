<?php

declare(strict_types=1);

namespace App\Filament\Owners;

use App\Filament\Documents\ContractEditor;
use App\Owners\KeyHandover;
use App\Owners\OwnerDocuments;
use App\Owners\OwnerProfile;
use App\Signing\SigningFailed;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\Collection;
use Liberu\RealEstate\Parties\Models\Party;
use Liberu\RealEstate\Properties\Models\Property;

/** «Entrega de llaves» (owner file → Contratos): place, date and what the file lacks, then off to the owner for signature. */
final class KeyHandoverAction
{
    public static function make(): Action
    {
        return Action::make('key_handover')->label(__('propietarios.llaves.accion'))->icon('heroicon-m-key')->modalWidth('4xl')
            ->visible(fn (): bool => OwnerProfile::canAccess())
            ->disabled(fn (): bool => KeyHandover::template() === null)->tooltip(fn (): ?string => KeyHandover::template() === null ? __('propietarios.llaves.sin_plantilla') : null)
            ->modalHeading(__('propietarios.llaves.accion'))->modalDescription(__('propietarios.llaves.ayuda'))
            ->modalSubmitActionLabel(__('propietarios.llaves.enviar'))
            ->schema(function (Party $record): array {
                $properties = self::properties($record);
                $template = KeyHandover::template();
                $questions = $template ? KeyHandover::questions($template, $record, $properties->count() === 1 ? $properties->first() : null, auth()->user()?->name) : [];

                return [
                    // Only when the owner has more than one property: which one.
                    Select::make('property_id')->label(__('propietarios.cols.property'))->required()->live()->visible($properties->count() > 1)
                        ->options($properties->mapWithKeys(fn (Property $p): array => [$p->getKey() => $p->reference().' · '.$p->address])->all()),
                    ...collect($questions)->map(fn (array $q, string $key) => TextInput::make('values.'.$key)->label($q['label'])->required()->live(onBlur: true)->maxLength(500)->default($q['default']))->values()->all(),
                    ToggleButtons::make('channel')->label(__('propietarios.rgpd.enviar_por'))->inline()->required()
                        ->default(OwnerProfile::query()->where('party_id', $record->getKey())->value('preferred_channel') === 'email' ? 'email' : 'whatsapp')
                        ->options(['whatsapp' => 'WhatsApp', 'email' => __('E-mail')]),
                    ContractEditor::make('contrato')->label(__('plantillas.documento'))->helperText(__('plantillas.ayuda_contrato'))
                        ->contract($template, fn (Get $get): array => $template === null ? [] : OwnerDocuments::fill($template, $record, self::chosen($properties, $get('property_id')), (array) $get('values'))['values']),
                ];
            })
            ->action(function (array $data, Party $record, Action $action): void {
                $property = self::chosen(self::properties($record), $data['property_id'] ?? null);
                try {
                    [$request, $sent, $translation] = KeyHandover::send($record, $property, (array) ($data['values'] ?? []), (string) $data['channel'], (int) auth()->id(), $data['contrato'] ?? null);
                } catch (SigningFailed $e) {
                    Notification::make()->danger()->title(__('propietarios.rgpd.no_enviado'))->body($e->getMessage())->persistent()->send();
                    $action->halt();

                    return;
                }
                Notification::make()->success()->title($request->driver === 'simulado' ? __('propietarios.rgpd.enviado_simulado') : __('propietarios.llaves.enviado'))
                    ->body(trim(__('propietarios.llaves.en_contratos').' '.(! $sent && $request->driver !== 'simulado'
                        ? __('propietarios.rgpd.enviado_sin_mensaje', ['channel' => $data['channel'] === 'email' ? __('E-mail') : 'WhatsApp']) : '').' '.$translation))->send();
            });
    }

    /** @param Collection<int, Property> $properties */
    private static function chosen(Collection $properties, int|string|null $id): ?Property
    {
        return $properties->count() === 1 ? $properties->first() : $properties->firstWhere('id', (int) $id);
    }

    /** @return Collection<int, Property> */
    private static function properties(Party $owner): Collection
    {
        return Property::query()->whereIn('id', OwnerProfile::propertyIds($owner))->orderBy('id')->get();
    }
}
