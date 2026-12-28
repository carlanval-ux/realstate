<?php

use App\Models\User;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Liberu\Foundation\Organizations\Models\Team;
use Livewire\Mechanisms\HandleRequests\EndpointResolver;
use Spatie\Permission\Models\Role;

beforeEach(fn () => config(['app.staff_only' => true]));

function staffOnlyUser(string $role = 'super_admin'): User
{
    $team = Team::factory()->create();
    $user = User::factory()->create(['current_team_id' => $team->getKey(), 'password' => Hash::make('Example-Pass-1!')]);
    $team->users()->attach($user);
    setPermissionsTeamId($team->getKey());
    $user->assignRole(Role::findOrCreate($role, 'web'));
    setPermissionsTeamId(null);

    return $user;
}

it('opens only the login and recovery pages to guests', function (): void {
    $open = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        // The debugging tools have their own gate and are not registered in production.
        if (! in_array('GET', $route->methods(), true) || preg_match('#^(api/|livewire|telescope|_)#', $route->uri())) {
            continue;
        }

        app('auth')->forgetGuards();
        if ($this->get('/'.preg_replace('/\{\w+\??\}/', '1', $route->uri()))->isSuccessful()) {
            $open[] = $route->uri();
        }
    }
    sort($open);

    expect($open)->toBe(['admin/login', 'forgot-password', 'reset-password/{token}', 'sanctum/csrf-cookie', 'up']);
});

it('opens only status checks to guests in the API', function (): void {
    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (in_array('GET', $route->methods(), true) && str_starts_with($route->uri(), 'api/') && ! str_ends_with($route->uri(), '/status')) {
            app('auth')->forgetGuards();
            expect($this->getJson('/'.preg_replace('/\{\w+\??\}/', '1', $route->uri()))->status())->toBeIn([401, 404], $route->uri());
        }
    }

    $this->getJson('/api/v1/public/properties')->assertNotFound();
    $this->postJson('/api/v1/auth/register')->assertNotFound();
});

it('sends guests to the login page', function (string $path): void {
    $this->get($path)->assertRedirect('/admin/login');
})->with(['/', '/properties', '/properties/1', '/news', '/contact', '/about', '/login', '/two-factor-challenge', '/unknown']);

it('answers 401 to guests that expect JSON', function (string $path): void {
    $this->getJson($path)->assertUnauthorized();
})->with(['/properties', '/about', '/api/v1/real-estate/properties']);

it('closes registration and social login', function (string $method, string $path): void {
    $this->call($method, $path)->assertNotFound();
    expect(User::query()->count())->toBe(0);
})->with([['GET', '/register'], ['POST', '/register'], ['GET', '/oauth/google'], ['GET', '/oauth/google/callback'], ['GET', '/oauth/telegram/verify']]);

it('has one login and sends signed-in users to their dashboard', function (): void {
    $user = staffOnlyUser();

    $this->post('/login', ['email' => $user->email, 'password' => 'Example-Pass-1!'])->assertRedirect('/admin/login');
    $this->assertGuest();

    $this->followingRedirects()->get('/dashboard')->assertOk()->assertSee('data.password');
    $this->actingAs($user)->get('/')->assertRedirect('/dashboard');
});

it('lets token clients use the API', function (): void {
    $user = staffOnlyUser();
    $token = $this->postJson('/api/v1/auth/token', ['email' => $user->email, 'password' => 'Example-Pass-1!'])->assertOk()->json('plainTextToken');
    app('auth')->forgetGuards();

    $this->withToken($token)->getJson('/api/v1/real-estate/properties')->assertOk();
});

// Livewire 4 serves its endpoint under a hashed prefix.
it('lets guests reach the Livewire endpoint', function (): void {
    $response = $this->postJson(EndpointResolver::updatePath(), []);

    expect($response->headers->get('Location'))->toBeNull()->and($response->status())->not->toBe(401);
});

it('answers the session probe', function (): void {
    $this->get('/_auth/check')->assertUnauthorized();
    $this->actingAs(staffOnlyUser())->get('/_auth/check')->assertNoContent();
});

it('changes nothing when it is off', function (): void {
    Bus::fake();
    config(['app.staff_only' => false]);

    foreach (['/', '/about', '/properties', '/login', '/register', '/admin/login', '/api/v1/public/properties'] as $path) {
        $this->get($path)->assertOk();
    }
    $this->get('/_auth/check')->assertNotFound();
    $this->postJson('/api/v1/auth/register')->assertUnprocessable();
});
