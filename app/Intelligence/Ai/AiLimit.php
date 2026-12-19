<?php

declare(strict_types=1);

namespace App\Intelligence\Ai;

use Illuminate\Database\Eloquent\Model;

/**
 * Monthly AI cost limits of a team (clarto_ai_limits): for the whole team and for each user, in the currency the
 * provider reports (OpenRouter: USD). At aviso_pct % the run goes on with a warning; at 100 % it is not sent.
 * No row or an empty limit = no limit. Calls whose cost the provider does not report count as 0.
 *
 * @property int $team_id
 * @property float|null $limite_equipo
 * @property float|null $limite_usuario
 * @property int $aviso_pct
 */
final class AiLimit extends Model
{
    protected $table = 'clarto_ai_limits';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['limite_equipo' => 'float', 'limite_usuario' => 'float', 'aviso_pct' => 'integer'];
    }

    public static function forTeam(int|string $teamId): self
    {
        return self::query()->firstOrNew(['team_id' => $teamId], ['aviso_pct' => 80]);
    }

    /** @return array{equipo: float, usuario: float} spent this month */
    public static function spent(int|string $teamId, int|string|null $userId): array
    {
        $runs = AiRun::query()->thisMonth()->where('team_id', $teamId);

        return [
            'equipo' => round((float) (clone $runs)->sum('coste'), 6),
            'usuario' => $userId === null ? 0.0 : round((float) $runs->where('user_id', $userId)->sum('coste'), 6),
        ];
    }

    /**
     * Before a call: throws when a limit is reached; returns the warning to show when past aviso_pct, else null.
     *
     * @throws AiBudgetExceeded
     */
    public static function check(int|string|null $teamId, int|string|null $userId): ?string
    {
        if ($teamId === null) {
            return null;   // console and system runs belong to no team
        }
        $limits = self::forTeam($teamId);
        $spent = self::spent($teamId, $userId);
        $warning = null;
        foreach (['equipo' => $limits->limite_equipo, 'usuario' => $userId === null ? null : $limits->limite_usuario] as $scope => $limit) {
            if ($limit === null || $limit <= 0) {
                continue;
            }
            $which = $scope === 'equipo' ? 'el límite mensual de coste de IA del equipo' : 'tu límite mensual de coste de IA';
            if ($spent[$scope] >= $limit) {
                throw new AiBudgetExceeded(sprintf('Se ha alcanzado %s (%s de %s). Pide a un administrador que lo amplíe o espera al mes que viene; mientras tanto puedes rellenar el formulario a mano.', $which, self::money($spent[$scope]), self::money($limit)));
            }
            if ($spent[$scope] >= $limit * $limits->aviso_pct / 100) {
                $warning ??= sprintf('Aviso: se ha gastado el %d %% de %s (%s de %s).', (int) round($spent[$scope] * 100 / $limit), $which, self::money($spent[$scope]), self::money($limit));
            }
        }

        return $warning;
    }

    public static function money(float $amount): string
    {
        return number_format($amount, $amount < 1 ? 4 : 2, ',', '.').' $';
    }
}
