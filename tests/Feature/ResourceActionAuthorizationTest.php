<?php

use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Facades\Filament;
use Filament\Resources\Pages\EditRecord;
use Filament\Resources\Pages\ListRecords;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\Foundation\OrganizationsFilament\App\Resources\TeamMemberResource\Pages\ListTeamMembers;
use Liberu\Foundation\OrganizationsFilament\Resources\TeamBackupResource\Pages\ListTeamBackups;
use Liberu\Foundation\OrganizationsFilament\Resources\TeamResource\Pages\ListTeams;
use Liberu\Foundation\RolesPermissions\Models\Permission;
use Liberu\Foundation\RolesPermissions\Models\Role;
use Liberu\RealEstate\Instructions\Models\Instruction;
use Liberu\RealEstate\InstructionsFilament\Resources\InstructionResource;
use Liberu\RealEstate\Listings\Models\Listing;
use Liberu\RealEstate\ListingsFilament\Resources\ListingResource;
use Liberu\RealEstate\Marketing\Models\MarketingCampaign;
use Liberu\RealEstate\MarketingFilament\Resources\MarketingCampaignResource;
use Liberu\RealEstate\Matching\Models\MatchProfile;
use Liberu\RealEstate\MatchingFilament\Resources\MatchProfileResource;
use Liberu\RealEstate\MediaAndDocuments\Models\MediaDocument;
use Liberu\RealEstate\MediaAndDocumentsFilament\Resources\MediaDocumentResource;
use Liberu\RealEstate\Parties\Models\Party;
use Liberu\RealEstate\Parties\Models\PartyRelationship;
use Liberu\RealEstate\PartiesFilament\Resources\PartyResource;
use Liberu\RealEstate\PortalsReporting\Models\PortalReport;
use Liberu\RealEstate\PortalsReportingFilament\Resources\PortalReportResource;
use Liberu\RealEstate\SalesProgression\Models\SalesProgression;
use Liberu\RealEstate\SalesProgressionFilament\Resources\SalesProgressionResource;
use Liberu\RealEstate\Valuations\Models\Valuation;
use Liberu\RealEstate\ValuationsFilament\Resources\ValuationResource;
use Liberu\RealEstate\Viewings\Models\Viewing;
use Liberu\RealEstate\ViewingsFilament\Resources\ViewingResource;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/** Signs in a team member who holds only these permissions. */
function memberWithPermissions(string ...$permissions): Team
{
    $team = Team::factory()->create();
    $member = User::factory()->create(['current_team_id' => $team->id]);
    $team->users()->attach($member);

    setPermissionsTeamId($team->id);
    $role = Role::create(['name' => 'example_role', 'guard_name' => 'web', 'team_id' => $team->id]);
    $role->givePermissionTo(array_map(fn (string $name) => Permission::findOrCreate($name, 'web'), $permissions));
    $member->assignRole($role);

    test()->actingAs($member);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setTenant($team);

    return $team;
}

/** Sends what the browser sends, without the checks that the testing helpers add. */
function runRowAction(string $page, Model $record, string $action, array $data = []): Testable
{
    return Livewire::test($page)
        ->call('mountAction', $action, [], ['table' => true, 'recordKey' => (string) $record->getKey()])
        ->set('mountedActions.0.data', $data)
        ->call('callMountedAction');
}

function rowState(Model $record): array
{
    return [$record->fresh()->getAttributes(), PartyRelationship::query()->count()];
}

dataset('actions that change a record', [
    'instruction submit' => [InstructionResource::class, Instruction::class, ['subject' => 'Example', 'status' => 'draft'], 'submit'],
    'instruction approve' => [InstructionResource::class, Instruction::class, ['subject' => 'Example', 'status' => 'pending_approval'], 'approve'],
    'instruction reject' => [InstructionResource::class, Instruction::class, ['subject' => 'Example', 'status' => 'pending_approval'], 'reject'],
    'instruction withdraw' => [InstructionResource::class, Instruction::class, ['subject' => 'Example', 'status' => 'approved'], 'withdraw'],
    'listing section' => [ListingResource::class, Listing::class, ['title' => 'Example', 'status' => 'draft'], 'section', ['section' => 'channel_content', 'value' => 'Example']],
    'listing ready' => [ListingResource::class, Listing::class, ['title' => 'Example', 'status' => 'draft'], 'ready'],
    'listing publish' => [ListingResource::class, Listing::class, ['title' => 'Example', 'status' => 'ready'], 'publish'],
    'listing suspend' => [ListingResource::class, Listing::class, ['title' => 'Example', 'status' => 'published'], 'suspend'],
    'listing withdraw' => [ListingResource::class, Listing::class, ['title' => 'Example', 'status' => 'published'], 'withdraw'],
    'campaign schedule' => [MarketingCampaignResource::class, MarketingCampaign::class, ['name' => 'Example', 'channel' => 'email', 'status' => 'draft'], 'schedule'],
    'campaign activate' => [MarketingCampaignResource::class, MarketingCampaign::class, ['name' => 'Example', 'channel' => 'email', 'status' => 'scheduled'], 'activate'],
    'campaign send now' => [MarketingCampaignResource::class, MarketingCampaign::class, ['name' => 'Example', 'channel' => 'email', 'status' => 'active', 'content' => ['subject' => 'Example', 'body' => 'Example'], 'audience' => ['emails' => ['reader@example.test']]], 'send_now'],
    'campaign section' => [MarketingCampaignResource::class, MarketingCampaign::class, ['name' => 'Example', 'channel' => 'email', 'status' => 'draft'], 'update_section', ['section' => 'content', 'value' => '{"subject":"Example"}']],
    'match score' => [MatchProfileResource::class, MatchProfile::class, ['subject' => 'Example', 'score' => 1], 'calculate_score', ['criteria' => '{"min_price":1}', 'property' => '{"price":2}']],
    'document order' => [MediaDocumentResource::class, MediaDocument::class, ['kind' => 'photo', 'path' => 'example.jpg'], 'reorder', ['sort_order' => 5]],
    'document retention' => [MediaDocumentResource::class, MediaDocument::class, ['kind' => 'photo', 'path' => 'example.jpg'], 'retention', ['retention_until' => '2040-01-01']],
    'party consent granted' => [PartyResource::class, Party::class, ['created_by' => 1, 'type' => 'buyer', 'name' => 'Example'], 'grant_consent'],
    'party consent revoked' => [PartyResource::class, Party::class, ['created_by' => 1, 'type' => 'buyer', 'name' => 'Example', 'consent_at' => '2030-01-01'], 'revoke_consent'],
    'party relationship' => [PartyResource::class, Party::class, ['created_by' => 1, 'type' => 'buyer', 'name' => 'Example'], 'relationship', ['related_party_id' => 'other', 'relationship' => 'partner']],
    'portal report queue' => [PortalReportResource::class, PortalReport::class, ['portal' => 'Example', 'report_type' => 'leads', 'status' => 'draft'], 'queue'],
    'portal report publish' => [PortalReportResource::class, PortalReport::class, ['portal' => 'Example', 'report_type' => 'leads', 'status' => 'queued'], 'publish'],
    'portal report metric' => [PortalReportResource::class, PortalReport::class, ['portal' => 'Example', 'report_type' => 'leads', 'status' => 'draft'], 'metric', ['metric' => 'fee', 'value' => 3]],
    'sale exchange' => [SalesProgressionResource::class, SalesProgression::class, ['subject' => 'Example', 'status' => 'in_progress'], 'exchange'],
    'sale complete' => [SalesProgressionResource::class, SalesProgression::class, ['subject' => 'Example', 'status' => 'exchanged'], 'complete'],
    'sale section' => [SalesProgressionResource::class, SalesProgression::class, ['subject' => 'Example', 'status' => 'in_progress'], 'section', ['section' => 'chain', 'value' => '{"position":1}']],
    'valuation schedule' => [ValuationResource::class, Valuation::class, ['subject' => 'Example', 'status' => 'draft'], 'schedule', ['scheduled_at' => '2040-01-01 10:00:00']],
    'valuation complete' => [ValuationResource::class, Valuation::class, ['subject' => 'Example', 'status' => 'scheduled'], 'complete', ['valued_amount' => 100]],
    'valuation convert' => [ValuationResource::class, Valuation::class, ['subject' => 'Example', 'status' => 'completed'], 'convert', ['type' => 'sale']],
    'viewing confirm' => [ViewingResource::class, Viewing::class, ['subject' => 'Example', 'status' => 'requested', 'starts_at' => '2040-01-01'], 'confirm'],
    'viewing complete' => [ViewingResource::class, Viewing::class, ['subject' => 'Example', 'status' => 'confirmed', 'starts_at' => '2040-01-01'], 'complete'],
    'viewing cancel' => [ViewingResource::class, Viewing::class, ['subject' => 'Example', 'status' => 'requested', 'starts_at' => '2040-01-01'], 'cancel'],
    'viewing no show' => [ViewingResource::class, Viewing::class, ['subject' => 'Example', 'status' => 'confirmed', 'starts_at' => '2040-01-01'], 'no_show'],
]);

it('runs a row action only for members who may update the record', function (string $resource, string $model, array $attributes, string $action, array $data = []) {
    Mail::fake();
    $name = class_basename($model);
    $page = $resource::getPages()['index']->getPage();

    foreach ([false, true] as $mayUpdate) {
        $team = memberWithPermissions("ViewAny:{$name}", ...($mayUpdate ? ["Update:{$name}"] : []));
        $record = $model::query()->forceCreate(['team_id' => $team->id, ...$attributes]);

        if (($data['related_party_id'] ?? null) !== null) {
            $data['related_party_id'] = Party::query()->forceCreate(['team_id' => $team->id, ...$attributes])->getKey();
        }

        $before = rowState($record);
        $ran = false;

        try {
            runRowAction($page, $record, $action, $data);
        } catch (TypeError) {
            // Three published actions pass their JSON field on as text. Reaching them is what matters here.
            $ran = true;
        }

        expect($ran || rowState($record) != $before)->toBe($mayUpdate);
    }
})->with('actions that change a record');

it('keeps the calculations that save nothing available to every reader', function (string $resource, string $model, array $attributes, string $action, array $data) {
    $team = memberWithPermissions('ViewAny:'.class_basename($model));
    $record = $model::query()->forceCreate(['team_id' => $team->id, ...$attributes]);

    Livewire::test($resource::getPages()['index']->getPage())
        ->callTableAction($action, $record, $data)
        ->assertHasNoTableActionErrors();
})->with([
    'property estimate' => [ValuationResource::class, Valuation::class, ['subject' => 'Example', 'status' => 'draft'], 'property_estimate', ['area_sqft' => 900, 'bedrooms' => 2, 'bathrooms' => 1, 'year_built' => 1990, 'property_type' => 'house']],
    'mortgage estimate' => [ValuationResource::class, Valuation::class, ['subject' => 'Example', 'status' => 'draft'], 'mortgage_estimate', ['property_price' => 100, 'loan_amount' => 80, 'interest_rate' => 3, 'loan_term_years' => 25]],
    'rental yield estimate' => [ValuationResource::class, Valuation::class, ['subject' => 'Example', 'status' => 'draft'], 'rental_yield_estimate', ['property_value' => 100, 'annual_rental_income' => 10]],
    'brochure' => [MediaDocumentResource::class, MediaDocument::class, ['kind' => 'photo', 'path' => 'example.jpg'], 'brochure', ['title' => 'Example', 'price' => 100]],
]);

it('shows the recommendations action to every reader', function () {
    $team = memberWithPermissions('ViewAny:MatchProfile');
    $record = MatchProfile::query()->forceCreate(['team_id' => $team->id, 'subject' => 'Example']);

    Livewire::test(MatchProfileResource::getPages()['index']->getPage())
        ->assertTableActionVisible('recommend_properties', $record)
        ->assertTableActionHidden('calculate_score', $record);
});

/** Stand-ins for actions that a later module release could add without authorization. */
class ListInstructionsWithNewActions extends ListRecords
{
    protected static string $resource = InstructionResource::class;

    protected function getHeaderActions(): array
    {
        return [Action::make('new_header')];
    }

    public function table(Table $table): Table
    {
        return parent::table($table)
            ->pushRecordActions([Action::make('new_row'), Action::make('self_authorized')->authorize(true)])
            ->pushToolbarActions([BulkAction::make('new_bulk')]);
    }
}

class EditInstructionWithNewAction extends EditRecord
{
    protected static string $resource = InstructionResource::class;

    protected function getHeaderActions(): array
    {
        return [Action::make('new_edit_header')];
    }
}

it('hides new actions until the member holds the matching permission', function (array $permissions, bool $create, bool $update) {
    $team = memberWithPermissions('ViewAny:Instruction', ...$permissions);
    $record = Instruction::query()->forceCreate(['team_id' => $team->id, 'subject' => 'Example', 'status' => 'draft']);

    $page = Livewire::test(ListInstructionsWithNewActions::class)
        ->assertTableActionVisible('self_authorized', $record)
        ->{$create ? 'assertActionVisible' : 'assertActionHidden'}('new_header')
        ->{$update ? 'assertTableActionVisible' : 'assertTableActionHidden'}('new_row', $record)
        ->{$update ? 'assertTableActionVisible' : 'assertTableActionHidden'}('edit', $record)
        ->{$update ? 'assertTableBulkActionVisible' : 'assertTableBulkActionHidden'}('new_bulk');

    // Filament's own table controls are not resource actions.
    $page->sortTable('created_at')->assertCanSeeTableRecords([$record]);
})->with([
    'reader' => [[], false, false],
    'creator' => [['Create:Instruction'], true, false],
    'editor' => [['Update:Instruction'], false, true],
]);

it('checks the record on an edit page', function () {
    $team = memberWithPermissions('ViewAny:Instruction', 'Update:Instruction');
    $record = Instruction::query()->forceCreate(['team_id' => $team->id, 'subject' => 'Example', 'status' => 'draft']);

    Livewire::test(EditInstructionWithNewAction::class, ['record' => $record->getKey()])
        ->assertActionVisible('new_edit_header')
        ->fillForm(['subject' => 'Changed'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($record->fresh()->subject)->toBe('Changed');
});

/** The panels do not register the backup and member resources, so their pages have no address of their own. */
function nameUnregisteredTeamPages(): void
{
    foreach (['team-backups', 'team-roles', 'team-members'] as $slug) {
        Route::get("example/{$slug}", fn (): string => '')->name("filament.admin.resources.{$slug}.index");
    }

    Route::getRoutes()->refreshNameLookups();
}

it('rejects every request to the team pages without the required access', function (string $page) {
    nameUnregisteredTeamPages();
    $team = memberWithPermissions('ViewAny:Team', 'ViewAny:TeamBackup', 'ViewAny:User');
    $member = auth()->user();

    Livewire::test($page)->assertForbidden();

    $admin = User::factory()->create(['current_team_id' => $team->id]);
    $admin->assignRole(Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web', 'team_id' => $team->id]));
    $this->actingAs($admin);
    $opened = Livewire::test($page)->assertOk();

    // The page is already open when the access is lost.
    $this->actingAs($member->fresh());
    $opened->call('mountAction', 'any')->assertForbidden();
})->with([ListTeams::class, ListTeamBackups::class, ListTeamMembers::class]);

it('leaves member management to the team owner', function () {
    nameUnregisteredTeamPages();
    $team = memberWithPermissions();
    $member = auth()->user();
    $this->actingAs($team->owner->forceFill(['current_team_id' => $team->id]));

    Livewire::test(ListTeamMembers::class)
        ->assertActionVisible('addMember')
        ->assertTableActionVisible('changeRole', $member)
        ->assertTableActionVisible('removeMember', $member)
        ->assertTableBulkActionVisible('setRole');
});
