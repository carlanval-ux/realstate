<?php

use App\Models\User;
use Illuminate\Testing\TestResponse;
use JoelButcher\Socialstream\Socialstream;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GoogleProvider;
use Laravel\Socialite\Two\User as SocialiteUser;
use PragmaRX\Google2FA\Google2FA;

function socialUser(string $provider, string $id, bool $twoFactor = false): User
{
    $user = User::factory()->create();
    Socialstream::$connectedAccountModel::forceCreate(['user_id' => $user->id, 'provider' => $provider, 'provider_id' => $id, 'email' => 'shared@example.test', 'token' => 'example']);

    if ($twoFactor) {
        $user->forceFill([
            'two_factor_secret' => encrypt(app(Google2FA::class)->generateSecretKey()),
            'two_factor_recovery_codes' => encrypt(json_encode(['first-code'])),
            'two_factor_confirmed_at' => now(),
        ])->save();
    }

    return $user;
}

function socialCallback(string $provider, string $id): TestResponse
{
    if ($provider === 'telegram') {
        config(['services.telegram.bot_token' => 'example']);
        $data = ['auth_date' => (string) now()->timestamp, 'first_name' => 'Example', 'id' => $id];
        $text = collect($data)->map(fn (string $value, string $key): string => "{$key}={$value}")->implode("\n");

        return test()->get('/oauth/telegram/verify?'.http_build_query([...$data, 'hash' => hash_hmac('sha256', $text, hash('sha256', 'example', true))]));
    }

    config(['socialstream.providers' => ['google'], 'services.google' => ['client_id' => 'example', 'client_secret' => 'example', 'redirect' => '/oauth/google/callback']]);
    $account = (new SocialiteUser())->map(['id' => $id, 'name' => 'Example', 'email' => 'shared@example.test'])->setToken('example')->setExpiresIn(3600);
    Socialite::shouldReceive('driver')->andReturn(Mockery::mock(GoogleProvider::class)->shouldReceive('user')->andReturn($account)->getMock());

    return test()->get('/oauth/google/callback?code=example&state=example');
}

it('signs in the user of the connected account', function (string $provider): void {
    socialUser($provider, '1', twoFactor: true);
    $user = socialUser($provider, '2');

    socialCallback($provider, '2')->assertRedirect('/dashboard');
    $this->assertAuthenticatedAs($user);
})->with(['google', 'telegram']);

it('asks for the second factor of the connected account', function (string $provider): void {
    socialUser($provider, '1');
    $user = socialUser($provider, '2', twoFactor: true);

    socialCallback($provider, '2')->assertRedirect('/two-factor-challenge');
    $this->assertGuest();

    $this->post('/two-factor-challenge', ['code' => '000000'])->assertRedirect('/two-factor-challenge');
    $this->assertGuest();

    socialCallback($provider, '2');
    $this->post('/two-factor-challenge', ['code' => app(Google2FA::class)->getCurrentOtp(decrypt($user->two_factor_secret))])->assertRedirect('/dashboard');
    $this->assertAuthenticatedAs($user);
})->with(['google', 'telegram']);
