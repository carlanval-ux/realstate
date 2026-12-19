<?php

use App\Intelligence\Data\Contracts\Provenance;
use App\Intelligence\Data\Models\Listing;
use App\Intelligence\Data\Models\Source;
use App\Intelligence\Data\Models\Study;
use App\Intelligence\Data\ProviderRegistry;
use App\Intelligence\IntelligenceAccess;
use App\Models\User;
use App\Modules\ClartoModules;
use App\Modules\ModuleDisabled;
use App\Modules\ModuleStatus;
use App\Valuations\ValuationAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Liberu\Foundation\Organizations\Models\Team;

/** Puts the user in the team with that role (as «Roles» does), creating «staff» like the package seeder. */
function iiRole(User $user, Team $team, string $role): User
{
    $roleId = DB::table('roles')->where('team_id', $team->id)->where('name', $role)->value('id')
        ?? DB::table('roles')->insertGetId(['team_id' => $team->id, 'name' => $role, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('model_has_roles')->insertOrIgnore(['role_id' => $roleId, 'model_type' => $user->getMorphClass(), 'model_id' => $user->id, 'team_id' => $team->id]);
    $team->users()->syncWithoutDetaching([$user->id => ['role' => 'editor']]);

    return $user->fresh();
}

/** Runs the permissions migration again (it must be idempotent; it also gives «staff» its set). */
function iiMigratePermissions(): void
{
    (require database_path('migrations/2027_02_01_000002_add_clarto_intelligence_permissions.php'))->up();
}

beforeEach(function () {
    $this->team = Team::factory()->create(['user_id' => User::factory()->create()->id]);
    $this->other = Team::factory()->create(['user_id' => User::factory()->create()->id]);
    $this->sales = iiRole(User::factory()->create(), $this->team, 'staff');
    $this->analyst = iiRole(User::factory()->create(), $this->team, IntelligenceAccess::ANALYST);
    $this->manager = iiRole(User::factory()->create(), $this->team, IntelligenceAccess::MANAGER);
    $this->outsider = iiRole(User::factory()->create(), $this->other, IntelligenceAccess::ANALYST);
    iiMigratePermissions();
});

it('creates the nine permissions and the team roles idempotently', function () {
    iiMigratePermissions();
    iiMigratePermissions();

    expect(DB::table('permissions')->whereIn('name', IntelligenceAccess::PERMISSIONS)->count())->toBe(9);
    foreach ([$this->team, $this->other] as $team) {
        foreach ([IntelligenceAccess::ANALYST, IntelligenceAccess::MANAGER] as $role) {
            expect(DB::table('roles')->where('team_id', $team->id)->where('name', $role)->count())->toBe(1);
        }
    }
});

it('follows the role table of §10', function () {
    $can = fn (User $u, string $p): bool => IntelligenceAccess::allows($u, $this->team->id, $p);

    // Comercial (staff)
    expect($can($this->sales, IntelligenceAccess::VIEW))->toBeTrue()
        ->and($can($this->sales, IntelligenceAccess::CREATE))->toBeTrue()
        ->and($can($this->sales, IntelligenceAccess::SHARE))->toBeTrue()
        ->and($can($this->sales, IntelligenceAccess::VALIDATE))->toBeFalse()
        ->and($can($this->sales, IntelligenceAccess::INSTRUCTIONS))->toBeFalse()
        ->and($can($this->sales, IntelligenceAccess::PROVIDERS))->toBeFalse();
    // Analista
    expect($can($this->analyst, IntelligenceAccess::VALIDATE))->toBeTrue()
        ->and($can($this->analyst, IntelligenceAccess::INSTRUCTIONS))->toBeTrue()
        ->and($can($this->analyst, IntelligenceAccess::PROVIDERS))->toBeFalse();
    // Responsable: no providers, but sees their consumption
    expect($can($this->manager, IntelligenceAccess::VALIDATE))->toBeTrue()
        ->and($can($this->manager, IntelligenceAccess::PROVIDERS))->toBeFalse()
        ->and(IntelligenceAccess::canViewUsage($this->manager, $this->team->id))->toBeTrue()
        ->and(IntelligenceAccess::canViewUsage($this->analyst, $this->team->id))->toBeFalse();
    // The team's administration passes always
    expect($can(User::find($this->team->user_id), IntelligenceAccess::PROVIDERS))->toBeTrue();
});

it('lets nobody from another team see anything', function () {
    $study = Study::query()->create(['team_id' => $this->team->id, 'tipo' => 'valoracion']);
    $clarto = Source::key('clarto');
    $own = Listing::query()->create(['team_id' => $this->team->id, 'source_id' => $clarto->id, 'procedencia' => Provenance::Observado, 'obtenido_en' => now(), 'precio' => 200000]);
    $shared = Listing::query()->create(['team_id' => null, 'source_id' => $clarto->id, 'procedencia' => Provenance::Observado, 'obtenido_en' => now(), 'precio' => 150000]);

    expect(IntelligenceAccess::allows($this->outsider, $this->team->id, IntelligenceAccess::VIEW))->toBeFalse()
        ->and(Study::query()->visibleTo($this->outsider)->pluck('id')->all())->toBe([])
        ->and(Study::query()->visibleTo($this->sales)->pluck('id')->all())->toBe([$study->id])
        ->and(Listing::query()->visibleTo($this->outsider)->pluck('id')->all())->toBe([$shared->id])
        ->and(Listing::query()->visibleTo($this->sales)->orderBy('id')->pluck('id')->all())->toBe([$own->id, $shared->id])
        ->and(Study::query()->visibleTo(null)->count())->toBe(0);
});

it('creates the roles in a company created later, on request and without touching the package catalog', function () {
    $new = Team::factory()->create(['user_id' => User::factory()->create()->id]);
    expect(DB::table('roles')->where('team_id', $new->id)->count())->toBe(0);

    IntelligenceAccess::ensureTeamRoles($new->id);
    IntelligenceAccess::ensureTeamRoles($new->id);

    expect(DB::table('roles')->where('team_id', $new->id)->whereIn('name', [IntelligenceAccess::ANALYST, IntelligenceAccess::MANAGER])->count())->toBe(2);
    $analyst = iiRole(User::factory()->create(), $new, IntelligenceAccess::ANALYST);
    expect(IntelligenceAccess::allows($analyst, $new->id, IntelligenceAccess::VALIDATE))->toBeTrue();
});

it('keeps the valuation permissions as they were', function () {
    expect(DB::table('permissions')->whereIn('name', ValuationAccess::PERMISSIONS)->count())->toBe(2)
        ->and(ValuationAccess::allows($this->analyst, $this->team->id))->toBeFalse()
        ->and(ValuationAccess::allows($this->manager, $this->team->id, ValuationAccess::MANAGE))->toBeFalse();
});

it('only lets «inteligencia.proveedores» change the source order', function () {
    expect(fn () => app(ProviderRegistry::class)->setOrder(['casafari', 'lystos'], $this->manager, $this->team->id))
        ->toThrow(AuthorizationException::class);

    $admin = User::find($this->team->user_id);
    app(ProviderRegistry::class)->setOrder(['casafari', 'lystos'], $admin, $this->team->id);

    expect(array_slice(app(ProviderRegistry::class)->order(), 0, 3))->toBe(['casafari', 'lystos', 'idealista']);
});

it('is a module of its own with a switch that stops new operations without deleting anything', function () {
    expect(ClartoModules::keys())->toContain('inteligencia')->toContain('valoraciones')
        ->and(ClartoModules::displayName('inteligencia'))->toBe(__('inteligencia.modulo.nombre'))
        ->and(ClartoModules::isImplemented('inteligencia'))->toBeTrue()
        ->and(ClartoModules::status('inteligencia'))->toBe(ModuleStatus::Enabled)
        ->and(IntelligenceAccess::menuVisible($this->sales, $this->team->id))->toBeTrue();

    $study = Study::query()->create(['team_id' => $this->team->id, 'tipo' => 'mercado']);
    config(['modules.disabled' => ['clarto-inteligencia']]);
    app()->forgetScopedInstances();

    expect(ClartoModules::status('inteligencia'))->toBe(ModuleStatus::Disabled)
        ->and(IntelligenceAccess::menuVisible($this->sales, $this->team->id))->toBeFalse()
        ->and(fn () => ClartoModules::ensureEnabled('inteligencia'))->toThrow(ModuleDisabled::class)
        ->and(Study::query()->whereKey($study->id)->exists())->toBeTrue()
        ->and(ClartoModules::switchedOn('valoraciones'))->toBeTrue();
});
