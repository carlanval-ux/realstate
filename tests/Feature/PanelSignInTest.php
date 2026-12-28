<?php

use App\Collaborators\Collaborations;
use App\Collaborators\Collaborator;
use App\Filament\Pages\Auth\ClartoLogin;
use App\Filament\Pages\Auth\CollaboratorLogin;
use App\Models\User;
use App\Modules\ClartoModules;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Hash;
use JoelButcher\Socialstream\Socialstream;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GoogleProvider;
use Laravel\Socialite\Two\User as GoogleUser;
use Liberu\Foundation\Organizations\Models\Team;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    config(['app.staff_only' => true]);
    ClartoModules::enable(Collaborations::MODULE);
});

/** A user with this role, or an external collaborator («colaborador», without team). */
function panelUser(string $role, bool $twoFactor = false): User
{
    $team = Team::factory()->create();
    $user = User::factory()->create(['password' => Hash::make('Example-Pass-1!')]);

    if ($role === 'colaborador') {
        Collaborator::query()->create(['team_id' => $team->getKey(), 'kind' => 'persona', 'name' => 'Example', 'email' => $user->email, 'locale' => 'es', 'user_id' => $user->id, 'status' => Collaborator::ACTIVE]);
    } else {
        $team->users()->attach($user);
        $user->forceFill(['current_team_id' => $team->getKey()])->save();
        setPermissionsTeamId($team->getKey());
        $user->assignRole(Role::findOrCreate($role, 'web'));
        setPermissionsTeamId(null);
    }
    if ($twoFactor) {
        $user->forceFill([
            'two_factor_secret' => encrypt(app(Google2FA::class)->generateSecretKey()),
            'two_factor_recovery_codes' => encrypt(json_encode(['first-code', 'second-code'])),
            'two_factor_confirmed_at' => now(),
        ])->save();
    }

    return $user;
}

/** Sends e-mail and password on the login page of the panel. */
function panelLogin(User $user, string $panel = 'admin'): Testable
{
    Filament::setCurrentPanel(Filament::getPanel($panel));

    return Livewire::test($panel === 'admin' ? ClartoLogin::class : CollaboratorLogin::class)
        ->fillForm(['email' => $user->email, 'password' => 'Example-Pass-1!'])->call('authenticate');
}

function currentCode(User $user): string
{
    return app(Google2FA::class)->getCurrentOtp(decrypt($user->two_factor_secret));
}

dataset('accounts', [['super_admin', 'admin'], ['admin', 'admin'], ['staff', 'admin'], ['colaborador', 'colaboradores']]);

it('serves the login pages with password recovery', function (): void {
    $this->get('/admin/login')->assertOk()->assertSeeLivewire(ClartoLogin::class)->assertSee(['autocomplete="username"', 'name="password"'], false)
        ->assertSee(Filament::getPanel('admin')->hasPasswordReset() ? '/admin/password-reset/request' : '/forgot-password');
    $this->get('/colaboradores/login')->assertOk()->assertSeeLivewire(CollaboratorLogin::class)->assertSee('/colaboradores/password-reset/request');
    $this->get('/app')->assertRedirect();
    $this->followingRedirects()->get('/app')->assertOk()->assertSeeLivewire(ClartoLogin::class);
});

it('signs in accounts without a second factor in one step', function (string $role, string $panel): void {
    $user = panelUser($role);

    panelLogin($user, $panel)->assertHasNoErrors()->assertRedirect();
    $this->assertAuthenticatedAs($user);
    $this->followingRedirects()->get('/'.$panel)->assertOk();
})->with('accounts');

it('asks for the code of the authenticator app', function (string $role, string $panel): void {
    $user = panelUser($role, twoFactor: true);

    $login = panelLogin($user, $panel)->assertHasNoErrors()->assertNoRedirect();
    $this->assertGuest();

    $login->set('data.multiFactor.app.code', '000000')->call('authenticate')
        ->assertHasErrors(['data.multiFactor.app.code'])->assertSet('data.multiFactor.app.code', null);
    $this->assertGuest();

    $login->call('authenticate')->assertHasErrors(['data.multiFactor.app.code' => 'required']);
    $this->assertGuest();

    $login->set('data.multiFactor.app.code', currentCode($user))->call('authenticate')->assertHasNoErrors()->assertRedirect();
    $this->assertAuthenticatedAs($user);
})->with('accounts');

it('accepts each recovery code once', function (string $role, string $panel): void {
    $user = panelUser($role, twoFactor: true);
    $recover = fn (string $code): Testable => panelLogin($user, $panel)
        ->set('data.multiFactor.app.useRecoveryCode', true)->set('data.multiFactor.app.recoveryCode', $code)->call('authenticate');

    $recover('unknown-code')->assertHasErrors(['data.multiFactor.app.recoveryCode']);
    $this->assertGuest();

    $recover('first-code')->assertHasNoErrors()->assertRedirect();
    $this->assertAuthenticatedAs($user);

    auth()->logout();
    $this->travel(2)->minutes(); // past the limit of attempts per minute
    $recover('first-code')->assertHasErrors(['data.multiFactor.app.recoveryCode']);
    $this->assertGuest();
})->with([['staff', 'admin'], ['colaborador', 'colaboradores']]);

it('sends the staff of the app panel there', function (string $role, bool $twoFactor): void {
    $user = panelUser($role, $twoFactor);

    $login = panelLogin($user)->assertHasNoErrors();
    if ($twoFactor) {
        $this->assertGuest();
        $login->set('data.multiFactor.app.code', currentCode($user))->call('authenticate')->assertHasNoErrors();
    }
    $login->assertRedirect(url('/dashboard'));
    $this->assertAuthenticatedAs($user);

    $this->followingRedirects()->get('/app')->assertOk();
    $this->get('/admin')->assertForbidden();
    $this->get('/admin/login')->assertRedirect(url('/dashboard'));
})->with(['host', 'sales_agent'])->with([false, true]);

it('does not sign in accounts without access to the panel', function (string $role, string $panel, bool $twoFactor): void {
    panelLogin(panelUser($role, $twoFactor), $panel)->assertHasErrors(['data.email']);
    $this->assertGuest();
})->with([['buyer', 'admin'], ['tenant', 'admin'], ['seller', 'admin'], ['landlord', 'admin'], ['contractor', 'admin'], ['colaborador', 'admin'], ['staff', 'colaboradores'], ['sales_agent', 'colaboradores']])
    ->with([false, true]);

it('does not sign in disabled accounts', function (string $role, string $panel, bool $twoFactor): void {
    $user = panelUser($role, $twoFactor);
    $user->forceFill(['disabled_at' => now()])->save();

    panelLogin($user, $panel)->assertHasErrors(['data.email']);
    $this->assertGuest();
})->with([['staff', 'admin'], ['sales_agent', 'admin'], ['colaborador', 'colaboradores']])->with([false, true]);

it('does not sign in an account that is disabled during the second step', function (): void {
    $user = panelUser('staff', twoFactor: true);
    $login = panelLogin($user);
    $user->forceFill(['disabled_at' => now()])->save();

    $login->set('data.multiFactor.app.code', currentCode($user))->call('authenticate')->assertHasErrors(['data.email']);
    $this->assertGuest();
});

it('keeps the second factor after Google', function (): void {
    config(['services.google' => ['client_id' => 'example', 'client_secret' => 'example', 'redirect' => '/oauth/google/callback']]);
    $user = panelUser('staff', twoFactor: true);
    foreach ([[panelUser('staff'), 'other'], [$user, 'own']] as [$owner, $id]) {
        Socialstream::$connectedAccountModel::forceCreate(['user_id' => $owner->id, 'provider' => 'google', 'provider_id' => $id, 'email' => 'shared@example.test', 'token' => 'example']);
    }
    $google = (new GoogleUser())->setRaw(['email_verified' => true])->map(['id' => 'own', 'name' => 'Example', 'email' => 'shared@example.test'])->setToken('example')->setExpiresIn(3600);
    Socialite::shouldReceive('driver')->andReturn(Mockery::mock(GoogleProvider::class)->shouldReceive('user')->andReturn($google)->getMock());

    $this->get('/oauth/google/callback?code=example&state=example')->assertRedirect('/two-factor-challenge');
    $this->assertGuest();
    $this->get('/two-factor-challenge')->assertOk();
    $this->post('/two-factor-challenge', ['code' => currentCode($user)])->assertRedirect();
    $this->assertAuthenticatedAs($user);
});

it('issues API tokens without a web session in staff-only mode', function (string $role, bool $staffOnly): void {
    config(['app.staff_only' => $staffOnly]);
    $user = panelUser($role);

    $token = $this->withHeader('Origin', config('app.url'))
        ->postJson('/api/v1/auth/token', ['email' => $user->email, 'password' => 'Example-Pass-1!'])->assertOk()->json('plainTextToken');
    expect(auth('web')->check())->toBe(! $staffOnly);

    auth()->forgetGuards();
    $this->flushSession()->flushHeaders()->withToken($token)->getJson('/api/v1/auth/user')->assertOk()->assertJsonPath('user.id', $user->id);
})->with(['buyer', 'staff'])->with([true, false]);
