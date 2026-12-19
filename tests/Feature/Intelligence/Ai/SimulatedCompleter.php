<?php

declare(strict_types=1);

namespace Tests\Feature\Intelligence\Ai;

use App\Ai\AiUnavailable;
use App\Ai\Contracts\TextCompleter;

/**
 * SIMULATED AI for tests: answers from a script, records what it was sent, never calls a provider. Every test that
 * uses it says «simulado» in its name. The real provider is exercised only by AnalystLiveTest (off by default).
 */
final class SimulatedCompleter implements TextCompleter
{
    /** @var list<array{task: string, system: string, user: string}> */
    public array $calls = [];

    /** @param  list<string|AiUnavailable>  $answers  one per call; an exception is thrown */
    public function __construct(public array $answers = [], public ?string $missing = null, public ?float $cost = 0.001) {}

    public static function install(array $answers = [], ?string $missing = null, ?float $cost = 0.001): self
    {
        $fake = new self($answers, $missing, $cost);
        app()->instance(TextCompleter::class, $fake);

        return $fake;
    }

    public function complete(string $task, string $system, string $user): array
    {
        $this->calls[] = ['task' => $task, 'system' => $system, 'user' => $user];
        $answer = array_shift($this->answers) ?? '{}';
        if ($answer instanceof AiUnavailable) {
            throw $answer;
        }

        return ['content' => $answer, 'model' => 'simulado/modelo', 'usage' => ['entrada' => 120, 'salida' => 40, 'coste' => $this->cost]];
    }

    public function missingConfiguration(): ?string
    {
        return $this->missing;
    }
}
