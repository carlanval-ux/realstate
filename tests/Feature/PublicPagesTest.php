<?php

use App\Models\User;
use App\Providers\AppServiceProvider;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Vite;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\RealEstate\PartiesLivewire\Components\ContactEnquiryForm;
use Liberu\RealEstate\Properties\Application\CreateProperty;
use Livewire\Livewire;

function publicPagesProperty(User $user, int $teamId): int
{
    return app(CreateProperty::class)->handle($teamId, $user->getKey(), [
        'address' => '1 High Street',
        'title' => 'Session property',
        'list_date' => now()->subDay()->toDateString(),
    ])->getKey();
}

/** Drops the in-memory user and session, so only the cookie can identify the next request. */
function publicPagesNewRequest(): void
{
    app('auth')->forgetGuards();
    app('session')->forgetDrivers();
    app()->forgetInstance('session.store');
}

it('shows properties to a user identified only by the login session cookie', function (): void {
    config(['session.driver' => 'database']);
    $user = User::factory()->create();
    $team = Team::factory()->create(['user_id' => $user->getKey()]);
    $user->forceFill(['current_team_id' => $team->getKey()])->save();
    $property = publicPagesProperty($user, $team->getKey());

    publicPagesNewRequest();
    $login = $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect()->assertSessionHasNoErrors();
    $cookie = $login->getCookie(config('session.cookie'))->getValue();

    publicPagesNewRequest();
    $this->withCookie(config('session.cookie'), $cookie)->get('/properties')->assertOk()->assertSee('1 High Street');

    publicPagesNewRequest();
    $this->withCookie(config('session.cookie'), $cookie)->get("/properties/{$property}")->assertOk()->assertSee('Session property');

    publicPagesNewRequest();
    $this->withCookie(config('session.cookie'), 'unknown')->get('/properties')->assertOk()->assertDontSee('1 High Street');
});

it('still shows no property data to visitors', function (): void {
    $user = User::factory()->create();
    $property = publicPagesProperty($user, 10);

    $this->get('/properties')->assertOk()->assertSee('0 properties found.')->assertDontSee('1 High Street')->assertHeader('X-Frame-Options');
    $this->get("/properties/{$property}")->assertForbidden()->assertDontSee('Session property');
});

it('adds the web group once and only to the property pages', function (): void {
    foreach (['property.list', 'property.search', 'property.compare', 'property.book', 'property.detail'] as $name) {
        expect(array_count_values(Route::getRoutes()->getByName($name)->gatherMiddleware())['web'] ?? 0)->toBe(1);
    }

    expect(Route::getRoutes()->getByName('public.properties.index')->gatherMiddleware())->not->toContain('web');
});

it('gives shared layout pages a title and a stylesheet', function (string $path): void {
    $html = $this->get($path)->assertOk()->getContent();

    expect($html)->toContain('<title>'.config('app.name').'</title>')
        ->toContain('<link rel="stylesheet" href="'.Vite::asset('resources/css/app.css').'"')
        ->and(substr_count($html, '<main'))->toBe(1);
})->with(['/properties', '/properties/search', '/calculators']);

it('serves the contact page with one main landmark', function (): void {
    Livewire::component('contact-enquiry-form', ContactEnquiryForm::class);

    expect(substr_count($this->get('/contact')->assertOk()->getContent(), '<main'))->toBe(1);
});

it('links each contact error to its field', function (): void {
    Livewire::component('test-contact-enquiry-form', ContactEnquiryForm::class);

    $html = Livewire::test('test-contact-enquiry-form')->assertDontSeeHtml('aria-invalid="true"')->call('submit')->html();

    foreach (['name', 'email', 'message'] as $field) {
        expect($html)->toMatch('/id="contact-'.$field.'"[^>]*aria-invalid="true"[^>]*aria-describedby="contact-'.$field.'-error"/')
            ->toMatch('/id="contact-'.$field.'-error"[^>]*role="alert"/');
    }
});

it('leaves cached routes as they were stored', function (): void {
    app()->instance('routes.cached', true);
    $route = Route::getRoutes()->getByName('property.list')->setAction(['middleware' => [], 'as' => 'property.list', 'uses' => fn () => null]);

    app()->register(AppServiceProvider::class, force: true);

    expect($route->middleware())->toBe([]);
});
