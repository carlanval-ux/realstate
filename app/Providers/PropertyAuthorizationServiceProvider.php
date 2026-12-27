<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Liberu\RealEstate\Parties\Models\Party;
use Liberu\RealEstate\Properties\Models\Property;
use Liberu\RealEstate\Properties\Models\PropertyCategory;
use Liberu\RealEstate\Properties\Models\PropertyTemplate;
use Liberu\RealEstate\PropertiesLivewire\Components\PropertyList;
use Liberu\RealEstate\ViewingsLivewire\Components\ViewingBooking;
use Livewire\Component;
use Livewire\Livewire;

/**
 * Applies the property policies to the public pages and the API, whose module
 * code only checks the team. The panels keep their own checks.
 */
class PropertyAuthorizationServiceProvider extends ServiceProvider
{
    /** Route name after "real-estate." => [policy ability, route parameter or model class]. */
    private const API_ROUTES = [
        'properties.store' => ['create', Property::class],
        'properties.update' => ['update', 'property'],
        'properties.destroy' => ['delete', 'property'],
        'properties.transition' => ['update', 'property'],
        'properties.units' => ['update', 'property'],
        'properties.keys' => ['update', 'property'],
        'properties.walkability' => ['update', 'property'],
        'properties.ar-tour.enable' => ['update', 'property'],
        'properties.ar-tour.disable' => ['update', 'property'],
        'properties.ar-tour.settings' => ['update', 'property'],
        'property-categories.store' => ['create', PropertyCategory::class],
        'property-categories.update' => ['update', 'category'],
        'property-categories.destroy' => ['delete', 'category'],
        'property-templates.store' => ['create', PropertyTemplate::class],
        'property-templates.update' => ['update', 'template'],
        'property-templates.destroy' => ['delete', 'template'],
    ];

    public function boot(): void
    {
        Gate::define('team-policy', $this->allowsInCurrentTeam(...));
        Livewire::listen('call', $this->authorizePropertyAction(...));

        $this->app->booted($this->addPolicyMiddlewareToApiRoutes(...));
    }

    /**
     * Evaluates a policy in the user's current team, because public pages and
     * the API do not set a permission team as the panels do.
     */
    private function allowsInCurrentTeam(User $user, string $ability, Model|string $target): Response|bool
    {
        if ($target instanceof Model && (string) $target->getAttribute('team_id') !== (string) $user->current_team_id) {
            return Response::denyAsNotFound();
        }

        if ($user->current_team_id === null) {
            return false;
        }

        $previousTeam = getPermissionsTeamId();
        $user->unsetRelation('roles')->unsetRelation('permissions');
        setPermissionsTeamId($user->current_team_id);

        try {
            return $user->can($ability, $target);
        } finally {
            setPermissionsTeamId($previousTeam);
            $user->unsetRelation('roles')->unsetRelation('permissions');
        }
    }

    /** route:cache runs this callback too and stores the result. */
    private function addPolicyMiddlewareToApiRoutes(): void
    {
        if ($this->app->routesAreCached()) {
            return;
        }

        foreach (Route::getRoutes()->getRoutes() as $route) {
            [$ability, $target] = self::API_ROUTES[str((string) $route->getName())->after('real-estate.')->toString()] ?? [null, null];

            if ($ability !== null) {
                $route->middleware("can:team-policy,'{$ability}',{$target}");
            }
        }
    }

    /**
     * Runs before every Livewire action. The property components are final and
     * only check the team, so the policy is applied here.
     */
    private function authorizePropertyAction(Component $component, string $method, array $params): void
    {
        $teamId = auth()->user()?->current_team_id;

        if ($component instanceof PropertyList && in_array($method, ['publish', 'markUnderOffer', 'markSold', 'withdraw', 'saveUnit', 'recordKey'], true)) {
            abort_if($teamId === null, 403);
            Gate::authorize('team-policy', ['update', Property::query()->forTeam($teamId)->findOrFail(array_values($params)[0] ?? null)]);
        }

        if ($component instanceof ViewingBooking && $method === 'book' && $teamId !== null) {
            if ($component->propertyId !== null) {
                Property::query()->forTeam($teamId)->findOrFail($component->propertyId);
            }

            if ($component->partyId !== null) {
                Party::query()->forTeam($teamId)->findOrFail($component->partyId);
            }
        }
    }
}
