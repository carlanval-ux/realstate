<?php

use App\Ai\AiClient;
use App\Ai\Contracts\TextCompleter;
use App\Intelligence\Ai\AiPrompt;
use App\Intelligence\Ai\AiRun;
use App\Intelligence\Ai\StudyAnalyst;
use App\Intelligence\Ai\StudyDefinition;
use App\Models\AiSetting;

/*
 * REAL provider, OFF by default (issue #198: «batería de 20 consultas reales»). It spends tokens, so it runs only with
 *   CLARTO_IA_REAL=1 CLARTO_IA_CLAVE=<OpenRouter key> [CLARTO_IA_MODELO=<model>] vendor/bin/pest --filter=AnalystLive
 * The key lives only in the environment of that run (in-memory database); it is never saved. Each query's validated
 * definition is compared with the one a correct answer gives; the report goes to STDERR.
 */

it('interprets the 20 queries of the battery with the configured model (real)', function () {
    AiSetting::current()->forceFill(['provider' => 'openrouter', 'openrouter_api_key' => env('CLARTO_IA_CLAVE'), 'opencode_api_key' => null])->save();
    app()->bind(TextCompleter::class, fn (): TextCompleter => AiClient::make());
    if (filled(env('CLARTO_IA_MODELO'))) {
        AiPrompt::saveVersion(StudyAnalyst::FLOW_QUERY, StudyAnalyst::QUERY_INSTRUCTIONS, (string) env('CLARTO_IA_MODELO'), 'prueba real', null);
    }

    $rows = [];
    $right = 0;
    foreach (require __DIR__.'/consultas.php' as [$query, $ideal]) {
        $expected = StudyDefinition::fromAi($ideal, $query)['definicion'];
        $proposal = StudyAnalyst::make()->propose($query, null, null);
        $wrong = [];
        foreach ([...array_keys(array_diff_key($expected, ['filtros' => 1])), ...array_keys($expected['filtros'] + $proposal->definicion['filtros'])] as $field) {
            $want = $expected[$field] ?? $expected['filtros'][$field] ?? null;
            $got = $proposal->definicion[$field] ?? $proposal->definicion['filtros'][$field] ?? null;
            if ($want != $got) {
                $wrong[] = $field.': '.json_encode($got, JSON_UNESCAPED_UNICODE).' ≠ '.json_encode($want, JSON_UNESCAPED_UNICODE);
            }
        }
        $right += $wrong === [] ? 1 : 0;
        $rows[] = ($wrong === [] ? 'OK    ' : 'FALLO ').$query.($wrong === [] ? '' : "\n        ".implode("\n        ", $wrong))
            .($proposal->aviso !== null ? "\n        aviso: {$proposal->aviso}" : '');
    }
    $runs = AiRun::query()->get();
    fwrite(STDERR, "\n".implode("\n", $rows)."\n\nAciertos: {$right}/20 · modelo: ".$runs->pluck('modelo')->unique()->implode(', ')
        .' · coste: '.round((float) $runs->sum('coste'), 6).' $ · tokens: '.$runs->sum('tokens_entrada').' + '.$runs->sum('tokens_salida')
        .' · duración media: '.(int) $runs->avg('duracion_ms')." ms\n");

    expect($runs->where('resultado', 'ok')->count())->toBe(20)
        ->and($right)->toBeGreaterThanOrEqual(16);
})->skip(fn (): bool => env('CLARTO_IA_REAL') !== '1' || blank(env('CLARTO_IA_CLAVE')), 'Prueba real desactivada (CLARTO_IA_REAL=1 y CLARTO_IA_CLAVE para activarla).');
