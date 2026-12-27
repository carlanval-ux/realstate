<?php

use App\Models\User;
use Dom\HTMLDocument;
use Filament\Facades\Filament;
use Filament\Tables\Table;
use Illuminate\Support\Facades\File;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\Foundation\RolesPermissions\Models\Role;
use Liberu\RealEstate\CoreFilament\Resources\BranchResource\Pages\ListBranches;
use Liberu\RealEstate\Properties\Domain\PropertyStatus;
use Liberu\RealEstate\Properties\Models\Property;
use Liberu\RealEstate\PropertiesFilament\Resources\PropertyResource\Pages\CreateProperty;
use Liberu\RealEstate\PropertiesFilament\Resources\PropertyResource\Pages\ListProperties;
use Livewire\Livewire;

function propertyListTeam(): Team
{
    $admin = User::factory()->create();
    $team = Team::factory()->create(['user_id' => $admin->id]);
    $admin->forceFill(['current_team_id' => $team->id])->save();
    setPermissionsTeamId($team->id);
    $admin->assignRole(Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web', 'team_id' => $team->id]));

    test()->actingAs($admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setTenant($team);

    return $team;
}

function listedProperty(Team $team, ?string $title = 'Example cottage'): Property
{
    return Property::query()->forceCreate([
        'team_id' => $team->id,
        'created_by' => auth()->id(),
        'title' => $title,
        'address' => '1 Example Street',
        'property_type' => 'house',
        'status' => PropertyStatus::Available,
    ]);
}

it('translates every panel label the modules ask for', function (string $locale) {
    $missing = [];

    foreach ([base_path('modules'), app_path()] as $directory) {
        foreach (File::allFiles($directory) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            preg_match_all("/(?:__|trans)\(\s*'(filament\.[a-z0-9_.]+[a-z0-9_])'\s*[,)]/", $file->getContents(), $matches);

            foreach ($matches[1] as $key) {
                if (! trans()->hasForLocale($key, $locale)) {
                    $missing[$key] = $file->getFilename();
                }
            }
        }
    }

    expect($missing)->toBe([]);
})->with(['en', 'ru', 'tg', 'uz']);

it('shows no raw key and no foreign navigation group in the property list', function (string $locale, string $group) {
    $team = propertyListTeam();
    listedProperty($team);

    $html = $this->withSession(['locale' => $locale])
        ->get(ListProperties::getUrl(tenant: $team))
        ->assertOk()
        ->getContent();

    $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
    $groups = array_map(
        fn ($label): string => trim($label->textContent),
        iterator_to_array($document->querySelectorAll('.fi-sidebar-group-label')),
    );

    expect($document->body->textContent)->not->toMatch('/filament\.[a-z_]+\.(fields|actions)\./')
        ->and($groups)->toContain($group)->not->toContain('Недвижимость');
})->with([['en', 'Marketing & portals'], ['ru', 'Маркетинг и порталы']]);

it('shows the useful property columns and keeps the rest available', function () {
    $team = propertyListTeam();
    listedProperty($team);

    $table = Livewire::test(ListProperties::class)->instance()->getTable();
    $columns = $table->getColumns();

    expect(array_keys($table->getVisibleColumns()))
        ->toBe(['title', 'photo', 'address', 'property_type', 'deal_type', 'status', 'price', 'bedrooms'])
        ->and($columns)->toHaveCount(22)
        ->and(array_keys(array_filter($columns, fn ($column): bool => ! $column->isToggleable())))->toBe(['title'])
        ->and($table->isStackedOnMobile())->toBeTrue();
});

it('gives each property row one named link and keeps its actions', function (?string $title, string $name) {
    $team = propertyListTeam();
    $property = listedProperty($team, $title);

    $list = Livewire::test(ListProperties::class);
    $cells = HTMLDocument::createFromString($list->html(), LIBXML_NOERROR)->querySelectorAll('tbody a.fi-ta-col');

    expect($cells)->toHaveCount(1)
        ->and(trim($cells->item(0)->textContent))->toBe($name);

    foreach (['edit', 'favorite', 'similar', 'unit', 'key', 'under_offer', 'sold', 'withdraw', 'delete'] as $action) {
        $list->assertTableActionVisible($action, $property);
    }

    $list->callTableAction('withdraw', $property);
    expect($property->fresh()->status)->toBe(PropertyStatus::Withdrawn);
})->with([['Example cottage', 'Example cottage'], [null, '1 Example Street']]);

it('leaves other tables and their cell links alone', function () {
    propertyListTeam();

    expect(Livewire::test(ListBranches::class)->instance()->getTable()::class)
        ->toBe(Table::class);
});

it('moves form tabs that do not fit into a menu', function () {
    propertyListTeam();

    Livewire::test(CreateProperty::class)
        ->assertSee('isScrollable: false', false)
        ->assertDontSee('isScrollable: true', false);
});

it('outlines focus on the panel controls Filament leaves almost unmarked', function (string $selector) {
    $css = File::get(resource_path('css/filament/theme.css'));

    expect($css)->toMatch('/'.preg_quote($selector, '/').'(,\s+\.[\w-]+)* \{\s+&:focus-visible \{\s+outline: 2px solid var\(--gray-950\);/');
})->with(['.fi-sidebar-item-btn', '.fi-tenant-menu-trigger', '.fi-tabs-item', '.fi-btn']);
