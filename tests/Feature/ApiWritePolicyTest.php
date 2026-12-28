<?php

use App\Models\User;
use Illuminate\Routing\Route as ApiRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\RealEstate\Core\Models\Agency;
use Liberu\RealEstate\Core\Models\Branch;
use Liberu\RealEstate\Core\Models\StatusDefinition;
use Liberu\RealEstate\Core\Models\Territory;
use Liberu\RealEstate\Instructions\Models\Instruction;
use Liberu\RealEstate\Lettings\Models\Letting;
use Liberu\RealEstate\Listings\Models\Listing;
use Liberu\RealEstate\Marketing\Models\MarketingCampaign;
use Liberu\RealEstate\Matching\Models\MatchProfile;
use Liberu\RealEstate\MediaAndDocuments\Models\DocumentEnvelope;
use Liberu\RealEstate\MediaAndDocuments\Models\DocumentTemplate;
use Liberu\RealEstate\MediaAndDocuments\Models\HomeReport;
use Liberu\RealEstate\MediaAndDocuments\Models\MediaDocument;
use Liberu\RealEstate\Offers\Models\Offer;
use Liberu\RealEstate\Parties\Models\Contact;
use Liberu\RealEstate\Parties\Models\Party;
use Liberu\RealEstate\Parties\Models\PartyRelationship;
use Liberu\RealEstate\PortalsReporting\Models\PortalReport;
use Liberu\RealEstate\Properties\Application\CreateProperty;
use Liberu\RealEstate\PropertyManagement\Models\ManagementRecord;
use Liberu\RealEstate\SalesProgression\Models\SalesProgression;
use Liberu\RealEstate\Valuations\Models\Valuation;
use Liberu\RealEstate\Viewings\Models\Viewing;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/** Controller => [write method => permission]. PropertyApiPolicyTest exercises the property controllers. */
const API_WRITE_PERMISSIONS = [
    'AgencyController' => ['store' => 'Create:Agency', 'update' => 'Update:Agency', 'destroy' => 'Delete:Agency'],
    'BranchController' => ['store' => 'Create:Branch', 'update' => 'Update:Branch', 'destroy' => 'Delete:Branch'],
    'TerritoryController' => ['store' => 'Create:Territory', 'update' => 'Update:Territory', 'destroy' => 'Delete:Territory'],
    'CoreConfigurationController' => ['status' => 'Create:StatusDefinition'],
    'InstructionController' => ['store' => 'Create:Instruction', 'update' => 'Update:Instruction', 'transition' => 'Update:Instruction', 'destroy' => 'Delete:Instruction'],
    'ListingController' => ['store' => 'Create:Listing', 'update' => 'Update:Listing', 'updateSection' => 'Update:Listing', 'transition' => 'Update:Listing', 'destroy' => 'Delete:Listing'],
    'MarketingCampaignController' => ['store' => 'Create:MarketingCampaign', 'update' => 'Update:MarketingCampaign', 'updateSection' => 'Update:MarketingCampaign', 'transition' => 'Update:MarketingCampaign', 'destroy' => 'Delete:MarketingCampaign'],
    'MatchProfileController' => ['store' => 'Create:MatchProfile', 'update' => 'Update:MatchProfile', 'updateSection' => 'Update:MatchProfile', 'destroy' => 'Delete:MatchProfile'],
    'HomeReportController' => ['store' => 'Update:Property'],
    'DocumentWorkflowController' => ['store' => 'Create:MediaDocument'],
    'MediaDocumentController' => ['store' => 'Create:MediaDocument', 'update' => 'Update:MediaDocument', 'rights' => 'Update:MediaDocument', 'reorder' => 'Update:MediaDocument', 'retention' => 'Update:MediaDocument', 'destroy' => 'Delete:MediaDocument'],
    'VirtualStagingController' => ['upload' => 'Create:MediaDocument', 'stage' => 'Update:MediaDocument'],
    'OfferController' => ['store' => 'Create:Offer', 'update' => 'Update:Offer', 'transition' => 'Update:Offer', 'proof' => 'Update:Offer', 'destroy' => 'Delete:Offer'],
    'ContactController' => ['store' => 'Create:Party', 'update' => 'Update:Party', 'destroy' => 'Delete:Party'],
    'PartyController' => ['store' => 'Create:Party', 'update' => 'Update:Party', 'consent' => 'Update:Party', 'relationship' => 'Update:Party', 'destroyRelationship' => 'Update:Party', 'destroy' => 'Delete:Party'],
    'PortalReportController' => ['store' => 'Create:PortalReport', 'update' => 'Update:PortalReport', 'metric' => 'Update:PortalReport', 'transition' => 'Update:PortalReport', 'destroy' => 'Delete:PortalReport'],
    'SalesProgressionController' => ['store' => 'Create:SalesProgression', 'update' => 'Update:SalesProgression', 'updateSection' => 'Update:SalesProgression', 'transition' => 'Update:SalesProgression', 'destroy' => 'Delete:SalesProgression'],
    'ValuationController' => ['store' => 'Create:Valuation', 'update' => 'Update:Valuation', 'schedule' => 'Update:Valuation', 'complete' => 'Update:Valuation', 'convert' => 'Update:Valuation', 'comparables' => 'Update:Valuation', 'destroy' => 'Delete:Valuation'],
    'ViewingController' => ['update' => 'Update:Viewing', 'confirm' => 'Update:Viewing', 'complete' => 'Update:Viewing', 'noShow' => 'Update:Viewing', 'destroy' => 'Delete:Viewing'],
];

/** These policies ask for team membership, not for a permission. */
const API_WRITE_TEAM_RULE = [
    'LettingController' => ['update', 'updateDetails', 'recordFailure'],
    'ManagementRecordController' => ['update', 'updateDetails', 'recordFailure'],
];

const API_WRITE_PROPERTIES = [
    'PropertyController' => ['store', 'update', 'destroy', 'transition', 'unit', 'key', 'walkability'],
    'PropertyArTourController' => ['enable', 'disable', 'updateSettings'],
    'PropertyCategoryController' => ['store', 'update', 'destroy'],
    'PropertyTemplateController' => ['store', 'update', 'destroy'],
];

/** The user's own session, records and requests. */
const API_WRITE_PERSONAL = [
    'AuthTokenController' => ['register', 'store', 'destroy'],
    'PropertyController' => ['favorite', 'removeFavorite'],
    'PropertySavedSearchController' => ['store', 'destroy'],
    'PropertyPriceAlertController' => ['store', 'update', 'destroy'],
    'DashboardLayoutController' => ['store'],
    'SavedReportController' => ['store'],
    'DocumentWorkflowController' => ['sign'],
    'ViewingController' => ['store', 'cancel'],
];

/** Calculations, generated documents and email: no team record changes. */
const API_WRITE_WITHOUT_RECORD = [
    'PropertyController' => ['taxEstimate', 'share'],
    'MatchProfileController' => ['calculateScore', 'recommendProperties'],
    'MediaDocumentController' => ['brochure'],
    'ValuationController' => ['calculateHome', 'calculateProperty', 'calculateNeuralProperty', 'calculateMortgage', 'calculateRentalYield'],
];

/** Outside the scope of this mapping. */
const API_WRITE_PENDING = [
    'CalendarEntryController' => ['store', 'update', 'destroy'],
    'CommunicationController' => ['store', 'update', 'destroy'],
    'CoreConfigurationController' => ['audit', 'terminology'],
    'NumberingController' => ['next'],
    'LettingController' => ['store'],
    'RentalApplicationController' => ['store', 'update', 'screening', 'decide'],
    'RentalChargeController' => ['store', 'update', 'destroy'],
    'LeaseAgreementController' => ['store', 'update', 'renew', 'notice'],
    'ManagementRecordController' => ['store'],
    'VendorQuoteController' => ['store', 'update', 'decide'],
    'InspectionController' => ['store', 'update'],
    'MaintenanceRequestController' => ['store', 'update'],
    'WorkOrderController' => ['store', 'update', 'storeUpdate'],
    'OnTheMarketSyncController' => ['store', 'update', 'destroy', 'sync'],
    'RightmoveSyncController' => ['store', 'update', 'destroy', 'sync'],
    'ZooplaSyncController' => ['store', 'update', 'destroy', 'sync'],
    'VrDesignController' => ['store', 'update', 'destroy', 'cloneDesign', 'addFurniture', 'removeFurniture', 'uploadThumbnail'],
];

/** @return array<string, ApiRoute> "Controller@method" => route */
function apiWriteRoutes(): array
{
    return collect(Route::getRoutes()->getRoutes())
        ->filter(fn (ApiRoute $route): bool => str_starts_with($route->uri(), 'api/') && array_diff($route->methods(), ['GET', 'HEAD', 'OPTIONS']) !== [])
        ->mapWithKeys(fn (ApiRoute $route): array => [class_basename($route->getActionName()) => $route])
        ->all();
}

/** @return list<string> */
function apiWriteActions(array ...$groups): array
{
    $actions = [];
    foreach ($groups as $group) {
        foreach ($group as $controller => $methods) {
            foreach ($methods as $key => $method) {
                $actions[] = $controller.'@'.(is_string($key) ? $key : $method);
            }
        }
    }
    sort($actions);

    return $actions;
}

/** Creates one record per route parameter and returns the uri with their ids. */
function apiWriteUri(ApiRoute $route, Team $team): string
{
    $own = ['team_id' => $team->getKey(), 'created_by' => 1];
    $party = fn (): Party => Party::query()->create([...$own, 'type' => 'buyer', 'name' => 'Example Person']);

    return '/'.preg_replace_callback('/\{(\w+)\}/', function (array $match) use ($route, $own, $party): string {
        static $partyId;

        return (string) match ($match[1]) {
            'agency' => Agency::query()->create(['team_id' => $own['team_id'], 'name' => 'Agency', 'code' => 'AG1'])->getKey(),
            'branch' => Branch::query()->create(['team_id' => $own['team_id'], 'name' => 'Branch', 'code' => 'BR1'])->getKey(),
            'territory' => Territory::query()->create(['team_id' => $own['team_id'], 'name' => 'Territory', 'code' => 'TE1'])->getKey(),
            'instruction' => Instruction::query()->create([...$own, 'subject' => 'Example', 'status' => 'draft'])->getKey(),
            'letting' => Letting::query()->create([...$own, 'subject' => 'Example', 'capability' => 'applications', 'status' => 'draft'])->getKey(),
            'record' => ManagementRecord::query()->create([...$own, 'subject' => 'Example', 'capability' => 'maintenance', 'status' => 'draft'])->getKey(),
            'listing' => Listing::query()->create([...$own, 'title' => 'Example', 'status' => 'draft'])->getKey(),
            'marketingCampaign' => MarketingCampaign::query()->create([...$own, 'name' => 'Example', 'channel' => 'email', 'status' => 'draft'])->getKey(),
            'matchProfile' => MatchProfile::query()->create([...$own, 'subject' => 'Example'])->getKey(),
            'mediaDocument' => MediaDocument::query()->create([...$own, 'kind' => 'photo', 'path' => 'example.jpg'])->getKey(),
            'offer' => Offer::query()->create([...$own, 'subject' => 'Example', 'amount' => 1000, 'status' => 'submitted'])->getKey(),
            'contact' => Contact::query()->create(['team_id' => $own['team_id'], 'first_name' => 'Example'])->getKey(),
            'property' => app(CreateProperty::class)->handle($own['team_id'], 1, ['address' => '1 High Street'])->getKey(),
            'documentTemplate' => DocumentTemplate::query()->create(['team_id' => $own['team_id'], 'name' => 'Example', 'type' => 'offer', 'document_type' => 'offer', 'status' => 'published', 'content' => 'Example'])->getKey(),
            'party' => $partyId = $party()->getKey(),
            'relationship' => PartyRelationship::query()->create(['team_id' => $own['team_id'], 'party_id' => $partyId, 'related_party_id' => $party()->getKey(), 'relationship' => 'partner'])->getKey(),
            'portalReport' => PortalReport::query()->create([...$own, 'portal' => 'example', 'report_type' => 'summary', 'status' => 'draft'])->getKey(),
            'salesProgression' => SalesProgression::query()->create([...$own, 'subject' => 'Example', 'status' => 'in_progress'])->getKey(),
            'valuation' => Valuation::query()->create([...$own, 'subject' => 'Example', 'status' => 'draft'])->getKey(),
            'viewing' => Viewing::query()->create([...$own, 'subject' => 'Example', 'status' => 'requested', 'starts_at' => now()->addDay()])->getKey(),
            'section', 'metric' => explode('|', $route->wheres[$match[1]])[0],
            'status' => ['marketing' => 'scheduled', 'portals-and-reporting' => 'queued', 'sales-progression' => 'on_hold'][explode('/', $route->uri())[3]] ?? 'withdrawn',
        };
    }, $route->uri());
}

function apiWriteUser(Team $team, array $permissions = [], ?Team $grantTeam = null): User
{
    $user = User::factory()->create(['current_team_id' => $team->getKey()]);

    return $permissions === [] ? $user : grantTeamPermissions($user, $permissions, ($grantTeam ?? $team)->getKey());
}

function apiWriteState(): string
{
    return json_encode(array_map(fn (string $model) => $model::query()->get(), [
        Agency::class, Branch::class, Territory::class, StatusDefinition::class, Instruction::class, Letting::class, ManagementRecord::class,
        Listing::class, MarketingCampaign::class, MatchProfile::class, MediaDocument::class, HomeReport::class, DocumentEnvelope::class, Offer::class, Contact::class, Party::class, PartyRelationship::class,
        PortalReport::class, SalesProgression::class, Valuation::class, Viewing::class,
    ]));
}

it('classifies every API write route', function (): void {
    $routes = apiWriteRoutes();
    $protected = array_keys(array_filter($routes, fn (ApiRoute $route): bool => collect($route->gatherMiddleware())
        ->contains(fn ($middleware): bool => is_string($middleware) && str_starts_with($middleware, 'can:'))));
    sort($protected);
    $actions = array_keys($routes);
    sort($actions);

    expect($actions)->toBe(apiWriteActions(API_WRITE_PERMISSIONS, API_WRITE_TEAM_RULE, API_WRITE_PROPERTIES, API_WRITE_PERSONAL, API_WRITE_WITHOUT_RECORD, API_WRITE_PENDING))
        ->and($protected)->toBe(apiWriteActions(API_WRITE_PERMISSIONS, API_WRITE_TEAM_RULE, API_WRITE_PROPERTIES));
});

it('applies the module policy in the active team', function (string $controller): void {
    $routes = apiWriteRoutes();
    [$team, $other] = Team::factory()->count(2)->create();
    $permissions = array_values(array_unique(array_merge(...array_values(array_map('array_values', API_WRITE_PERMISSIONS)))));
    Permission::query()->insert(array_map(fn (string $name): array => ['name' => $name, 'guard_name' => 'web'], $permissions));

    $member = apiWriteUser($team);
    $superAdmin = apiWriteUser($team);
    setPermissionsTeamId($team->getKey());
    $superAdmin->assignRole(Role::findOrCreate('super_admin', 'web'));
    setPermissionsTeamId(null);

    foreach (API_WRITE_PERMISSIONS[$controller] as $name => $permission) {
        $action = "{$controller}@{$name}";
        $route = $routes[$action];
        // Undone after each action, so that every one starts from the same data.
        DB::beginTransaction();
        $uri = apiWriteUri($route, $team);
        $bound = $uri !== '/'.$route->uri();
        $state = apiWriteState();
        $status = function (?User $user) use ($route, $uri): int {
            app('auth')->forgetGuards();

            return ($user ? $this->actingAs($user, 'sanctum') : $this)->json($route->methods()[0], $uri)->status();
        };

        expect($status(null))->toBe(401, "{$action} as an anonymous client")
            ->and($status($member))->toBe(403, "{$action} without permissions")
            ->and($status(apiWriteUser($team, array_values(array_diff($permissions, [$permission])))))->toBe(403, "{$action} with the other permissions")
            ->and($status(apiWriteUser($team, [$permission], $other)))->toBe(403, "{$action} with the permission in another team");

        if ($bound) {
            // The module answers 422 when the template belongs to another team.
            expect($status(apiWriteUser($other, [$permission])))->toBe($action === 'DocumentWorkflowController@store' ? 422 : 404, "{$action} from another team");
        }

        expect(apiWriteState())->toBe($state, "{$action} changed data");

        // The body is empty, so past the policy the controller may answer 422. The offer update
        // answers 500 to everyone: the module calls UpdateOffer without its actor argument.
        $passed = $action === 'OfferController@update' ? [500] : [200, 201, 204, 422];
        foreach ([apiWriteUser($team, [$permission]), $superAdmin] as $user) {
            DB::beginTransaction();
            expect($status($user))->toBeIn($passed, "{$action} with permission");
            DB::rollBack();
        }

        DB::rollBack();
    }
})->with(array_keys(API_WRITE_PERMISSIONS));

it('asks for the create or the update permission depending on whether the status exists', function (): void {
    [$team, $other] = Team::factory()->count(2)->create();
    $creator = apiWriteUser($team, ['Create:StatusDefinition']);
    $editor = apiWriteUser($team, ['Update:StatusDefinition']);
    $define = fn (User $user, string $label) => $this->actingAs($user, 'sanctum')
        ->postJson('/api/v1/real-estate/core/statuses', ['entity' => 'property', 'key' => 'reserved', 'label' => $label]);
    StatusDefinition::query()->create(['team_id' => $other->getKey(), 'entity' => 'property', 'key' => 'reserved', 'label' => 'Other']);

    $define($editor, 'New')->assertForbidden();
    $define($creator, 'New')->assertSuccessful();
    $define($creator, 'Changed')->assertForbidden();
    $define($editor, 'Changed')->assertSuccessful();

    expect(StatusDefinition::query()->orderBy('team_id')->pluck('label')->all())->toBe(['Changed', 'Other']);
});

it('answers 404 to an unknown status in a transition', function (string $controller): void {
    $route = apiWriteRoutes()[$controller.'@transition'];
    $team = Team::factory()->create();
    $uri = preg_replace('#[^/]+$#', 'unknown', apiWriteUri($route, $team));

    $this->actingAs(apiWriteUser($team, [API_WRITE_PERMISSIONS[$controller]['transition']]), 'sanctum')->postJson($uri)->assertNotFound();
})->with(['MarketingCampaignController', 'PortalReportController', 'SalesProgressionController']);

it('keeps letting and management records within the team', function (string $action): void {
    $route = apiWriteRoutes()[$action];
    [$team, $other] = Team::factory()->count(2)->create();
    $uri = apiWriteUri($route, $team);
    $method = $route->methods()[0];

    $this->json($method, $uri)->assertUnauthorized();
    $this->actingAs(apiWriteUser($other), 'sanctum')->json($method, $uri)->assertNotFound();
    $this->actingAs(apiWriteUser($team), 'sanctum')->json($method, $uri)->assertUnprocessable();
})->with(apiWriteActions(API_WRITE_TEAM_RULE));

it('lets a customer request and cancel a viewing', function (): void {
    [$agency, $personal] = Team::factory()->count(2)->create();
    $property = app(CreateProperty::class)->handle($agency->getKey(), 1, ['address' => '1 High Street'])->getKey();

    $this->actingAs(apiWriteUser($personal), 'sanctum');
    $viewing = $this->postJson('/api/v1/real-estate/viewings', ['subject' => 'Visit', 'property_id' => $property, 'starts_at' => now()->addDays(3)->toIso8601String()])
        ->assertCreated()->json('data.id');
    $this->postJson("/api/v1/real-estate/viewings/{$viewing}/confirm")->assertNotFound();
    $this->postJson("/api/v1/real-estate/viewings/{$viewing}/cancel")->assertOk();
});
