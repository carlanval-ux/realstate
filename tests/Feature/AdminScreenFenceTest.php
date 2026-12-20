<?php

use App\Http\Middleware\AdminScreenFence;
use App\Models\User;
use App\Valuations\ValuationAccess;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Liberu\Foundation\Organizations\Models\Team;

/** Puts the user in the team with that role, creating the role when the team does not have it yet. */
function fenceRole(User $user, Team $team, string $role): User
{
    $roleId = DB::table('roles')->where('team_id', $team->id)->where('name', $role)->value('id')
        ?? DB::table('roles')->insertGetId(['team_id' => $team->id, 'name' => $role, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('model_has_roles')->insertOrIgnore(['role_id' => $roleId, 'model_type' => $user->getMorphClass(), 'model_id' => $user->id, 'team_id' => $team->id]);
    $team->users()->syncWithoutDetaching([$user->id => ['role' => 'editor']]);
    $user->forceFill(['current_team_id' => $team->id])->save();

    return $user->fresh();
}

/** Screens that only asked for panel access before (inventory of the PR): administration of the company only. */
const FENCE_ADMIN_SCREENS = [
    'albaranes', 'articulos-albaran', 'notas-cobro', 'colaboradores', 'estadisticas', 'news-articles', 'property-saved-searches',
    'propietarios', 'propietarios-pendientes', 'solicitudes-inmuebles', 'solicitudes-por-vincular', 'solicitudes-ajustes',
    'whatsapp-enviados', 'manage-site-settings', 'teams',
];

beforeEach(function () {
    $this->team = Team::factory()->create(['user_id' => User::factory()->create()->id]);
    $this->staff = fenceRole(User::factory()->create(), $this->team, 'staff');
    $this->admin = fenceRole(User::factory()->create(), $this->team, 'admin');
    $this->base = '/admin/'.$this->team->id;
});

it('refuses those screens to a «staff» without permissions', function (string $screen) {
    $this->actingAs($this->staff)->get("{$this->base}/{$screen}")->assertForbidden();
})->with(FENCE_ADMIN_SCREENS);

it('opens them to the company administrator', function (string $screen) {
    $this->actingAs($this->admin)->get("{$this->base}/{$screen}")->assertOk();
})->with(FENCE_ADMIN_SCREENS);

it('asks for «valoraciones.ver» on both valuation lists', function () {
    foreach (['valoraciones', 'valoraciones-manuales'] as $screen) {
        $this->actingAs($this->staff)->get("{$this->base}/{$screen}")->assertForbidden();
        $this->actingAs($this->admin)->get("{$this->base}/{$screen}")->assertOk();
    }

    $roleId = DB::table('roles')->where(['team_id' => $this->team->id, 'name' => 'staff'])->value('id');
    $permission = DB::table('permissions')->where('name', ValuationAccess::VIEW)->value('id')
        ?? DB::table('permissions')->insertGetId(['name' => ValuationAccess::VIEW, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('role_has_permissions')->insert(['role_id' => $roleId, 'permission_id' => $permission]);

    $this->actingAs($this->staff)->get("{$this->base}/valoraciones")->assertOk();
    $this->actingAs($this->staff)->get("{$this->base}/albaranes")->assertForbidden();
});

it('keeps the technical overviews for super administrators only', function () {
    $this->actingAs($this->admin)->get("{$this->base}/overview-search")->assertForbidden();
});

it('keeps the summary, the manual and «Incidencias y mejoras» open to everyone in the panel', function (string $screen) {
    $this->actingAs($this->staff)->get($this->base.$screen)->assertOk();
})->with(['', '/manual', '/solicitud-mejoras']);

it('hides the refused screens from the menu and the global search', function () {
    $this->actingAs($this->staff);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setTenant($this->team);
    expect(AdminScreenFence::navigationCss())->toContain('a[href$="/albaranes"]')->toContain('a[href$="/manage-site-settings"]')
        ->and(AdminScreenFence::allowsUrl("http://x{$this->base}/albaranes/5/edit"))->toBeFalse()
        ->and(AdminScreenFence::allowsUrl("http://x{$this->base}/manual"))->toBeTrue();

    $this->actingAs($this->admin);
    expect(AdminScreenFence::navigationCss())->toBe('')
        ->and(AdminScreenFence::allowsUrl("http://x{$this->base}/albaranes/5/edit"))->toBeTrue();
});
