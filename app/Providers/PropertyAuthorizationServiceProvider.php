<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Liberu\RealEstate\Core\Models\Agency;
use Liberu\RealEstate\Core\Models\Branch;
use Liberu\RealEstate\Core\Models\StatusDefinition;
use Liberu\RealEstate\Core\Models\Territory;
use Liberu\RealEstate\CoreApi\Http\Controllers\AgencyController;
use Liberu\RealEstate\CoreApi\Http\Controllers\BranchController;
use Liberu\RealEstate\CoreApi\Http\Controllers\CoreConfigurationController;
use Liberu\RealEstate\CoreApi\Http\Controllers\TerritoryController;
use Liberu\RealEstate\Instructions\Models\Instruction;
use Liberu\RealEstate\InstructionsApi\Http\Controllers\InstructionController;
use Liberu\RealEstate\Lettings\Models\Letting;
use Liberu\RealEstate\LettingsApi\Http\Controllers\LettingController;
use Liberu\RealEstate\Listings\Models\Listing;
use Liberu\RealEstate\ListingsApi\Http\Controllers\ListingController;
use Liberu\RealEstate\Marketing\Models\MarketingCampaign;
use Liberu\RealEstate\MarketingApi\Http\Controllers\MarketingCampaignController;
use Liberu\RealEstate\Matching\Models\MatchProfile;
use Liberu\RealEstate\MatchingApi\Http\Controllers\MatchProfileController;
use Liberu\RealEstate\MediaAndDocuments\Models\MediaDocument;
use Liberu\RealEstate\MediaAndDocumentsApi\Http\Controllers\DocumentWorkflowController;
use Liberu\RealEstate\MediaAndDocumentsApi\Http\Controllers\HomeReportController;
use Liberu\RealEstate\MediaAndDocumentsApi\Http\Controllers\MediaDocumentController;
use Liberu\RealEstate\MediaAndDocumentsApi\Http\Controllers\VirtualStagingController;
use Liberu\RealEstate\Offers\Models\Offer;
use Liberu\RealEstate\OffersApi\Http\Controllers\OfferController;
use Liberu\RealEstate\Parties\Models\Party;
use Liberu\RealEstate\PartiesApi\Http\Controllers\ContactController;
use Liberu\RealEstate\PartiesApi\Http\Controllers\PartyController;
use Liberu\RealEstate\PortalsReporting\Models\PortalReport;
use Liberu\RealEstate\PortalsReportingApi\Http\Controllers\PortalReportController;
use Liberu\RealEstate\Properties\Models\Property;
use Liberu\RealEstate\Properties\Models\PropertyCategory;
use Liberu\RealEstate\Properties\Models\PropertyTemplate;
use Liberu\RealEstate\PropertiesApi\Http\Controllers\PropertyArTourController;
use Liberu\RealEstate\PropertiesApi\Http\Controllers\PropertyCategoryController;
use Liberu\RealEstate\PropertiesApi\Http\Controllers\PropertyController;
use Liberu\RealEstate\PropertiesApi\Http\Controllers\PropertyTemplateController;
use Liberu\RealEstate\PropertiesLivewire\Components\PropertyList;
use Liberu\RealEstate\PropertyManagement\Models\ManagementRecord;
use Liberu\RealEstate\PropertyManagementApi\Http\Controllers\ManagementRecordController;
use Liberu\RealEstate\SalesProgression\Models\SalesProgression;
use Liberu\RealEstate\SalesProgressionApi\Http\Controllers\SalesProgressionController;
use Liberu\RealEstate\Valuations\Models\Valuation;
use Liberu\RealEstate\ValuationsApi\Http\Controllers\ValuationController;
use Liberu\RealEstate\Viewings\Models\Viewing;
use Liberu\RealEstate\ViewingsApi\Http\Controllers\ViewingController;
use Liberu\RealEstate\ViewingsLivewire\Components\ViewingBooking;
use Livewire\Component;
use Livewire\Livewire;

/**
 * Applies the module policies to the public pages and the API from the host,
 * because modules/ is overwritten by Composer. The panels keep their own checks.
 */
class PropertyAuthorizationServiceProvider extends ServiceProvider
{
    /**
     * Controller => [model, route parameter, exceptions]. "store" needs the
     * create ability, "destroy" delete and any other write update, unless the
     * exceptions name another ability or null for none.
     */
    private const API_CONTROLLERS = [
        PropertyController::class => [Property::class, 'property', ['favorite' => null, 'removeFavorite' => null, 'taxEstimate' => null, 'share' => null]],
        PropertyArTourController::class => [Property::class, 'property'],
        PropertyCategoryController::class => [PropertyCategory::class, 'category'],
        PropertyTemplateController::class => [PropertyTemplate::class, 'template'],
        AgencyController::class => [Agency::class, 'agency'],
        BranchController::class => [Branch::class, 'branch'],
        TerritoryController::class => [Territory::class, 'territory'],
        InstructionController::class => [Instruction::class, 'instruction'],
        LettingController::class => [Letting::class, 'letting', ['store' => null]],
        ManagementRecordController::class => [ManagementRecord::class, 'record', ['store' => null]],
        ListingController::class => [Listing::class, 'listing'],
        MarketingCampaignController::class => [MarketingCampaign::class, 'marketingCampaign'],
        MatchProfileController::class => [MatchProfile::class, 'matchProfile', ['calculateScore' => null, 'recommendProperties' => null]],
        HomeReportController::class => [Property::class, 'property', ['store' => 'update']],
        DocumentWorkflowController::class => [MediaDocument::class, '', ['sign' => null]],
        MediaDocumentController::class => [MediaDocument::class, 'mediaDocument', ['brochure' => null]],
        VirtualStagingController::class => [MediaDocument::class, 'mediaDocument', ['upload' => 'create']],
        OfferController::class => [Offer::class, 'offer'],
        // Contacts use the party permissions.
        ContactController::class => [Party::class, 'contact', ['update' => 'Update:Party', 'destroy' => 'Delete:Party']],
        PartyController::class => [Party::class, 'party'],
        PortalReportController::class => [PortalReport::class, 'portalReport'],
        SalesProgressionController::class => [SalesProgression::class, 'salesProgression'],
        ValuationController::class => [Valuation::class, 'valuation', ['calculateHome' => null, 'calculateProperty' => null, 'calculateNeuralProperty' => null, 'calculateMortgage' => null, 'calculateRentalYield' => null]],
        // Customers request and cancel their own viewings.
        ViewingController::class => [Viewing::class, 'viewing', ['store' => null, 'cancel' => null]],
    ];

    public function boot(): void
    {
        Gate::define('team-policy', $this->allowsInCurrentTeam(...));
        Gate::define('define-status', $this->allowsDefiningStatus(...));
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

    /** The same request creates a status or updates the one with that entity and key. */
    private function allowsDefiningStatus(User $user): Response|bool
    {
        $status = StatusDefinition::query()
            ->where(['team_id' => $user->current_team_id, 'entity' => request()->input('entity'), 'key' => request()->input('key')])
            ->first();

        return $this->allowsInCurrentTeam($user, $status ? 'update' : 'create', $status ?? StatusDefinition::class);
    }

    /** route:cache runs this callback too and stores the result. */
    private function addPolicyMiddlewareToApiRoutes(): void
    {
        if ($this->app->routesAreCached()) {
            return;
        }

        foreach (Route::getRoutes()->getRoutes() as $route) {
            [$controller, $method] = [...explode('@', $route->getActionName()), ''];
            [$model, $parameter, $exceptions] = [...(self::API_CONTROLLERS[$controller] ?? [null, null]), []];

            if ($model === null || $route->methods() === ['GET', 'HEAD']) {
                continue;
            }

            $ability = array_key_exists($method, $exceptions) ? $exceptions[$method] : match ($method) {
                'store' => 'create',
                'destroy' => 'delete',
                default => 'update',
            };

            if ($ability !== null) {
                $target = $ability === 'create' ? $model : $parameter;
                $route->middleware("can:team-policy,'{$ability}',{$target}");
            }
        }

        Route::getRoutes()->getByAction(CoreConfigurationController::class.'@status')?->middleware('can:define-status');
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
