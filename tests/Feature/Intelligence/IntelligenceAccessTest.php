<?php

use App\Capture\CaptureAccess;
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
use App\Transfers\TransferAccess;
use App\Valuations\ValuationAccess;
use Filament\Facades\Filament;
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

it('gives a company created later the module roles and a «staff» with its permissions, inmuebles included', function () {
    foreach (IntelligenceAccess::PROPERTY_PERMISSIONS as $name) {
        DB::table('permissions')->insertOrIgnore(['name' => $name, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
    }
    $new = Team::factory()->create(['user_id' => User::factory()->create()->id]);
    IntelligenceAccess::ensureTeamRoles($new->id, newCompany: true);   // idempotent
    $held = fn (string $role): array => DB::table('roles as r')->join('role_has_permissions as rp', 'rp.role_id', '=', 'r.id')
        ->join('permissions as p', 'p.id', '=', 'rp.permission_id')->where('r.team_id', $new->id)->where('r.name', $role)->orderBy('p.name')->pluck('p.name')->all();
    $sales = iiRole(User::factory()->create(), $new, 'staff');
    $analyst = iiRole(User::factory()->create(), $new, IntelligenceAccess::ANALYST);

    expect(DB::table('roles')->where('team_id', $new->id)->orderBy('name')->pluck('name')->all())->toBe([IntelligenceAccess::ANALYST, IntelligenceAccess::MANAGER, 'staff'])
        ->and($held('staff'))->toEqualCanonicalizing([...IntelligenceAccess::ROLE_PERMISSIONS['staff'], ...IntelligenceAccess::PROPERTY_PERMISSIONS, CaptureAccess::SALES, TransferAccess::CALCULATE])
        ->and($held(IntelligenceAccess::ANALYST))->not->toContain(IntelligenceAccess::PROVIDERS, 'Create:Property', 'Delete:Property')
        ->and(IntelligenceAccess::allows($sales, $new->id, IntelligenceAccess::CREATE))->toBeTrue()
        ->and(IntelligenceAccess::allows($sales, $new->id, IntelligenceAccess::VALIDATE))->toBeFalse()
        ->and(IntelligenceAccess::allows($analyst, $new->id, IntelligenceAccess::VALIDATE))->toBeTrue();
});

it('leaves an existing company\'s «staff» as it is when the property migration runs', function () {
    DB::table('permissions')->insertOrIgnore(['name' => 'View:Property', 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
    $staff = DB::table('roles')->where('team_id', $this->team->id)->where('name', 'staff')->value('id');
    DB::table('role_has_permissions')->where('role_id', $staff)->delete();

    (require database_path('migrations/2027_02_07_000001_grant_clarto_intelligence_property_permissions.php'))->up();

    expect(DB::table('role_has_permissions')->where('role_id', $staff)->count())->toBe(0)
        ->and(DB::table('role_has_permissions as rp')->join('roles as r', 'r.id', '=', 'rp.role_id')->join('permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('r.team_id', $this->team->id)->where('p.name', 'View:Property')->orderBy('r.name')->pluck('r.name')->all())->toBe([IntelligenceAccess::ANALYST, IntelligenceAccess::MANAGER]);
});

it('lets «analista» and «responsable» into /admin without «staff», while the module is on', function () {
    $admin = Filament::getPanel('admin');
    $nobody = User::factory()->create();

    expect($this->analyst->canAccessPanel($admin))->toBeTrue()
        ->and($this->manager->canAccessPanel($admin))->toBeTrue()
        ->and($nobody->canAccessPanel($admin))->toBeFalse();

    config(['modules.disabled' => ['clarto-inteligencia']]);
    app()->forgetScopedInstances();
    expect($this->analyst->fresh()->canAccessPanel($admin))->toBeFalse();
});

it('keeps someone in /admin only through those roles inside the module screens', function () {
    $base = '/admin/'.$this->team->id;
    $both = iiRole(iiRole(User::factory()->create(), $this->team, 'staff'), $this->team, IntelligenceAccess::ANALYST);

    $this->actingAs($this->analyst)->get($base.'/inteligencia/estudios')->assertOk();
    $this->actingAs($this->analyst)->get($base.'/manage-site-settings')->assertForbidden();
    $this->actingAs($this->manager)->get($base.'/albaranes')->assertForbidden();
    expect(IntelligenceAccess::moduleOnly($this->analyst))->toBeTrue()
        ->and(IntelligenceAccess::moduleOnly($both))->toBeFalse()
        ->and(IntelligenceAccess::moduleOnly($this->sales))->toBeFalse();
});

it('keeps the valuation permissions as they were', function () {
    expect(DB::table('permissions')->whereIn('name', ValuationAccess::PERMISSIONS)->count())->toBe(2)
        ->and(ValuationAccess::allows($this->analyst, $this->team->id))->toBeFalse()
        ->and(ValuationAccess::allows($this->manager, $this->team->id, ValuationAccess::MANAGE))->toBeFalse();
});

it('only lets «inteligencia.proveedores» change the source order', function () {
    expect(fn () => app(ProviderRegistry::class)->setOrder(['clarto', 'mvi'], $this->manager, $this->team->id))
        ->toThrow(AuthorizationException::class);

    $admin = User::find($this->team->user_id);
    app(ProviderRegistry::class)->setOrder(['clarto', 'mvi'], $admin, $this->team->id);

    expect(array_slice(app(ProviderRegistry::class)->order(), 0, 3))->toBe(['clarto', 'mvi', 'catastro']);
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
