<?php

use App\Filament\Intelligence\Prompts\AiInstructionsPage;
use App\Intelligence\Ai\AiLimit;
use App\Intelligence\Ai\AiPrompt;
use App\Intelligence\Ai\StudyAnalyst;
use App\Intelligence\IntelligenceAccess;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Liberu\Foundation\Organizations\Models\Team;
use Livewire\Livewire;

/* «Instrucciones de IA» in the admin panel (issue #197): edit, version, go back, limits; who may enter. */

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->team = Team::factory()->create(['user_id' => $this->owner->id]);
    $this->owner->forceFill(['current_team_id' => $this->team->id])->save();
    (require database_path('migrations/2027_02_01_000002_add_clarto_intelligence_permissions.php'))->up();
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

it('is a page of the admin panel', function () {
    expect(Filament::getPanel('admin')->getPages())->toContain(AiInstructionsPage::class);
});

it('saves versions, goes back to an older one and saves the limits', function () {
    iiActAs($this->owner, $this->team);
    $page = Livewire::test(AiInstructionsPage::class)->assertOk()->assertSee('Instrucciones por flujo')
        ->assertSet('data.instrucciones', StudyAnalyst::QUERY_INSTRUCTIONS);

    $page->fillForm(['instrucciones' => 'Versión uno de las instrucciones del analista.', 'nota' => 'uno'])->call('save')->assertHasNoFormErrors();
    $page->fillForm(['instrucciones' => 'Versión dos de las instrucciones del analista.', 'modelo' => 'proveedor/modelo'])->call('save');
    expect(AiPrompt::active(StudyAnalyst::FLOW_QUERY)->version)->toBe(2);

    $page->callTableAction('restore', AiPrompt::query()->where('version', 1)->sole());
    expect(AiPrompt::active(StudyAnalyst::FLOW_QUERY)->only(['version', 'instrucciones', 'autor_id']))
        ->toBe(['version' => 3, 'instrucciones' => 'Versión uno de las instrucciones del analista.', 'autor_id' => $this->owner->id]);

    $page->fillForm(['flujo' => StudyAnalyst::FLOW_EXPLAIN])->assertSet('flow', StudyAnalyst::FLOW_EXPLAIN)
        ->assertSet('data.instrucciones', StudyAnalyst::EXPLAIN_INSTRUCTIONS);

    $page->fillForm(['limite_equipo' => '25', 'limite_usuario' => '5', 'aviso_pct' => 75], 'limitsForm')->call('saveLimits');
    expect(AiLimit::forTeam($this->team->id)->only(['limite_equipo', 'limite_usuario', 'aviso_pct']))
        ->toBe(['limite_equipo' => 25.0, 'limite_usuario' => 5.0, 'aviso_pct' => 75]);
});

it('keeps the comercial out and lets the analyst edit without touching the limits', function () {
    $role = fn (string $name): int => DB::table('roles')->where('team_id', $this->team->id)->where('name', $name)->value('id')
        ?? DB::table('roles')->insertGetId(['team_id' => $this->team->id, 'name' => $name, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
    $member = function (string $roleName) use ($role): User {
        $user = User::factory()->create(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($user, ['role' => 'editor']);
        DB::table('model_has_roles')->insert(['role_id' => $role($roleName), 'model_type' => $user->getMorphClass(), 'model_id' => $user->id, 'team_id' => $this->team->id]);

        return $user;
    };
    $sales = $member('staff');
    $analyst = $member(IntelligenceAccess::ANALYST);
    (require database_path('migrations/2027_02_01_000002_add_clarto_intelligence_permissions.php'))->up();

    iiActAs($sales, $this->team);
    expect(AiInstructionsPage::canAccess())->toBeFalse();

    iiActAs($analyst, $this->team);
    expect(AiInstructionsPage::canAccess())->toBeTrue();
    Livewire::test(AiInstructionsPage::class)->assertOk()
        ->fillForm(['instrucciones' => 'Instrucciones que escribe la analista del equipo.'])->call('save')
        ->call('saveLimits')->assertForbidden();
    expect(AiPrompt::active(StudyAnalyst::FLOW_QUERY)->autor_id)->toBe($analyst->id)
        ->and(AiLimit::query()->count())->toBe(0);
});

/** Signs in and enters the team, as the panel does. */
function iiActAs(User $user, Team $team): void
{
    test()->actingAs($user);
    Filament::setTenant($team);
}
