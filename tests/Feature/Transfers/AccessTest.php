<?php

declare(strict_types=1);

use App\Http\Middleware\IntelligenceOnlyFence;
use App\Intelligence\IntelligenceAccess;
use App\Models\User;
use App\Modules\ClartoModules;
use App\Modules\ModuleStatus;
use App\Transfers\Models\Quote;
use App\Transfers\Models\Tariff;
use App\Transfers\TransferAccess;
use Illuminate\Support\Facades\DB;
use Liberu\Foundation\Organizations\Models\Team;
use Tests\Support\TransferTariff;

beforeEach(function () {
    $this->team = Team::factory()->create(['user_id' => User::factory()->create()->id]);
    $this->other = Team::factory()->create(['user_id' => User::factory()->create()->id]);
    /** A member of the company, with that role in it when one is given. */
    $this->person = function (?string $role, ?Team $team = null): User {
        $team ??= $this->team;
        $user = User::factory()->create(['current_team_id' => $team->id, 'locale' => 'es']);
        $team->users()->syncWithoutDetaching([$user->id => ['role' => 'editor']]);
        if ($role !== null) {
            $roleId = DB::table('roles')->where('team_id', $team->id)->where('name', $role)->value('id')
                ?? DB::table('roles')->insertGetId(['team_id' => $team->id, 'name' => $role, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('model_has_roles')->insert(['role_id' => $roleId, 'model_type' => $user->getMorphClass(), 'model_id' => $user->id, 'team_id' => $team->id]);
        }

        return $user->fresh();
    };
    $this->held = fn (User $user): array => array_values(array_filter(TransferAccess::PERMISSIONS, fn (string $p): bool => TransferAccess::allows($user, $this->team->id, $p)));
});

it('gives each role its set in a company created later, and nothing to anybody else', function (?string $role, array $expected) {
    expect(($this->held)(($this->person)($role)))->toBe($expected);
})->with([
    'comercial' => ['staff', [TransferAccess::CALCULATE]],
    'responsable' => [IntelligenceAccess::MANAGER, [TransferAccess::CALCULATE, TransferAccess::RATES, TransferAccess::ADJUST, TransferAccess::DISCOUNT, TransferAccess::FINANCE, TransferAccess::REVIEW, TransferAccess::SIGN, TransferAccess::DILIGENCE, TransferAccess::BILLING]],
    'admin' => ['admin', TransferAccess::PERMISSIONS],
    'analista' => [IntelligenceAccess::ANALYST, []],
    'sin rol' => [null, []],
]);

it('lets nobody in from another company, without signing in or with the module off', function () {
    expect(($this->held)(($this->person)('admin', $this->other)))->toBe([])
        ->and(($this->held)(($this->person)(IntelligenceAccess::MANAGER, $this->other)))->toBe([])
        ->and(TransferAccess::allows(null, $this->team->id, TransferAccess::CALCULATE))->toBeFalse()
        ->and(TransferAccess::allows(($this->person)('admin'), null, TransferAccess::CALCULATE))->toBeFalse();

    config(['modules.disabled' => ['clarto-traspasos']]);
    expect(($this->held)(($this->person)('admin')))->toBe([]);
});

it('gives the permissions to the roles that already exist, as many times as it runs', function () {
    $staff = DB::table('roles')->where('team_id', $this->team->id)->where('name', 'staff')->value('id');
    DB::table('role_has_permissions')->where('role_id', $staff)->delete();
    $migration = require database_path('migrations/2027_02_24_000002_seed_clarto_transfer_permissions.php');
    $migration->up();
    $migration->up();

    expect(DB::table('permissions')->whereIn('name', TransferAccess::PERMISSIONS)->count())->toBe(10)
        ->and(($this->held)(($this->person)('staff')))->toBe([TransferAccess::CALCULATE]);
});

it('gives the permissions of the file without giving back those somebody has taken away, and takes away only its own', function () {
    $manager = ($this->person)(IntelligenceAccess::MANAGER);
    $rates = DB::table('permissions')->where('name', TransferAccess::RATES)->value('id');
    DB::table('role_has_permissions')->where('permission_id', $rates)->delete();
    $migration = require database_path('migrations/2027_02_25_000002_seed_clarto_transfer_file_permissions.php');
    $migration->down();
    expect(($this->held)($manager))->toBe([TransferAccess::CALCULATE, TransferAccess::ADJUST, TransferAccess::DISCOUNT, TransferAccess::DILIGENCE, TransferAccess::BILLING]);

    $migration->up();
    $migration->up();
    expect(($this->held)($manager))->toBe([TransferAccess::CALCULATE, TransferAccess::ADJUST, TransferAccess::DISCOUNT, TransferAccess::FINANCE, TransferAccess::REVIEW, TransferAccess::SIGN, TransferAccess::DILIGENCE, TransferAccess::BILLING]);
});

it('shows a commercial only the quotes they carry, and who adjusts them all of the company', function () {
    [$sales, $colleague, $manager] = [($this->person)('staff'), ($this->person)('staff'), ($this->person)(IntelligenceAccess::MANAGER)];
    $quote = fn (Team $team, User $user): int => Quote::query()->create(['team_id' => $team->id, 'user_id' => $user->id, 'entrada' => []])->id;
    $own = $quote($this->team, $sales);
    $theirs = $quote($this->team, $colleague);
    $foreign = $quote($this->other, $sales);
    $seen = fn (?User $user, Team $team): array => TransferAccess::limit(Quote::query(), $user, $team->id)->orderBy('id')->pluck('id')->all();

    expect($seen($sales, $this->team))->toBe([$own])
        ->and($seen($manager, $this->team))->toBe([$own, $theirs])
        ->and($seen(($this->person)('admin'), $this->team))->toBe([$own, $theirs])
        ->and($seen($manager, $this->other))->toBe([])
        ->and($seen(null, $this->team))->toBe([])
        ->and($seen(($this->person)('admin', $this->other), $this->other))->toBe([$foreign]);
});

it('opens the screens to whoever may use them, and the fee schedule only to whoever may see it', function (?string $role, bool $quotes, bool $rates) {
    $this->actingAs(($this->person)($role));
    $base = "/admin/{$this->team->id}/traspasos";

    $this->get($base.'/presupuestos')->assertStatus($quotes ? 200 : 403);
    $this->get($base.'/operaciones')->assertStatus($quotes ? 200 : 403);
    $this->get($base.'/operaciones/nueva')->assertStatus($quotes ? 200 : 403);
    $this->get($base.'/tarifas')->assertStatus($rates ? 200 : 403);
})->with([
    'comercial' => ['staff', true, false],
    'responsable' => [IntelligenceAccess::MANAGER, true, true],
    'admin' => ['admin', true, true],
    'analista' => [IntelligenceAccess::ANALYST, false, false],
]);

it('keeps the analyst out by permission: the fence alone would let them through', function () {
    $this->actingAs(($this->person)(IntelligenceAccess::ANALYST));
    $base = "/admin/{$this->team->id}/traspasos";

    expect(IntelligenceOnlyFence::allowsUrl($base))->toBeTrue()->and(IntelligenceOnlyFence::allowsUrl($base.'/tarifas'))->toBeTrue()
        ->and(IntelligenceOnlyFence::allowsUrl("/admin/{$this->team->id}/traspasos-otra-cosa"))->toBeFalse();
    $this->get($base)->assertForbidden();
});

it('is a module that comes on and says when the fee schedule is missing', function () {
    expect(ClartoModules::isImplemented('traspasos'))->toBeTrue()
        ->and(ClartoModules::switchedOn('traspasos'))->toBeTrue()
        ->and(ClartoModules::displayName('traspasos'))->not->toBe('traspasos.modulo.nombre')
        ->and(ClartoModules::status('traspasos'))->toBe(ModuleStatus::PendingConfiguration);

    Tariff::query()->create(['team_id' => $this->team->id, 'valores' => TransferTariff::values()])->approve(($this->person)('admin'), now());
    expect(ClartoModules::status('traspasos'))->toBe(ModuleStatus::Enabled);
});
