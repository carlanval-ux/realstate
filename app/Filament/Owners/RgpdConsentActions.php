<?php

declare(strict_types=1);

namespace App\Filament\Owners;

use App\Documents\RecordDocument;
use App\Owners\OwnerProfile;
use App\Owners\RgpdConsentDocument;
use App\Signing\SigningFailed;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Text;
use Illuminate\Support\Carbon;
use Illuminate\Support\HtmlString;
use Liberu\RealEstate\Parties\Models\Party;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * «Consentimientos (RGPD)» of the owner file: generate the consent document (then print it or send it for
 * signature) and upload the paper-signed copy. See RgpdConsentDocument.
 */
final class RgpdConsentActions
{
    /** @return list<Action> */
    public static function make(): array
    {
        return [self::generate(), self::upload()];
    }

    private static function generate(): Action
    {
        return Action::make('rgpd_generate')->label(__('propietarios.rgpd.generar'))->icon('heroicon-m-document-text')
            ->visible(fn (): bool => OwnerProfile::canAccess())
            ->disabled(fn (): bool => RgpdConsentDocument::template() === null)->tooltip(fn (): ?string => RgpdConsentDocument::template() === null ? __('propietarios.rgpd.sin_plantilla') : null)
            ->modalHeading(__('propietarios.rgpd.generar'))->modalDescription(__('propietarios.rgpd.generar_ayuda', ['version' => OwnerProfile::CONSENT_VERSION]))
            ->schema(fn (Party $record): array => [
                Text::make(fn (): HtmlString => self::summary($record)),
                ToggleButtons::make('channel')->label(__('propietarios.rgpd.enviar_por'))->inline()->default('whatsapp')->required()
                    ->options(['whatsapp' => 'WhatsApp', 'email' => __('E-mail')]),
            ])
            ->modalSubmitActionLabel(__('propietarios.rgpd.imprimir'))
            ->extraModalFooterActions(fn (Action $action): array => [
                $action->makeModalSubmitAction('send', arguments: ['send' => true])->label(__('propietarios.rgpd.enviar'))->icon('heroicon-m-paper-airplane')->color('success'),
            ])
            ->action(function (array $data, array $arguments, Party $record, Action $action): ?StreamedResponse {
                try {
                    if ($arguments['send'] ?? false) {
                        [$request, $sent, $translation] = RgpdConsentDocument::send($record, (string) $data['channel'], (int) auth()->id());
                        Notification::make()->success()->title($request->driver === 'simulado' ? __('propietarios.rgpd.enviado_simulado') : __('propietarios.rgpd.enviado'))
                            ->body(trim(($sent || $request->driver === 'simulado' ? '' : __('propietarios.rgpd.enviado_sin_mensaje', ['channel' => $data['channel'] === 'email' ? __('E-mail') : 'WhatsApp'])).' '.$translation) ?: null)->send();

                        return null;
                    }
                    $pdf = RgpdConsentDocument::pdf($record);
                } catch (SigningFailed $e) {
                    Notification::make()->danger()->title(__('propietarios.rgpd.no_enviado'))->body($e->getMessage())->persistent()->send();
                    $action->halt();

                    return null;
                }

                return response()->streamDownload(function () use ($pdf): void {
                    echo $pdf;
                }, 'consentimiento-rgpd-'.$record->getKey().'.pdf', ['Content-Type' => 'application/pdf']);
            });
    }

    private static function upload(): Action
    {
        return Action::make('rgpd_upload')->label(__('propietarios.rgpd.subir'))->icon('heroicon-m-arrow-up-tray')->color('gray')
            ->visible(fn (): bool => OwnerProfile::canAccess())
            ->modalHeading(__('propietarios.rgpd.subir'))->modalDescription(__('propietarios.rgpd.subir_ayuda'))
            ->schema(fn (Party $record): array => [
                FileUpload::make('file')->label(__('propietarios.rgpd.archivo'))->required()
                    ->disk(RecordDocument::DISK)->directory('documentos/'.$record->team_id)->visibility('private')
                    ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png'])->maxSize(RecordDocument::MAX_KB)->storeFileNamesIn('original_name'),
                DatePicker::make('signed_at')->label(__('propietarios.rgpd.fecha_firma'))->required()->default(now())->maxDate(now()),
                ToggleButtons::make('marketing')->label(__('propietarios.rgpd.comerciales'))->inline()->required()
                    ->options(['si' => __('propietarios.yes'), 'no' => __('propietarios.no')]),
            ])
            ->action(function (array $data, Party $record, Action $action): void {
                try {
                    RgpdConsentDocument::paper($record, (string) $data['file'], $data['original_name'] ?? null, (string) $data['marketing'],
                        Carbon::parse($data['signed_at'].' 12:00', 'Europe/Madrid'), (int) auth()->id());
                } catch (SigningFailed $e) {
                    Notification::make()->danger()->title($e->getMessage())->send();
                    $action->halt();

                    return;
                }
                Notification::make()->success()->title(__('propietarios.rgpd.subido'))->send();
            });
    }

    /** What the document will say (filled in from the file) and what is missing. */
    private static function summary(Party $record): HtmlString
    {
        $template = RgpdConsentDocument::template();
        if ($template === null) {
            return new HtmlString('<p>'.e(__('propietarios.rgpd.sin_plantilla')).'</p>');
        }
        $filled = RgpdConsentDocument::fill($template, $record);
        $labels = collect((array) $template->fields)->pluck('label', 'key');
        $rows = collect($filled['values'])->filter(fn (?string $v): bool => filled($v))
            ->map(fn (string $v, string $k): string => '<li><strong>'.e($labels[$k] ?? $k).':</strong> '.e($v).'</li>')->implode('');

        return new HtmlString('<p style="font-weight:600">'.e(__('propietarios.rgpd.datos')).'</p><ul style="margin:.25rem 0 0 1rem;list-style:disc;font-size:.875rem">'.$rows.'</ul>'
            .($filled['missing'] !== [] ? '<p style="color:var(--danger-600);margin-top:.5rem">'.e(__('propietarios.rgpd.faltan', ['fields' => implode(', ', $filled['missing'])])).'</p>' : ''));
    }
}
