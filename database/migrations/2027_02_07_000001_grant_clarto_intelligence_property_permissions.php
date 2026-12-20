<?php

declare(strict_types=1);

use App\Intelligence\IntelligenceAccess;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * «analista» and «responsable» of every existing company get the property permissions the module needs (open the file
 * and value it from «Detalles»: IntelligenceAccess::PROPERTY_PERMISSIONS). Idempotent; «staff» and «admin» untouched.
 */
return new class() extends Migration
{
    public function up(): void
    {
        foreach (DB::table('teams')->pluck('id') as $teamId) {
            IntelligenceAccess::ensureTeamRoles($teamId);
        }
    }

    public function down(): void
    {
        $permissions = DB::table(config('permission.table_names.permissions', 'permissions'))->whereIn('name', IntelligenceAccess::PROPERTY_PERMISSIONS)->pluck('id');
        $roles = DB::table(config('permission.table_names.roles', 'roles'))->whereIn('name', [IntelligenceAccess::ANALYST, IntelligenceAccess::MANAGER])->pluck('id');
        DB::table(config('permission.table_names.role_has_permissions', 'role_has_permissions'))->whereIn('role_id', $roles)->whereIn('permission_id', $permissions)->delete();
    }
};
