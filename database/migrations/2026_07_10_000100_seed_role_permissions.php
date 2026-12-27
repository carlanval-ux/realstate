<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Replaces the roles-permissions migration of the same name, which resets the
 * permissions of the global system roles. Grants made before it are kept.
 */
return new class() extends Migration
{
    public function up(): void
    {
        $table = config('permission.table_names.role_has_permissions');
        $grants = DB::table($table)->get()->map(fn (object $grant): array => (array) $grant);

        (require base_path('modules/roles-permissions/database/migrations/2026_07_10_000100_seed_role_permissions.php'))->up();

        $grants->chunk(500)->each(fn ($chunk) => DB::table($table)->insertOrIgnore($chunk->all()));
        app('cache')->forget(config('permission.cache.key'));
    }

    public function down(): void
    {
        // The module migration cannot be reversed either.
    }
};
