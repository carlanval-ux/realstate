<?php

declare(strict_types=1);

namespace App\InboundMail;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Per company: polling on/off and interval, AI on/off, person in charge of each area (gets its «Entrada» items
 * assigned, with a notice and the TARMIO task), retention; and the
 * IMAP cursor (UIDVALIDITY + last UID read). Only one company can poll the mailbox.
 */
final class InboundMailSettings extends Model
{
    public const DEFAULTS = ['polling' => false, 'interval_minutes' => 5, 'ai' => true, 'ai_model' => null, 'area_owners' => [], 'retention_days' => 730];

    /** Advertising and automatic messages are kept this long (days), whatever the retention. */
    public const SHORT_RETENTION = 30;

    protected $table = 'clarto_inbound_mail_settings';

    protected $primaryKey = 'team_id';

    public $incrementing = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['polling' => 'boolean', 'ai' => 'boolean', 'area_owners' => 'array', 'last_poll_at' => 'datetime'];
    }

    public static function forTeam(int|string|null $teamId): self
    {
        $settings = $teamId === null ? null : self::query()->find($teamId);

        return $settings ?? new self(['team_id' => $teamId] + self::DEFAULTS);
    }

    /** The person in charge of an area (area_owners: key → user id), else the one of «Otros»; only staff of the team. */
    public function ownerFor(?string $key): ?User
    {
        $owners = (array) $this->area_owners;
        foreach ([$owners[$key] ?? null, $owners['otros'] ?? null] as $id) {
            $user = filled($id) ? User::query()->find((int) $id) : null;
            if ($user !== null && InboundMailAccess::isTeamStaff($user, $this->team_id)) {
                return $user;
            }
        }

        return null;
    }
}
