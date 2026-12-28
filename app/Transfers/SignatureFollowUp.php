<?php

declare(strict_types=1);

namespace App\Transfers;

use App\Capture\Notices;
use App\Filament\Transfers\QuoteResource;
use App\Filament\Transfers\TransferResource;
use App\Models\User;
use App\Signing\SignatureRequest;
use App\Transfers\Models\TransferSignature;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Liberu\Foundation\Organizations\Models\Team;
use Throwable;

/**
 * What happens in «Traspasos» when a paper of theirs is finished with: signed, declined, expired or cancelled. It is written
 * in the history, whoever carries it is told and, once a payer has everything signed, they have accepted the quote.
 */
final class SignatureFollowUp
{
    /**
     * Hears every signature request of the panel. It must never throw: it would stop the reconciliation of the others. The
     * notice may come twice, late or in the middle of a transaction, so what counts is what is kept once that has ended.
     */
    public static function changed(SignatureRequest $request): void
    {
        if (! $request->isFinal() || ! str_starts_with((string) $request->template_key, Documents::PREFIX)) {
            return;
        }
        $id = $request->getKey();
        $user = auth()->user();
        try {
            DB::afterCommit(function () use ($id, $user): void {
                try {
                    self::follow($id, $user instanceof User ? $user : null);
                } catch (Throwable $e) {
                    report($e);
                }
            });
        } catch (Throwable $e) {
            report($e);
        }
    }

    private static function follow(int $id, ?User $user): void
    {
        $signature = TransferSignature::query()->with(['request', 'quote', 'transfer', 'payer', 'person'])->where('signature_request_id', $id)->first();
        if ($signature === null) {
            return;
        }
        $state = Signatures::state($signature);
        // Somebody of the company cancels it or files the paper; the rest, whoever signs or the time.
        $by = $state === 'anulado' || $signature->request->documents()->where('kind', 'papel')->exists() ? $user : null;
        $new = Signatures::note($signature, 'firma_'.$state, $by, $signature->request->signers()->whereNotNull('decline_reason')->value('decline_reason'));

        $result = null;
        if ($state === 'firmado' && $signature->payer !== null) {
            try {
                if (Quotes::acceptSigned($signature->payer)) {
                    [$result, $new] = ['traspasos_firma.campana.aceptado', true];
                }
            } catch (TransferException $e) {
                // It was replaced, rejected or out of date before they signed: whoever carries it decides.
                $result = 'traspasos_motivos.'.$e->reason;
                $new = Signatures::note($signature, 'firma_sin_aceptar', null, (string) trans($result, [], 'es')) || $new;
            }
        }
        if ($new) {
            self::tell($signature, $state, $result, $by);
        }
    }

    /**
     * The bell of whoever carries it or, when nobody does any more, of those who see everything. Not of who has just done it.
     *
     * @param  ?string  $result  what has followed for the quote, a text of lang: each one reads it in their language
     */
    private static function tell(TransferSignature $signature, string $state, ?string $result, ?User $by): void
    {
        $of = $signature->quote ?? $signature->transfer;
        if ($of === null) {
            return;
        }
        $url = ($signature->quote !== null ? QuoteResource::class : TransferResource::class)::getUrl('edit', ['record' => $of], panel: 'admin', tenant: Team::query()->find($of->team_id));
        $people = TransferAccess::allows($of->user, $of->team_id, TransferAccess::CALCULATE) ? [$of->user] : Notices::people((int) $of->team_id, TransferAccess::ADJUST);
        foreach ($people as $user) {
            if ($user === null || $user->is($by)) {
                continue;
            }
            $locale = $user->locale ?: 'es';
            rescue(fn () => Notification::make()->status(['firmado' => 'success', 'rechazado' => 'danger'][$state] ?? 'warning')
                ->title(__('traspasos_firma.campana.'.$state, ['documento' => __('traspasos_documentos.tipos.'.$signature->tipo, locale: $locale), 'referencia' => $of->referencia], $locale))->body($result === null ? null : __($result, [], $locale))
                ->actions([Action::make('abrir')->label(__('traspasos_firma.campana.abrir', locale: $locale))->url($url)])->sendToDatabase($user), report: true);
        }
    }
}
