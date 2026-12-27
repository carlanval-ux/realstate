<?php

use App\Models\User;
use Dom\HTMLDocument;
use Illuminate\Support\Str;

// These pages 500'd before the Clear Signal auth components were published
// (the Jetstream auth components were never installed). Each must now render.

it('renders the login page in the Clear Signal style', function () {
    $this->get('/login')
        ->assertOk()
        ->assertSee('cs-card', false)          // shared Clear Signal card
        ->assertSee('Back to home', false);    // shared authentication-card chrome
});

it('renders the registration page in the Clear Signal style', function () {
    $this->get('/register')
        ->assertOk()
        ->assertSee('cs-card', false)
        ->assertSee('Back to home', false);
});

it('renders the forgot-password page', function () {
    $this->get('/forgot-password')
        ->assertOk()
        ->assertSee('cs-card', false);
});

it('renders the reset-password page', function () {
    $this->get('/reset-password/'.Str::random(40))
        ->assertOk()
        ->assertSee('cs-card', false);
});

// WCAG contrast ratio of a guest-layout colour over the surface, optionally tinted with that same colour.
function authColorContrast(string $css, string $token, float $tint = 0): float
{
    $channels = function (string $name) use ($css): array {
        preg_match('/--'.$name.': (#[0-9a-f]{6});/', $css, $match);

        return array_map(hexdec(...), str_split(substr($match[1], 1), 2));
    };
    $luminance = function (array $color): float {
        [$red, $green, $blue] = array_map(
            fn (float $value): float => $value <= 0.04045 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4,
            array_map(fn (float $value): float => $value / 255, $color),
        );

        return 0.2126 * $red + 0.7152 * $green + 0.0722 * $blue;
    };

    $foreground = $channels($token);
    $background = array_map(
        fn (int $front, int $back): float => $front * $tint + $back * (1 - $tint),
        $foreground,
        $channels('surface'),
    );
    $levels = [$luminance($foreground), $luminance($background)];

    return (max($levels) + 0.05) / (min($levels) + 0.05);
}

it('gives the login page a main landmark and a level one heading', function () {
    $html = $this->get('/login')->assertOk()->getContent();

    expect(substr_count($html, '<main'))->toBe(1)
        ->and(substr_count($html, '<h1'))->toBe(1)
        ->and($html)->not->toContain('aria-invalid')
        ->not->toContain('role="alert"');
});

it('announces rejected credentials and links them to both fields', function () {
    $html = $this->from('/login')
        ->followingRedirects()
        ->post('/login', ['email' => 'nobody@example.test', 'password' => 'wrong-password'])
        ->assertOk()
        ->getContent();
    $page = HTMLDocument::createFromString($html, LIBXML_NOERROR);
    $alert = $page->querySelector('[role="alert"]');

    expect($alert?->textContent)->toContain(__('auth.failed'));

    // Both fields are flagged, so the page never hints at which one was wrong.
    foreach (['email', 'password'] as $id) {
        $field = $page->getElementById($id);

        expect($field->getAttribute('aria-invalid'))->toBe('true')
            ->and($field->getAttribute('aria-describedby'))->toBe($alert->id);
    }
});

it('keeps errors and field borders readable in both colour schemes', function () {
    [$light, $dark] = explode('@media (prefers-color-scheme: dark)', $this->get('/login')->getContent(), 2);

    foreach ([$light, $dark] as $css) {
        expect(authColorContrast($css, 'danger', tint: 0.08))->toBeGreaterThanOrEqual(4.5)
            ->and(authColorContrast($css, 'ink-muted'))->toBeGreaterThanOrEqual(3.0);
    }

    expect($light.$dark)->toContain('border: 1px solid var(--ink-muted)');
});

it('gives every other auth page one main landmark and one level one heading', function (string $view) {
    $html = $this->withViewErrors([])
        ->view($view, ['request' => request()])
        ->__toString();

    expect(substr_count($html, '<main'))->toBe(1)
        ->and(substr_count($html, '<h1'))->toBe(1)
        ->and($html)->not->toContain('aria-invalid');
})->with([
    'auth.register',
    'auth.forgot-password',
    'auth.reset-password',
    'auth.confirm-password',
    'auth.two-factor-challenge',
    'auth.verify-email',
]);

it('links each auth error to its own field', function (string $view, array $fields) {
    $errors = array_fill_keys($fields, ['First problem.', 'Second problem.']);
    $page = HTMLDocument::createFromString(
        $this->withViewErrors($errors)->view($view, ['request' => request()])->__toString(),
        LIBXML_NOERROR,
    );

    foreach ($fields as $id) {
        $field = $page->getElementById($id);
        $descriptions = array_map(
            fn (string $descriptionId): ?string => $page->getElementById($descriptionId)?->textContent,
            explode(' ', $field->getAttribute('aria-describedby') ?? ''),
        );

        expect($field->getAttribute('aria-invalid'))->toBe('true')
            ->and($descriptions)->toBe(['First problem.', 'Second problem.']);
    }

    expect($page->querySelectorAll('[aria-invalid]')->length)->toBe(count($fields));
})->with([
    ['auth.register', ['name', 'email', 'password']],
    ['auth.forgot-password', ['email']],
    ['auth.reset-password', ['email', 'password']],
    ['auth.confirm-password', ['password']],
    ['auth.two-factor-challenge', ['code']],
    ['auth.two-factor-challenge', ['recovery_code']],
]);

it('loads the script that switches the two-factor page to a recovery code', function () {
    $html = $this->withViewErrors([])->view('auth.two-factor-challenge')->__toString();
    $page = HTMLDocument::createFromString($html, LIBXML_NOERROR);

    expect($page->querySelector('script[src*="livewire"]'))->not->toBeNull()
        ->and($html)->toContain('recovery: false')
        // Only the visible field is submitted.
        ->and($page->getElementById('code')->getAttribute('x-bind:disabled'))->toBe('recovery')
        ->and($page->getElementById('recovery_code')->getAttribute('x-bind:disabled'))->toBe('! recovery');
});

it('returns to the recovery code after rejecting one', function () {
    $this->withViewErrors(['recovery_code' => 'Invalid.'])
        ->view('auth.two-factor-challenge')
        ->assertSee('recovery: true', false);
});

it('accepts each recovery code only once', function () {
    $user = User::factory()->create();
    $user->forceFill([
        'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'),
        'two_factor_recovery_codes' => encrypt(json_encode(['fixture-code'])),
        'two_factor_confirmed_at' => now(),
    ])->save();
    $attempt = fn (string $code) => $this->withSession(['login.id' => $user->id, 'login.remember' => false])
        ->post('/two-factor-challenge', ['recovery_code' => $code]);

    $attempt('made-up-code')->assertSessionHasErrors('recovery_code');
    $this->assertGuest();

    $attempt('fixture-code')->assertSessionHasNoErrors();
    $this->assertAuthenticatedAs($user);

    auth()->logout();
    $attempt('fixture-code')->assertSessionHasErrors('recovery_code');
    $this->assertGuest();
});
