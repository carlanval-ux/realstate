<?php

use App\Filament\Intelligence\ComparablesPage;
use App\Filament\Intelligence\IntelligenceSection;
use App\Filament\Intelligence\StudyReport;
use App\Filament\Intelligence\StudyResource;
use App\Filament\Intelligence\StudyResource\Pages\CreateStudy;
use App\Filament\Intelligence\StudyResource\Pages\EditStudy;
use App\Filament\Intelligence\StudyResource\Pages\ListStudies;
use App\Intelligence\Data\Models\Listing;
use App\Intelligence\Data\Models\Study;
use App\Intelligence\Data\Models\Transaction;
use App\Intelligence\IntelligenceAccess;
use App\Intelligence\Studies\ManualComparables;
use App\Intelligence\Studies\StudyFlow;
use App\Models\User;
use App\Support\PropertyDetails;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Liberu\Foundation\Organizations\Models\Team;
use Livewire\Livewire;

require_once __DIR__.'/StudyHelpers.php';

/** Block 4 screens (#188, #191, #192, #193): studies, the study screen, manual comparables and the file's section. */
beforeEach(function () {
    $this->team = Team::factory()->create(['user_id' => User::factory()->create()->id]);
    $this->other = Team::factory()->create(['user_id' => User::factory()->create()->id]);
    $this->sales = b4Role(User::factory()->create(['current_team_id' => $this->team->id]), $this->team, 'staff');
    $this->analyst = b4Role(User::factory()->create(['current_team_id' => $this->team->id]), $this->team, IntelligenceAccess::ANALYST);
    $this->outsider = b4Role(User::factory()->create(['current_team_id' => $this->other->id]), $this->other, IntelligenceAccess::ANALYST);
    (require database_path('migrations/2027_02_01_000002_add_clarto_intelligence_permissions.php'))->up();
    $this->property = b4Property($this->team, $this->sales);
    $this->actingAs($this->sales);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setTenant($this->team);
});

/** The quick form of «Añadir oferta». */
function b4Offer(array $data = []): array
{
    return ['tipo' => 'oferta', 'operacion' => 'venta', 'precio' => 239000, 'superficie' => 88, 'superficie_tipo' => 'construida', 'fecha' => now()->subDays(3)->toDateString(),
        'tipologia' => 'piso', 'fuente' => 'Idealista', 'enlace' => 'https://www.idealista.com/inmueble/1/', 'codigo_postal' => '46006', 'municipio_ine' => '46250',
        'barrio' => 'Russafa', 'coordenadas' => '39.4629, -0.3742', 'planta' => '3', 'dormitorios' => 3, 'ascensor' => 'si', ...$data];
}

it('adds an offer and a closing by hand, observed, of the team, warning of a duplicate', function () {
    $offer = ManualComparables::create(b4Offer(), $this->team->id, $this->sales);
    expect($offer)->toBeInstanceOf(Listing::class)
        ->and($offer->team_id)->toBe($this->team->id)
        ->and($offer->procedencia->value)->toBe('observado')
        ->and($offer->source->clave)->toBe('clarto')
        ->and($offer->superficie_construida_origen)->toBe('anuncio')
        ->and((float) $offer->lat)->toBe(39.4629)
        ->and($offer->atributos)->toMatchArray(['alta' => 'manual', 'fuente' => 'Idealista', 'user_id' => $this->sales->id]);

    $closing = ManualComparables::create(b4Offer(['tipo' => 'cierre', 'evidencia' => 'escritura', 'superficie' => 74, 'superficie_tipo' => 'util', 'coordenadas' => null]),
        $this->team->id, $this->sales);
    expect($closing)->toBeInstanceOf(Transaction::class)
        ->and($closing->origen)->toBe('clarto')
        ->and($closing->superficie_util_origen)->toBe('escritura')
        ->and($closing->atributos['barrio'])->toBe('Russafa');

    // A withdrawn listing is not a sale: a closing needs its proof; the minimum is price, surface, date and source.
    expect(fn () => ManualComparables::create(b4Offer(['tipo' => 'cierre', 'evidencia' => 'anuncio_retirado']), $this->team->id, $this->sales))->toThrow(DomainException::class)
        ->and(fn () => ManualComparables::create(b4Offer(['fuente' => '']), $this->team->id, $this->sales))->toThrow(DomainException::class)
        ->and(fn () => ManualComparables::create(b4Offer(), $this->other->id, $this->sales))->toThrow(AuthorizationException::class);

    // Same spot (≈ 11 m), similar surface, same floor: a possible duplicate. Other floor or another team's: no.
    expect(ManualComparables::duplicates(b4Offer(['coordenadas' => '39.4630, -0.3742', 'superficie' => 90]), $this->team->id)->pluck('id')->all())->toBe([$offer->id])
        ->and(ManualComparables::duplicates(b4Offer(['coordenadas' => '39.4630, -0.3742', 'planta' => '5']), $this->team->id))->toHaveCount(0)
        ->and(ManualComparables::duplicates(b4Offer(['coordenadas' => '39.4630, -0.3742']), $this->other->id))->toHaveCount(0);

    // Deleted only by its author or a validator, and only while no study uses it.
    expect(ManualComparables::canDelete($offer, $this->outsider))->toBeFalse()
        ->and(ManualComparables::canDelete($offer, $this->sales))->toBeTrue();
    $study = StudyFlow::start('mercado', $this->team->id, $this->sales, $this->property);
    $study->items()->create(['listing_id' => $offer->id, 'incluido' => true]);
    expect(ManualComparables::canDelete($offer, $this->sales))->toBeFalse();
});

it('feeds the manual comparables into the team\'s studies and keeps them from other teams', function () {
    foreach ([['coordenadas' => '39.4629, -0.3742'], ['coordenadas' => '39.4620, -0.3735', 'dormitorios' => null], ['coordenadas' => '39.4633, -0.3750', 'tipo' => 'cierre', 'evidencia' => 'notarial']] as $data) {
        ManualComparables::create(b4Offer($data), $this->team->id, $this->sales);
    }
    ManualComparables::create(b4Offer(), $this->other->id, $this->outsider);

    $study = StudyFlow::start('valoracion', $this->team->id, $this->sales, $this->property);
    StudyFlow::calculate($study, $this->sales);

    expect($study->fresh()->resultado['comparables'])->toBe(['ofertas' => 2, 'cierres' => 1, 'incluidos' => 3])
        ->and($study->fresh()->estado)->toBe('para_revisar');
});

it('shows the studies, opens one and calculates it from its screen', function () {
    $this->actingAs($this->sales);
    $study = StudyFlow::start('mercado', $this->team->id, $this->sales, $this->property);
    $foreign = StudyFlow::start('mercado', $this->other->id, $this->outsider);

    Livewire::test(ListStudies::class)->assertOk()->assertCanSeeTableRecords([$study])->assertCanNotSeeTableRecords([$foreign]);

    Livewire::test(EditStudy::class, ['record' => $study->getRouteKey()])
        ->assertOk()
        ->assertSee('Estudio de mercado')
        ->assertSee('Carrer de Sueca, 12')            // the address the file gave
        ->assertSee('Guardar y calcular')
        ->assertActionVisible('calcular')
        ->assertActionHidden('validar')
        ->callAction('calcular')
        ->assertRedirect(StudyResource::getUrl('edit', ['record' => $study]));

    expect($study->fresh()->estado)->toBe('datos_insuficientes');     // no comparables yet: says so, no figures invented
    expect(StudyResource::canView($foreign))->toBeFalse();
});

it('creates a study from scratch with its market, and saves changes through the flow', function () {
    $this->actingAs($this->sales);

    Livewire::test(CreateStudy::class)
        ->fillForm(['tipo' => 'mercado', 'titulo' => 'Pisos en Gandia', 'definicion' => ['operacion' => 'venta', 'tipologia' => 'piso', 'ambito' => 'municipio', 'municipio_ine' => '46131']])
        ->call('create')
        ->assertHasNoFormErrors();

    $study = Study::query()->where('titulo', 'Pisos en Gandia')->firstOrFail();
    expect($study->definicion['municipio_ine'])->toBe('46131')
        ->and($study->created_by)->toBe($this->sales->id);

    Livewire::test(EditStudy::class, ['record' => $study->getRouteKey()])
        ->fillForm(['definicion.ambito' => 'codigo_postal', 'definicion.codigo_postal' => '46730'])
        ->call('save')
        ->assertHasNoFormErrors();
    expect($study->fresh()->definicion['ambito'])->toBe('codigo_postal')
        ->and($study->fresh()->definicion['municipio_ine'])->toBe('46131');
});

it('shows a validated study read-only, with «Nueva versión» instead of saving', function () {
    $this->actingAs($this->analyst);
    $study = StudyFlow::start('mercado', $this->team->id, $this->analyst, $this->property);
    $study->forceFill(['estado' => 'para_revisar'])->save();

    Livewire::test(EditStudy::class, ['record' => $study->getRouteKey()])->assertActionVisible('validar')->callAction('validar');
    expect($study->fresh()->estado)->toBe('validado');
    expect((string) StudyReport::history($study->fresh()))->toContain('Validado')->toContain('Para revisar')->not->toContain('para_revisar');

    Livewire::test(EditStudy::class, ['record' => $study->getRouteKey()])
        ->assertActionHidden('calcular')
        ->assertActionVisible('nueva_version')
        ->assertFormFieldIsDisabled('definicion.ambito')
        ->callAction('nueva_version');
    expect(Study::query()->where('parent_id', $study->id)->value('version'))->toBe(2);
});

it('lists and adds manual comparables from «Inteligencia › Comparables»', function () {
    $this->actingAs($this->sales);
    $offer = ManualComparables::create(b4Offer(), $this->team->id, $this->sales);
    $foreign = ManualComparables::create(b4Offer(), $this->other->id, $this->outsider);

    Livewire::test(ComparablesPage::class)
        ->assertOk()
        ->assertCanSeeTableRecords([$offer])
        ->assertCanNotSeeTableRecords([$foreign])
        ->callAction('nueva_cierre', data: ['operacion' => 'venta', 'precio' => 205000, 'fecha' => now()->subMonth()->toDateString(), 'superficie' => 80,
            'superficie_tipo' => 'construida', 'tipologia' => 'piso', 'fuente' => 'Notaría de Gandia', 'evidencia' => 'notarial', 'codigo_postal' => '46730',
            'municipio_ine' => '46131', 'coordenadas' => '38.9680, -0.1810'])
        ->assertHasNoActionErrors();

    $closing = Transaction::query()->where('team_id', $this->team->id)->firstOrFail();
    expect((float) $closing->precio)->toBe(205000.0)
        ->and($closing->evidencia)->toBe('notarial')
        ->and((float) $closing->lat)->toBe(38.968);
});

it('offers «Valorar», «Estudio de mercado» and «Análisis de inversión» on the file only to the team', function () {
    $section = IntelligenceSection::section();
    expect(collect(IntelligenceSection::TYPES)->keys()->all())->toBe(['valoracion', 'mercado', 'inversion']);

    $this->actingAs($this->outsider);
    expect(IntelligenceAccess::menuVisible($this->outsider, $this->property->team_id))->toBeFalse();

    $this->actingAs($this->sales);
    expect(IntelligenceAccess::menuVisible($this->sales, $this->property->team_id))->toBeTrue();
    $study = StudyFlow::start('valoracion', $this->property->team_id, $this->sales, $this->property);
    expect(Study::query()->where('property_id', $this->property->id)->pluck('id')->all())->toBe([$study->id])
        ->and($section)->not->toBeNull();
});

it('keeps the internal details of the file out of the website and the AI writer', function () {
    $this->property->forceFill(['characteristics' => ['superficie_util_origen' => 'visita', 'ocupacion' => 'alquilado', 'vistas' => ['mar'], 'planta' => '3']])->save();
    $property = $this->property->fresh();

    $groups = collect(PropertyDetails::rows($property, 'es'))->pluck('grupo')->all();
    expect($groups)->not->toContain('inteligencia')
        ->and(PropertyDetails::facts($property))->not->toHaveKey('Ocupación')
        ->and(PropertyDetails::isPrivate('ocupacion'))->toBeTrue()
        ->and(PropertyDetails::isPrivate('planta'))->toBeFalse()
        ->and(PropertyDetails::value($property, 'ocupacion'))->toBe('alquilado')
        ->and(PropertyDetails::label('ocupacion', 'es'))->toBe('Ocupación')
        ->and(PropertyDetails::label('ocupacion', 'en'))->toBe('Occupancy')
        ->and(PropertyDetails::groupLabel('inteligencia', 'va'))->toBe('Dades per a valorar i invertir (intern)');
});

it('has every screen text in the four languages', function () {
    $flatten = function (array $a, string $prefix = '') use (&$flatten): array {
        $out = [];
        foreach ($a as $k => $v) {
            $out = is_array($v) ? [...$out, ...$flatten($v, $prefix.$k.'.')] : [...$out, $prefix.$k];
        }

        return $out;
    };
    $es = $flatten(require lang_path('es/inteligencia_pantallas.php'));
    foreach (['va', 'en', 'tr'] as $locale) {
        expect(array_values(array_diff($es, $flatten(require lang_path($locale.'/inteligencia_pantallas.php')))))->toBe([], $locale);
    }
});
