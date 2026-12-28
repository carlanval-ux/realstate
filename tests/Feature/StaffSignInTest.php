<?php

use App\Filament\Auth\StaffLogin;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Liberu\Foundation\Organizations\Models\Team;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    config(['app.staff_only' => true]);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

function signInUser(string $role, bool $twoFactor = false): User
{
    $team = Team::factory()->create();
    $user = User::factory()->create(['current_team_id' => $team->getKey(), 'password' => Hash::make('Example-Pass-1!')]);
    $team->users()->attach($user);
    setPermissionsTeamId($team->getKey());
    $user->assignRole(Role::findOrCreate($role, 'web'));
    setPermissionsTeamId(null);

    if ($twoFactor) {
        $user->forceFill([
            'two_factor_secret' => encrypt(app(Google2FA::class)->generateSecretKey()),
            'two_factor_recovery_codes' => encrypt(json_encode(['first-code', 'second-code'])),
            'two_factor_confirmed_at' => now(),
        ])->save();
    }

    return $user;
}

function submitPassword(User $user, string $password = 'Example-Pass-1!'): Testable
{
    return Livewire::test(StaffLogin::class)->fillForm(['email' => $user->email, 'password' => $password])->call('authenticate');
}

it('serves the login page of the panel', function (): void {
    $this->get('/admin/login')->assertOk()->assertSeeLivewire(StaffLogin::class)->assertSee(config('app.name'))->assertSee(route('password.request'));
    $this->get('/login')->assertRedirect('/admin/login');
});

it('signs in staff without a second factor in one step', function (string $role): void {
    $user = signInUser($role);

    submitPassword($user)->assertHasNoErrors()->assertRedirect();

    $this->assertAuthenticatedAs($user);
    $this->followingRedirects()->get('/dashboard')->assertOk();
})->with(['super_admin', 'admin', 'staff']);

it('asks for the code of the authenticator app', function (string $role, bool $staffOnly): void {
    config(['app.staff_only' => $staffOnly]);
    $user = signInUser($role, twoFactor: true);

    $login = submitPassword($user)->assertHasNoErrors()->assertNoRedirect();
    $this->assertGuest();

    $login->set('data.multiFactor.app.code', '000000')->call('authenticate')->assertHasErrors(['data.multiFactor.app.code'])->assertSet('data.multiFactor.app.code', null);
    $this->assertGuest();

    $login->call('authenticate')->assertHasErrors(['data.multiFactor.app.code' => 'required']);
    $this->assertGuest();

    $login->set('data.multiFactor.app.code', app(Google2FA::class)->getCurrentOtp(decrypt($user->two_factor_secret)))->call('authenticate')->assertHasNoErrors()->assertRedirect();
    $this->assertAuthenticatedAs($user);
})->with([['super_admin', true], ['staff', true], ['sales_agent', true], ['super_admin', false], ['admin', false], ['staff', false]]);

it('accepts each recovery code once', function (): void {
    $user = signInUser('admin', twoFactor: true);
    $recover = fn (string $code): Testable => submitPassword($user)
        ->set('data.multiFactor.app.useRecoveryCode', true)
        ->set('data.multiFactor.app.recoveryCode', $code)
        ->call('authenticate');

    $recover('unknown-code')->assertHasErrors(['data.multiFactor.app.recoveryCode']);
    $this->assertGuest();

    $recover('first-code')->assertHasNoErrors()->assertRedirect();
    $this->assertAuthenticatedAs($user);
    expect($user->refresh()->recoveryCodes())->toHaveCount(2)->toContain('second-code')->not->toContain('first-code');

    auth()->logout();
    $this->travel(2)->minutes(); // past the limit of attempts per minute
    $recover('first-code')->assertHasErrors(['data.multiFactor.app.recoveryCode']);
    $this->assertGuest();
});

it('signs in after recovering the password', function (bool $twoFactor): void {
    Notification::fake();
    $user = signInUser('staff', $twoFactor);

    $this->post('/forgot-password', ['email' => $user->email])->assertSessionHasNoErrors();
    Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user): bool {
        $this->get('/reset-password/'.$notification->token.'?email='.urlencode($user->email))->assertOk();
        $this->post('/reset-password', ['token' => $notification->token, 'email' => $user->email, 'password' => 'Another-Pass-2!', 'password_confirmation' => 'Another-Pass-2!'])
            ->assertSessionHasNoErrors();

        return true;
    });
    $this->assertGuest();

    submitPassword($user, 'Another-Pass-2!')->assertHasNoErrors();
    expect(auth()->check())->toBe(! $twoFactor);
})->with([false, true]);

it('opens the app panel to staff who work only there', function (string $role): void {
    $user = signInUser($role);

    submitPassword($user)->assertHasNoErrors()->assertRedirect(url('/dashboard'));
    $this->assertAuthenticatedAs($user);
    expect($this->get('/dashboard')->assertRedirect()->headers->get('Location'))->toContain('/app');
    $this->followingRedirects()->get('/dashboard')->assertOk();
    $this->get('/admin')->assertForbidden();
    $this->get('/admin/login')->assertRedirect(url('/dashboard'));
})->with(['host', 'sales_agent']);

it('does not sign in the roles without a staff panel', function (string $role, bool $staffOnly): void {
    config(['app.staff_only' => $staffOnly]);

    submitPassword(signInUser($role))->assertHasErrors(['data.email']);
    $this->assertGuest();

    submitPassword(signInUser($role, twoFactor: true))->assertHasErrors(['data.email']);
    $this->assertGuest();
})->with(['buyer', 'tenant', 'seller', 'landlord', 'contractor'])->with([true, false]);

it('keeps the app panel roles on the site login when the mode is off', function (): void {
    config(['app.staff_only' => false]);

    submitPassword(signInUser('sales_agent'))->assertHasErrors(['data.email']);
    $this->assertGuest();
});

it('issues API tokens without a web session in staff-only mode', function (string $role, bool $staffOnly): void {
    config(['app.staff_only' => $staffOnly]);
    $user = signInUser($role);

    $token = $this->withHeader('Origin', config('app.url'))
        ->postJson('/api/v1/auth/token', ['email' => $user->email, 'password' => 'Example-Pass-1!'])->assertOk()->json('plainTextToken');
    expect(auth('web')->check())->toBe(! $staffOnly);

    auth()->forgetGuards();
    expect($this->get('/app')->isOk())->toBe(! $staffOnly);

    auth()->forgetGuards();
    $this->flushSession()->flushHeaders()->withToken($token)->getJson('/api/v1/auth/user')->assertOk()->assertJsonPath('user.id', $user->id);
})->with(['buyer', 'staff'])->with([true, false]);
