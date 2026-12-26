<?php

declare(strict_types=1);

namespace App\Capture\Models;

use App\Capture\Notices;
use App\Models\WhatsAppLine;
use App\WhatsApp\Phone;
use App\WhatsApp\Waha;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The WhatsApp number used only to win homes: its own session, apart from the company's line (WhatsAppLine). When something
 * goes wrong it is suspended until a person looks at it; no other number ever takes its place.
 *
 * @property string $session
 * @property string $status WAHA's
 * @property ?string $phone
 * @property int $fallos refusals in a row
 * @property ?Carbon $suspendida_en
 */
final class Line extends Model
{
    /** Also what goes out without passing through here: GoHighLevel's agent, or somebody from the phone itself. */
    public const EVENTS = [...Waha::EVENTS, 'message.any'];

    /** Refusals in a row that suspend it. */
    public const MAX_FAILURES = 3;

    protected $table = 'clarto_captacion_lines';

    protected $guarded = ['id'];

    protected $attributes = ['status' => 'SIN_CREAR', 'fallos' => 0];

    protected function casts(): array
    {
        return ['status_at' => 'datetime', 'suspendida_en' => 'datetime', 'fallos' => 'integer'];
    }

    public static function forTeam(int $teamId): self
    {
        return self::query()->firstOrCreate(['team_id' => $teamId], ['session' => 'captacion-'.$teamId]);
    }

    public function ready(): bool
    {
        return $this->status === WhatsAppLine::WORKING && $this->suspendida_en === null;
    }

    /** Another department's number is never used, not even by mistake. */
    public function sharesNumber(): bool
    {
        return $this->phone !== null && WhatsAppLine::query()->where('phone', $this->phone)->exists();
    }

    public function refreshFromWaha(?Waha $waha = null): self
    {
        $session = ($waha ?? new Waha())->session($this->session);

        return $this->applyStatus((string) ($session['status'] ?? 'SIN_CREAR'), $session['me'] ?? null);
    }

    /** @param array<string, mixed>|null $me */
    public function applyStatus(string $status, ?array $me): self
    {
        $was = $this->status;
        $this->forceFill(['status' => $status, 'status_at' => now()]);
        if ($status === WhatsAppLine::WORKING && is_array($me)) {
            $this->forceFill(['phone' => Phone::fromChatId((string) ($me['id'] ?? '')) ?? $this->phone, 'push_name' => $me['pushName'] ?? $this->push_name]);
        }
        $this->save();
        if ($was !== $status) {
            Event::log($this->team_id, 'linea', $status);
        }
        if ($this->suspendida_en === null && $this->sharesNumber()) {
            $this->suspend('numero_de_otra_linea');
        } elseif ($was === WhatsAppLine::WORKING && in_array($status, ['FAILED', 'STOPPED', 'SCAN_QR_CODE', 'SIN_CREAR'], true) && $this->suspendida_en === null) {
            $this->suspend('linea_desconectada');
        }

        return $this;
    }

    /** One refusal more; the third in a row suspends it. */
    public function failed(): void
    {
        $this->increment('fallos');
        if ($this->fallos >= self::MAX_FAILURES && $this->suspendida_en === null) {
            $this->suspend('fallos_seguidos');
        }
    }

    public function suspend(string $why): void
    {
        $this->forceFill(['suspendida_en' => now(), 'suspendida_motivo' => $why])->save();
        Event::log($this->team_id, 'linea', $why);
        Notices::toOperators($this->team_id, __('captacion.linea.suspendida_titulo'), Event::why($why));
    }

    public function resume(): void
    {
        $this->forceFill(['suspendida_en' => null, 'suspendida_motivo' => null, 'fallos' => 0])->save();
        Event::log($this->team_id, 'linea', 'reanudada');
    }
}
