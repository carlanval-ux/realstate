<?php

declare(strict_types=1);

use App\Collaborators\Import\PhotoDuplicates;
use App\Filament\PropertyPhotos;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\RealEstate\MediaAndDocuments\Models\MediaDocument;
use Liberu\RealEstate\Properties\Models\Property;
use Liberu\RealEstate\PropertiesFilament\Resources\PropertyResource\Pages\EditProperty;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

require_once __DIR__.'/Intelligence/StudyHelpers.php';

/** «Descargar fotos»: the ZIP of a property's photos, for another platform. */
beforeEach(function () {
    Storage::fake('public');
    $this->team = Team::factory()->create(['user_id' => User::factory()->create()->id]);
    $this->other = Team::factory()->create(['user_id' => User::factory()->create()->id]);
    $this->member = function (string $role, Team $team, bool $edits): User {
        $user = b4Role(User::factory()->create(['current_team_id' => $team->id, 'locale' => 'es']), $team, $role);
        if ($edits) {
            setPermissionsTeamId($team->id);
            foreach (['ViewAny:Property', 'View:Property', 'Update:Property'] as $permission) {
                $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
            }
        }

        return $user->fresh();
    };
    $this->agent = ($this->member)('inventario', $this->team, true);
    $this->property = b4Property($this->team, $this->agent);
    $this->photo = function (int $order, string $kind = 'photo', array $metadata = [], int $width = 640): MediaDocument {
        $image = imagecreatetruecolor($width, 480);
        imagefill($image, 0, 0, imagecolorallocate($image, 40 * $order, 90, 120));
        ob_start();
        imagepng($image);
        Storage::disk('public')->put($path = "inmuebles/{$kind}-{$order}.png", (string) ob_get_clean());

        return MediaDocument::query()->create(['team_id' => $this->team->id, 'created_by' => $this->agent->id, 'property_id' => $this->property->id,
            'kind' => $kind, 'path' => $path, 'sort_order' => $order, 'metadata' => $metadata]);
    };
    $this->url = route('clarto.documentos.descargar', ['source' => 'fotos', 'id' => $this->property->id]);
    app()->setLocale('es');
});

it('downloads the saved photos and plans as JPG, in order, and nothing that may not leave', function () {
    ($this->photo)(2, 'photo', [], 3000);
    ($this->photo)(1);
    ($this->photo)(1, 'floorplan');
    ($this->photo)(3, 'photo', ['marca_agua_sin_retirar' => true]);
    ($this->photo)(4, 'photo', [PhotoDuplicates::FLAG => 1]);
    Storage::disk('public')->put('inmuebles/rota.jpg', 'no es una foto');
    MediaDocument::query()->create(['team_id' => $this->team->id, 'created_by' => $this->agent->id, 'property_id' => $this->property->id, 'kind' => 'photo', 'path' => 'inmuebles/rota.jpg', 'sort_order' => 5]);

    $answer = $this->actingAs($this->agent)->get($this->url)->assertOk()->assertDownload($this->property->reference().'-fotos.zip');
    $zip = new ZipArchive;
    expect($zip->open($answer->baseResponse->getFile()->getPathname()))->toBeTrue();
    $names = array_map(fn (int $i): string => (string) $zip->getNameIndex($i), range(0, $zip->numFiles - 1));
    $ref = $this->property->reference();
    expect($names)->toBe(["{$ref}-foto-01.jpg", "{$ref}-foto-02.jpg", "{$ref}-plano-01.jpg"]);

    $first = getimagesizefromstring((string) $zip->getFromIndex(0));
    $wide = getimagesizefromstring((string) $zip->getFromIndex(1));
    expect($first['mime'])->toBe('image/jpeg')->and($first[0])->toBe(640)->and($wide[0])->toBe(2560);

    $corner = fn (int $i): int => imagecolorat(imagecreatefromstring((string) $zip->getFromIndex($i)), 320, 240);   // the needle is in the centre
    $plain = fn (int $i): int => imagecolorat(imagecreatefromstring((string) $zip->getFromIndex($i)), 5, 5);
    expect($corner(0))->not->toBe($plain(0))->and($corner(2))->toBe($plain(2));   // marked photo, clean plan
});

it('is only for whoever may edit the property', function () {
    ($this->photo)(1);
    $this->get($this->url)->assertRedirect();
    $this->actingAs(($this->member)('mirona', $this->team, false))->get($this->url)->assertNotFound();
    $this->actingAs(($this->member)('inventario', $this->other, true))->get($this->url)->assertNotFound();
});

it('answers 404 without photos', function () {
    $this->actingAs($this->agent)->get($this->url)->assertNotFound();
    expect(PropertyPhotos::downloadable($this->property))->toBeEmpty();
});

it('shows the button in the record only when there is something to download', function () {
    Gate::before(fn (): bool => true);
    $this->actingAs($this->agent);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setTenant($this->team);
    $open = fn () => Livewire::test(EditProperty::class, ['record' => $this->property->getRouteKey()])->assertOk();
    $open()->assertDontSee('Descargar fotos');
    ($this->photo)(1);
    $open()->assertSee('Descargar fotos')->assertSee($this->url);
});