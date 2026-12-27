<?php

namespace App\Providers;

use App\Actions\GenerateRedirectForProvider;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Resources\Events\RecordCreated;
use Filament\Resources\Pages\Page;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use JoelButcher\Socialstream\Contracts\OAuthLoginResponse;
use JoelButcher\Socialstream\Contracts\OAuthRegisterResponse;
use JoelButcher\Socialstream\Events\NewOAuthRegistration;
use JoelButcher\Socialstream\Socialstream;
use Liberu\Foundation\Identity\Socialstream\Http\Responses\SpaAwareOAuthResponse;
use Liberu\Foundation\Identity\Socialstream\Listeners\SyncNewOAuthUserToCrm;
use Liberu\Foundation\IdentityFilament\Resources\UserResource\Pages\CreateUser;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\RealEstate\Parties\Models\Party;
use Liberu\RealEstate\Properties\Models\Property;
use Liberu\RealEstate\PropertiesLivewire\Components\PropertyList;
use Liberu\RealEstate\ViewingsLivewire\Components\ViewingBooking;
use Livewire\Component;
use Livewire\Livewire;

/**
 * Host behaviour that the published modules do not provide. It lives here
 * because composer install overwrites any edit made inside modules/.
 */
class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->app->booted(function (): void {
            $this->configureSocialLogins();
            $this->addWebMiddlewareToPropertyRoutes();
        });

        $this->configureUserRolesField();

        Gate::define('update-listed-property', $this->canUpdateListedProperty(...));
        Livewire::listen('call', $this->authorizePropertyAction(...));

        // Filament dispatches this event by name, with the values as arguments.
        Event::listen(RecordCreated::class, $this->attachCreatedUserToTeam(...));
    }

    private function configureSocialLogins(): void
    {
        $this->loadRoutesFrom(base_path('modules/identity-socialstream/routes/web.php'));

        Socialstream::generatesProvidersRedirectsUsing(GenerateRedirectForProvider::class);
        $this->app->extend(OAuthLoginResponse::class, fn ($default) => new SpaAwareOAuthResponse($default));
        $this->app->extend(OAuthRegisterResponse::class, fn ($default) => new SpaAwareOAuthResponse($default));

        Event::listen(NewOAuthRegistration::class, SyncNewOAuthUserToCrm::class);
    }

    /**
     * The module registers these pages without the web group, so they had no
     * session. route:cache runs this callback too and stores the result.
     */
    private function addWebMiddlewareToPropertyRoutes(): void
    {
        if ($this->app->routesAreCached()) {
            return;
        }

        $names = ['property.list', 'property.search', 'property.compare', 'property.book', 'property.detail'];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (in_array($route->getName(), $names, true) && ! in_array('web', $route->middleware(), true)) {
                $route->middleware('web');
            }
        }
    }

    /**
     * Applies the property policy in the team that owns the property, because
     * the public pages do not set a permission team as the panels do.
     */
    private function canUpdateListedProperty(User $user, Property $property): bool
    {
        $previousTeam = getPermissionsTeamId();
        $user->unsetRelation('roles')->unsetRelation('permissions');
        setPermissionsTeamId($property->getAttribute('team_id'));

        try {
            return $user->can('update', $property);
        } finally {
            setPermissionsTeamId($previousTeam);
            $user->unsetRelation('roles')->unsetRelation('permissions');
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
            Gate::authorize('update-listed-property', Property::query()->forTeam($teamId)->findOrFail(array_values($params)[0] ?? null));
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

    private function configureUserRolesField(): void
    {
        Select::configureUsing(function (Select $select): void {
            if ($select->getName() !== 'roles') {
                return;
            }

            $superAdmin = config('filament-shield.super_admin.name', 'super_admin');

            // Also enforced on the server: disabled options fail validation.
            $select
                ->disableOptionWhen(fn (string $label): bool => $label === $superAdmin && ! (auth()->user()?->isSuperAdmin() ?? false))
                // Without a team the pivot row would grant the role in every team.
                ->pivotData(fn (): array => ['team_id' => getPermissionsTeamId()]);
        });
    }

    /**
     * A user without a team can sign in but cannot reach any tenant panel.
     */
    private function attachCreatedUserToTeam(Model $user, array $data, Page $page): void
    {
        $team = Filament::getTenant();

        if (! $page instanceof CreateUser || ! $user instanceof User || ! $team instanceof Team) {
            return;
        }

        $team->users()->syncWithoutDetaching([$user->getKey()]);

        if ($user->current_team_id === null) {
            $user->forceFill(['current_team_id' => $team->id])->save();
        }
    }
}
