<?php

use App\Ai\AiUnavailable;
use App\Intelligence\Ai\AiRun;
use App\Intelligence\Ai\StudyAnalyst;
use App\Intelligence\Ai\StudyDefinition;
use App\Models\User;
use App\Modules\ModuleDisabled;
use Tests\Feature\Intelligence\Ai\SimulatedCompleter;

/*
 * Issue #198: natural-language query → validated study definition. The AI is SIMULATED (SimulatedCompleter): these
 * tests prove what PHP keeps and drops of an answer. The real model is measured by AnalystLiveTest (off by default).
 */

beforeEach(function () {
    $this->user = User::factory()->create();
});

/** @return list<array{0: string, 1: array<string, mixed>}> */
function iiConsultas(): array
{
    return require __DIR__.'/consultas.php';
}

it('keeps every field of a correct answer for the 20 queries of the battery (simulado)', function (string $query, array $ideal) {
    $checked = StudyDefinition::fromAi($ideal, $query);

    expect($checked['descartados'])->toBe([]);
    foreach (['dormitorios_min', 'dormitorios_max', 'banos_min', 'superficie_min', 'superficie_max', 'precio_min', 'precio_max', 'ascensor', 'terraza', 'garaje', 'trastero', 'piscina', 'exterior'] as $filter) {
        expect($checked['definicion']['filtros'][$filter] ?? null)->toEqual($ideal[$filter] ?? null);
    }
    expect($checked['definicion']['tipologia'])->toBe($ideal['tipologia'] ?? null)
        ->and($checked['definicion']['operacion'])->toBe($ideal['operacion'] ?? null)
        ->and($checked['definicion']['barrio'])->toBe($ideal['barrio'] ?? null)
        ->and($checked['definicion']['codigoPostal'])->toBe($ideal['codigo_postal'] ?? null);
    if (isset($ideal['municipio'])) {
        expect($checked['definicion']['municipioIne'])->not->toBeNull("municipio sin código INE: {$ideal['municipio']}");
    }
})->with(fn (): array => iiConsultas());

it('turns the owner\'s example into a study definition and asks for the municipality (simulado)', function () {
    $fake = SimulatedCompleter::install(['```json
        {"operacion": null, "tipologia": "vivienda", "municipio": null, "distrito": null, "barrio": "Russafa", "codigo_postal": null,
         "direccion": null, "radio_metros": null, "dormitorios_min": 2, "dormitorios_max": 2, "banos_min": null, "superficie_min": 60,
         "superficie_max": 90, "precio_min": null, "precio_max": null, "ascensor": true, "terraza": null, "garaje": null, "trastero": null,
         "piscina": null, "exterior": null, "preguntas": []}
        ```']);

    $proposal = StudyAnalyst::make()->propose('Analiza viviendas de dos dormitorios, entre 60 y 90 m², con ascensor, en Russafa', $this->user, 3);

    expect($proposal->origen)->toBe('ia')
        ->and($proposal->definicion)->toBe([
            'operacion' => null, 'tipologia' => 'vivienda', 'municipio' => null, 'municipioIne' => null, 'codigoPostal' => null,
            'distrito' => null, 'barrio' => 'Russafa', 'direccion' => null, 'radioMetros' => null,
            'filtros' => ['dormitorios_min' => 2, 'dormitorios_max' => 2, 'superficie_min' => 60, 'superficie_max' => 90, 'ascensor' => true],
        ])
        ->and($proposal->preguntas)->toBe(['¿En qué municipio está Russafa? Indícalo para buscar en el sitio correcto.'])
        ->and($proposal->runId)->toBe(AiRun::query()->sole()->id)
        ->and($fake->calls[0]['system'])->toBe(StudyAnalyst::QUERY_INSTRUCTIONS);

    $query = $proposal->toMarketQuery();
    expect($query->operacion)->toBe('venta')->and($query->barrio)->toBe('Russafa')->and($query->tipologia)->toBe('vivienda')
        ->and($query->filtros['superficie_max'])->toBe(90);
});

it('drops what the AI made up and asks instead (simulado)', function () {
    SimulatedCompleter::install([json_encode([
        'operacion' => 'alquiler', 'tipologia' => 'piso', 'municipio' => 'Valencia', 'barrio' => 'Ruzafa', 'codigo_postal' => '46006',
        'dormitorios_min' => 3, 'superficie_min' => 60, 'superficie_max' => 90, 'precio_max' => 250000, 'ascensor' => true, 'terraza' => true,
        'preguntas' => ['¿Te interesan también los áticos?'],
    ])]);

    $proposal = StudyAnalyst::make()->propose('Viviendas de dos dormitorios entre 60 y 90 m² con ascensor en Russafa', $this->user, 3);
    $d = $proposal->definicion;

    // Kept: what the query says. Dropped: rent, «piso», Valencia, «Ruzafa», the postcode, 3 rooms, the price, the terrace.
    expect($d['filtros'])->toBe(['superficie_min' => 60, 'superficie_max' => 90, 'ascensor' => true])
        ->and([$d['operacion'], $d['tipologia'], $d['municipio'], $d['barrio'], $d['codigoPostal']])->toBe([null, null, null, null, null])
        ->and($proposal->preguntas)->toContain('¿Te interesan también los áticos?')
        ->and(implode(' ', $proposal->preguntas))->toContain('«Valencia»')->toContain('«Ruzafa»')->toContain('«3»')->toContain('«250000»')
        ->toContain('¿En qué zona quieres el estudio')
        ->and(AiRun::query()->sole()->detalle)->toContain('operacion')->toContain('precio_max')->toContain('terraza');
});

it('resolves the municipality with the INE list and checks ranges (simulado)', function () {
    $checked = StudyDefinition::fromAi(['municipio' => 'Sagunto', 'tipologia' => 'piso', 'superficie_min' => 90, 'superficie_max' => 60, 'dormitorios_min' => 2],
        'Pisos de 2 dormitorios en Sagunto entre 90 y 60 m²');

    expect($checked['definicion']['municipioIne'])->toBe('46220')
        ->and($checked['definicion']['filtros'])->toBe(['dormitorios_min' => 2])
        ->and($checked['descartados'])->toContain('superficie');
});

it('reads numbers written in figures and in words', function () {
    expect(StudyDefinition::numbersIn('tres dormitorios, 1.000 m², hasta 250.000 €, 300 mil o 1,5 millones, 150k, a 2 km, un baño'))
        ->toContain(3.0, 1000.0, 250000.0, 300000.0, 1500000.0, 150000.0, 2000.0, 1.0)
        ->and(StudyDefinition::numbersIn('un piso en Gandia'))->not->toContain(1.0)
        ->and(StudyDefinition::numbersIn('90m2'))->not->toContain(2.0);
});

it('works without AI: it says so and leaves the form (simulado)', function () {
    SimulatedCompleter::install(missing: 'No hay clave de IA configurada.');
    $none = StudyAnalyst::make()->propose('Pisos en Gandia', $this->user, 3);

    SimulatedCompleter::install([new AiUnavailable('El proveedor no responde')]);
    $down = StudyAnalyst::make()->propose('Pisos en Gandia', $this->user, 3);

    SimulatedCompleter::install(['Claro, aquí tienes el análisis del mercado de Gandia: está subiendo.']);
    $chatter = StudyAnalyst::make()->propose('Pisos en Gandia', $this->user, 3);

    expect($none->origen)->toBe('formulario')->and($none->aviso)->toContain('No hay clave de IA configurada')->toContain('formulario')
        ->and($none->definicion['filtros'])->toBe([])
        ->and($down->aviso)->toContain('El proveedor no responde')
        ->and($chatter->origen)->toBe('formulario')->and($chatter->aviso)->toContain('filtro válido')
        ->and(AiRun::query()->orderBy('id')->pluck('resultado')->all())->toBe(['sin_clave', 'error', 'rechazado']);
});

it('sends no contact data and refuses when the module is off (simulado)', function () {
    $fake = SimulatedCompleter::install(['{}']);
    StudyAnalyst::make()->propose('Pisos en Gandia para mi cliente, llámale al 612 345 678 o escribe a cliente@correo.es', $this->user, 3);
    expect($fake->calls[0]['user'])->not->toContain('612 345 678')->not->toContain('cliente@correo.es');

    config(['modules.disabled' => ['clarto-inteligencia']]);
    app()->forgetScopedInstances();
    expect(fn () => StudyAnalyst::make()->propose('Pisos en Gandia', $this->user, 3))->toThrow(ModuleDisabled::class)
        ->and(count($fake->calls))->toBe(1);
});

it('explains a computed result only with its figures (simulado)', function () {
    SimulatedCompleter::install(['La mediana de la oferta es 2.950 €/m² con 18 anuncios, por encima de los 2.700 €/m² oficiales.']);
    $draft = StudyAnalyst::make()->explain(['oferta' => ['mediana_eur_m2' => 2950, 'muestra' => 18], 'oficial' => ['eur_m2' => 2700]], 'TEXTO AUTOMÁTICO', $this->user, 3);

    expect($draft->origen)->toBe('ia')->and($draft->texto)->toContain('2.950');
});
