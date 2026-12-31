<?php

use App\Ai\AiClient;
use App\Ai\AiQuotaExceeded;
use App\Ai\AiUnavailable;
use App\Intelligence\Ai\AiBudgetExceeded;
use App\Intelligence\Ai\AiFlows;
use App\Intelligence\Ai\AiLimit;
use App\Intelligence\Ai\AiPrompt;
use App\Intelligence\Ai\AiRun;
use App\Intelligence\Ai\AiRunner;
use App\Intelligence\Ai\StudyAnalyst;
use App\Models\AiSetting;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Intelligence\Ai\SimulatedCompleter;

/*
 * Issue #197: versioned instructions, provider and model, audit of each call, monthly cost limits. The AI is
 * SIMULATED (SimulatedCompleter or Http::fake): no provider is called.
 */

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->teamId = 7;
});

it('runs the code default as version 0 and keeps every saved version', function () {
    $flow = StudyAnalyst::FLOW_QUERY;
    expect(AiPrompt::active($flow)->version)->toBe(0)
        ->and(AiPrompt::active($flow)->instrucciones)->toBe(StudyAnalyst::QUERY_INSTRUCTIONS);

    $v1 = AiPrompt::saveVersion($flow, 'Primera versión de las instrucciones del analista.', null, 'primera', $this->user->id);
    $v2 = AiPrompt::saveVersion($flow, 'Segunda versión, con otro modelo y más reglas.', 'proveedor/otro-modelo', 'segunda', $this->user->id);

    expect([$v1->version, $v2->version])->toBe([1, 2])
        ->and(AiPrompt::active($flow)->version)->toBe(2)
        ->and(AiPrompt::active($flow)->modelo)->toBe('proveedor/otro-modelo')
        ->and(AiPrompt::query()->where('flujo', $flow)->where('activa', true)->count())->toBe(1);

    // Going back copies v1 as v3 (history in order, nothing deleted); 0 brings back the code's default.
    $v3 = AiPrompt::restore($flow, 1, $this->user->id);
    expect($v3->version)->toBe(3)->and($v3->instrucciones)->toBe($v1->instrucciones)->and($v3->nota)->toBe('Vuelta a la versión 1')
        ->and(AiPrompt::query()->where('flujo', $flow)->count())->toBe(3);
    expect(AiPrompt::restore($flow, 0, $this->user->id)->instrucciones)->toBe(StudyAnalyst::QUERY_INSTRUCTIONS);

    // The other flow is untouched.
    expect(AiPrompt::active(StudyAnalyst::FLOW_EXPLAIN)->version)->toBe(0);
});

it('rejects empty instructions and unknown flows', function () {
    expect(fn () => AiPrompt::saveVersion(StudyAnalyst::FLOW_QUERY, '  corto ', null, null, null))->toThrow(InvalidArgumentException::class)
        ->and(fn () => AiPrompt::saveVersion('no_existe', str_repeat('x', 40), null, null, null))->toThrow(InvalidArgumentException::class);
});

it('lets another block define its flows', function () {
    AiFlows::define('kit_prueba', 'Kit de prueba', 'Instrucciones del kit de prueba para el bloque 5.');

    expect(AiFlows::options())->toHaveKey('kit_prueba')
        ->and(AiPrompt::active('kit_prueba')->instrucciones)->toBe('Instrucciones del kit de prueba para el bloque 5.')
        ->and(fn () => AiFlows::define('Mal Nombre', 'x', 'y'))->toThrow(InvalidArgumentException::class);
});

it('audits a call with flow, version, model, tokens, cost and duration, and nothing of the text (simulado)', function () {
    $fake = SimulatedCompleter::install(['respuesta']);
    AiPrompt::saveVersion(StudyAnalyst::FLOW_QUERY, 'Instrucciones guardadas por el equipo para la prueba.', null, null, $this->user->id);

    $call = AiRunner::make()->run(StudyAnalyst::FLOW_QUERY, 'consulta de prueba', $this->user, $this->teamId);
    $run = AiRun::query()->sole();

    expect($call['contenido'])->toBe('respuesta')
        ->and($fake->calls[0]['system'])->toBe('Instrucciones guardadas por el equipo para la prueba.')
        ->and($fake->calls[0]['task'])->toBe('analysis')
        ->and($run->only(['team_id', 'user_id', 'flujo', 'prompt_version', 'proveedor', 'modelo', 'tokens_entrada', 'tokens_salida', 'resultado']))->toBe([
            'team_id' => 7, 'user_id' => $this->user->id, 'flujo' => StudyAnalyst::FLOW_QUERY, 'prompt_version' => 1,
            'proveedor' => 'SimulatedCompleter', 'modelo' => 'simulado/modelo', 'tokens_entrada' => 120, 'tokens_salida' => 40, 'resultado' => 'ok',
        ])
        ->and($run->coste)->toBe(0.001)
        ->and($run->duracion_ms)->toBeInt()
        ->and(json_encode($run->getAttributes()))->not->toContain('consulta de prueba')->not->toContain('respuesta');
});

it('records the calls that could not be made: no key and provider error (simulado)', function () {
    SimulatedCompleter::install(missing: 'Falta la clave de IA.');
    expect(fn () => AiRunner::make()->run(StudyAnalyst::FLOW_QUERY, 'x', $this->user, $this->teamId))->toThrow(AiUnavailable::class);

    $fake = SimulatedCompleter::install([new AiQuotaExceeded('Cupo agotado')]);
    expect(fn () => AiRunner::make()->run(StudyAnalyst::FLOW_QUERY, 'x', $this->user, $this->teamId))->toThrow(AiQuotaExceeded::class);

    expect(AiRun::query()->orderBy('id')->pluck('resultado')->all())->toBe(['sin_clave', 'error'])
        ->and(AiRun::query()->where('resultado', 'error')->value('detalle'))->toBe('Cupo agotado');
});

it('warns past the notice threshold and stops at the monthly limit, per user and per team (simulado)', function () {
    $other = User::factory()->create();
    AiLimit::query()->create(['team_id' => $this->teamId, 'limite_equipo' => 1.00, 'limite_usuario' => 0.50, 'aviso_pct' => 80]);
    $spend = fn (User $u, float $cost) => AiRun::query()->create(['team_id' => $this->teamId, 'user_id' => $u->id, 'flujo' => 'x', 'resultado' => 'ok', 'coste' => $cost]);

    $fake = SimulatedCompleter::install(['a', 'b', 'c']);
    expect(AiLimit::check($this->teamId, $this->user->id))->toBeNull();

    $spend($this->user, 0.41);   // 82 % of the user's limit
    expect(AiRunner::make()->run(StudyAnalyst::FLOW_QUERY, 'x', $this->user, $this->teamId)['aviso'])->toContain('82 %')->toContain('tu límite');

    $spend($this->user, 0.10);   // past 0,50
    expect(fn () => AiRunner::make()->run(StudyAnalyst::FLOW_QUERY, 'x', $this->user, $this->teamId))
        ->toThrow(AiBudgetExceeded::class, 'tu límite mensual');
    expect(count($fake->calls))->toBe(1)   // the refused call never reached the provider
        ->and(AiRun::query()->where('resultado', 'limite')->count())->toBe(1);

    // Another person still has room until the team's limit is reached.
    expect(AiRunner::make()->run(StudyAnalyst::FLOW_QUERY, 'x', $other, $this->teamId)['contenido'])->toBe('b');
    $spend($other, 0.49);
    expect(fn () => AiLimit::check($this->teamId, $other->id))->toThrow(AiBudgetExceeded::class, 'del equipo');

    // Last month's spending does not count; another team has no limit.
    AiRun::query()->update(['created_at' => now()->subMonthNoOverflow()]);
    expect(AiLimit::check($this->teamId, $this->user->id))->toBeNull()
        ->and(AiLimit::check(99, $this->user->id))->toBeNull();
});

it('keeps a drafted text only when every figure is in the facts, else the template (simulado)', function () {
    $facts = ['precio_mediano' => 245000, 'eur_m2' => 3120.5, 'muestra' => 14, 'propietario' => 'Ana Pérez', 'contacto' => ['telefono' => '612345678']];
    $fake = SimulatedCompleter::install([
        'El precio mediano es de 245.000 € y el metro cuadrado sale a 3.120,5 € con 14 testigos.',
        'El precio mediano es de 260.000 €.',
    ]);
    $runner = AiRunner::make();

    $good = $runner->draft(StudyAnalyst::FLOW_EXPLAIN, $facts, 'PLANTILLA', $this->user, $this->teamId, 'valenciano');
    $bad = $runner->draft(StudyAnalyst::FLOW_EXPLAIN, $facts, 'PLANTILLA', $this->user, $this->teamId);

    expect($good->origen)->toBe('ia')->and($good->texto)->toContain('245.000')
        ->and($bad->origen)->toBe('plantilla')->and($bad->texto)->toBe('PLANTILLA')->and($bad->motivo)->toContain('cifras')
        ->and(AiRun::query()->orderBy('id')->pluck('resultado')->all())->toBe(['ok', 'plantilla']);
    // No personal data reached the AI; the language was asked for.
    expect($fake->calls[0]['user'])->not->toContain('Ana')->not->toContain('612345678')->toContain('IDIOMA DE LA RESPUESTA: valenciano');
});

it('falls back to the template without AI and redacts contact data in free text (simulado)', function () {
    SimulatedCompleter::install(missing: 'Sin clave');
    $draft = AiRunner::make()->draft(StudyAnalyst::FLOW_EXPLAIN, ['a' => 1], 'PLANTILLA', null, null);

    expect($draft->origen)->toBe('plantilla')->and($draft->motivo)->toBe('Sin clave')
        ->and(AiRunner::redact('Llama a ana@correo.es o al 612 345 678, DNI 12345678Z, 250.000 €'))
        ->toBe('Llama a [correo] o al [teléfono], DNI [documento], 250.000 €');
});

it('AiClient: «analysis» uses the writing model, asks OpenRouter for the cost and returns the usage; writing sends what it sent before (simulado)', function () {
    AiSetting::current()->forceFill(['openrouter_api_key' => 'clave-ficticia'])->save();
    $sent = [];
    Http::fake(function (Request $request) use (&$sent) {
        $sent[] = $request->data();

        return Http::response(['model' => $request->data()['model'], 'choices' => [['message' => ['content' => 'OK']]],
            'usage' => ['prompt_tokens' => 11, 'completion_tokens' => 2, 'cost' => 0.00042]]);
    });

    $analysis = AiClient::make()->complete('analysis', 'sistema', 'usuario', timeout: 5);
    $writing = AiClient::make()->complete('writing', 'sistema', 'usuario', timeout: 5);
    $translation = AiClient::make()->complete('translation', 'sistema', 'usuario', timeout: 5);

    expect($analysis)->toBe(['content' => 'OK', 'model' => AiSetting::DEFAULT_WRITING_MODEL, 'usage' => ['entrada' => 11, 'salida' => 2, 'coste' => 0.00042]])
        ->and($sent[0]['usage'])->toBe(['include' => true])->and($sent[0]['temperature'])->toBe(0.1)
        ->and($sent[1])->not->toHaveKey('usage')->and($sent[1]['temperature'])->toBe(0.5)->and($sent[1]['model'])->toBe(AiSetting::DEFAULT_WRITING_MODEL)
        ->and($sent[2])->not->toHaveKey('usage')->and($sent[2]['temperature'])->toBe(0.2)->and($sent[2]['model'])->toBe(AiSetting::DEFAULT_TRANSLATION_MODEL)
        ->and($writing['content'])->toBe('OK')->and($translation['model'])->toBe(AiSetting::DEFAULT_TRANSLATION_MODEL);
});
