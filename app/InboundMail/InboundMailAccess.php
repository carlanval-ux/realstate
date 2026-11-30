<?php

declare(strict_types=1);

namespace App\InboundMail;

use App\Collaborators\CollaboratorAccess;
use App\Models\ImprovementRequest;
use Illuminate\Support\Facades\DB;
use Liberu\Foundation\Organizations\Models\Team;

/**
 * Who sees «Correo entrante»: staff (never collaborators) of the mailbox's team who are super administrators, team
 * administrators, or hold «correo.ver» (list, sender, subject, category; review) in that team. Bodies and attachments
 * need «correo.contenido» (or administration). A message assigned to a staff member of the team is visible to them
 * (body included) and they can reply or pass it on, even without those permissions. Another team never sees it. Permissions created by migration 2026_12_03_000001.
 */
final class InboundMailAccess
{
    public const VIEW = 'correo.ver';

    public const CONTENT = 'correo.contenido';

    public const PERMISSIONS = [self::VIEW, self::CONTENT];

    public static function canView(?object $user, int|string|null $teamId): bool
    {
        return self::allows($user, $teamId, self::PERMISSIONS);
    }

    public static function canReadContent(?object $user, int|string|null $teamId): bool
    {
        return self::allows($user, $teamId, [self::CONTENT]);
    }

    /** The page: the whole inbox (canView), or only what is assigned to them (staff member of that team). */
    public static function canOpen(?object $user, int|string|null $teamId): bool
    {
        return self::canView($user, $teamId)
            || ($teamId !== null && $user instanceof \App\Models\User && self::isTeamStaff($user, $teamId)
                && InboundMail::query()->where('team_id', $teamId)->where('assigned_to', $user->getKey())->exists());
    }

    /** Assigned to them, and still a staff member of the message's team (removed from the team = no access). */
    public static function isAssignee(?object $user, InboundMail $mail): bool
    {
        return $user instanceof \App\Models\User && $mail->assigned_to !== null && (string) $mail->assigned_to === (string) $user->getKey()
            && self::isTeamStaff($user, $mail->team_id);
    }

    /** Body, attachments and thread of one message. */
    public static function canReadMail(?object $user, InboundMail $mail): bool
    {
        return self::canReadContent($user, $mail->team_id) || self::isAssignee($user, $mail);
    }

    /** Reply from the panel: who can read it, to a person (never to automatic messages). */
    public static function canReply(?object $user, InboundMail $mail): bool
    {
        return self::canReadMail($user, $mail) && filled($mail->from_email) && ! $mail->is_auto && $mail->category !== 'automatico';
    }

    /** Assign / pass on: whoever sees the whole inbox, and the current assignee. */
    public static function canAssign(?object $user, InboundMail $mail): bool
    {
        return self::canView($user, $mail->team_id) || self::isAssignee($user, $mail);
    }

    /** Edit the «pie de correo» of anyone on the team (everyone edits their own): super and team administrators. */
    public static function canEditSignatures(?object $user, int|string|null $teamId): bool
    {
        return $teamId !== null && $user instanceof \App\Models\User && CollaboratorAccess::isStaff($user)
            && ($user->isSuperAdmin() || ImprovementRequest::isTeamAdmin($user, $teamId));
    }

    /** Staff (never collaborators) who belong to that team: who a message can be assigned to. */
    public static function isTeamStaff(?object $user, int|string $teamId): bool
    {
        if (! CollaboratorAccess::isStaff($user) || ! $user instanceof \App\Models\User) {
            return false;
        }
        $team = Team::query()->find($teamId);

        return $team !== null && $team->hasUser($user);
    }

    /** @return array<int, string> id => name of the team's staff */
    public static function assignableUsers(int|string $teamId): array
    {
        $team = Team::query()->find($teamId);

        return $team === null ? [] : $team->allUsers()->filter(fn ($u) => CollaboratorAccess::isStaff($u))
            ->sortBy('name')->mapWithKeys(fn ($u) => [(int) $u->getKey() => (string) $u->name])->all();
    }

    /** @param list<string> $names any of these permissions, through a role in that team or directly */
    private static function allows(?object $user, int|string|null $teamId, array $names): bool
    {
        if (! CollaboratorAccess::isStaff($user) || $teamId === null || ! $user instanceof \App\Models\User) {
            return false;
        }
        if ($user->isSuperAdmin() || ImprovementRequest::isTeamAdmin($user, $teamId)) {
            return true;
        }
        $t = fn (string $key, string $default): string => (string) (config("permission.table_names.{$key}") ?: $default);
        $teamKey = (string) (config('permission.column_names.team_foreign_key') ?: 'team_id');
        $modelKey = (string) (config('permission.column_names.model_morph_key') ?: 'model_id');
        $ids = DB::table($t('permissions', 'permissions'))->whereIn('name', $names)->where('guard_name', 'web')->pluck('id');
        if ($ids->isEmpty()) {
            return false;
        }

        return DB::table($t('model_has_roles', 'model_has_roles').' as mr')
            ->join($t('role_has_permissions', 'role_has_permissions').' as rp', 'rp.role_id', '=', 'mr.role_id')
            ->where("mr.{$modelKey}", $user->getKey())->where('mr.model_type', $user->getMorphClass())
            ->where("mr.{$teamKey}", $teamId)->whereIn('rp.permission_id', $ids)->exists()
            || DB::table($t('model_has_permissions', 'model_has_permissions'))
                ->where($modelKey, $user->getKey())->where('model_type', $user->getMorphClass())
                ->where($teamKey, $teamId)->whereIn('permission_id', $ids)->exists();
    }
}
