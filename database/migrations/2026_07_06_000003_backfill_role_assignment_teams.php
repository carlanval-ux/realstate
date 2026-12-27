<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Replaces the roles-permissions migration of the same name. It moves every
 * assignment to the user's current team, which is only right for databases
 * that had no teams: here it would change access and, when a user holds a role
 * in two teams, break the unique index.
 */
return new class() extends Migration
{
    public function up(): void
    {
        if (DB::table(config('permission.table_names.model_has_roles'))->whereNotNull('team_id')->exists()) {
            return;
        }

        (require base_path('modules/roles-permissions/database/migrations/2026_07_06_000003_backfill_role_assignment_teams.php'))->up();
    }

    public function down(): void
    {
        // The module migration cannot be reversed either.
    }
};
