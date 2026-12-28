<?php

use App\Models\User;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\RealEstate\Parties\Models\Party;
use Liberu\RealEstate\Properties\Application\CreateProperty;
use Liberu\RealEstate\Properties\Application\TransitionProperty;
use Liberu\RealEstate\Properties\Domain\PropertyStatus;
use Liberu\RealEstate\Properties\Models\Property;
use Liberu\RealEstate\Properties\Models\PropertyKey;
use Liberu\RealEstate\Properties\Models\PropertySavedSearch;
use Liberu\RealEstate\Properties\Models\PropertyUnit;
use Liberu\RealEstate\PropertiesLivewire\Components\AdvancedPropertySearch;
use Liberu\RealEstate\PropertiesLivewire\Components\PropertyDetail;
use Liberu\RealEstate\PropertiesLivewire\Components\PropertyList;
use Liberu\RealEstate\Viewings\Models\Viewing;
use Liberu\RealEstate\ViewingsLivewire\Components\ViewingBooking;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/** Creates a member of the team; the permissions are granted in $grantTeam. */
function listingMember(Team $team, array $permissions = [], ?Team $grantTeam = null): User
{
    $user = User::factory()->create();
    $user->forceFill(['current_team_id' => $team->getKey()])->save();
    $team->users()->syncWithoutDetaching([$user->getKey()]);

    setPermissionsTeamId(($grantTeam ?? $team)->getKey());
    $role = Role::create(['name' => 'listing-role-'.$user->getKey(), 'guard_name' => 'web', 'team_id' => ($grantTeam ?? $team)->getKey()]);
    foreach ($permissions as $permission) {
        $role->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }
    $user->assignRole($role);
    setPermissionsTeamId(null); // Public requests start without a permission team.

    return $user->fresh();
}

function listingProperty(Team $team, PropertyStatus $status = PropertyStatus::Draft): Property
{
    $property = app(CreateProperty::class)->handle($team->getKey(), 1, [
        'address' => '1 High Street',
        'live_tour_available' => true,
        'list_date' => now()->subDay()->toDateString(),
    ]);

    return $status === PropertyStatus::Draft
        ? $property
        : app(TransitionProperty::class)->handle($team->getKey(), 1, $property->getKey(), $status);
}

function listingBooking(int $propertyId, array $extra = [])
{
    $component = Livewire::test(ViewingBooking::class, ['propertyId' => $propertyId]);
    $date = now()->next('Tuesday')->toDateString();
    $component->set('date', $date)->set('subject', 'Visit');

    foreach ($extra as $name => $value) {
        $component->set($name, $value);
    }

    return $component->set('selectedSlot', $component->viewData('availableSlots')[0])->call('book');
}

dataset('listing changes', [
    'publish' => ['publish', PropertyStatus::Draft, PropertyStatus::Available],
    'under offer' => ['markUnderOffer', PropertyStatus::Available, PropertyStatus::UnderOffer],
    'sold' => ['markSold', PropertyStatus::Available, PropertyStatus::Sold],
    'withdraw' => ['withdraw', PropertyStatus::Available, PropertyStatus::Withdrawn],
]);

it('changes a status only with the update permission in the active team', function (string $method, PropertyStatus $from, PropertyStatus $to): void {
    [$team, $other] = Team::factory()->count(2)->create();
    $property = listingProperty($team, $from);
    $events = $property->history()->count();

    foreach ([
        listingMember($team, ['ViewAny:Property', 'View:Property']),
        listingMember($team, ['Update:Property'], $other),
    ] as $user) {
        Livewire::actingAs($user)->test(PropertyList::class)->call($method, $property->getKey())->assertForbidden();
    }

    Livewire::actingAs(listingMember($other, ['Update:Property']))
        ->test(PropertyList::class)->call($method, $property->getKey())->assertNotFound();

    expect($property->fresh()->status)->toBe($from)->and($property->history()->count())->toBe($events);

    Livewire::actingAs(listingMember($team, ['Update:Property']))
        ->test(PropertyList::class)->call($method, $property->getKey())->assertOk()->assertSet('error', null);

    expect($property->fresh()->status)->toBe($to)->and(getPermissionsTeamId())->toBeNull();
})->with('listing changes');

it('records units and keys only with the update permission in the active team', function (string $method, array $data, string $model): void {
    [$team, $other] = Team::factory()->count(2)->create();
    $property = listingProperty($team);

    Livewire::actingAs(listingMember($team, ['View:Property']))->test(PropertyList::class)->call($method, $property->getKey(), $data)->assertForbidden();
    Livewire::actingAs(listingMember($other, ['Update:Property']))->test(PropertyList::class)->call($method, $property->getKey(), $data)->assertNotFound();
    expect($model::query()->count())->toBe(0);

    Livewire::actingAs(listingMember($team, ['Update:Property']))->test(PropertyList::class)->call($method, $property->getKey(), $data)->assertOk();
    expect($model::query()->count())->toBe(1);
})->with([
    'unit' => ['saveUnit', ['label' => 'Flat 1'], PropertyUnit::class],
    'key' => ['recordKey', ['key_reference' => 'K1'], PropertyKey::class],
]);

it('rejects listing changes from visitors', function (): void {
    $property = listingProperty(Team::factory()->create());

    Livewire::test(PropertyList::class)->call('withdraw', $property->getKey())->assertForbidden();
    expect($property->fresh()->status)->toBe(PropertyStatus::Draft);
});

it('offers status buttons only to users who can use them and confirms the final ones', function (): void {
    $team = Team::factory()->create();
    listingProperty($team, PropertyStatus::Available);

    Livewire::actingAs(listingMember($team, ['View:Property']))->test(PropertyList::class)
        ->assertSee('1 High Street')->assertSeeHtml('toggleFavorite(')->assertSee('Similar')
        ->assertDontSeeHtml('markUnderOffer(')->assertDontSeeHtml('markSold(')->assertDontSeeHtml('withdraw(');

    $html = Livewire::actingAs(listingMember($team, ['Update:Property']))->test(PropertyList::class)
        ->assertSeeHtml('markUnderOffer(')->html();

    expect($html)->toMatch('/markSold\(\d+\)"\s+wire:confirm="[^"]+"/')->toMatch('/withdraw\(\d+\)"\s+wire:confirm="[^"]+"/');
});

it('keeps favourites open to every member who sees the property and closed to other teams', function (): void {
    [$team, $other] = Team::factory()->count(2)->create();
    $property = listingProperty($team);

    $this->actingAs(listingMember($team));
    Livewire::test(PropertyList::class)->call('toggleFavorite', $property->getKey())->assertOk();
    Livewire::test(PropertyDetail::class, ['propertyId' => $property->getKey()])->call('toggleFavorite')->assertSet('isFavorited', false);
    Livewire::test(PropertyList::class)->call('toggleFavorite', $property->getKey());
    expect($property->favorites()->count())->toBe(1);

    $this->actingAs(listingMember($other));
    Livewire::test(PropertyList::class)->call('toggleFavorite', $property->getKey())->assertNotFound();
    Livewire::test(PropertyDetail::class, ['propertyId' => $property->getKey()])->assertNotFound();
    expect($property->favorites()->count())->toBe(1);
});

it('books viewings only for properties and parties of the active team', function (): void {
    [$team, $other] = Team::factory()->count(2)->create();
    $property = listingProperty($team);
    $foreign = listingProperty($other);
    $party = Party::query()->create(['team_id' => $other->getKey(), 'type' => 'applicant', 'name' => 'Example Person', 'created_by' => 1]);

    $this->actingAs(listingMember($team));
    listingBooking($foreign->getKey())->assertNotFound();
    listingBooking($property->getKey(), ['partyId' => $party->getKey()])->assertNotFound();
    expect(Viewing::query()->count())->toBe(0);

    listingBooking($property->getKey())->assertOk()->assertSet('booked', true);
    expect(Viewing::query()->sole()->property_id)->toEqual($property->getKey());
});

it('keeps saved searches private to their owner', function (): void {
    $team = Team::factory()->create();
    $owner = listingMember($team);

    Livewire::actingAs($owner)->test(AdvancedPropertySearch::class)->set('savedSearchName', 'Mine')->call('saveSearch');
    $search = PropertySavedSearch::query()->sole();

    try {
        Livewire::actingAs(listingMember($team, ['Update:Property']))->test(AdvancedPropertySearch::class)->call('deleteSearch', $search->getKey());
    } catch (Throwable) {
        // Rejected either way; the record is what matters.
    }

    expect($search->fresh())->not->toBeNull();
});
