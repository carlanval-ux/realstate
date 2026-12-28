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
use Liberu\RealEstate\Marketing\Domain\MarketingCampaignStatus;
use Liberu\RealEstate\MarketingApi\Http\Controllers\MarketingCampaignController;
use Liberu\RealEstate\PortalsReporting\Domain\PortalReportStatus;
use Liberu\RealEstate\PortalsReportingApi\Http\Controllers\PortalReportController;
use Liberu\RealEstate\SalesProgression\Domain\SalesProgressionStatus;
use Liberu\RealEstate\SalesProgressionApi\Http\Controllers\SalesProgressionController;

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
            $this->limitTransitionRoutesToKnownStatuses();
        });

        $this->configureUserRolesField();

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

    /** The modules turn the status in the address into an enum without checking it. */
    private function limitTransitionRoutesToKnownStatuses(): void
    {
        foreach ([
            MarketingCampaignController::class => MarketingCampaignStatus::cases(),
            PortalReportController::class => PortalReportStatus::cases(),
            SalesProgressionController::class => SalesProgressionStatus::cases(),
        ] as $controller => $statuses) {
            Route::getRoutes()->getByAction($controller.'@transition')?->whereIn('status', array_column($statuses, 'value'));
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
