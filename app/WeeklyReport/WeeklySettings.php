<?php

declare(strict_types=1);

namespace App\WeeklyReport;

use Illuminate\Database\Eloquent\Model;

/**
 * Per company: who the partners are (user, area, WhatsApp number), who coordinates and when the Monday reminder
 * goes out. Nobody is a partner until the owner says so here.
 */
final class WeeklySettings extends Model
{
    public const DEFAULTS = ['enabled' => false, 'reminder_day' => 1, 'reminder_time' => '09:00', 'deadline_time' => '14:00', 'coordinator_id' => null, 'partners' => [],
        'whatsapp_agent' => false, 'whatsapp_ai' => false, 'whatsapp_only' => []];

    protected $table = 'clarto_weekly_settings';

    protected $primaryKey = 'team_id';

    public $incrementing = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'whatsapp_agent' => 'boolean', 'whatsapp_ai' => 'boolean', 'whatsapp_only' => 'array', 'reminder_day' => 'integer', 'coordinator_id' => 'integer', 'partners' => 'array', 'last_reminder_week' => 'date'];
    }

    public static function forTeam(int|string|null $teamId): self
    {
        return ($teamId === null ? null : self::query()->find($teamId)) ?? new self(['team_id' => $teamId] + self::DEFAULTS);
    }

    /** @return array<int, array{user_id: int, area: ?string, whatsapp: ?string}> by user id */
    public function partnerList(): array
    {
        $list = [];
        foreach ((array) $this->partners as $p) {
            if (filled($p['user_id'] ?? null)) {
                $list[(int) $p['user_id']] = ['user_id' => (int) $p['user_id'], 'area' => filled($p['area'] ?? null) ? (string) $p['area'] : null, 'whatsapp' => filled($p['whatsapp'] ?? null) ? (string) $p['whatsapp'] : null];
            }
        }

        return $list;
    }

    /**
     * «Rellenar por WhatsApp» for this partner: switched on, and either for everyone or this partner is in «Probar solo
     * con». The others keep the form (normal reminder, no replies, no AI).
     */
    public function usesAgent(?int $userId): bool
    {
        $only = array_map('intval', (array) $this->whatsapp_only);

        return $this->whatsapp_agent && $this->partner($userId) !== null && ($only === [] || in_array((int) $userId, $only, true));
    }

    public function partner(?int $userId): ?array
    {
        return $userId === null ? null : ($this->partnerList()[$userId] ?? null);
    }
}
