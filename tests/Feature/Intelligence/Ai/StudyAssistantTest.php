<?php

use App\Filament\Intelligence\StudyResource;
use App\Filament\Intelligence\StudyResource\Pages\CreateStudy;
use App\Filament\Intelligence\StudyResource\Pages\EditStudy;
use App\Intelligence\Ai\AiLimit;
use App\Intelligence\Ai\AiRun;
use App\Intelligence\Ai\StudyAssistant;
use App\Intelligence\Data\Models\Study;
use App\Intelligence\IntelligenceAccess;
use App\Intelligence\Studies\StudyChange;
use App\Intelligence\Studies\StudyFlow;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Liberu\Foundation\Organizations\Models\Team;
use Livewire\Livewire;
use Tests\Feature\Intelligence\Ai\SimulatedCompleter;

require_once __DIR__.'/../StudyHelpers.php';

/*
 * The AI analyst inside the studies: «Pregunta al analista» fills the study's market for the user to check, and
 * «Explicar con IA» comments a calculated result into the history without touching the study. The AI is SIMULATED
 * (SimulatedCompleter): no provider is called.
 */

const B6_QUERY = 'pisos de 3 habitaciones en Russafa vendidos en el último año';

beforeEach(function () {
    Carbon::setTestNow('2026-12-20 10:00:00');
    $this->team = Team::factory()->create(['user_id' => User::factory()->create()->id]);
    $this->other = Team::factory()->create(['user_id' => User::factory()->create()->id]);
    $this->sales = b4Role(User::factory()->create(['current_team_id' => $this->team->id]), $this->team, 'staff');
    $this->analyst = b4Role(User::factory()->create(['current_team_id' => $this->team->id]), $this->team, IntelligenceAccess::ANALYST);
    $this->outsider = b4Role(User::factory()->create(['current_team_id' => $this->other->id]), $this->other, IntelligenceAccess::ANALYST);
    (require database_path('migrations/2027_02_01_000002_add_clarto_intelligence_permissions.php'))->up();
    $this->actingAs($this->sales);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setTenant($this->team);
});

afterEach(fn () => Carbon::setTestNow());

/** What the simulated AI answers for B6_QUERY (with a guess it must not keep and a question naming a paid provider). */
function b6Answer(): string
{
    return (string) json_encode(['operacion' => 'venta', 'tipologia' => 'piso', 'barrio' => 'Russafa', 'municipio' => null, 'dormitorios_min' => 3, 'dormitorios_max' => 3,
        'terraza' => true, 'precio_max' => 300000, 'preguntas' => ['¿Quieres que lo compare con Idealista?']]);
}

/** A valuation already calculated by the engines (figures as block 3 stores them), waiting for review. */
function b6Calculated(Team $team, User $user): Study
{
    $study = StudyFlow::start('valoracion', $team->id, $user, null, ['ambito' => 'barrio', 'municipio_ine' => '46250', 'municipio' => 'València', 'barrio' => 'Russafa']);
    $study->forceFill(['estado' => 'para_revisar', 'resultado' => [
        'calculado_en' => '2026-12-19T09:00:00+00:00',
        'comparables' => ['ofertas' => 6, 'cierres' => 2, 'incluidos' => 8],
        'valoracion' => ['estado' => 'calculado', 'procedencia' => 'estimado', 'huella' => 'abc123',
            'resultado' => ['valor_redondeado' => 245000, 'eur_m2' => 2722.5, 'intervalo' => ['inferior' => 231000, 'superior' => 259000], 'confianza' => ['nivel' => 'media']],
            'comparables' => [['id' => 'listing:1', 'precio' => 249000, 'fuente' => 'Lystos (consulta manual)']]],
    ]])->save();

    return $study;
}

it('turns a plain question into the study\'s market, keeping only what the user said (simulado)', function () {
    $fake = SimulatedCompleter::install([b6Answer()]);

    $out = StudyAssistant::propose(B6_QUERY, $this->sales, $this->team->id, ['sujeto' => ['property_id' => 9], 'operacion' => 'alquiler', 'municipio_ine' => '46131']);

    expect($out['origen'])->toBe('ia')
        ->and($out['definicion'])->toMatchArray(['operacion' => 'venta', 'tipologia' => 'piso', 'ambito' => 'barrio', 'barrio' => 'Russafa',
            'municipio_ine' => null, 'sujeto' => ['property_id' => 9]])
        ->and($out['definicion']['filtros'])->toBe(['dormitorios_min' => 3, 'dormitorios_max' => 3, 'desde' => '2025-12-20'])
        ->and(implode(' ', $out['preguntas']))->toContain('municipio')->not->toContain('Idealista')
        ->and($fake->calls)->toHaveCount(1)
        ->and(AiRun::query()->where('team_id', $this->team->id)->where('flujo', 'analista_consulta')->value('resultado'))->toBe('ok');
});

it('reads the period from the user\'s words, not from the AI', function (string $query, ?string $since) {
    expect(StudyAssistant::since($query, Carbon::parse('2026-12-20')))->toBe($since);
})->with([
    ['vendidos en el último año', '2025-12-20'],
    ['alquileres de los últimos 6 meses', '2026-06-20'],
    ['ventas de los últimos tres años', '2023-12-20'],
    ['flats sold in the last 2 years', '2024-12-20'],
    ['pisos venuts en els darrers 3 mesos', '2026-09-20'],
    ['ventas desde 2025', '2025-01-01'],
    ['pisos en Russafa', null],
]);

it('fills the new study\'s form, and creating it accepts the proposal and records it (simulado)', function () {
    SimulatedCompleter::install([b6Answer()]);

    Livewire::test(CreateStudy::class)
        ->assertSee('Pregunta al analista')
        ->set('data.analista_pregunta', B6_QUERY)
        ->call('askAnalyst')
        ->assertSet('data.definicion.barrio', 'Russafa')
        ->assertSet('data.definicion.ambito', 'barrio')
        ->assertSet('data.titulo', B6_QUERY)
        ->assertSee('Propuesta de la IA')
        ->assertSee('¿En qué municipio está Russafa?')
        ->set('data.definicion.municipio_ine', '46250')            // the user's correction
        ->call('create')
        ->assertHasNoFormErrors();

    $study = Study::query()->where('titulo', B6_QUERY)->firstOrFail();
    $log = StudyChange::query()->where('study_id', $study->id)->where('accion', 'ia')->firstOrFail();
    expect($study->definicion)->toMatchArray(['ambito' => 'barrio', 'barrio' => 'Russafa', 'municipio_ine' => '46250', 'tipologia' => 'piso'])
        ->and($study->definicion['filtros']['desde'])->toBe('2025-12-20')
        ->and($log->campo)->toBe('analista')
        ->and($log->despues['consulta'])->toBe(B6_QUERY)
        ->and($log->despues['run'])->toBe(AiRun::query()->latest('id')->value('id'));
});

it('says so and leaves the form by hand when the AI is off (simulado)', function () {
    SimulatedCompleter::install([], missing: 'Falta la clave de IA (simulado).');

    Livewire::test(CreateStudy::class)
        ->fillForm(['tipo' => 'mercado', 'definicion' => ['ambito' => 'municipio', 'municipio_ine' => '46131']])
        ->set('data.analista_pregunta', B6_QUERY)
        ->call('askAnalyst')
        ->assertSet('data.definicion.municipio_ine', '46131')
        ->assertSee('Falta la clave de IA (simulado).')
        ->set('data.titulo', 'A mano')
        ->call('create')
        ->assertHasNoFormErrors();

    $study = Study::query()->where('titulo', 'A mano')->firstOrFail();
    expect(StudyChange::query()->where('study_id', $study->id)->where('accion', 'ia')->exists())->toBeFalse()
        ->and(AiRun::query()->value('resultado'))->toBe('sin_clave');
});

it('fills a draft from its screen; a closed study is not filled (simulado)', function () {
    SimulatedCompleter::install([b6Answer()]);
    $study = StudyFlow::start('mercado', $this->team->id, $this->sales, null, ['ambito' => 'municipio', 'municipio_ine' => '46131']);

    Livewire::test(EditStudy::class, ['record' => $study->getRouteKey()])
        ->set('data.analista_pregunta', B6_QUERY)
        ->call('askAnalyst')
        ->assertSet('data.definicion.barrio', 'Russafa')
        ->set('data.definicion.municipio_ine', '46250')
        ->call('save')
        ->assertHasNoFormErrors();
    expect($study->fresh()->definicion['barrio'])->toBe('Russafa')
        ->and(StudyChange::query()->where('study_id', $study->id)->where('accion', 'ia')->where('campo', 'analista')->count())->toBe(1);

    $closed = b6Calculated($this->team, $this->sales);
    StudyFlow::validate($closed, $this->analyst);
    $before = $closed->fresh()->definicion;
    Livewire::test(EditStudy::class, ['record' => $closed->getRouteKey()])->set('data.analista_pregunta', B6_QUERY)->call('askAnalyst');
    expect($closed->fresh()->definicion)->toBe($before);
});

it('needs «inteligencia.crear» in the study\'s own company (simulado)', function () {
    SimulatedCompleter::install([b6Answer(), b6Answer()]);
    $plain = User::factory()->create(['current_team_id' => $this->team->id]);
    $this->team->users()->attach($plain->id, ['role' => 'editor']);

    expect(fn () => StudyAssistant::propose(B6_QUERY, $plain, $this->team->id))->toThrow(AuthorizationException::class)
        ->and(fn () => StudyAssistant::propose(B6_QUERY, $this->outsider, $this->team->id))->toThrow(AuthorizationException::class);
});

it('explains a validated study from its figures into the history, never touching it (simulado)', function () {
    $study = b6Calculated($this->team, $this->sales);
    StudyFlow::validate($study, $this->analyst);
    $study->refresh();
    $stored = [$study->estado, $study->resultado, $study->updated_at->toIso8601String()];
    $fake = SimulatedCompleter::install(['Con 8 comparables, el valor estimado es de 245.000 €, entre 231.000 € y 259.000 €; la confianza es media.']);

    $draft = StudyAssistant::explain($study, $this->sales);

    $study->refresh();
    expect($draft->origen)->toBe('ia')
        ->and([$study->estado, $study->resultado, $study->updated_at->toIso8601String()])->toBe($stored)      // value, state and result untouched
        ->and(StudyAssistant::latestExplanation($study)?->despues['texto'])->toBe($draft->texto)
        ->and($fake->calls[0]['user'])->not->toContain('Lystos')->not->toContain('abc123')->toContain('245000');

    Livewire::test(EditStudy::class, ['record' => $study->getRouteKey()])
        ->assertSee('Texto generado por IA')
        ->assertSee('245.000 €, entre 231.000 €');
});

it('throws away an explanation with an invented figure or a paid provider, and says why (simulado)', function () {
    $study = b6Calculated($this->team, $this->sales);
    SimulatedCompleter::install(['El valor es de 310.000 €.', 'Según Idealista, el valor es de 245.000 €.']);

    $invented = StudyAssistant::explain($study, $this->sales);
    $named = StudyAssistant::explain($study, $this->sales);

    expect([$invented->origen, $invented->texto])->toBe(['plantilla', ''])
        ->and($invented->motivo)->toContain('cifras')
        ->and($named->origen)->toBe('plantilla')
        ->and($named->motivo)->toContain('proveedor')
        ->and(StudyAssistant::latestExplanation($study))->toBeNull()
        ->and(AiRun::query()->where('resultado', 'plantilla')->count())->toBe(2);
});

it('writes in the panel\'s language and stops at the monthly limit with a clear notice (simulado)', function () {
    $study = b6Calculated($this->team, $this->sales);
    $fake = SimulatedCompleter::install(['The estimated value is 245.000 €.']);
    app()->setLocale('en');
    expect(StudyAssistant::explain($study, $this->sales)->origen)->toBe('ia')
        ->and($fake->calls[0]['user'])->toContain('IDIOMA DE LA RESPUESTA: inglés');
    app()->setLocale('es');

    AiLimit::query()->create(['team_id' => $this->team->id, 'limite_equipo' => 0.001, 'aviso_pct' => 80]);
    Livewire::test(EditStudy::class, ['record' => $study->getRouteKey()])
        ->callAction('explicar')
        ->assertNotified('No se ha podido generar la explicación. El estudio no cambia.');
    expect(AiRun::query()->latest('id')->value('resultado'))->toBe('limite')
        ->and(StudyChange::query()->where('study_id', $study->id)->where('accion', 'ia')->count())->toBe(1)
        ->and($study->fresh()->estado)->toBe('para_revisar');
});

it('offers «Explicar con IA» only on a calculated study of the user\'s company', function () {
    $draft = StudyFlow::start('mercado', $this->team->id, $this->sales);
    $calculated = b6Calculated($this->team, $this->sales);

    Livewire::test(EditStudy::class, ['record' => $draft->getRouteKey()])->assertActionHidden('explicar');
    Livewire::test(EditStudy::class, ['record' => $calculated->getRouteKey()])->assertActionVisible('explicar');
    expect(StudyAssistant::canExplain($calculated, $this->outsider))->toBeFalse()
        ->and(fn () => StudyAssistant::explain($calculated, $this->outsider))->toThrow(AuthorizationException::class)
        ->and(StudyResource::canView($calculated))->toBeTrue();
});
