<?php

use App\Intelligence\Data\Contracts\Provenance;
use App\Intelligence\Data\Dedup\PropertyLinks;
use App\Intelligence\Data\Models\Listing;
use App\Intelligence\Data\Models\Source;
use App\Intelligence\Data\Models\Study;
use App\Intelligence\Data\Models\Transaction;
use App\Intelligence\IntelligenceAccess;
use App\Intelligence\Studies\StudyFlow;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Liberu\Foundation\Organizations\Models\Team;

require_once __DIR__.'/../StudyHelpers.php';

/* Duplicados entre fuentes (#205) y pares oferta-cierre (#206), con datos SINTÉTICOS. */

const DUP_RC = '9999901YJ2799N0001ZZ';

beforeEach(function () {
    $this->team = Team::factory()->create(['user_id' => User::factory()->create()->id]);
    $this->other = Team::factory()->create(['user_id' => User::factory()->create()->id]);
    $this->sales = b4Role(User::factory()->create(['current_team_id' => $this->team->id]), $this->team, 'staff');
    b4Role($this->sales, $this->team, IntelligenceAccess::ANALYST);
    $this->plain = User::factory()->create(['current_team_id' => $this->team->id]);   // no role: no «inteligencia.*»
    (require database_path('migrations/2027_02_01_000002_add_clarto_intelligence_permissions.php'))->up();
    $region = DB::table('real_estate_regions')->insertGetId(['name' => 'Región sintética', 'slug' => 'region-sintetica-'.Str::random(6), 'created_at' => now(), 'updated_at' => now()]);
    $city = DB::table('real_estate_cities')->insertGetId(['region_id' => $region, 'name' => 'València', 'slug' => 'valencia-sintetica-'.Str::random(6), 'ine_code' => '46250', 'created_at' => now(), 'updated_at' => now()]);
    $this->property = b4Property($this->team, $this->sales, ['city_id' => $city]);
    $this->actingAs($this->sales);
    foreach ([[39.4620, -0.3735, 252000, 90], [39.4633, -0.3750, 261000, 92], [39.4624, -0.3744, 247000, 88], [39.4629, -0.3738, 258000, 94]] as [$lat, $lng, $price, $m2]) {
        b4Listing(['lat' => $lat, 'lng' => $lng, 'precio' => $price, 'superficie_construida' => $m2]);
    }
});

function dupClosing(array $attributes = []): Transaction
{
    return Transaction::query()->create([
        'team_id' => null, 'source_id' => Source::key('clarto')->id, 'origen' => 'clarto', 'evidencia' => 'escritura', 'procedencia' => Provenance::Observado,
        'obtenido_en' => now(), 'licencia' => 'propia', 'operacion' => 'venta', 'tipologia' => 'piso', 'precio' => 240000, 'fecha_cierre' => now()->subDays(20)->toDateString(),
        'superficie_construida' => 90, 'superficie_construida_origen' => 'escritura', 'municipio_ine' => '46250', 'codigo_postal' => '46006',
        'lat' => 39.4626, 'lng' => -0.3742, ...$attributes,
    ]);
}

function dupStudy(string $type, Team $team, User $user, mixed $property = null): Study
{
    $study = $type === 'mercado'
        ? StudyFlow::start('mercado', $team->id, $user, null, ['ambito' => 'municipio', 'municipio_ine' => '46250', 'municipio' => 'València', 'tipologia' => 'piso'])
        : StudyFlow::start('valoracion', $team->id, $user, $property);
    StudyFlow::calculate($study, $user);

    return $study->refresh();
}

it('une sin borrar el mismo piso llegado por dos vías y la valoración lo cuenta una vez, con el motivo', function () {
    $portal = b4Listing(['referencia_catastral' => DUP_RC, 'precio' => 250000, 'lat' => 39.4627, 'lng' => -0.3741]);
    $manual = b4Listing(['team_id' => $this->team->id, 'referencia_catastral' => DUP_RC, 'precio' => 251000, 'lat' => 39.4627, 'lng' => -0.3741,
        'atributos' => ['alta' => 'manual', 'fuente' => 'Agencia sintética']]);

    $study = dupStudy('valoracion', $this->team, $this->sales, $this->property);
    $item = $study->items()->where('listing_id', $portal->id)->sole();
    $link = PropertyLinks::linksOf($this->team->id, 'listing:'.$portal->id)->sole();

    expect($link->estado)->toBe(PropertyLinks::JOINED)->and($link->origen)->toBe(PropertyLinks::AUTOMATIC)
        ->and(collect($link->criterios)->pluck('criterio'))->toContain('referencia_catastral')
        ->and($item->incluido)->toBeFalse()->and($item->motivo)->toStartWith('Mismo inmueble que listing:'.$manual->id.' (comparable manual (Agencia sintética); unión automática')
        ->and($study->items()->where('listing_id', $manual->id)->sole()->incluido)->toBeTrue()
        ->and(collect($study->resultado['valoracion']['comparables'])->pluck('id'))->not->toContain('listing:'.$portal->id)
        ->and(Listing::query()->whereKey([$portal->id, $manual->id])->count())->toBe(2)
        ->and($study->resultado['comparables']['duplicados'])->toBe(1);
});

it('un posible duplicado no se une solo; el comercial lo une, lo separa y la búsqueda automática respeta su decisión', function () {
    $a = b4Listing(['direccion' => 'Carrer de Sueca, 14', 'precio' => 230000, 'lat' => 39.4611, 'lng' => -0.3711]);
    $b = b4Listing(['direccion' => 'C/ Sueca 14', 'precio' => 231000, 'lat' => 39.4611, 'lng' => -0.3711]);
    $keys = ['listing:'.$a->id, 'listing:'.$b->id];

    PropertyLinks::refresh($this->team->id);
    expect(PropertyLinks::linksOf($this->team->id, $keys[0])->sole()->estado)->toBe(PropertyLinks::POSSIBLE)
        ->and(PropertyLinks::duplicatesAmong($this->team->id, $keys))->toBe([]);

    PropertyLinks::join($this->team->id, $keys[0], $keys[1], $this->sales, 'Mismo anuncio en dos portales');
    expect(PropertyLinks::duplicatesAmong($this->team->id, $keys))->toHaveKey($keys[1])
        ->and(PropertyLinks::duplicatesAmong($this->team->id, $keys)[$keys[1]]['motivo'])->toContain('unido a mano');

    PropertyLinks::separate($this->team->id, $keys[0], $keys[1], $this->sales, 'Son dos pisos del mismo rellano');
    PropertyLinks::refresh($this->team->id);
    $link = PropertyLinks::linksOf($this->team->id, $keys[0])->sole();

    expect($link->estado)->toBe(PropertyLinks::SEPARATED)->and($link->user_id)->toBe($this->sales->id)->and($link->motivo)->toBe('Son dos pisos del mismo rellano')
        ->and(PropertyLinks::duplicatesAmong($this->team->id, $keys))->toBe([]);
});

it('cada empresa ve solo sus uniones y sin permiso de comparables no se une ni se separa nada', function () {
    $a = b4Listing(['referencia_catastral' => DUP_RC]);
    $b = b4Listing(['referencia_catastral' => DUP_RC, 'precio' => 241000]);
    PropertyLinks::refresh($this->team->id);
    $keys = ['listing:'.$a->id, 'listing:'.$b->id];

    expect(PropertyLinks::duplicatesAmong($this->team->id, $keys))->toHaveCount(1)
        ->and(PropertyLinks::linksOf($this->other->id, $keys[0]))->toBeEmpty()
        ->and(PropertyLinks::duplicatesAmong($this->other->id, $keys))->toBe([])
        ->and(fn () => PropertyLinks::separate($this->team->id, $keys[0], $keys[1], $this->plain))->toThrow(AuthorizationException::class);
});

it('no une por error: referencias catastrales distintas, otra planta o dos ventas separadas por meses', function () {
    b4Listing(['referencia_catastral' => DUP_RC]);
    b4Listing(['referencia_catastral' => '9999901YJ2799N0002ZZ']);
    b4Listing(['direccion' => 'Carrer de Sueca, 20', 'planta' => '1', 'lat' => 39.4650, 'lng' => -0.3760]);
    b4Listing(['direccion' => 'Carrer de Sueca, 20', 'planta' => '2', 'lat' => 39.4650, 'lng' => -0.3760]);
    dupClosing(['referencia_catastral' => '9999901YJ2799N0003ZZ', 'fecha_cierre' => now()->subDays(20)->toDateString()]);
    dupClosing(['referencia_catastral' => '9999901YJ2799N0003ZZ', 'fecha_cierre' => now()->subDays(400)->toDateString()]);

    PropertyLinks::refresh($this->team->id);

    expect(DB::table('clarto_ii_duplicates')->where('estado', PropertyLinks::JOINED)->count())->toBe(0);
});

it('un anuncio y el cierre de su venta: la valoración cuenta el cierre; el estudio de mercado, los dos, y los empareja', function () {
    $offer = b4Listing(['referencia_catastral' => DUP_RC, 'precio' => 260000, 'publicado_en' => now()->subDays(120)->toDateString(), 'lat' => 39.4627, 'lng' => -0.3741]);
    $sale = dupClosing(['referencia_catastral' => DUP_RC, 'precio' => 247000, 'lat' => 39.4627, 'lng' => -0.3741]);

    $valuation = dupStudy('valoracion', $this->team, $this->sales, $this->property);
    $market = dupStudy('mercado', $this->team, $this->sales);
    $sheets = $market->resultado['indicadores'];

    expect($valuation->items()->where('listing_id', $offer->id)->sole()->motivo)->toStartWith('Vendido: cuenta su cierre transaction:'.$sale->id)
        ->and($market->items()->where('listing_id', $offer->id)->sole()->incluido)->toBeTrue()
        ->and($market->items()->where('transaction_id', $sale->id)->sole()->incluido)->toBeTrue()
        ->and($sheets['diferencia_oferta_cierre']['estado'])->toBe('no_calculable')
        ->and($sheets['diferencia_oferta_cierre']['motivo'])->toBe('Muestra insuficiente: 1 pares oferta-cierre de 5 necesarios')
        ->and($sheets['tiempo_comercializacion']['motivo'])->toBe('Muestra insuficiente: 1 ventas con fecha de publicación de 5 necesarios');
});

it('el anuncio de Lystos nunca forma pareja con un cierre (no llegaría a un documento de cliente)', function () {
    b4Listing(['referencia_catastral' => DUP_RC, 'precio' => 260000, 'atributos' => ['alta' => 'manual', 'fuente' => 'Lystos'], 'lat' => 39.4627, 'lng' => -0.3741]);
    dupClosing(['referencia_catastral' => DUP_RC, 'precio' => 247000, 'lat' => 39.4627, 'lng' => -0.3741]);

    $sheets = dupStudy('mercado', $this->team, $this->sales)->resultado['indicadores'];

    expect($sheets['diferencia_oferta_cierre']['estado'])->toBe('no_calculable')
        ->and($sheets['diferencia_oferta_cierre']['motivo'])->toBe('Ningún cierre de la zona tiene el precio anunciado del mismo inmueble');
});

it('un registro que ya no existe deja de estar unido', function () {
    $a = b4Listing(['referencia_catastral' => DUP_RC]);
    b4Listing(['referencia_catastral' => DUP_RC, 'precio' => 241000]);
    PropertyLinks::refresh($this->team->id);
    $a->delete();
    PropertyLinks::refresh($this->team->id);

    expect(DB::table('clarto_ii_duplicates')->count())->toBe(0);
});
