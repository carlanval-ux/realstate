<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

pest()->extend(TestCase::class)->in('Unit');

// The runtime-selection rule reads config('modules.*'), which needs a booted container.
pest()->extend(TestCase::class)->in('Architecture');

/** Grants permissions through a role of the team, leaving no permission team set, as in a new request. */
function grantTeamPermissions(User $user, array $permissions, int $teamId): User
{
    setPermissionsTeamId($teamId);
    $role = Role::create(['name' => 'test-role-'.$user->getKey(), 'guard_name' => 'web', 'team_id' => $teamId]);
    $role->givePermissionTo(array_map(fn (string $permission) => Permission::findOrCreate($permission, 'web'), $permissions));
    $user->assignRole($role);
    setPermissionsTeamId(null);

    return $user->unsetRelation('roles')->unsetRelation('permissions');
}
