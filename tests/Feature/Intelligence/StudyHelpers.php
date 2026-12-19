<?php

use App\Intelligence\Data\Contracts\Provenance;
use App\Intelligence\Data\Models\Listing;
use App\Intelligence\Data\Models\Source;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\RealEstate\Properties\Models\Property;

/* Helpers of the block 4 tests (StudyFlowTest, StudyScreensTest). Not a test file: required by them. */

function b4Role(User $user, Team $team, string $role): User
{
    $roleId = DB::table('roles')->where('team_id', $team->id)->where('name', $role)->value('id')
        ?? DB::table('roles')->insertGetId(['team_id' => $team->id, 'name' => $role, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('model_has_roles')->insertOrIgnore(['role_id' => $roleId, 'model_type' => $user->getMorphClass(), 'model_id' => $user->id, 'team_id' => $team->id]);
    $team->users()->syncWithoutDetaching([$user->id => ['role' => 'editor']]);

    return $user->fresh();
}

/** A flat in Russafa (València) with what a file usually holds. */
function b4Property(Team $team, User $user, array $attributes = []): Property
{
    return Property::query()->create([
        'team_id' => $team->id, 'created_by' => $user->id, 'property_type' => 'apartment', 'status' => 'available',
        'title' => 'Piso en Russafa', 'address' => 'Carrer de Sueca, 12', 'postal_code' => '46006',
        'latitude' => 39.4627, 'longitude' => -0.3741, 'price' => 250000, 'bedrooms' => 3, 'bathrooms' => 2, 'area_sqft' => 95,
        ...$attributes,
    ]);
}

/** A listing observed in the market, shared (team_id null) unless said otherwise. */
function b4Listing(array $attributes = []): Listing
{
    return Listing::query()->create([
        'team_id' => null, 'source_id' => Source::key('clarto')->id, 'procedencia' => Provenance::Observado, 'obtenido_en' => now(),
        'licencia' => 'propia', 'operacion' => 'venta', 'tipologia' => 'piso', 'precio' => 240000, 'superficie_construida' => 90,
        'superficie_construida_origen' => 'anuncio', 'dormitorios' => 3, 'municipio_ine' => '46250', 'codigo_postal' => '46006',
        'lat' => 39.4630, 'lng' => -0.3745, 'publicado_en' => now()->subMonth()->toDateString(), ...$attributes,
    ]);
}
