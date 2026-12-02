<?php

declare(strict_types=1);

namespace App\Filament\Communications;

use App\Collaborators\Collaborator;
use App\Collaborators\CollaboratorAccess;
use App\Communications\Communications;
use App\Filament\Collaborators\CollaboratorUi;
use App\Models\Communication;
use App\Models\WhatsAppLine;
use App\WhatsApp\Phone;
use Filament\Notifications\Notification;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use Liberu\RealEstate\Parties\Models\Party;
use Livewire\Attributes\Locked;
use Livewire\Component;
use RuntimeException;

/**
 * WhatsApp window, chat style, on a client record (Party: owners, contacts, tenants…) and on an external
 * collaborator's record: the conversation with that person through the team's line (incoming and outgoing, in order,
 * with time and delivered/read status) and a box to write. Everything goes through the shared log
 * (App\Communications\Communications::send → clarto_communications, WAHA line of the team); nothing new is stored.
 *
 * - Client: the messages linked to the contact (party_id), like its «Communications» timeline but WhatsApp only.
 * - Collaborator: the messages with its WhatsApp number (they are never linked to a contact), including those of the
 *   «Solicitudes» assistant. They never reach GoHighLevel (GhlWhatsApp::inbound and the connector exclude them).
 *
 * Staff only: a collaborator user (collaborator panel) gets 403; another team's record 404. Service messages only.
 * The view polls every few seconds while visible; incoming messages are marked read once the window has been seen.
 */
final class WhatsAppChat extends Component
{
    public const CLIENT = 'cliente';

    public const COLLABORATOR = 'colaborador';

    public const MAX_LENGTH = 4000;

    #[Locked]
    public string $kind = self::CLIENT;

    #[Locked]
    public int $recordId = 0;

    /** Idempotency key of the message being written: a double click or a retried request never sends twice. */
    #[Locked]
    public string $key = '';

    /** The window has been on screen: incoming messages count as read from then on. */
    public bool $seen = false;

    public string $body = '';

    public function mount(string $kind, int $recordId): void
    {
        abort_unless(in_array($kind, [self::CLIENT, self::COLLABORATOR], true), 404);
        $this->kind = $kind;
        $this->recordId = $recordId;
        $this->counterpart();   // 403 / 404 before anything is shown
        $this->key = (string) Str::uuid();
    }

    public function counterpart(): Party|Collaborator
    {
        return self::find($this->kind, $this->recordId, auth()->user());
    }

    /** The person of the record, only for the team's own staff (never from the collaborator panel). */
    public static function find(string $kind, int $id, ?object $user): Party|Collaborator
    {
        abort_if($user === null || CollaboratorAccess::isCollaborator($user), 403);
        if ($kind === self::COLLABORATOR) {
            abort_unless(CollaboratorAccess::isStaff($user), 403);

            return Collaborator::query()->where('team_id', CollaboratorUi::teamId())->findOrFail($id);
        }

        return Party::query()->forTeam((int) ($user->current_team_id ?? 0))->findOrFail($id);
    }

    public function markSeen(): void
    {
        $this->seen = true;
    }

    public function send(): void
    {
        $body = trim($this->body);
        if ($body === '') {
            return;
        }
        if (mb_strlen($body) > self::MAX_LENGTH) {
            Notification::make()->title(__('chat_whatsapp.not_sent'))->body(__('chat_whatsapp.too_long', ['n' => self::MAX_LENGTH]))->danger()->send();

            return;
        }
        try {
            $message = self::deliver($this->counterpart(), $body, $this->key, auth()->id());
        } catch (RuntimeException $e) {
            Notification::make()->title(__('chat_whatsapp.not_sent'))->body($e->getMessage())->danger()->send();

            return;
        }
        if ($message->status === 'error') {
            // Logged as «Not sent» in the thread; the text and the key stay, so «Send» again retries that same message.
            Notification::make()->title(__('chat_whatsapp.not_sent'))->body($message->error)->danger()->persistent()->send();

            return;
        }
        $this->reset('body');
        $this->key = (string) Str::uuid();
        $this->seen = true;
    }

    public function render(): View
    {
        $who = $this->counterpart();
        if ($this->seen) {
            self::markRead($who);
        }

        return view('filament.communications.whatsapp-chat', self::viewData($who, $this->kind));
    }

    /**
     * Sends a service WhatsApp to the person through the shared log, by the team's line. Throws on invalid input
     * (no number, empty text, unfilled {placeholder}); a delivery problem comes back as a «Not sent» row.
     */
    public static function deliver(Party|Collaborator $who, string $body, string $key, ?int $userId): Communication
    {
        $phone = self::phoneOf($who) ?? throw new RuntimeException(__('chat_whatsapp.no_phone_error'));
        $party = $who instanceof Party ? $who : null;

        return Communications::send($who->team_id, $party, 'whatsapp', $phone, $body, [
            'key' => 'chat-whatsapp:'.$key, 'user_id' => $userId, 'purpose' => 'servicio',
            'source' => $party ? 'panel' : 'colaboradores', 'related' => $party ? null : $who,
        ]);
    }

    /** E.164 number to write to: the client's phone, the collaborator's WhatsApp. */
    public static function phoneOf(Party|Collaborator $who): ?string
    {
        return Phone::e164($who instanceof Collaborator ? $who->whatsapp : $who->phone);
    }

    /** @return Collection<int, Communication> oldest first */
    public static function messages(Party|Collaborator $who, int $limit = 150): Collection
    {
        return self::query($who)?->with('author:id,name')->latest('id')->limit($limit)->get()->reverse()->values() ?? new Collection;
    }

    public static function unread(Party|Collaborator $who): int
    {
        return self::query($who)?->where('direction', Communication::IN)->whereNull('read_at')->count() ?? 0;
    }

    public static function markRead(Party|Collaborator $who): void
    {
        self::query($who)?->where('direction', Communication::IN)->whereNull('read_at')->update(['read_at' => now()]);
    }

    /** @return array<string, mixed> */
    public static function viewData(Party|Collaborator $who, string $kind): array
    {
        $line = WhatsAppLine::query()->where('team_id', $who->team_id)->first();

        return [
            'kind' => $kind, 'name' => (string) $who->name, 'phone' => self::phoneOf($who), 'items' => self::messages($who),
            'lineLabel' => $line?->statusLabel() ?? __('chat_whatsapp.line_missing'), 'lineOk' => $line?->connected() === true,
        ];
    }

    /** WhatsApp messages of the team with this person (null: a collaborator without a WhatsApp number). */
    private static function query(Party|Collaborator $who): ?Builder
    {
        $q = Communication::query()->where('team_id', $who->team_id)->where('channel', 'whatsapp');
        if ($who instanceof Party) {
            return $q->where('party_id', $who->getKey());
        }
        $phone = self::phoneOf($who);

        return $phone === null ? null : $q->where('phone', $phone);
    }
}
