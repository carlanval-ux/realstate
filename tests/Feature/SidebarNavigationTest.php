<?php

use App\Filament\ClartoNavigation;
use App\Filament\MenuPreferences;
use App\Filament\PanelScreens;
use App\Filament\SidebarNavigation;
use App\Http\Middleware\AdminScreenFence;
use App\Http\Middleware\IntelligenceOnlyFence;
use App\Intelligence\IntelligenceAccess;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationManager;
use Illuminate\Support\Facades\DB;
use Liberu\Foundation\Organizations\Models\Team;

/** A person of the team with that role, the role being created when the team does not have it yet. */
function menuUser(Team $team, string $role): User
{
    $user = User::factory()->create(['current_team_id' => $team->id, 'locale' => 'es']);
    $roleId = DB::table('roles')->where(['team_id' => $team->id, 'name' => $role])->value('id')
        ?? DB::table('roles')->insertGetId(['team_id' => $team->id, 'name' => $role, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('model_has_roles')->insert(['role_id' => $roleId, 'model_type' => $user->getMorphClass(), 'model_id' => $user->id, 'team_id' => $team->id]);
    $team->users()->syncWithoutDetaching([$user->id => ['role' => 'editor']]);

    return $user->fresh();
}

/**
 * Pages and resources enter themselves only while the panel asks the manager of the container for the menu.
 *
 * @param  class-string<NavigationManager>  $menu
 * @return array<string, list<string>> group => addresses of its screens, as that menu lists them
 */
function menuOf(string $menu = SidebarNavigation::class): array
{
    app()->instance(NavigationManager::class, new $menu());
    $list = [];
    foreach (Filament::getNavigation() as $group) {
        foreach ($group->getItems() as $item) {
            $list[(string) $group->getLabel()][] = (string) $item->getUrl();
        }
    }

    return $list;
}

beforeEach(function () {
    $this->team = Team::factory()->create(['user_id' => User::factory()->create()->id]);
    $this->enter = function (string $role): User {
        $user = menuUser($this->team, $role);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->team);

        return $user;
    };
});

it('keeps every entry of the old menu that person may open, and adds none', function (string $role) {
    ($this->enter)($role);
    $before = collect(menuOf(NavigationManager::class))->flatten();
    $after = collect(menuOf())->flatten();
    $may = $before->reject(fn (string $url): bool => ClartoNavigation::hiddenFromMenu($url) || ! AdminScreenFence::allowsUrl($url) || ! IntelligenceOnlyFence::allowsUrl($url));

    expect($after->sort()->values()->all())->toBe($may->sort()->values()->all())
        ->and($after->duplicates()->all())->toBe([])->and($after)->not->toBeEmpty();
})->with(['super_admin', 'admin', 'staff', IntelligenceAccess::ANALYST, IntelligenceAccess::MANAGER]);

it('gives a place to every entry of the menu', function () {
    ($this->enter)('super_admin');
    $screens = collect(menuOf())->flatten()->map(PanelScreens::path(...));
    $lost = $screens->reject(fn (string $screen): bool => SidebarNavigation::placeOf($screen) !== null);

    expect($screens)->not->toBeEmpty()->and($lost->values()->all())->toBe([]);
});

it('lists each screen once', function () {
    expect(collect(SidebarNavigation::GROUPS)->flatMap(fn (array $group): array => $group[1])->duplicates()->all())->toBe([]);
});

it('puts administration last and names everything in the three languages', function () {
    ($this->enter)('super_admin');
    foreach (['es', 'en', 'tr'] as $lang) {
        app()->setLocale($lang);
        $names = collect(array_keys(SidebarNavigation::GROUPS))->map(fn (string $key): string => __("navegacion.grupos.{$key}"));
        expect(array_keys(menuOf()))->toBe($names->values()->all())
            ->and($names->filter(fn (string $name): bool => str_contains($name, 'navegacion.'))->all())->toBe([])
            ->and(array_keys(trans('navegacion.pantallas', [], $lang)))->toBe(array_keys(trans('navegacion.pantallas', [], 'es')));
    }
    expect(array_slice(array_keys(SidebarNavigation::GROUPS), -3))->toBe(SidebarNavigation::ADMINISTRATION);
});

it('shows a commercial neither the administration nor what the panel refuses', function () {
    ($this->enter)('staff');
    $screens = collect(menuOf())->flatten()->map(PanelScreens::path(...));

    expect($screens)->not->toBeEmpty()->and($screens->intersect(['manage-site-settings', 'teams', 'activity-logs', 'modulos', 'notas-cobro'])->all())->toBe([]);
    $this->get("/admin/{$this->team->id}/manage-site-settings")->assertForbidden();   // hiding is not what protects it
});

it('keeps each person\'s favourites and folded menu, and nobody else\'s', function () {
    $this->post('/clarto/menu', ['plegado' => true])->assertRedirect();
    $user = ($this->enter)('admin');
    $this->postJson('/clarto/menu', ['favoritos' => ['admin:propietarios', 'admin:']])->assertNoContent();
    $this->postJson('/clarto/menu', ['plegado' => true])->assertNoContent();

    expect(MenuPreferences::of($user))->toBe(['favoritos' => ['admin:propietarios', 'admin:'], 'plegado' => true])
        ->and(MenuPreferences::of(menuUser($this->team, 'staff')))->toBe(['favoritos' => [], 'plegado' => null]);
    foreach ([['https://malo.example'], ['admin:propietarios', 'admin:propietarios'], array_map(fn (int $i): string => "admin:p{$i}", range(0, MenuPreferences::MAX_FAVOURITES))] as $bad) {
        $this->postJson('/clarto/menu', ['favoritos' => $bad])->assertUnprocessable();
    }
});

it('draws the menu, its search and the favourites in the panel', function () {
    ($this->enter)('admin');
    $this->get("/admin/{$this->team->id}")->assertOk()->assertSee('cl-zone--administracion', false)->assertSee('Espacio de trabajo')->assertSee('Buscar en el menú');
});
