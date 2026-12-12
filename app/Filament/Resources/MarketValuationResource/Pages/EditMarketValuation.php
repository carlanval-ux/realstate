<?php

declare(strict_types=1);

namespace App\Filament\Resources\MarketValuationResource\Pages;

use App\Filament\Resources\MarketValuationResource;
use App\Filament\Resources\ValuationRequestResource;
use App\Valuations\MarketValuation;
use App\Valuations\MarketValuationReport;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;

/**
 * The survey (tabs), the AI proposal and the auditor's figures. Saving logs every figure changed against the AI's;
 * «Pedir propuesta a la IA» and «Cerrar y generar documento» save the form first.
 */
final class EditMarketValuation extends EditRecord
{
    protected static string $resource = MarketValuationResource::class;

    protected function getHeaderActions(): array
    {
        /** @var MarketValuation $record */
        $record = $this->getRecord();

        return [
            Action::make('pedir_ia')->label('Pedir propuesta a la IA')->icon('heroicon-o-sparkles')->color('primary')
                ->requiresConfirmation(fn (): bool => $record->ai_proposal !== null)
                ->modalDescription('Se guarda el peritaje y la IA prepara una propuesta nueva con todos sus datos (sin datos personales). Tus cifras del auditor no se sustituyen. Puede tardar hasta un minuto.')
                ->action(function (): void {
                    $this->save(shouldRedirect: false, shouldSendSavedNotification: false);
                    MarketValuationResource::askAi($this->getRecord()->refresh());
                    $this->fillForm();
                }),
            Action::make('cerrar')->label('Cerrar y generar documento')->icon('heroicon-o-document-check')->color('success')
                ->visible(fn (): bool => $record->status !== 'cerrada')
                ->requiresConfirmation()->modalDescription('Se guarda la valoración con tu precio final y se genera la «Propuesta de valoración ajustada a mercado» en PDF (no es una tasación). Podrás seguir corrigiéndola y volver a descargarla.')
                ->action(function () {
                    $this->save(shouldRedirect: false, shouldSendSavedNotification: false);
                    /** @var MarketValuation $valuation */
                    $valuation = $this->getRecord()->refresh();
                    if (($error = MarketValuationResource::closeError($valuation)) !== null) {
                        Notification::make()->title($error)->danger()->send();

                        return null;
                    }
                    $valuation->forceFill(['status' => 'cerrada', 'closed_at' => now(), 'auditor_id' => auth()->id()])->save();

                    return self::download($valuation);
                }),
            self::pdfAction(),
            Action::make('origen')->label(fn (): string => 'Automática '.$record->sourceRequest?->reference)->icon('heroicon-o-calculator')->color('gray')
                ->visible(fn (): bool => $record->sourceRequest !== null)
                ->url(fn (): string => ValuationRequestResource::getUrl('index').'?tableSearch='.rawurlencode((string) $record->sourceRequest?->reference)),
        ];
    }

    public static function pdfAction(): Action
    {
        return Action::make('pdf')->label('Descargar documento (PDF)')->icon('heroicon-o-document-arrow-down')->color('gray')
            ->visible(fn (MarketValuation $record): bool => $record->status === 'cerrada')
            ->action(function (MarketValuation $record) {
                if (($error = MarketValuationResource::closeError($record)) !== null) {
                    Notification::make()->title($error)->danger()->send();

                    return null;
                }

                return self::download($record);
            });
    }

    private static function download(MarketValuation $valuation): mixed
    {
        return response()->streamDownload(fn () => print (MarketValuationReport::render($valuation)), 'valoracion-'.$valuation->reference.'.pdf', ['Content-Type' => 'application/pdf']);
    }

    /** Clean figures (list of adjustments, €/m² from the final price) and the change log against the AI. */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        /** @var MarketValuation $record */
        $record = $this->getRecord();
        $final = (array) ($data['final'] ?? []);
        $start = (float) ($final['eur_m2_base'] ?? 0) * (float) ($final['superficie_m2'] ?? 0);
        // A percentage wins over a fixed amount (as in the computed value), so its amount follows it.
        $final['ajustes'] = array_values(array_map(fn (array $a): array => [
            'caracteristica' => (string) ($a['caracteristica'] ?? ''), 'porcentaje' => is_numeric($a['porcentaje'] ?? null) ? (float) $a['porcentaje'] : null,
            'importe' => is_numeric($a['porcentaje'] ?? null) && $start > 0 ? (int) round($start * (float) $a['porcentaje'] / 100) : (is_numeric($a['importe'] ?? null) ? (int) $a['importe'] : null),
            'justificacion' => (string) ($a['justificacion'] ?? ''),
        ], (array) ($final['ajustes'] ?? [])));
        $final['eur_m2'] = (float) ($final['superficie_m2'] ?? 0) > 0 && (float) ($final['precio'] ?? 0) > 0 ? (int) round((float) $final['precio'] / (float) $final['superficie_m2']) : null;
        $record->recordChanges((array) $record->final, $final, auth()->user());

        return [...$data, 'final' => $final, 'historial' => $record->historial,
            'catastro' => is_array($data['catastro'] ?? null) && $data['catastro'] !== [] ? $data['catastro'] : null];
    }
}
