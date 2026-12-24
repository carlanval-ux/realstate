<?php

use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\RealEstate\Properties\Models\Property;
use Liberu\RealEstate\PropertiesFilament\Resources\PropertyResource\Pages\ListProperties;
use Livewire\Livewire;

function propertyListAdmin(Team $team): User
{
    $user = User::factory()->create();
    $roleId = DB::table('roles')->where('team_id', $team->id)->where('name', 'super_admin')->value('id')
        ?? DB::table('roles')->insertGetId(['team_id' => $team->id, 'name' => 'super_admin', 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('model_has_roles')->insertOrIgnore(['role_id' => $roleId, 'model_type' => $user->getMorphClass(), 'model_id' => $user->id, 'team_id' => $team->id]);
    $team->users()->syncWithoutDetaching([$user->id => ['role' => 'editor']]);
    $user->forceFill(['current_team_id' => $team->id])->save();

    return $user->fresh();
}

function propertyListItem(Team $team, User $user, string $title, array $attributes = [], ?string $tags = null): Property
{
    $property = Property::query()->create([
        'team_id' => $team->id, 'created_by' => $user->id, 'property_type' => 'apartment', 'deal_type' => 'sale', 'status' => 'available',
        'title' => $title, 'address' => 'Calle Ficticia, 1', 'price' => 200000, 'bedrooms' => 3, 'bathrooms' => 1, 'area_sqft' => 90, ...$attributes,
    ]);
    $property->forceFill(['clarto_tags' => $tags])->saveQuietly();

    return $property;
}

beforeEach(function () {
    app()->setLocale('es');
    $this->team = Team::factory()->create(['user_id' => User::factory()->create()->id]);
    $this->user = propertyListAdmin($this->team);
    $this->actingAs($this->user);
    setPermissionsTeamId($this->team->id);
    Filament::setCurrentPanel('admin');
    Filament::setTenant($this->team, isQuiet: true);

    $this->investors = propertyListItem($this->team, $this->user, 'Edificio uno', ['property_type' => 'commercial', 'price' => 500000, 'bedrooms' => 0], 'especial-inversores');
    $this->both = propertyListItem($this->team, $this->user, 'Vivienda dos', ['price' => 90000, 'bedrooms' => 2], 'con-inquilinos,especial-inversores');
    $this->plain = propertyListItem($this->team, $this->user, 'Vivienda tres');
});

it('finds listings by their web labels', function () {
    Livewire::test(ListProperties::class)
        ->filterTable('clarto_tags', ['especial-inversores'])
        ->assertCanSeeTableRecords([$this->investors, $this->both])->assertCanNotSeeTableRecords([$this->plain])
        ->filterTable('clarto_tags', ['con-inquilinos'])
        ->assertCanSeeTableRecords([$this->both])->assertCanNotSeeTableRecords([$this->investors, $this->plain]);
});

it('searches by label, by the name the team gives it, by type and by reference', function () {
    foreach (['inversores', 'oportunidad de inversion'] as $search) {
        Livewire::test(ListProperties::class)->searchTable($search)
            ->assertCanSeeTableRecords([$this->investors, $this->both])->assertCanNotSeeTableRecords([$this->plain]);
    }
    Livewire::test(ListProperties::class)->searchTable('piso')
        ->assertCanSeeTableRecords([$this->both, $this->plain])->assertCanNotSeeTableRecords([$this->investors]);
    Livewire::test(ListProperties::class)->searchTable($this->plain->reference())
        ->assertCanSeeTableRecords([$this->plain])->assertCanNotSeeTableRecords([$this->investors, $this->both]);
});

it('filters by type, price, bedrooms and date added', function () {
    $list = fn () => Livewire::test(ListProperties::class);

    $list()->filterTable('property_type', ['commercial'])->assertCanSeeTableRecords([$this->investors])->assertCanNotSeeTableRecords([$this->both, $this->plain]);
    $list()->filterTable('precio', ['min' => '100000', 'max' => '300000'])->assertCanSeeTableRecords([$this->plain])->assertCanNotSeeTableRecords([$this->investors, $this->both]);
    $list()->filterTable('dormitorios', ['min' => '3'])->assertCanSeeTableRecords([$this->plain])->assertCanNotSeeTableRecords([$this->investors, $this->both]);

    $this->plain->forceFill(['created_at' => '2026-01-10 23:30:00'])->saveQuietly();   // 11 January in Madrid
    $list()->filterTable('alta', ['desde' => '2026-01-11', 'hasta' => '2026-01-11'])->assertCanSeeTableRecords([$this->plain])->assertCanNotSeeTableRecords([$this->investors, $this->both]);
    $list()->filterTable('alta', ['hasta' => '2026-01-10'])->assertCanNotSeeTableRecords([$this->plain, $this->investors, $this->both]);
});

it('never lists another company\'s property, whatever the filter', function () {
    $other = Team::factory()->create(['user_id' => User::factory()->create()->id]);
    $foreign = propertyListItem($other, $this->user, 'Ajeno', [], 'especial-inversores');

    Livewire::test(ListProperties::class)->filterTable('clarto_tags', ['especial-inversores'])->assertCanNotSeeTableRecords([$foreign]);
    Livewire::test(ListProperties::class)->searchTable('inversores')->assertCanNotSeeTableRecords([$foreign]);
});

it('remembers each person\'s columns and their order after logging out', function () {
    $page = Livewire::test(ListProperties::class);
    $columns = collect($page->instance()->tableColumns);
    expect($columns->every(fn (array $c): bool => $c['isToggleable']))->toBeTrue();

    $chosen = $columns->map(fn (array $c): array => [...$c, 'isToggled' => in_array($c['name'], ['price', 'title', 'clarto_tags'], true)])
        ->sortBy(fn (array $c): int => $c['name'] === 'price' ? 0 : 1)->values()->all();
    $page->call('applyTableColumnManager', $chosen, true);

    $visible = fn (): array => array_keys(Livewire::test(ListProperties::class)->instance()->getTable()->getVisibleColumns());
    session()->flush();
    expect($visible())->toBe(['price', 'title', 'clarto_tags']);

    $this->actingAs(propertyListAdmin($this->team));   // a colleague keeps the usual columns
    session()->flush();
    expect($visible())->toContain('reference', 'address', 'status');

    $this->actingAs($this->user);
    session()->flush();
    Livewire::test(ListProperties::class)->call('resetTableColumnManager');
    expect($visible())->toContain('reference', 'address', 'status')
        ->and(DB::table('clarto_table_layouts')->where('user_id', $this->user->id)->exists())->toBeFalse();
});
