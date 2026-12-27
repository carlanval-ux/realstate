<?php

use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Gate;
use JoelButcher\Socialstream\Contracts\GeneratesProviderRedirect;
use JoelButcher\Socialstream\Contracts\OAuthLoginResponse;
use Liberu\Foundation\Identity\Jobs\SyncNewUserToCrm;
use Liberu\Foundation\Identity\Socialstream\Http\Responses\SpaAwareOAuthResponse;
use Liberu\Foundation\IdentityFilament\Resources\UserResource\Pages\CreateUser;
use Liberu\Foundation\IdentityFilament\Resources\UserResource\Pages\EditUser;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\Foundation\RolesPermissions\Models\Role;
use Liberu\RealEstate\Properties\Models\City;
use Liberu\RealEstate\PropertiesFilament\Resources\CityResource;
use Livewire\Livewire;

function actingInAdminPanel(string $role): Team
{
    $team = Team::factory()->create();
    $user = User::factory()->create(['current_team_id' => $team->id]);

    setPermissionsTeamId($team->id);
    $user->assignRole(Role::firstOrCreate(['name' => $role, 'guard_name' => 'web', 'team_id' => $team->id]));
    Gate::before(fn () => true);

    test()->actingAs($user);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setTenant($team);

    return $team;
}

it('stores the signup intent when registering through the api', function () {
    Bus::fake([SyncNewUserToCrm::class]);

    $this->postJson('/api/v1/auth/register', [
        'name' => 'Example Tenant',
        'email' => 'tenant@example.test',
        'password' => 'Str0ng-Example-Pass!',
        'password_confirmation' => 'Str0ng-Example-Pass!',
        'signup_intent' => 'tenant',
    ])->assertCreated();

    $this->assertDatabaseHas('users', ['email' => 'tenant@example.test', 'signup_intent' => 'tenant']);
});

it('attaches api registrations to the configured public team', function () {
    Bus::fake([SyncNewUserToCrm::class]);
    Team::factory()->create();
    $public = Team::factory()->create();

    expect(config('identity'))->toHaveKey('public_team_id');
    config(['identity.public_team_id' => $public->id]);

    $this->postJson('/api/v1/auth/register', [
        'name' => 'Example Buyer',
        'email' => 'buyer@example.test',
        'password' => 'Str0ng-Example-Pass!',
        'password_confirmation' => 'Str0ng-Example-Pass!',
    ])->assertCreated();

    expect(User::firstWhere('email', 'buyer@example.test')->current_team_id)->toBe($public->id);
});

it('does not let a non super admin grant the super admin role', function () {
    $team = actingInAdminPanel('admin');
    $superAdmin = Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web', 'team_id' => $team->id]);
    $target = User::factory()->create();

    Livewire::test(EditUser::class, ['record' => $target->getKey()])
        ->fillForm(['email' => $target->email, 'roles' => [$superAdmin->id]])
        ->call('save')
        ->assertHasFormErrors();

    expect($target->fresh()->isSuperAdmin())->toBeFalse();
});

it('assigns roles from the user form within the current team', function () {
    $team = actingInAdminPanel('super_admin');
    $staff = Role::firstOrCreate(['name' => 'staff', 'guard_name' => 'web', 'team_id' => $team->id]);
    $target = User::factory()->create();

    Livewire::test(EditUser::class, ['record' => $target->getKey()])
        ->fillForm(['email' => $target->email, 'roles' => [$staff->id]])
        ->call('save')
        ->assertHasNoFormErrors();

    $this->assertDatabaseHas('model_has_roles', ['model_id' => $target->id, 'role_id' => $staff->id, 'team_id' => $team->id]);
});

it('attaches users created in the panel to the current team', function () {
    $team = actingInAdminPanel('super_admin');

    Livewire::test(CreateUser::class)
        ->fillForm(['name' => 'Example Staff', 'email' => 'staff@example.test', 'password' => 'Str0ng-Example-Pass!'])
        ->call('create')
        ->assertHasNoFormErrors();

    $created = User::firstWhere('email', 'staff@example.test');
    expect($created->current_team_id)->toBe($team->id)
        ->and($team->users()->whereKey($created->id)->exists())->toBeTrue();
});

it('renders the login page when the telegram login is configured', function () {
    config(['services.telegram.bot_username' => 'example_bot']);

    $this->get('/login')->assertOk()->assertSee(route('oauth.telegram.callback'), false);
});

it('returns social logins started by the spa to the spa', function () {
    config(['services.google' => ['client_id' => 'example', 'client_secret' => 'example', 'redirect' => 'https://example.test/cb']]);
    request()->merge(['spa' => '1']);
    request()->setLaravelSession(session()->driver());

    app(GeneratesProviderRedirect::class)->generate('google');

    expect(session('socialstream.spa_redirect'))->toBeTrue()
        ->and(app(OAuthLoginResponse::class))->toBeInstanceOf(SpaAwareOAuthResponse::class);
});

it('denies geography edits without the permission', function () {
    $this->actingAs(User::factory()->create());

    expect(CityResource::getEditAuthorizationResponse(new City())->denied())->toBeTrue()
        ->and(CityResource::getCreateAuthorizationResponse()->denied())->toBeTrue()
        ->and(CityResource::canViewAny())->toBeFalse();
});
