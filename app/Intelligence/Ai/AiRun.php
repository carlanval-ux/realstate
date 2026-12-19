<?php

declare(strict_types=1);

namespace App\Intelligence\Ai;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Audit of one AI call (clarto_ai_runs): who, team, flow, instructions version, provider, model, tokens, cost,
 * duration and outcome. It never keeps the prompt or the answer (§12: no unnecessary personal data).
 *
 * resultado: ok (used as is) · plantilla (set aside, the deterministic text was used) · rechazado (answer not valid)
 * · error (provider failed) · limite (monthly cost limit reached, not sent) · sin_clave (AI not configured, not sent).
 *
 * @property int|null $team_id
 * @property int|null $user_id
 * @property string $flujo
 * @property int $prompt_version
 * @property string|null $modelo
 * @property float|null $coste
 * @property string $resultado
 * @property string|null $detalle
 */
final class AiRun extends Model
{
    public const UPDATED_AT = null;

    public const RESULTS = ['ok', 'plantilla', 'rechazado', 'error', 'limite', 'sin_clave'];

    protected $table = 'clarto_ai_runs';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['coste' => 'float', 'tokens_entrada' => 'integer', 'tokens_salida' => 'integer', 'duracion_ms' => 'integer', 'prompt_version' => 'integer'];
    }

    /** @param  Builder<self>  $query */
    public function scopeThisMonth(Builder $query): Builder
    {
        return $query->whereBetween('created_at', [now()->startOfMonth(), now()->endOfMonth()]);
    }

    /** Marks a call whose answer the caller set aside (validation failed, unknown numbers). */
    public function setAside(string $result, string $why): void
    {
        $this->forceFill(['resultado' => $result, 'detalle' => mb_strimwidth($why, 0, 500, '…')])->save();
    }
}
