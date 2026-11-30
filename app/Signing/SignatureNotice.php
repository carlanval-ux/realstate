<?php

declare(strict_types=1);

namespace App\Signing;

use App\Filament\Resources\SignatureRequestResource;
use Filament\Actions\Action;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Liberu\Foundation\Organizations\Models\Team;
use Throwable;

/**
 * Notices of the signatures to the team (the administrators of the request's company): a signer signed or declined,
 * the document is signed by everyone, it expired, or something failed (SMS, CLARTO's automatic signature, the
 * collaborator's invitation). Bell (Filament database notification) and e-mail; never with the document or its data.
 * DocuSeal does not report a bounced e-mail, so that one cannot be told.
 */
final class SignatureNotice extends Notification
{
    /** @param array<string, string> $params */
    public function __construct(public readonly string $kind, public readonly array $params, public readonly string $url) {}

    /**
     * What changed in a reconciliation, against the states before it.
     *
     * @param  array{status: string, last_error?: ?string, signers: array<int, string>}  $before
     */
    public static function changes(SignatureRequest $request, array $before): void
    {
        foreach ($request->signers()->get() as $signer) {
            $was = $before['signers'][$signer->getKey()] ?? null;
            if ($signer->status === $was || AutoSign::isFor($signer)) {
                continue;
            }
            if ($signer->status === 'firmado' && $request->status !== 'completada') {
                self::send($request, 'signed', ['name' => $signer->name]);
            } elseif ($signer->status === 'rechazado') {
                self::send($request, 'declined', ['name' => $signer->name, 'reason' => $signer->decline_reason ?: __('no reason given')]);
            }
        }
        if ($request->status !== $before['status'] && in_array($request->status, ['completada', 'caducada'], true)) {
            self::send($request, $request->status === 'completada' ? 'completed' : 'expired');
        }
        if (filled($request->last_error) && $request->last_error !== ($before['last_error'] ?? null)) {
            self::problem($request, (string) $request->last_error);
        }
    }

    /** Something failed that the team has to look at. Never throws: a notice cannot break a webhook. */
    public static function problem(SignatureRequest $request, string $what): void
    {
        self::send($request, 'problem', ['what' => $what]);
    }

    /** @param array<string, string> $params */
    private static function send(SignatureRequest $request, string $kind, array $params = []): void
    {
        try {
            $team = $request->team_id ? Team::query()->find($request->team_id) : null;
            if ($team === null) {
                return;
            }
            $url = SignatureRequestResource::getUrl('view', ['record' => $request], panel: 'admin', tenant: $team);
            foreach (collect($team->allUsers())->filter(fn ($u): bool => method_exists($u, 'isAdmin') && $u->isAdmin()) as $user) {
                $user->notifyNow(new self($kind, $params + ['title' => $request->title], $url));
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return filled($notifiable->email ?? null) ? ['database', 'mail'] : ['database'];
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        return FilamentNotification::make()->title($this->title())->body($this->body())->icon('heroicon-o-pencil-square')
            ->color(match ($this->kind) {
                'completed', 'signed' => 'success',
                'declined', 'problem' => 'danger',
                default => 'warning',
            })
            ->actions([Action::make('open')->label(__('Open the follow-up'))->markAsRead()->url($this->url)])
            ->getDatabaseMessage();
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject($this->title())->line($this->body())->action(__('Open the follow-up'), $this->url);
    }

    private function title(): string
    {
        return match ($this->kind) {
            'signed' => __(':name has signed «:title»', $this->params),
            'declined' => __(':name has declined «:title»', $this->params),
            'completed' => __('«:title» is signed by everyone', $this->params),
            'expired' => __('«:title» expired without all the signatures', $this->params),
            default => __('Problem with «:title»', $this->params),
        };
    }

    private function body(): string
    {
        return match ($this->kind) {
            'signed' => __('The next signer has it now. The panel follows it.'),
            'declined' => __('Reason: :reason. To sign it, correct it and send it again from the request.', $this->params),
            'completed' => __('The signed PDF and the audit log are saved with the request.'),
            'expired' => __('Nobody can sign it now. To sign it, send it again from the request.'),
            default => $this->params['what'] ?? '',
        };
    }
}
