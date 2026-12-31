<?php

declare(strict_types=1);

namespace App\Filament\Owners;

use App\Filament\Communications\CommunicationsUi;
use App\Filament\Documents\ContractEditor;
use App\Owners\OwnerIntake;
use App\Owners\OwnerIntakes;
use App\Owners\OwnerProfile;
use App\Signing\FormTemplate;
use App\Signing\SigningFailed;
use App\Signing\TemplateEditor;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\Str;
use Liberu\RealEstate\Parties\Models\Party;
use Liberu\RealEstate\Properties\Models\Property;

/**
 * «Enviar formulario al propietario» (owner file, at the top and in Inmuebles): a personal link (OwnerIntake, DAYS days, single use)
 * sent by WhatsApp or e-mail with the panel's own channels, where the owner fills in their data and those of the
 * property and accepts the privacy policy. {enlace} in the text is replaced by the link only when it is sent.
 */
final class OwnerIntakeAction
{
    public static function make(): Action
    {
        return Action::make('send_owner_form')->label(__('propietarios.formulario.accion'))->icon('heroicon-m-clipboard-document-list')->modalWidth('4xl')
            ->visible(fn (): bool => OwnerProfile::canAccess())
            ->modalHeading(__('propietarios.formulario.accion'))->modalDescription(__('propietarios.formulario.accion_ayuda', ['days' => OwnerIntake::DAYS]))
            ->modalSubmitActionLabel(__('propietarios.formulario.accion_enviar'))
            ->fillForm(fn (Party $record): array => ['operation' => 'alquiler', 'channel' => 'whatsapp', 'to' => CommunicationsUi::defaultTo($record, 'whatsapp'),
                ...self::texts($record, 'alquiler'), 'key' => (string) Str::uuid()])
            ->schema(fn (Party $record): array => [
                ToggleButtons::make('operation')->label(__('propietarios.formulario.venta.operacion'))->inline()->live()->required()
                    ->options(__('propietarios.formulario.venta.operaciones'))->helperText(__('propietarios.formulario.venta.operacion_ayuda'))
                    ->afterStateUpdated(function (?string $state, Set $set) use ($record): void {
                        foreach (self::texts($record, $state ?? 'alquiler') as $field => $text) {
                            $set($field, $text);
                        }
                    }),
                Select::make('property_id')->label(__('propietarios.cols.property'))->placeholder(__('propietarios.formulario.inmueble_nuevo'))
                    ->options(Property::query()->whereIn('id', OwnerProfile::propertyIds($record))->get()->mapWithKeys(fn (Property $p): array => [$p->getKey() => $p->reference().' · '.$p->address])->all()),
                ToggleButtons::make('channel')->hiddenLabel()->inline()->live()->required()
                    ->options(['whatsapp' => 'WhatsApp', 'email' => __('E-mail')])
                    ->afterStateUpdated(fn (?string $state, Set $set) => $set('to', CommunicationsUi::defaultTo($record, $state ?? 'whatsapp'))),
                TextInput::make('to')->label(fn (Get $get): string => $get('channel') === 'email' ? __('E-mail') : __('Recipient'))->required(),
                TextInput::make('subject')->label(__('Subject'))->maxLength(200)
                    ->visible(fn (Get $get): bool => $get('channel') === 'email')->required(fn (Get $get): bool => $get('channel') === 'email'),
                Textarea::make('body')->label(__('Message'))->required()->rows(6)->maxLength(3000)->helperText(__('propietarios.formulario.mensaje_ayuda')),
                TextInput::make('key')->hidden(),
                self::contract(fn (): ?FormTemplate => self::rental($record)),
            ])
            ->action(function (array $data, Party $record, Action $action): void {
                if (! self::send($record, $data, (int) auth()->id())) {
                    $action->halt();
                }
            });
    }

    /**
     * The rental contract that goes out to be signed when the owner sends the form, to be read and changed before that. What
     * it depends on is yet to be told by the owner, so it is shown with the name of each field. A sale has none here.
     *
     * @param  Closure(): ?FormTemplate  $form
     */
    public static function contract(Closure $form): ContractEditor
    {
        return ContractEditor::make('contrato')->label(__('plantillas.contrato_alquiler'))->helperText(__('plantillas.ayuda_alquiler'))
            ->visible(fn (Get $get): bool => $get('operation') === 'alquiler')
            ->contract($form);
    }

    /** The rental contract that owner would sign. */
    private static function rental(Party $owner): ?FormTemplate
    {
        return OwnerIntakes::template(OwnerProfile::query()->where('party_id', $owner->getKey())->value('person_type') ?? 'fisica');
    }

    /** @return array{subject: string, body: string} the default message of a rental or a sale link */
    private static function texts(Party $owner, string $operation): array
    {
        $k = 'propietarios.formulario.'.($operation === 'venta' ? 'venta.' : '');

        return ['subject' => __($k.'asunto'), 'body' => __($k.'mensaje', ['name' => Str::before((string) $owner->name, ' ')])];
    }

    /** Issues the link and sends it; a link whose message could not be sent is revoked at once. */
    public static function send(Party $owner, array $data, int $userId): bool
    {
        $property = filled($data['property_id'] ?? null) ? Property::query()->whereIn('id', OwnerProfile::propertyIds($owner))->find($data['property_id']) : null;
        $operation = (string) ($data['operation'] ?? 'alquiler');
        $template = $operation === 'alquiler' ? self::rental($owner) : null;
        try {
            $own = $template === null ? null : TemplateEditor::own($template, $data['contrato'] ?? null, $userId);
        } catch (SigningFailed $e) {
            Notification::make()->danger()->title($e->getMessage())->persistent()->send();

            return false;
        }
        [$intake, $url] = OwnerIntake::issue($owner, $property, $userId, $data['channel'], sentTo: $data['to'], operation: $operation);
        $intake->forceFill(['contract_text' => $own])->save();
        $body = (string) $data['body'];
        $body = str_contains($body, '{enlace}') ? str_replace('{enlace}', $url, $body) : rtrim($body)."\n\n".$url;
        $sent = CommunicationsUi::deliver($owner, ['to' => $data['to'], 'body' => $body, 'subject' => $data['subject'] ?? null, 'key' => $data['key'] ?? (string) Str::uuid()], $data['channel']);
        if (! $sent) {
            $intake->forceFill(['revoked_at' => now()])->save();
        }

        return $sent;
    }
}
