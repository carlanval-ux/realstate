<?php

declare(strict_types=1);

namespace App\Intelligence\Ai;

use InvalidArgumentException;

/**
 * The AI flows of «Inteligencia inmobiliaria» (issue #197): each one has a name, the AiClient task it runs as and the
 * default instructions written in the code (version 0). The team edits them in «Instrucciones de IA»; what it saves
 * is a new version in clarto_ai_prompts (AiPrompt). Only this module's flows: the manual valuation's and the other
 * modules' instructions stay in their classes (§0.1).
 *
 * Another block adds its flows with one line in ClartoIntelligenceServiceProvider::boot():
 * AiFlows::define('kit_reel', 'Guion de reel', $instrucciones). Definitions only, identical for every request, so the
 * static list is safe under Octane.
 */
final class AiFlows
{
    /** @var array<string, array{etiqueta: string, tarea: 'writing'|'translation'|'analysis', instrucciones: string}> */
    private static array $defined = [];

    /** @param  string  $task  writing, translation or analysis (AiClient's tasks) */
    public static function define(string $key, string $label, string $instructions, string $task = 'writing'): void
    {
        if (! preg_match('/^[a-z][a-z0-9_]{1,59}$/', $key) || ! in_array($task, ['writing', 'translation', 'analysis'], true)) {
            throw new InvalidArgumentException("Flujo de IA no válido: {$key} ({$task})");
        }
        self::$defined[$key] = ['etiqueta' => $label, 'tarea' => $task, 'instrucciones' => $instructions];
    }

    /** @return array<string, array{etiqueta: string, tarea: 'writing'|'translation'|'analysis', instrucciones: string}> */
    public static function all(): array
    {
        return [
            StudyAnalyst::FLOW_QUERY => ['etiqueta' => 'Analista: consulta → definición del estudio', 'tarea' => 'analysis', 'instrucciones' => StudyAnalyst::QUERY_INSTRUCTIONS],
            StudyAnalyst::FLOW_EXPLAIN => ['etiqueta' => 'Analista: interpretación del resultado', 'tarea' => 'analysis', 'instrucciones' => StudyAnalyst::EXPLAIN_INSTRUCTIONS],
            ...self::$defined,
        ];
    }

    /** @return array{etiqueta: string, tarea: 'writing'|'translation'|'analysis', instrucciones: string} */
    public static function get(string $key): array
    {
        return self::all()[$key] ?? throw new InvalidArgumentException("Flujo de IA desconocido: {$key}");
    }

    /** @return array<string, string> key => label, for the screen */
    public static function options(): array
    {
        return array_map(fn (array $flow): string => $flow['etiqueta'], self::all());
    }
}
