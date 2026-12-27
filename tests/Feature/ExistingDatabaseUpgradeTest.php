<?php

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\Foundation\RolesPermissions\Models\Permission;
use Liberu\Foundation\RolesPermissions\Models\Role;

it('upgrades a database created by an earlier release without losing rows', function () {
    // Back to the earlier schema: team_id in the pivot keys, no invitation token.
    foreach (['model_has_roles' => 'role_id', 'model_has_permissions' => 'permission_id'] as $table => $key) {
        Schema::drop($table);
        Schema::create($table, function (Blueprint $blueprint) use ($table, $key): void {
            $blueprint->unsignedBigInteger($key);
            $blueprint->string('model_type');
            $blueprint->unsignedBigInteger('model_id');
            $blueprint->unsignedBigInteger('team_id');
            $blueprint->primary(['team_id', $key, 'model_id', 'model_type'], "{$table}_".($key === 'role_id' ? 'role' : 'permission').'_model_type_primary');
        });
    }
    Schema::table('team_invitations', function (Blueprint $table): void {
        $table->dropUnique(['token']);
        $table->dropColumn('token');
    });
    Schema::table('users', fn (Blueprint $table) => $table->dropColumn('signup_intent'));
    DB::table('migrations')->whereIn('migration', [
        '2024_02_21_190705_create_permission_tables',
        '2026_07_06_000003_backfill_role_assignment_teams',
        '2026_07_10_000100_seed_role_permissions',
        '2026_08_23_000000_add_token_to_team_invitations_table',
        '2026_08_24_050000_make_invitation_token_nullable',
        '2026_09_04_190000_add_signup_intent_to_users_table',
    ])->delete();

    [$first, $second] = Team::factory()->count(2)->create()->all();
    $user = User::factory()->create(['current_team_id' => $first->id]);
    $role = Role::query()->whereNull('team_id')->where('name', 'admin')->firstOrFail();
    $permission = Permission::create(['name' => 'custom_permission', 'guard_name' => 'web']);

    DB::table('role_has_permissions')->insert(['role_id' => $role->id, 'permission_id' => $permission->id]);
    // The same role in two teams: the module backfill would merge both rows.
    foreach ([$first, $second] as $team) {
        DB::table('model_has_roles')->insert(['role_id' => $role->id, 'model_type' => $user->getMorphClass(), 'model_id' => $user->id, 'team_id' => $team->id]);
    }
    DB::table('model_has_permissions')->insert(['permission_id' => $permission->id, 'model_type' => $user->getMorphClass(), 'model_id' => $user->id, 'team_id' => $second->id]);
    DB::table('team_invitations')->insert(['team_id' => $first->id, 'email' => 'invited@example.test', 'role' => 'staff']);

    $tables = ['users', 'roles', 'permissions', 'role_has_permissions', 'model_has_roles', 'model_has_permissions', 'team_invitations'];
    $before = collect($tables)->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->get()]);

    $this->artisan('migrate', ['--force' => true])->assertSuccessful();

    foreach ($before as $table => $rows) {
        foreach ($rows as $row) {
            $this->assertDatabaseHas($table, (array) $row);
        }
    }
    expect(DB::table('model_has_roles')->count())->toBe(2)
        ->and(Schema::hasColumn('users', 'signup_intent'))->toBeTrue()
        ->and(Schema::hasColumn('team_invitations', 'token'))->toBeTrue();

    foreach (['model_has_roles', 'model_has_permissions'] as $table) {
        expect(collect(Schema::getColumns($table))->firstWhere('name', 'team_id')['nullable'])->toBeTrue();
    }
});
