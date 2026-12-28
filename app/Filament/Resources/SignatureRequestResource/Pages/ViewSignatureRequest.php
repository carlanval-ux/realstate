<?php

declare(strict_types=1);

namespace App\Filament\Resources\SignatureRequestResource\Pages;

use App\Filament\Resources\SignatureRequestResource;
use App\Signing\AutoSign;
use App\Signing\DocusealProvider;
use App\Signing\SignatureDocument;
use App\Signing\SignatureRequest;
use App\Signing\SignatureSigner;
use App\Signing\Signing;
use App\Signing\SigningFailed;
use App\Transfers\Documents as TransferDocuments;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use App\Filament\Pages\SendForSignature;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Storage;

/** One request: check the state with the provider, download the PDF sent / signed / audit log, SMS the link or a reminder. */
final class ViewSignatureRequest extends ViewRecord
{
    protected static string $resource = SignatureRequestResource::class;

    protected function getHeaderActions(): array
    {
        /** @var SignatureRequest $request */
        $request = $this->getRecord();
        $pendingSigners = fn (): array => $request->signers()->whereNotIn('status', ['firmado', 'rechazado'])->whereNotNull('phone')->get()
            ->mapWithKeys(fn (SignatureSigner $s): array => [$s->getKey() => $s->name.' · +'.$s->phone])->all();
        // Signers still to sign (CLARTO's automatic signature is not one of them: it needs no e-mail or link).
        $waiting = fn (): array => $request->signers()->whereNotIn('status', ['firmado', 'rechazado'])->whereNotNull('provider_submitter_id')->get()
            ->reject(fn (SignatureSigner $s): bool => AutoSign::isFor($s))
            ->mapWithKeys(fn (SignatureSigner $s): array => [$s->getKey() => $s->name.' · '.$s->email])->all();

        return [
            Action::make('reconcile')->label(__('Check status'))->icon('heroicon-m-arrow-path')
                ->visible(fn (): bool => filled($request->provider_submission_id) && $request->driver !== 'simulado')
                ->action(function () use ($request): void {
                    try {
                        Signing::make()->reconcile($request);
                        Notification::make()->title(__('Status: :s', ['s' => $request->refresh()->statusLabel()]))->success()->send();
                    } catch (SigningFailed $e) {
                        Notification::make()->title(__('Could not check the status'))->body($e->getMessage())->danger()->send();
                    }
                    $this->redirect(SignatureRequestResource::getUrl('view', ['record' => $request]));
                }),
            ActionGroup::make([
                Action::make('resend')->label(__('Send a reminder (the signing e-mail again)'))->icon('heroicon-m-envelope')
                    ->schema([
                        Select::make('signer')->label(__('Signer'))->options($waiting)->required(),
                        Toggle::make('without_code')->label(__('Without the code by SMS'))->helperText(__('Only if the code does not reach the signer.')),
                    ])
                    ->action(function (array $data) use ($request): void {
                        $signer = $request->signers()->findOrFail($data['signer']);
                        try {
                            (new DocusealProvider)->resend((string) $signer->provider_submitter_id, (bool) ($data['without_code'] ?? false));
                            if ($data['without_code'] ?? false) {
                                $signer->forceFill(['require_phone_2fa' => false])->save();
                            }
                            Notification::make()->title(__('E-mail sent again to :e', ['e' => $signer->email]))->success()->send();
                        } catch (SigningFailed $e) {
                            Notification::make()->title(__('Not sent'))->body($e->getMessage())->danger()->send();
                        }
                    }),
                Action::make('correct')->label(__('Correct e-mail or mobile and send again'))->icon('heroicon-m-pencil-square')
                    ->schema([
                        Select::make('signer')->label(__('Signer'))->options($waiting)->required()->live()
                            ->afterStateUpdated(function ($state, callable $set) use ($request): void {
                                $s = $request->signers()->find($state);
                                $set('email', $s?->email);
                                $set('phone', $s?->phone ? '+'.$s->phone : null);
                            }),
                        TextInput::make('email')->label(__('E-mail'))->email()->required(),
                        TextInput::make('phone')->label(__('Mobile'))->tel()->helperText(__('With a new mobile, DocuSeal also sends the link by SMS.')),
                    ])
                    ->action(function (array $data) use ($request): void {
                        try {
                            $signer = Signing::make()->correctSigner($request->signers()->findOrFail($data['signer']), $data['email'] ?? null, $data['phone'] ?? null);
                            Notification::make()->title(__('Corrected and sent again to :e', ['e' => $signer->email]))->success()->send();
                        } catch (SigningFailed $e) {
                            Notification::make()->title(__('Not sent'))->body($e->getMessage())->danger()->send();
                        }
                        $this->redirect(SignatureRequestResource::getUrl('view', ['record' => $request]));
                    }),
                Action::make('link')->label(__('Show signing link'))->icon('heroicon-m-link')
                    ->schema([Select::make('signer')->label(__('Signer'))->options($waiting)->required()])
                    ->modalDescription(__('Personal link of that signer: whoever opens it can sign as them. Give it only to them.'))
                    ->action(fn (array $data) => Notification::make()->title(__('Signing link'))
                        ->body((string) $request->signers()->findOrFail($data['signer'])->sign_url)->persistent()->send()),
            ])->label(__('Signers'))->icon('heroicon-m-user-group')->button()->color('gray')
                ->visible(fn (): bool => ! $request->isFinal() && $request->driver === 'docuseal' && filled($request->provider_submission_id)),
            Action::make('sign_clarto')->label(__('Sign now as CLARTO'))->icon('heroicon-m-check-badge')->color('success')
                ->visible(fn (): bool => ! $request->isFinal() && $request->driver === 'docuseal' && ($c = $request->signers()->get()
                    ->first(fn (SignatureSigner $s): bool => strtoupper((string) ($s->provider_role ?: $s->role)) === AutoSign::ROLE && ! in_array($s->status, ['firmado', 'rechazado'], true))) !== null
                    && $request->signers()->whereKeyNot($c->getKey())->where('status', '!=', 'firmado')->doesntExist())
                ->requiresConfirmation()->modalDescription(__('CLARTO signs with the signature uploaded in Forms (or the representative\'s name) and DocuSeal seals the PDF with the company certificate.'))
                ->action(function () use ($request): void {
                    try {
                        Signing::make()->signAsClarto($request);
                        Notification::make()->title(__('Status: :s', ['s' => $request->refresh()->statusLabel()]))->success()->send();
                    } catch (SigningFailed $e) {
                        Notification::make()->title(__('CLARTO has not signed'))->body($e->getMessage())->danger()->send();
                    }
                    $this->redirect(SignatureRequestResource::getUrl('view', ['record' => $request]));
                }),
            Action::make('expiry')->label(__('Expiry date'))->icon('heroicon-m-calendar-days')->color('gray')
                ->visible(fn (): bool => ! $request->isFinal() && filled($request->provider_submission_id))
                ->fillForm(fn (): array => ['expires_at' => $request->expires_at?->timezone('Europe/Madrid')->toDateString()])
                ->schema([DatePicker::make('expires_at')->label(__('Nobody can sign after'))->native()->minDate(now()->addDay()->toDateString())
                    ->helperText(__('Empty: it does not expire. DocuSeal marks it expired and the panel shows it.'))])
                ->action(function (array $data) use ($request): void {
                    try {
                        Signing::make()->setExpiry($request, filled($data['expires_at'] ?? null) ? \Illuminate\Support\Carbon::parse($data['expires_at'], 'Europe/Madrid') : null);
                        Notification::make()->title(__('Expiry date saved'))->success()->send();
                    } catch (SigningFailed $e) {
                        Notification::make()->title(__('Not saved'))->body($e->getMessage())->danger()->send();
                    }
                    $this->redirect(SignatureRequestResource::getUrl('view', ['record' => $request]));
                }),
            Action::make('again')->label(__('Correct and send again'))->icon('heroicon-m-document-duplicate')->color('gray')
                // Those of «Traspasos» are sent again from their quote.
                ->visible(fn (): bool => $request->status !== 'completada' && filled($request->provider_submission_id) && SendForSignature::canAccess() && ! str_starts_with((string) $request->template_key, TransferDocuments::PREFIX))
                ->requiresConfirmation()->modalDescription(fn (): string => $request->isFinal()
                    ? __('A new send opens with the same data, to correct it; you must preview it before sending.')
                    : __('This send is cancelled now (its links stop working) and a new one opens with the same data, to correct it; you must preview it before sending.'))
                ->action(function () use ($request): void {
                    try {
                        if (! $request->isFinal()) {
                            Signing::make()->cancel($request);
                        }
                        $this->redirect(SendForSignature::getUrl(['copia' => $request->getKey()]));
                    } catch (SigningFailed $e) {
                        Notification::make()->title(__('Not cancelled'))->body($e->getMessage())->danger()->send();
                    }
                }),
            Action::make('cancel')->label(__('Cancel the send'))->icon('heroicon-m-x-circle')->color('danger')
                ->visible(fn (): bool => ! $request->isFinal() && filled($request->provider_submission_id))
                ->requiresConfirmation()->modalDescription(__('The signing links stop working and nobody else can sign this document. It cannot be undone: to sign it later, send it again.'))
                ->action(function () use ($request): void {
                    try {
                        Signing::make()->cancel($request);
                        Notification::make()->title(__('Send cancelled'))->success()->send();
                    } catch (SigningFailed $e) {
                        Notification::make()->title(__('Not cancelled'))->body($e->getMessage())->danger()->send();
                    }
                    $this->redirect(SignatureRequestResource::getUrl('view', ['record' => $request]));
                }),
            ActionGroup::make([
                $this->smsAction('enlace', __('Send signing link by SMS'), $pendingSigners),
                $this->smsAction('recordatorio', __('Send SMS reminder'), $pendingSigners),
            ])->label(__('SMS'))->icon('heroicon-m-chat-bubble-left-ellipsis')->button()->color('gray')
                ->visible(fn (): bool => ! $request->isFinal() && filled($request->provider_submission_id)),
            ActionGroup::make([
                Action::make('sent')->label(__('PDF sent'))->icon('heroicon-m-document-arrow-down')
                    ->visible(fn (): bool => filled($request->document_path))
                    ->action(fn () => Storage::disk(config('firma.disk'))->download($request->document_path, 'enviado-'.$request->getKey().'.pdf')),
                ...$request->documents()->get()->map(fn (SignatureDocument $d) => Action::make('doc'.$d->getKey())
                    ->label(__(SignatureDocument::KINDS[$d->kind] ?? $d->kind).' · '.$d->name)->icon('heroicon-m-document-check')
                    ->action(fn () => Storage::disk(config('firma.disk'))->download($d->path, $d->kind.'-'.$request->getKey().'.'.(pathinfo($d->path, PATHINFO_EXTENSION) ?: 'pdf'))))->all(),
            ])->label(__('Download'))->icon('heroicon-m-arrow-down-tray')->button()->color('gray'),
        ];
    }

    /** @param callable(): array<int, string> $signers */
    private function smsAction(string $kind, string $label, callable $signers): Action
    {
        return Action::make('sms_'.$kind)->label($label)
            ->schema([Select::make('signer')->label(__('Signer'))->options($signers)->required()])
            ->modalDescription(__('Individual message to this signer only. It does not verify identity or change the signature level.'))
            ->action(function (array $data) use ($kind): void {
                $signer = SignatureSigner::query()->where('signature_request_id', $this->getRecord()->getKey())->findOrFail($data['signer']);
                try {
                    $sms = Signing::make()->sendSms($signer, $kind, auth()->id());
                    Notification::make()->title($sms->status === 'aceptado' ? __('SMS sent') : __('SMS not sent'))
                        ->body($sms->error)->{$sms->status === 'aceptado' ? 'success' : 'warning'}()->send();
                } catch (SigningFailed $e) {
                    Notification::make()->title(__('SMS not sent'))->body($e->getMessage())->danger()->send();
                }
            });
    }
}
