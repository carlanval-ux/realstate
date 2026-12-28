<?php

use App\Models\User;
use App\Providers\PropertyAuthorizationServiceProvider;
use Illuminate\Routing\Route as ApiRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\RealEstate\Properties\Application\CreateProperty;
use Liberu\RealEstate\Properties\Models\Property;
use Liberu\RealEstate\Properties\Models\PropertyCategory;
use Liberu\RealEstate\Properties\Models\PropertyFavorite;
use Liberu\RealEstate\Properties\Models\PropertyPriceAlert;
use Liberu\RealEstate\Properties\Models\PropertySavedSearch;
use Liberu\RealEstate\Properties\Models\PropertyTemplate;
use Spatie\Permission\Models\Role;

/** Write routes that do not change team data, so they need no policy. */
const PROPERTY_API_WITHOUT_POLICY = [
    // Personal data, limited to the signed-in user.
    'real-estate.properties.favorite',
    'real-estate.properties.favorite-remove',
    'real-estate.property-saved-searches.store',
    'real-estate.property-saved-searches.destroy',
    'real-estate.properties.price-alerts.store',
    'real-estate.price-alerts.update',
    'real-estate.price-alerts.destroy',
    // Nothing is stored: a calculation and an email.
    'real-estate.properties.tax-estimate',
    'real-estate.properties.share',
];

/** @return array<string, array{string, string, array<string, mixed>, string}> route => method, uri, body, permission */
function propertyApiWrites(): array
{
    $base = '/api/v1/real-estate/';

    return [
        'real-estate.properties.store' => ['POST', $base.'properties', ['address' => '2 High Street'], 'Create:Property'],
        'real-estate.properties.update' => ['PATCH', $base.'properties/{property}', ['address' => '3 High Street'], 'Update:Property'],
        'real-estate.properties.transition' => ['POST', $base.'properties/{property}/transition/available', [], 'Update:Property'],
        'real-estate.properties.units' => ['PUT', $base.'properties/{property}/units', ['label' => 'Flat 1'], 'Update:Property'],
        'real-estate.properties.keys' => ['POST', $base.'properties/{property}/keys', ['key_reference' => 'K1', 'quantity' => 1], 'Update:Property'],
        'real-estate.properties.walkability' => ['POST', $base.'properties/{property}/walkability', [], 'Update:Property'],
        'real-estate.properties.ar-tour.enable' => ['POST', $base.'properties/{property}/ar-tour/enable', [], 'Update:Property'],
        'real-estate.properties.ar-tour.disable' => ['POST', $base.'properties/{property}/ar-tour/disable', [], 'Update:Property'],
        'real-estate.properties.ar-tour.settings' => ['PATCH', $base.'properties/{property}/ar-tour/settings', ['auto_rotate' => false], 'Update:Property'],
        'real-estate.properties.destroy' => ['DELETE', $base.'properties/{property}', [], 'Delete:Property'],
        'real-estate.property-categories.store' => ['POST', $base.'property-categories', ['name' => 'Villas'], 'Create:PropertyCategory'],
        'real-estate.property-categories.update' => ['PATCH', $base.'property-categories/{category}', ['name' => 'Houses'], 'Update:PropertyCategory'],
        'real-estate.property-categories.destroy' => ['DELETE', $base.'property-categories/{category}', [], 'Delete:PropertyCategory'],
        'real-estate.property-templates.store' => ['POST', $base.'property-templates', ['name' => 'Brochure', 'content' => 'Text'], 'Create:PropertyTemplate'],
        'real-estate.property-templates.update' => ['PATCH', $base.'property-templates/{template}', ['name' => 'Flyer'], 'Update:PropertyTemplate'],
        'real-estate.property-templates.destroy' => ['DELETE', $base.'property-templates/{template}', [], 'Delete:PropertyTemplate'],
    ];
}

function propertyApiMember(?Team $team, array $permissions = [], ?Team $grantTeam = null): User
{
    $user = User::factory()->create(['current_team_id' => $team?->getKey()]);

    return $permissions === [] ? $user : grantTeamPermissions($user, $permissions, ($grantTeam ?? $team)->getKey());
}

/** Everything a rejected request must leave untouched. */
function propertyApiState(): string
{
    return json_encode([
        Property::withTrashed()->get(), PropertyCategory::all(), PropertyTemplate::all(),
        DB::table('real_estate_property_units')->get(), DB::table('real_estate_property_keys')->get(),
    ]);
}

it('classifies every write route of the property API', function (): void {
    $writes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn (ApiRoute $route): bool => str_starts_with($route->getActionName(), 'Liberu\\RealEstate\\PropertiesApi\\')
            && array_diff($route->methods(), ['GET', 'HEAD', 'OPTIONS']) !== []);

    $protected = $writes->filter(fn (ApiRoute $route): bool => collect($route->gatherMiddleware())
        ->contains(fn ($middleware): bool => is_string($middleware) && str_starts_with($middleware, 'can:team-policy,')));

    expect($writes->map(fn (ApiRoute $route): string => (string) $route->getName())->sort()->values()->all())
        ->toBe(collect(array_keys(propertyApiWrites()))->merge(PROPERTY_API_WITHOUT_POLICY)->sort()->values()->all())
        ->and($protected->map(fn (ApiRoute $route): string => (string) $route->getName())->sort()->values()->all())
        ->toBe(collect(array_keys(propertyApiWrites()))->sort()->values()->all());
});

it('applies the policy in the active team', function (string $name): void {
    [$method, $path, $body, $permission] = propertyApiWrites()[$name];
    config(['services.walkscore.api_key' => null]); // Local scores, no external call.

    [$team, $other] = Team::factory()->count(2)->create();
    $superAdmin = propertyApiMember($team);
    setPermissionsTeamId($team->getKey());
    $superAdmin->assignRole(Role::findOrCreate('super_admin', 'web'));
    setPermissionsTeamId(null);

    $uri = str_replace(['{property}', '{category}', '{template}'], [
        app(CreateProperty::class)->handle($team->getKey(), 1, ['address' => '1 High Street', 'latitude' => 51.5, 'longitude' => -0.1, 'model_3d_url' => 'https://example.test/model.glb'])->getKey(),
        PropertyCategory::query()->create(['team_id' => $team->getKey(), 'name' => 'Flats', 'slug' => 'flats'])->getKey(),
        PropertyTemplate::query()->create(['team_id' => $team->getKey(), 'name' => 'Letter', 'content' => 'Text'])->getKey(),
    ], $path);
    $state = propertyApiState();

    $this->json($method, $uri, $body)->assertUnauthorized();

    $otherPermissions = array_values(array_diff(array_unique(array_column(propertyApiWrites(), 3)), [$permission]));
    foreach ([
        propertyApiMember($team),
        propertyApiMember($team, $otherPermissions),
        propertyApiMember($team, [$permission], $other),
        propertyApiMember(null, [$permission], $other),
    ] as $index => $user) {
        $response = $this->actingAs($user, 'sanctum')->json($method, $uri, $body);
        expect($response->status())->toBe($index === 3 && $path !== $uri ? 404 : 403);
    }

    if ($path !== $uri) {
        $this->actingAs(propertyApiMember($other, [$permission]), 'sanctum')->json($method, $uri, $body)->assertNotFound();
    }

    expect(propertyApiState())->toBe($state);

    // Rolled back so that the second user starts from the same data.
    foreach ([propertyApiMember($team, [$permission]), $superAdmin] as $user) {
        DB::beginTransaction();
        $response = $this->actingAs($user, 'sanctum')->json($method, $uri, $body);
        expect($response->status())->toBeIn([200, 201, 204], $response->getContent());
        DB::rollBack();
    }

    expect(getPermissionsTeamId())->toBeNull();
})->with(array_keys(propertyApiWrites()));

it('keeps personal data open to members and private to each user', function (): void {
    $team = Team::factory()->create();
    [$owner, $colleague] = [propertyApiMember($team), propertyApiMember($team)];
    $property = app(CreateProperty::class)->handle($team->getKey(), 1, ['address' => '1 High Street', 'price' => 100000])->getKey();
    $base = '/api/v1/real-estate/';

    $this->actingAs($owner, 'sanctum');
    $this->postJson($base."properties/{$property}/favorite")->assertOk();
    $search = $this->postJson($base.'property-saved-searches', ['name' => 'Mine', 'criteria' => ['search' => 'High']])->assertCreated()->json('data.id');
    $alert = $this->postJson($base."properties/{$property}/price-alerts", ['alert_percentage' => 5, 'alert_frequency' => 'daily'])->assertCreated()->json('data.id');

    $this->actingAs($colleague, 'sanctum');
    $this->deleteJson($base."properties/favorites/{$property}")->assertOk()->assertJson(['removed' => false]);
    $this->deleteJson($base."property-saved-searches/{$search}")->assertOk()->assertJson(['deleted' => false]);
    $this->patchJson($base."price-alerts/{$alert}", ['is_active' => false])->assertNotFound();
    $this->deleteJson($base."price-alerts/{$alert}")->assertNotFound();

    expect(PropertyFavorite::query()->sole()->user_id)->toEqual($owner->getKey())
        ->and(PropertySavedSearch::query()->sole()->user_id)->toEqual($owner->getKey())
        ->and((bool) PropertyPriceAlert::query()->sole()->is_active)->toBeTrue();
});

it('does not require permissions to read', function (): void {
    $team = Team::factory()->create();
    $property = app(CreateProperty::class)->handle($team->getKey(), 1, ['address' => '1 High Street'])->getKey();

    $this->actingAs(propertyApiMember($team), 'sanctum');
    foreach (['properties', "properties/{$property}", 'property-categories', 'property-templates'] as $path) {
        $this->getJson('/api/v1/real-estate/'.$path)->assertOk();
    }
});

it('leaves cached routes as they were stored', function (): void {
    app()->instance('routes.cached', true);
    $route = Route::getRoutes()->getByName('real-estate.properties.store');
    $middleware = $route->middleware();

    app()->register(PropertyAuthorizationServiceProvider::class, force: true);

    expect($route->middleware())->toBe($middleware);
});
