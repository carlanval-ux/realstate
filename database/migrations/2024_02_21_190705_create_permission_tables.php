<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Replaces the roles-permissions migration of the same name, which was called
 * 2026_06_29_124225_create_permission_tables in earlier releases and would try
 * to create the tables again on databases that already have them.
 */
return new class() extends Migration
{
    public function up(): void
    {
        $tables = config('permission.table_names');

        if (! Schema::hasTable($tables['permissions'])) {
            $this->moduleMigration()->up();

            return;
        }

        // Earlier releases kept team_id in the primary key, so it could not be null.
        $this->makeTeamNullable($tables['model_has_permissions'], 'permission_id', 'model_has_permissions_permission_model_type_primary');
        $this->makeTeamNullable($tables['model_has_roles'], 'role_id', 'model_has_roles_role_model_type_primary');
    }

    public function down(): void
    {
        $this->moduleMigration()->down();
    }

    private function makeTeamNullable(string $table, string $pivotKey, string $index): void
    {
        $team = collect(Schema::getColumns($table))->firstWhere('name', 'team_id');

        if ($team === null || $team['nullable']) {
            return;
        }

        // One guarded step at a time: MySQL cannot roll back schema changes, so
        // an interrupted run has to be able to continue.
        $columns = ['team_id', $pivotKey, 'model_id', 'model_type'];

        if (Schema::hasIndex($table, $columns, 'primary')) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropPrimary($index));
        }

        if (! Schema::hasIndex($table, $columns, 'unique')) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->unique($columns, $index));
        }

        Schema::table($table, fn (Blueprint $blueprint) => $blueprint->unsignedBigInteger('team_id')->nullable()->change());
    }

    private function moduleMigration(): Migration
    {
        return require base_path('modules/roles-permissions/database/migrations/2024_02_21_190705_create_permission_tables.php');
    }
};
