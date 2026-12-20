<?php

declare(strict_types=1);

namespace App\Intelligence;

use App\Models\ImprovementRequest;
use App\Models\User;
use App\Modules\ClartoModules;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\PermissionRegistrar;

/**
 * Who may do what in «Inteligencia inmobiliaria» (docs/clarto/inteligencia-inmobiliaria.md §10). Same pattern as
 * ValuationAccess: Spatie permissions held through a role IN the record's team; super administrators and the team's
 * administration always pass; another team never sees anything. Each permission is checked on its own (holding
 * «validar» does not grant «proveedores»). Created by migration 2027_02_01_000002, which also creates the team roles
 * «analista» and «responsable» and gives «staff» (comercial) its set. «valoraciones.*» is not touched.
 *
 * The «propios / validados / asignados» nuances of the comercial column are the screens' job (block 4): this class
 * answers whether the permission is held at all.
 */
final class IntelligenceAccess
{
    public const MODULE = 'inteligencia';

    public const VIEW = 'inteligencia.ver';

    public const CREATE = 'inteligencia.crear';

    public const COMPARABLES = 'inteligencia.comparables';

    public const VALIDATE = 'inteligencia.validar';

    public const SHARE = 'inteligencia.compartir';

    public const RADAR = 'inteligencia.radar';

    public const INVESTORS = 'inteligencia.inversores';

    public const INSTRUCTIONS = 'inteligencia.instrucciones';

    public const PROVIDERS = 'inteligencia.proveedores';

    public const PERMISSIONS = [self::VIEW, self::CREATE, self::COMPARABLES, self::VALIDATE, self::SHARE, self::RADAR, self::INVESTORS, self::INSTRUCTIONS, self::PROVIDERS];

    public const ANALYST = 'analista';

    public const MANAGER = 'responsable';

    /** Comercial = the existing «staff» role. */
    public const SALES = 'staff';

    /** @var array<string, list<string>> role => permissions (§10). «admin» holds them all and passes anyway. */
    public const ROLE_PERMISSIONS = [
        self::SALES => [self::VIEW, self::CREATE, self::COMPARABLES, self::SHARE, self::RADAR, self::INVESTORS],
        self::ANALYST => [self::VIEW, self::CREATE, self::COMPARABLES, self::VALIDATE, self::SHARE, self::RADAR, self::INVESTORS, self::INSTRUCTIONS],
        self::MANAGER => [self::VIEW, self::CREATE, self::COMPARABLES, self::VALIDATE, self::SHARE, self::RADAR, self::INVESTORS, self::INSTRUCTIONS],
        'admin' => self::PERMISSIONS,
    ];

    /**
     * Inmuebles (Shield): what opening a property file and valuing it from its «Detalles» tab needs. Never create or
     * delete. Given to the module's roles of a team (ensureTeamRoles) and to «staff» of a company created later.
     */
    public const PROPERTY_PERMISSIONS = ['ViewAny:Property', 'View:Property', 'Update:Property'];

    public static function allows(?object $user, int|string|null $teamId, string $permission = self::VIEW): bool
    {
        if (! $user instanceof User || $teamId === null) {
            return false;
        }
        if ($user->isSuperAdmin() || ImprovementRequest::isTeamAdmin($user, $teamId)) {
            return true;
        }

        $permissionId = DB::table(self::table('permissions'))->where('name', $permission)->where('guard_name', 'web')->value('id');
        if ($permissionId === null) {
            return false;
        }
        $teamKey = (string) (config('permission.column_names.team_foreign_key') ?: 'team_id');
        $modelKey = (string) (config('permission.column_names.model_morph_key') ?: 'model_id');

        $viaRole = DB::table(self::table('model_has_roles').' as mr')
            ->join(self::table('role_has_permissions').' as rp', 'rp.role_id', '=', 'mr.role_id')
            ->where("mr.{$modelKey}", $user->getKey())->where('mr.model_type', $user->getMorphClass())
            ->where("mr.{$teamKey}", $teamId)->where('rp.permission_id', $permissionId)->exists();

        return $viaRole || DB::table(self::table('model_has_permissions'))
            ->where($modelKey, $user->getKey())->where('model_type', $user->getMorphClass())
            ->where($teamKey, $teamId)->where('permission_id', $permissionId)->exists();
    }

    /** Teams of the user where the permission is held (empty for a guest). @return list<int|string> */
    public static function teamsAllowing(?object $user, string $permission = self::VIEW): array
    {
        if (! $user instanceof User) {
            return [];
        }

        return collect($user->allTeams())->map->getKey()
            ->filter(fn ($teamId): bool => self::allows($user, $teamId, $permission))->values()->all();
    }

    /** «Responsable» sees the providers' consumption without managing providers (§10). */
    public static function canViewUsage(?object $user, int|string|null $teamId): bool
    {
        return self::allows($user, $teamId, self::PROVIDERS) || ($user instanceof User && $teamId !== null && DB::table(self::table('model_has_roles').' as mr')
            ->join(self::table('roles').' as r', 'r.id', '=', 'mr.role_id')
            ->where('mr.'.(config('permission.column_names.model_morph_key') ?: 'model_id'), $user->getKey())->where('mr.model_type', $user->getMorphClass())
            ->where('mr.'.(config('permission.column_names.team_foreign_key') ?: 'team_id'), $teamId)->where('r.name', self::MANAGER)->exists());
    }

    /** The «Inteligencia» menu: the module is on and the user may see studies in that team. */
    public static function menuVisible(?object $user, int|string|null $teamId): bool
    {
        return ClartoModules::switchedOn(self::MODULE) && self::allows($user, $teamId, self::VIEW);
    }

    /**
     * Creates the team roles «analista» and «responsable» with their permissions and the property ones (idempotent; the
     * migration runs it for every company). With $newCompany, also «staff» (comercial) with its set: a company created
     * later has no roles at all (the base roles are only seeded for the first one). An existing company's «staff» keeps
     * what it has.
     */
    public static function ensureTeamRoles(int|string $teamId, bool $newCompany = false): void
    {
        $roles = self::table('roles');
        $permissionIds = DB::table(self::table('permissions'))->whereIn('name', [...self::PERMISSIONS, ...self::PROPERTY_PERMISSIONS])
            ->where('guard_name', 'web')->pluck('id', 'name');
        foreach ($newCompany ? [self::ANALYST, self::MANAGER, self::SALES] : [self::ANALYST, self::MANAGER] as $name) {
            $roleId = DB::table($roles)->where('team_id', $teamId)->where('name', $name)->where('guard_name', 'web')->value('id')
                ?? DB::table($roles)->insertGetId(['team_id' => $teamId, 'name' => $name, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
            self::grant($roleId, $permissionIds->only([...self::ROLE_PERMISSIONS[$name], ...self::PROPERTY_PERMISSIONS])->values()->all());
        }
        rescue(fn () => app(PermissionRegistrar::class)->forgetCachedPermissions(), report: false);
    }

    /**
     * Holds «analista» or «responsable» in some team while the module is on: enough to enter /admin (App\Models\User),
     * where Shield and this class still decide what each screen shows. Checked on the pivot, team-agnostic, as the
     * panel check is (no team context yet).
     */
    public static function holdsModuleRole(User $user): bool
    {
        $modelKey = (string) (config('permission.column_names.model_morph_key') ?: 'model_id');

        return ClartoModules::switchedOn(self::MODULE) && DB::table(self::table('model_has_roles').' as mr')
            ->join(self::table('roles').' as r', 'r.id', '=', 'mr.role_id')
            ->where("mr.{$modelKey}", $user->getKey())->where('mr.model_type', $user->getMorphClass())
            ->whereIn('r.name', [self::ANALYST, self::MANAGER])->exists();
    }

    /** In /admin only through the module's roles: kept to its screens (App\Http\Middleware\IntelligenceOnlyFence). */
    public static function moduleOnly(User $user): bool
    {
        return ! $user->hasAdminAccess() && self::holdsModuleRole($user);
    }

    /** @param  list<int>  $permissionIds */
    public static function grant(int|string $roleId, array $permissionIds): void
    {
        $roleKey = (string) (config('permission.column_names.role_pivot_key') ?: 'role_id');
        $permissionKey = (string) (config('permission.column_names.permission_pivot_key') ?: 'permission_id');
        foreach ($permissionIds as $permissionId) {
            DB::table(self::table('role_has_permissions'))->insertOrIgnore([$roleKey => $roleId, $permissionKey => $permissionId]);
        }
    }

    /** Gates for the screens and documents: teamId is the record's team. */
    public static function defineGates(): void
    {
        foreach (self::PERMISSIONS as $permission) {
            Gate::define($permission, fn (?object $user, int|string|null $teamId = null): bool => self::allows($user, $teamId, $permission));
        }
    }

    private static function table(string $key): string
    {
        return (string) (config("permission.table_names.{$key}") ?: $key);
    }
}
