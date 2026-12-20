<?php

use App\Intelligence\Data\Models\Listing;
use App\Intelligence\Data\Models\Study;
use App\Intelligence\IntelligenceAccess;
use App\Intelligence\Studies\StudyFlow;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Liberu\Foundation\Organizations\Models\Team;

require_once __DIR__.'/StudyHelpers.php';

/** A provenance not allowed for clients (Lystos) never counts in the valuation figure (synthetic data). */
beforeEach(function () {
    $this->team = Team::factory()->create(['user_id' => User::factory()->create()->id]);
    $this->sales = b4Role(User::factory()->create(['current_team_id' => $this->team->id]), $this->team, 'staff');
    b4Role($this->sales, $this->team, IntelligenceAccess::ANALYST);
    (require database_path('migrations/2027_02_01_000002_add_clarto_intelligence_permissions.php'))->up();
    $region = DB::table('real_estate_regions')->insertGetId(['name' => 'Región sintética', 'slug' => 'region-sintetica-'.Str::random(6), 'created_at' => now(), 'updated_at' => now()]);
    $city = DB::table('real_estate_cities')->insertGetId(['region_id' => $region, 'name' => 'València', 'slug' => 'valencia-sintetica-'.Str::random(6), 'ine_code' => '46250', 'created_at' => now(), 'updated_at' => now()]);
    $this->property = b4Property($this->team, $this->sales, ['city_id' => $city]);
    $this->actingAs($this->sales);
    $this->lystos = b4Listing(['precio' => 258000, 'atributos' => ['alta' => 'manual', 'fuente' => 'Lystos']]);   // a little dearer (not an outlier): it moves the figure
    foreach ([[39.4620, -0.3735, 252000, 90], [39.4633, -0.3750, 261000, 92], [39.4624, -0.3744, 247000, 88], [39.4629, -0.3738, 258000, 94]] as [$lat, $lng, $price, $m2]) {
        b4Listing(['lat' => $lat, 'lng' => $lng, 'precio' => $price, 'superficie_construida' => $m2]);
    }
});

/** @return array{study: Study, valuation: array<string, mixed>} */
function restrictedValuation(Team $team, User $user, mixed $property): array
{
    $study = StudyFlow::start('valoracion', $team->id, $user, $property);
    StudyFlow::calculate($study, $user);
    $study->refresh();

    return ['study' => $study, 'valuation' => $study->resultado['valoracion']];
}

it('values with the 4 other offers and keeps the Lystos one in the table, excluded with the reason', function () {
    ['study' => $study, 'valuation' => $valuation] = restrictedValuation($this->team, $this->sales, $this->property);
    $item = $study->items()->where('listing_id', $this->lystos->id)->sole();

    expect($study->resultado['comparables'])->toMatchArray(['ofertas' => 5, 'incluidos' => 4])
        ->and(collect($valuation['comparables'])->pluck('id'))->not->toContain('listing:'.$this->lystos->id)
        ->and($item->incluido)->toBeFalse()
        ->and($item->motivo)->toBe('Uso interno: Lystos no autoriza aún su uso en valoraciones para clientes')
        ->and($study->items()->where('incluido', true)->count())->toBe(4);
});

it('counts the 5 again once the setting is emptied', function () {
    $without = restrictedValuation($this->team, $this->sales, $this->property)['valuation'];
    config(['inteligencia.documentos.procedencias_no_cliente' => []]);
    ['study' => $study, 'valuation' => $with] = restrictedValuation($this->team, $this->sales, $this->property);

    expect($study->resultado['comparables']['incluidos'])->toBe(5)
        ->and(collect($with['comparables'])->pluck('id'))->toContain('listing:'.$this->lystos->id)
        ->and($with['resultado']['valor_redondeado'])->toBeGreaterThan($without['resultado']['valor_redondeado']);
});

it('falls back to the usual short-sample warning when leaving Lystos out leaves too few comparables', function () {
    Listing::query()->whereKeyNot($this->lystos->id)->limit(2)->get()->each->delete();   // 2 others + Lystos: below the minimum without it
    ['study' => $study] = restrictedValuation($this->team, $this->sales, $this->property);

    expect($study->estado)->toBe('datos_insuficientes')
        ->and(collect($study->faltas)->pluck('source'))->toContain('muestra');
});

it('refuses to include the Lystos comparable by hand in a valuation (the next calculation would drop it again)', function () {
    ['study' => $study] = restrictedValuation($this->team, $this->sales, $this->property);
    $item = $study->items()->where('listing_id', $this->lystos->id)->sole();

    expect(fn () => StudyFlow::toggleComparable($item, $this->sales, true))
        ->toThrow(DomainException::class, 'Uso interno: Lystos no autoriza aún su uso en valoraciones para clientes')
        ->and($item->fresh()->incluido)->toBeFalse();
});
