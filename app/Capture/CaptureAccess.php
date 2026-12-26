<?php

declare(strict_types=1);

namespace App\Capture;

use App\Capture\Models\Opportunity;
use App\Intelligence\IntelligenceAccess;
use App\Modules\ClartoModules;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * Who does what in «Captación automatizada», on the roles each company already has. Permissions are looked up as those of
 * «Inteligencia inmobiliaria» are: through a role in that company; its administration always passes.
 */
final class CaptureAccess
{
    public const MODULE = 'captacion-automatizada';

    /** Figures of the whole company, without anybody's data. */
    public const METRICS = 'captacion_auto.metricas';

    /** Their own opportunities and appointments. */
    public const SALES = 'captacion_auto.comercial';

    /** Every opportunity: review, assign, pause campaigns and stop everything. */
    public const OPERATE = 'captacion_auto.operar';

    /** Settings, texts, campaigns, integrations and starting again after a stop. */
    public const CONFIGURE = 'captacion_auto.configurar';

    public const PERMISSIONS = [self::METRICS, self::SALES, self::OPERATE, self::CONFIGURE];

    /** @var array<string, list<string>> */
    public const ROLE_PERMISSIONS = [
        IntelligenceAccess::SALES => [self::SALES],
        IntelligenceAccess::ANALYST => [self::METRICS],
        IntelligenceAccess::MANAGER => [self::METRICS, self::SALES, self::OPERATE],
        'admin' => self::PERMISSIONS,
    ];

    /** The module is on and the person holds any of the permissions in that company. */
    public static function allows(?object $user, int|string|null $teamId, string ...$permissions): bool
    {
        if (! ClartoModules::switchedOn(self::MODULE)) {
            return false;
        }
        foreach ($permissions as $permission) {
            if (IntelligenceAccess::allows($user, $teamId, $permission)) {
                return true;
            }
        }

        return false;
    }

    /**
     * What that person may see: everything, or only what they carry.
     *
     * @param  Builder<Opportunity>  $query
     * @return Builder<Opportunity>
     */
    public static function limit(Builder $query, ?object $user, int|string|null $teamId): Builder
    {
        $query->where('team_id', $teamId);

        return self::allows($user, $teamId, self::OPERATE) ? $query : $query->where('responsable_id', $user?->getKey() ?? 0);
    }

    /** Gives each role its set, in one company or in all. A role that does not exist is not created. */
    public static function grantToRoles(int|string|null $teamId = null): void
    {
        $ids = DB::table(config('permission.table_names.permissions', 'permissions'))->whereIn('name', self::PERMISSIONS)->where('guard_name', 'web')->pluck('id', 'name');
        foreach (self::ROLE_PERMISSIONS as $role => $permissions) {
            $roles = DB::table(config('permission.table_names.roles', 'roles'))->where('name', $role)->where('guard_name', 'web')
                ->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId))->pluck('id');
            foreach ($roles as $roleId) {
                IntelligenceAccess::grant($roleId, $ids->only($permissions)->values()->all());
            }
        }
        rescue(fn () => app(PermissionRegistrar::class)->forgetCachedPermissions(), report: false);
    }
}
