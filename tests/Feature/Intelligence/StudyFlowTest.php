<?php

use App\Intelligence\Analytics\Finance\Provenance;
use App\Intelligence\Analytics\Finance\Residential\ScenarioSet;
use App\Intelligence\Data\Models\Study;
use App\Intelligence\Data\Models\StudyItem;
use App\Intelligence\IntelligenceAccess;
use App\Intelligence\Studies\InvestmentInputs;
use App\Intelligence\Studies\StudyChange;
use App\Intelligence\Studies\StudyFlow;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Liberu\Foundation\Organizations\Models\Team;

require_once __DIR__.'/StudyHelpers.php';

/** Block 4 (#192, #193): starting a study from the file, its states, immutable versions, validation and history. */
beforeEach(function () {
    $this->team = Team::factory()->create(['user_id' => User::factory()->create()->id]);
    $this->other = Team::factory()->create(['user_id' => User::factory()->create()->id]);
    $this->sales = b4Role(User::factory()->create(), $this->team, 'staff');
    $this->analyst = b4Role(User::factory()->create(), $this->team, IntelligenceAccess::ANALYST);
    $this->outsider = b4Role(User::factory()->create(), $this->other, IntelligenceAccess::ANALYST);
    (require database_path('migrations/2027_02_01_000002_add_clarto_intelligence_permissions.php'))->up();
    $this->property = b4Property($this->team, $this->sales);
});

it('starts a valuation from the file with its data and its market around it', function () {
    $study = StudyFlow::start('valoracion', $this->team->id, $this->sales, $this->property);
    $definition = $study->definicion;

    expect($study->estado)->toBe('borrador')
        ->and($study->version)->toBe(1)
        ->and($study->property_id)->toBe($this->property->id)
        ->and($study->titulo)->toContain('Carrer de Sueca, 12')
        ->and($definition['operacion'])->toBe('venta')
        ->and($definition['tipologia'])->toBe('piso')
        ->and($definition['ambito'])->toBe('radio')
        ->and((float) $definition['zona']['lat'])->toBe(39.4627)
        ->and($definition['zona']['radio_m'])->toBe(500)
        ->and($definition['filtros']['dormitorios_min'])->toBe(2)
        ->and($definition['filtros']['dormitorios_max'])->toBe(4)
        ->and($definition['sujeto']['precio'])->toEqual(250000)
        ->and($definition['sujeto']['superficie_construida'])->toEqual(95)
        ->and($definition['sujeto']['superficie_construida_origen'])->toBe('ficha')
        ->and(StudyChange::query()->where('study_id', $study->id)->value('accion'))->toBe('creado');
});

it('lets only the team start a study, and only of its own properties', function () {
    expect(fn () => StudyFlow::start('mercado', $this->team->id, $this->outsider, $this->property))->toThrow(AuthorizationException::class)
        ->and(fn () => StudyFlow::start('mercado', $this->other->id, $this->outsider, $this->property))->toThrow(AuthorizationException::class)
        ->and(Study::query()->count())->toBe(0);
});

it('runs the whole flow: calculate, review comparables, validate, share and a new version', function () {
    $near = [b4Listing(), b4Listing(['lat' => 39.4620, 'lng' => -0.3735, 'precio' => 255000]), b4Listing(['lat' => 39.4633, 'lng' => -0.3750, 'precio' => 230000])];
    b4Listing(['lat' => 39.4800, 'lng' => -0.3500]);                        // 3 km away
    b4Listing(['tipologia' => 'local']);                                    // not a flat
    b4Listing(['team_id' => $this->other->id]);                             // another company's

    $study = StudyFlow::start('valoracion', $this->team->id, $this->sales, $this->property);
    StudyFlow::calculate($study, $this->sales);                             // queue is sync in tests
    $study->refresh();

    expect($study->estado)->toBe('para_revisar')
        ->and($study->resultado['comparables'])->toBe(['ofertas' => 3, 'cierres' => 0, 'incluidos' => 3])
        ->and($study->items()->pluck('listing_id')->sort()->values()->all())->toBe(collect($near)->pluck('id')->sort()->values()->all());

    // Only a validator (or the creator with «comparables») excludes, and always with a reason.
    $item = $study->items()->first();
    expect(fn () => StudyFlow::toggleComparable($item, $this->analyst, false, ''))->toThrow(DomainException::class);
    StudyFlow::toggleComparable($item, $this->analyst, false, 'Reformado de lujo, no comparable');
    expect($item->fresh()->incluido)->toBeFalse()
        ->and($study->fresh()->estado)->toBe('borrador');

    // Two left: not enough.
    StudyFlow::calculate($study->fresh(), $this->sales);
    expect($study->fresh()->estado)->toBe('datos_insuficientes');
    StudyFlow::toggleComparable($item->fresh(), $this->analyst, true);
    StudyFlow::calculate($study->fresh(), $this->sales);
    $study->refresh();
    expect($study->estado)->toBe('para_revisar');

    // A salesperson does not validate; an analyst does.
    expect(fn () => StudyFlow::validate($study, $this->sales))->toThrow(AuthorizationException::class);
    StudyFlow::validate($study, $this->analyst);
    $study->refresh();
    expect($study->estado)->toBe('validado')
        ->and($study->validado_por)->toBe($this->analyst->id)
        ->and($study->validado_en)->not->toBeNull();

    // Closed: nothing changes it, neither the flow nor a direct write.
    expect(fn () => StudyFlow::update($study, $this->sales, ['ambito' => 'municipio']))->toThrow(DomainException::class)
        ->and(fn () => $study->forceFill(['titulo' => 'Otro'])->save())->toThrow(DomainException::class)
        ->and(fn () => StudyItem::query()->where('study_id', $study->id)->first()->forceFill(['incluido' => false])->save())->toThrow(DomainException::class)
        ->and(fn () => StudyItem::query()->where('study_id', $study->id)->first()->delete())->toThrow(DomainException::class);

    StudyFlow::share($study->fresh(), $this->sales);
    expect($study->fresh()->estado)->toBe('compartido');

    // A new version copies definition and comparables as a draft; the old one stays as it was.
    $v2 = StudyFlow::newVersion($study->fresh(), $this->sales);
    expect($v2->version)->toBe(2)
        ->and($v2->estado)->toBe('borrador')
        ->and($v2->parent_id)->toBe($study->id)
        ->and($v2->resultado)->toBeNull()
        ->and($v2->items()->count())->toBe(3)
        ->and($study->fresh()->estado)->toBe('compartido')
        ->and(fn () => StudyFlow::newVersion($study->fresh(), $this->sales))->toThrow(DomainException::class);

    StudyFlow::update($v2, $this->sales, array_replace($v2->definicion, ['zona' => [...$v2->definicion['zona'], 'radio_m' => 800]]), 'Valoración v2');
    $changes = StudyChange::query()->where('study_id', $v2->id)->where('accion', 'campo')->pluck('campo')->all();
    expect($changes)->toContain('zona.radio_m')->toContain('titulo');

    // History: every state of v1 with who did it.
    $states = StudyChange::query()->where('study_id', $study->id)->where('accion', 'estado')->pluck('despues')->map(fn (array $v) => $v['v'] ?? $v['estado'])->all();
    expect($states)->toBe(['calculando', 'para_revisar', 'borrador', 'calculando', 'datos_insuficientes', 'borrador', 'calculando', 'para_revisar', 'validado', 'compartido'])
        ->and(StudyChange::query()->where('study_id', $study->id)->where('accion', 'comparable')->count())->toBe(2)
        ->and(fn () => StudyChange::query()->first()->forceFill(['campo' => 'x'])->save())->toThrow(LogicException::class);
});

it('keeps a person\'s choice of comparables when recalculating', function () {
    b4Listing();
    b4Listing(['lat' => 39.4621]);
    b4Listing(['lat' => 39.4622]);
    $excluded = b4Listing(['lat' => 39.4623]);
    $study = StudyFlow::start('mercado', $this->team->id, $this->analyst, $this->property);
    StudyFlow::calculate($study, $this->analyst);
    StudyFlow::toggleComparable($study->items()->where('listing_id', $excluded->id)->first(), $this->analyst, false, 'Duplicado de otro portal');
    StudyFlow::calculate($study->fresh(), $this->analyst);

    $item = $study->items()->where('listing_id', $excluded->id)->first();
    expect($item->incluido)->toBeFalse()
        ->and($item->motivo)->toBe('Duplicado de otro portal')
        ->and($study->fresh()->resultado['comparables']['incluidos'])->toBe(3);
});

it('refuses to calculate a market without its scope and to share a study not validated or simulated', function () {
    $study = StudyFlow::start('mercado', $this->team->id, $this->sales, null, ['ambito' => 'poligono', 'zona' => ['poligono' => [[39.46, -0.37]]]]);
    expect(fn () => StudyFlow::calculate($study, $this->sales))->toThrow(DomainException::class, 'al menos 3');

    expect(fn () => StudyFlow::share($study, $this->sales))->toThrow(DomainException::class);
    $study->forceFill(['estado' => 'para_revisar', 'simulado' => true])->save();
    StudyFlow::validate($study, $this->analyst);
    expect(fn () => StudyFlow::share($study->fresh(), $this->sales))->toThrow(DomainException::class, 'simulados');
});

it('analyses an investment with the financial engine, with provenance, scenarios, sensitivity and maximum price', function () {
    if (! InvestmentInputs::available()) {
        $this->markTestSkipped('Sin el motor financiero (bloque 1).');
    }
    $study = StudyFlow::start('inversion', $this->team->id, $this->sales, $this->property->forceFill(['price' => 180000]));
    expect($study->definicion['inversion']['entradas']['precio_compra']['valor'])->toBe('180000')
        ->and($study->definicion['inversion']['entradas']['precio_compra']['fuente'])->toBe('Ficha del inmueble');

    // Missing inputs: the user is told all of them at once, nothing is invented.
    StudyFlow::calculate($study, $this->sales);
    $study->refresh();
    expect($study->estado)->toBe('datos_insuficientes')
        ->and($study->faltas[0]['reason'])->toContain('Faltan')->toContain('«Notaría»')->toContain('«Gestoría»')->not->toContain('«Precio de compra»');

    $value = fn (string $v, string $p = 'hipotesis_usuario', ?string $s = null): array => ['valor' => $v, 'procedencia' => $p, 'fuente' => $s, 'fecha' => null];
    $inputs = [
        'precio_compra' => $value('180000', 'dato_verificado', 'Nota simple'), 'notaria' => $value('900'), 'registro' => $value('500'), 'gestoria' => $value('400'),
        'otros_gastos_compra' => $value('0'), 'reforma' => $value('15000'), 'financiacion_porcentaje' => $value('70'), 'tipo_interes' => $value('3,2'),
        'plazo_prestamo_anos' => $value('25'), 'comision_apertura' => $value('0'), 'renta_mensual' => $value('1100'), 'vacancia' => $value('5'),
        'ibi' => $value('450'), 'comunidad' => $value('720'), 'seguro' => $value('250'), 'mantenimiento' => $value('600'), 'gestion_alquiler' => $value('0'),
        'crecimiento_renta' => $value('2'), 'crecimiento_gastos' => $value('2'), 'anos_tenencia' => $value('10'), 'precio_reventa' => $value('220000'),
        'gastos_venta' => $value('3'), 'tasa_descuento' => $value('6'),
    ];
    StudyFlow::update($study->fresh(), $this->sales, array_replace_recursive($study->definicion, ['inversion' => ['entradas' => $inputs, 'objetivo' => ['metrica' => 'rentabilidad_bruta', 'valor' => '7']]]));
    StudyFlow::calculate($study->fresh(), $this->sales);
    $study->refresh();
    $analysis = $study->resultado['inversion'];

    expect($study->estado)->toBe('para_revisar')
        ->and(round((float) $analysis['base']['metricas']['rentabilidad_bruta']['valor'], 4))->toBe(round(1100 * 12 / 180000, 4))
        ->and($analysis['base']['entradas']['precio_compra']['procedencia'])->toBe('dato_verificado')
        ->and($analysis['escenarios']['resumen'])->toHaveKey('tir')
        ->and($analysis['sensibilidad'])->toHaveCount(3)
        ->and($analysis['precio_maximo']['estado'])->toBe('encontrado')
        ->and(round((float) $analysis['precio_maximo']['precio_maximo']))->toBe(round(1100 * 12 / 0.07))
        ->and($analysis['base'])->not->toHaveKey('financiacion.cuadro');
});

it('starts the investment with the standard scenarios, editable per study', function () {
    if (! InvestmentInputs::available()) {
        $this->markTestSkipped('Sin el motor financiero (bloque 1).');
    }
    $study = StudyFlow::start('inversion', $this->team->id, $this->sales, $this->property);
    $investment = $study->definicion['inversion'];

    expect($investment['escenarios']['pesimista'])->toBe(['renta_mensual' => '-10', 'vacancia' => '5', 'reforma' => '20', 'precio_reventa' => '-10', 'tipo_interes' => '1'])
        ->and($investment['escenarios']['optimista']['tipo_interes'])->toBe('-0.5')
        ->and(InvestmentInputs::scenarioSet($investment)->source)->toBe(ScenarioSet::STANDARD_SOURCE)
        ->and(InvestmentInputs::scenarioSet([])->source)->toBe(ScenarioSet::STANDARD_SOURCE);

    $edited = InvestmentInputs::scenarioSet(array_replace_recursive($investment, ['escenarios' => ['pesimista' => ['renta_mensual' => '-15', 'vacancia' => '']]]));
    expect($edited->provenance)->toBe(Provenance::UserAssumption)
        ->and((float) $edited->pessimistic['renta_mensual'])->toBe(-0.15)
        ->and((float) $edited->pessimistic['vacancia'])->toBe(0.05)
        ->and($edited->source)->toBe('Escenarios ajustados en este estudio');
});
