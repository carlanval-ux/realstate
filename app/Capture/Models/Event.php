<?php

declare(strict_types=1);

namespace App\Capture\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The activity log: every change of state with its reason, permissions, what was sent or held back, settings, stops and
 * errors, with the version of the settings it was decided under. No personal data goes in it.
 *
 * @property string $tipo
 * @property ?string $de
 * @property ?string $a
 * @property ?string $motivo
 */
final class Event extends Model
{
    public const TYPES = ['estado', 'permiso', 'asignado', 'envio', 'bloqueo', 'cita', 'encargo', 'campana', 'texto', 'linea', 'ghl', 'config', 'parada', 'reanudado', 'error'];

    public const UPDATED_AT = null;

    protected $table = 'clarto_captacion_events';

    protected $guarded = ['id'];

    /** @param  string|null  $why  a reason of lang captacion.motivos, or words */
    public static function log(int $teamId, string $type, ?string $why = null, ?Opportunity $on = null, ?string $from = null, ?string $to = null): self
    {
        return self::query()->create([
            'team_id' => $teamId, 'opportunity_id' => $on?->getKey(), 'tipo' => $type, 'de' => $from, 'a' => $to,
            'motivo' => $why === null ? null : mb_strimwidth($why, 0, 490, '…'), 'user_id' => auth()->id(),
            'config_version' => (int) (Settings::query()->where('team_id', $teamId)->value('version') ?? 0),
        ]);
    }

    /** A reason in the reader's language, or as it was written. */
    public static function why(?string $reason): string
    {
        return $reason !== null && trans()->has('captacion.motivos.'.$reason) ? __('captacion.motivos.'.$reason) : (string) $reason;
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Opportunity, $this> */
    public function opportunity(): BelongsTo
    {
        return $this->belongsTo(Opportunity::class);
    }
}
