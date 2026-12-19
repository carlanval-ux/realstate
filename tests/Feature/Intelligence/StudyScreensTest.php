<?php

use App\Filament\Intelligence\ComparablesPage;
use App\Filament\Intelligence\IntelligenceSection;
use App\Filament\Intelligence\StudyReport;
use App\Filament\Intelligence\StudyResource;
use App\Filament\Intelligence\StudyResource\Pages\CreateStudy;
use App\Filament\Intelligence\StudyResource\Pages\EditStudy;
use App\Filament\Intelligence\StudyResource\Pages\ListStudies;
use App\Filament\Intelligence\StudyResource\RelationManagers\ComparablesRelationManager;
use App\Intelligence\Analytics\Valuation\ComparablesValuation;
use App\Intelligence\Data\Models\Listing;
use App\Intelligence\Data\Models\Study;
use App\Intelligence\Data\Models\Transaction;
use App\Intelligence\History\ValuationLinks;
use App\Intelligence\IntelligenceAccess;
use App\Intelligence\Studies\ManualComparables;
use App\Intelligence\Studies\StudyFlow;
use App\Models\User;
use App\Support\PropertyDetails;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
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
            'superficie_tipo' => 'construida', 'tipologia' => 'piso', 'fuente_tipo' => 'otra', 'fuente' => 'Notaría de Gandia', 'evidencia' => 'notarial', 'codigo_postal' => '46730',
            'municipio_ine' => '46131', 'coordenadas' => '38.9680, -0.1810'])
        ->assertHasNoActionErrors();

    $closing = Transaction::query()->where('team_id', $this->team->id)->firstOrFail();
    expect((float) $closing->precio)->toBe(205000.0)
        ->and($closing->evidencia)->toBe('notarial')
        ->and((float) $closing->lat)->toBe(38.968)
        ->and($closing->atributos['fuente'])->toBe('Notaría de Gandia')
        ->and($closing->atributos['consultado_en'])->toBe(now()->toDateString());
});

it('keeps the source, day and place for the next one with «Guardar y añadir otro»', function () {
    $this->actingAs($this->sales);

    Livewire::test(ComparablesPage::class)
        ->mountAction('nueva_oferta')
        ->fillForm(['operacion' => 'venta', 'precio' => 240000, 'superficie' => 85, 'tipologia' => 'piso', 'fuente_tipo' => 'lystos',
            'consultado_en' => now()->subDay()->toDateString(), 'codigo_postal' => '46006', 'municipio_ine' => '46250', 'barrio' => 'Russafa'])
        ->callMountedAction(['otro' => true])
        ->assertHasNoFormErrors()
        ->assertActionMounted('nueva_oferta')
        ->assertActionDataSet(['fuente_tipo' => 'lystos', 'barrio' => 'Russafa', 'precio' => null, 'superficie' => null]);

    $offer = Listing::query()->where('team_id', $this->team->id)->sole();
    expect($offer->atributos['fuente'])->toBe('Lystos (consulta manual)')
        ->and($offer->atributos['fuente_tipo'])->toBe('lystos')
        ->and($offer->atributos['consultado_en'])->toBe(now()->subDay()->toDateString())
        ->and($offer->obtenido_en->toDateString())->toBe(now()->subDay()->toDateString());
});

it('asks for the link of a portal and a detail for «Otra»', function () {
    expect(fn () => ManualComparables::create(b4Offer(['fuente_tipo' => 'portal', 'fuente' => 'Idealista', 'enlace' => null]), $this->team->id, $this->sales))
        ->toThrow(DomainException::class, 'enlace del anuncio')
        ->and(fn () => ManualComparables::create(b4Offer(['fuente_tipo' => 'otra', 'fuente' => '']), $this->team->id, $this->sales))->toThrow(DomainException::class)
        ->and(fn () => ManualComparables::create(b4Offer(['enlace' => 'javascript:alert(1)']), $this->team->id, $this->sales))->toThrow(DomainException::class)
        ->and(fn () => ManualComparables::create(b4Offer(['consultado_en' => now()->addDay()->toDateString()]), $this->team->id, $this->sales))->toThrow(DomainException::class);

    $offer = ManualComparables::create(b4Offer(['fuente_tipo' => 'portal', 'fuente' => 'Idealista']), $this->team->id, $this->sales);
    expect($offer->atributos['fuente'])->toBe('Portal (enlace) · Idealista');
});

it('warns that a Lystos comparable is for internal use only', function () {
    expect(ManualComparables::internalOnly(['fuente_tipo' => 'lystos']))->toBeTrue()
        ->and(ManualComparables::internalOnly(['fuente_tipo' => 'otra', 'fuente' => 'Consulta en LYSTOS']))->toBeTrue()
        ->and(ManualComparables::internalOnly(['fuente_tipo' => 'portal', 'fuente' => 'Idealista']))->toBeFalse();
    config(['inteligencia.documentos.procedencias_no_cliente' => []]);
    expect(ManualComparables::internalOnly(['fuente_tipo' => 'lystos']))->toBeFalse();
    config(['inteligencia.documentos.procedencias_no_cliente' => ['lystos']]);
    $this->actingAs($this->sales);

    Livewire::test(ComparablesPage::class)->mountAction('nueva_oferta')
        ->fillForm(['fuente_tipo' => 'portal'])->assertSchemaComponentExists('solo_interno', checkComponentUsing: fn ($c): bool => ! $c->isVisible())
        ->fillForm(['fuente_tipo' => 'lystos'])->assertSchemaComponentExists('solo_interno', checkComponentUsing: fn ($c): bool => $c->isVisible());
});

it('pastes several comparables at once, all or nothing', function () {
    $common = ['tipo' => 'oferta', 'operacion' => 'venta', 'tipologia' => 'piso', 'fuente_tipo' => 'lystos', 'consultado_en' => now()->toDateString(),
        'fecha' => now()->toDateString(), 'codigo_postal' => '46006', 'municipio_ine' => '46250'];
    $text = "Precio\tm²\tFecha\n245.000 €\t85\t12/12/2026\thttps://example.com/a\tCarrer de Sueca 20\tRussafa\n198000; 70,5; ; ; ; Ruzafa\n\n1.234,56|90|2026-12-01";

    expect(ManualComparables::paste("245000; 85\nmucho; 70", $common, $this->team->id, $this->sales))
        ->toMatchArray(['guardados' => 0])
        ->and(ManualComparables::paste("245000; 85\nmucho; 70", $common, $this->team->id, $this->sales)['errores'][0])->toContain('Línea 2')
        ->and(Listing::query()->where('team_id', $this->team->id)->count())->toBe(0);
    expect(fn () => ManualComparables::paste($text, $common, $this->other->id, $this->sales))->toThrow(AuthorizationException::class);

    $result = ManualComparables::paste($text, $common, $this->team->id, $this->sales);
    $rows = Listing::query()->where('team_id', $this->team->id)->orderBy('id')->get();
    expect($result['guardados'])->toBe(3)
        ->and($rows->pluck('precio')->map(fn ($p): float => (float) $p)->all())->toBe([245000.0, 198000.0, 1234.56])
        ->and((float) $rows[1]->superficie_construida)->toBe(70.5)
        ->and($rows[0]->publicado_en->toDateString())->toBe('2026-12-12')
        ->and($rows[1]->publicado_en->toDateString())->toBe(now()->toDateString())
        ->and($rows[0]->barrio)->toBe('Russafa')
        ->and($rows[0]->atributos['enlace'])->toBe('https://example.com/a')
        ->and($rows[2]->atributos['fuente'])->toBe('Lystos (consulta manual)');
});

it('pastes rows from «Pegar varios» and names the wrong lines', function () {
    $this->actingAs($this->sales);
    $common = ['tipo' => 'oferta', 'operacion' => 'venta', 'tipologia' => 'piso', 'fuente_tipo' => 'lystos', 'consultado_en' => now()->toDateString(),
        'superficie_tipo' => 'construida', 'codigo_postal' => '46006'];

    Livewire::test(ComparablesPage::class)
        ->callAction('pegar', data: $common + ['filas' => "245000; 85\nmucho; 70"])
        ->assertNotified('No se ha guardado nada: corrige estas líneas')
        ->assertActionMounted('pegar');
    expect(Listing::query()->where('team_id', $this->team->id)->count())->toBe(0);

    Livewire::test(ComparablesPage::class)
        ->callAction('pegar', data: $common + ['filas' => "245000; 85\n198000; 70"])
        ->assertNotified('2 comparables guardados.');

    expect(Listing::query()->where('team_id', $this->team->id)->count())->toBe(2);
});

it('reads Spanish numbers and dates from a pasted row', function () {
    expect(ManualComparables::number('245.000 €'))->toBe(245000.0)
        ->and(ManualComparables::number('85,5 m²'))->toBe(85.5)
        ->and(ManualComparables::number('85.5'))->toBe(85.5)
        ->and(ManualComparables::number('1.234.567,8'))->toBe(1234567.8)
        ->and(ManualComparables::number('—'))->toBeNull()
        ->and(ManualComparables::date('19/12/2026'))->toBe('2026-12-19')
        ->and(ManualComparables::date('01-02-26'))->toBe('2026-02-01')
        ->and(ManualComparables::date('2026-12-01'))->toBe('2026-12-01')
        ->and(ManualComparables::date('31/02/2026'))->toBeNull()
        ->and(ManualComparables::date(now()->addDays(2)->format('d/m/Y')))->toBeNull();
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

it('values with block 3: decides the comparables, flags the one to review and keeps the validated value', function () {
    $near = [b4Listing(), b4Listing(['lat' => 39.4620, 'lng' => -0.3735, 'precio' => 252000]), b4Listing(['lat' => 39.4633, 'lng' => -0.3750, 'precio' => 375000])];
    $study = StudyFlow::start('valoracion', $this->team->id, $this->sales, $this->property);
    StudyFlow::calculate($study, $this->sales);
    $study->refresh();
    $valuation = $study->resultado['valoracion'];
    $far = collect($valuation['comparables'])->firstWhere('id', 'listing:'.$near[2]->id);

    expect($study->estado)->toBe('para_revisar')
        ->and($valuation['estado'])->toBe('calculado')
        ->and($valuation['resultado']['valor_redondeado'])->toBeGreaterThan(0)
        ->and($far['revisar'])->toContain('se aleja')
        ->and(collect($valuation['avisos'])->contains(fn (string $w): bool => str_starts_with($w, 'Muestra pequeña')))->toBeTrue()
        ->and($study->items()->whereNull('puntuacion')->count())->toBe(0)
        ->and($study->resultado['indicadores']['oferta_muestras']['valor'])->toBe(3)
        ->and($study->metodologia_version)->toBe(ComparablesValuation::VERSION);

    Livewire::test(EditStudy::class, ['record' => $study->getRouteKey()])
        ->assertSee('Valoración por comparables')->assertSee('Revisa antes de validar')->assertSee('Muestra pequeña')
        ->assertSee('Revisa oferta '.$near[2]->id)->assertSee('Indicadores de mercado');
    Livewire::test(ComparablesRelationManager::class, ['ownerRecord' => $study, 'pageClass' => EditStudy::class])
        ->assertSee('se aleja');

    // An exclusion by hand reaches the engine as a manual decision with its reason.
    StudyFlow::toggleComparable($study->items()->where('listing_id', $near[2]->id)->first(), $this->analyst, false, 'Áticos de lujo');
    StudyFlow::calculate($study->fresh(), $this->sales);
    expect(collect($study->fresh()->resultado['valoracion']['comparables'])->firstWhere('id', 'listing:'.$near[2]->id))
        ->toMatchArray(['incluido' => false, 'codigo' => 'exclusion_manual'])
        ->and($study->fresh()->estado)->toBe('datos_insuficientes');

    StudyFlow::toggleComparable($study->items()->where('listing_id', $near[2]->id)->first(), $this->analyst, true);
    StudyFlow::calculate($study->fresh(), $this->sales);
    StudyFlow::validate($study->fresh(), $this->analyst);
    $study->refresh();
    expect($study->resultado['valor'])->toBe($study->resultado['valoracion']['resultado']['valor_redondeado'])
        ->and(ValuationLinks::deviations($this->team->id))->toBeArray();
});

it('imports the file of an MVI consultation from «Importar MVI»', function () {
    Storage::fake('local');
    $csv = "Fecha inscripción;Dirección;Municipio;CP;Superficie construida;Precio\n"
        ."14/05/2026;Calle Sintética 4;Sagunto;46520;90;185.000\n2026-03-02;Avenida Prueba 12;Sagunto;46520;100;210.000\n31/02/2026;Calle Falsa 1;Sagunto;46520;80;150.000\n";

    Livewire::test(ComparablesPage::class)
        ->callAction('importar_mvi', data: ['fichero' => UploadedFile::fake()->createWithContent('mvi.csv', $csv), 'consultado_en' => now()->toDateString()])
        ->assertHasNoActionErrors()
        ->assertNotified('MVI: 2 cierres importados, 0 repetidos y 1 filas rechazadas.')
        ->assertSet('vista', 'cierre')
        ->assertCanSeeTableRecords(Transaction::query()->where('team_id', $this->team->id)->get());

    expect(Transaction::query()->where('team_id', $this->team->id)->where('evidencia', 'registral')->count())->toBe(2)
        ->and(Storage::disk('local')->files('inteligencia/mvi/subidas'))->toBe([]);
});
