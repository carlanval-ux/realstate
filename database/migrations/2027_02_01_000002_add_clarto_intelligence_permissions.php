<?php

declare(strict_types=1);

use App\Intelligence\IntelligenceAccess;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * «Inteligencia inmobiliaria» permissions and roles (docs/clarto/inteligencia-inmobiliaria.md §10). Idempotent:
 * permissions inteligencia.*; team roles «analista» and «responsable» in every existing company (a company created later: call
 * IntelligenceAccess::ensureTeamRoles()); «staff» (comercial) and «admin» receive their set. Everything stays editable
 * from «Roles». valoraciones.ver / valoraciones.gestionar are not touched.
 */
return new class() extends Migration
{
    public function up(): void
    {
        $permissions = config('permission.table_names.permissions', 'permissions');
        foreach (IntelligenceAccess::PERMISSIONS as $name) {
            if (! DB::table($permissions)->where('name', $name)->where('guard_name', 'web')->exists()) {
                DB::table($permissions)->insert(['name' => $name, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
            }
        }

        foreach (DB::table('teams')->pluck('id') as $teamId) {
            IntelligenceAccess::ensureTeamRoles($teamId);
        }

        $ids = DB::table($permissions)->whereIn('name', IntelligenceAccess::PERMISSIONS)->where('guard_name', 'web')->pluck('id', 'name');
        foreach ([IntelligenceAccess::SALES, 'admin'] as $role) {
            foreach (DB::table(config('permission.table_names.roles', 'roles'))->where('name', $role)->where('guard_name', 'web')->pluck('id') as $roleId) {
                IntelligenceAccess::grant($roleId, $ids->only(IntelligenceAccess::ROLE_PERMISSIONS[$role])->values()->all());
            }
        }
        rescue(fn () => app(PermissionRegistrar::class)->forgetCachedPermissions(), report: false);
    }

    public function down(): void
    {
        DB::table(config('permission.table_names.roles', 'roles'))->whereIn('name', [IntelligenceAccess::ANALYST, IntelligenceAccess::MANAGER])->delete();
        DB::table(config('permission.table_names.permissions', 'permissions'))->whereIn('name', IntelligenceAccess::PERMISSIONS)->delete();
    }
};
