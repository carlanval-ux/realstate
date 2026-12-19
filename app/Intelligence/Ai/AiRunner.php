<?php

declare(strict_types=1);

namespace App\Intelligence\Ai;

use App\Ai\AiClient;
use App\Ai\AiUnavailable;
use App\Ai\Contracts\TextCompleter;
use App\Models\AiSetting;
use App\Valuations\ValuationEngine;
use JsonException;

/**
 * Runs the module's AI flows (issue #197): the flow's active instructions and model (AiPrompt), the monthly cost
 * limits (AiLimit) and an audit row per call (AiRun). The provider is whatever TextCompleter is bound (AiClient:
 * OpenRouter or OpenAI from «Inteligencia artificial», with OpenCode and the paid model as fallbacks); binding a
 * self-hosted one changes no caller.
 *
 * Layer 3 of §10: the AI interprets and writes, it never computes. draft() only keeps a text whose figures all exist
 * in the facts the engines produced (ValuationEngine::onlyKnownNumbers); otherwise the caller's template is used.
 */
final class AiRunner
{
    /** Keys that never go to the AI, at any depth (§12; same rule as MarketValuationAgent::input). */
    private const PERSONAL_KEYS = '/(^|_)(nombre|nombres|apellido|apellidos|email|correo|telefono|movil|whatsapp|dni|nie|nif|iban|cuenta|propietario|propietarios|cliente|clientes|contacto|firmante)(_|$)/i';

    public function __construct(private readonly TextCompleter $ai) {}

    public static function make(): self
    {
        return app(self::class);
    }

    /**
     * One audited call. The input must already be free of personal data (redact() / withoutPersonalData()).
     *
     * @return array{contenido: string, run: AiRun, aviso: ?string}
     *
     * @throws AiUnavailable no key, provider down or quota used up (recorded)
     * @throws AiBudgetExceeded monthly limit reached (recorded, nothing sent)
     */
    public function run(string $flow, string $input, ?object $user, int|string|null $teamId): array
    {
        $definition = AiFlows::get($flow);
        $prompt = AiPrompt::active($flow);
        $audit = ['team_id' => $teamId, 'user_id' => $user?->getKey(), 'flujo' => $flow, 'prompt_version' => $prompt->version, 'proveedor' => $this->provider(), 'modelo' => $prompt->modelo];

        if (($missing = $this->ai->missingConfiguration()) !== null) {
            AiRun::query()->create([...$audit, 'resultado' => 'sin_clave', 'detalle' => mb_strimwidth($missing, 0, 500, '…')]);

            throw new AiUnavailable($missing);
        }
        try {
            $warning = AiLimit::check($teamId, $user?->getKey());
        } catch (AiBudgetExceeded $e) {
            AiRun::query()->create([...$audit, 'resultado' => 'limite', 'detalle' => mb_strimwidth($e->getMessage(), 0, 500, '…')]);

            throw $e;
        }

        $started = hrtime(true);
        $elapsed = fn (): int => (int) ((hrtime(true) - $started) / 1_000_000);
        try {
            // A self-hosted TextCompleter takes no model or timeout: it answers with its own.
            $answer = $this->ai instanceof AiClient
                ? $this->ai->complete($definition['tarea'], $prompt->instrucciones, $input, $prompt->modelo ?: null, timeout: 90)
                : $this->ai->complete($definition['tarea'], $prompt->instrucciones, $input);
        } catch (AiUnavailable $e) {
            AiRun::query()->create([...$audit, 'resultado' => 'error', 'duracion_ms' => $elapsed(), 'detalle' => mb_strimwidth($e->getMessage(), 0, 500, '…')]);

            throw $e;
        }
        $usage = (array) ($answer['usage'] ?? []);
        $run = AiRun::query()->create([...$audit, 'resultado' => 'ok', 'modelo' => $answer['model'], 'duracion_ms' => $elapsed(),
            'tokens_entrada' => $usage['entrada'] ?? null, 'tokens_salida' => $usage['salida'] ?? null, 'coste' => $usage['coste'] ?? null]);

        return ['contenido' => $answer['content'], 'run' => $run, 'aviso' => $warning];
    }

    /**
     * A text written from facts an engine computed (a study result, a valuation, a financial analysis). Never throws
     * for AI problems: without AI, past the limit, or when the text cites a figure absent from the facts, the
     * deterministic $fallback is returned with the reason.
     *
     * @param  array<string, mixed>  $facts  personal keys are dropped before sending
     * @param  string|null  $language  e.g. «valenciano», «inglés», «turco»; null = the instructions' language
     */
    public function draft(string $flow, array $facts, string $fallback, ?object $user, int|string|null $teamId, ?string $language = null): AiDraft
    {
        $facts = self::withoutPersonalData($facts);
        try {
            $json = json_encode($facts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return new AiDraft($fallback, 'plantilla', 'Los datos no se pueden enviar a la IA.');
        }
        $input = "DATOS (las únicas cifras que puedes citar):\n{$json}".($language !== null ? "\n\nIDIOMA DE LA RESPUESTA: {$language}" : '');

        try {
            $call = $this->run($flow, $input, $user, $teamId);
        } catch (AiUnavailable|AiBudgetExceeded $e) {
            return new AiDraft($fallback, 'plantilla', $e->getMessage());
        }

        $text = trim($call['contenido']);
        if (! ValuationEngine::onlyKnownNumbers($text, self::figures($facts))) {
            $call['run']->setAside('plantilla', 'El texto citaba cifras que no están en los datos.');

            return new AiDraft($fallback, 'plantilla', 'La IA citó cifras que no están en los datos; se usa el texto automático.', $call['run']->id, $call['aviso']);
        }

        return new AiDraft($text, 'ia', null, $call['run']->id, $call['aviso']);
    }

    /**
     * Drops personal keys at any depth and redacts contact data inside strings.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    public static function withoutPersonalData(array $data): array
    {
        $clean = [];
        foreach ($data as $key => $value) {
            if (is_string($key) && preg_match(self::PERSONAL_KEYS, $key)) {
                continue;
            }
            $clean[$key] = match (true) {
                is_array($value) => self::withoutPersonalData($value),
                is_string($value) => self::redact($value),
                default => $value,
            };
        }

        return $clean;
    }

    /** E-mails, Spanish phone numbers, DNI/NIE and IBAN replaced by a placeholder (a free-text query may carry them). */
    public static function redact(string $text): string
    {
        return (string) preg_replace(
            ['/[^\s@<>()]+@[^\s@<>()]+\.[a-z]{2,}/i', '/\bES\d{2}(?:\s?\d{4}){5}\b/i', '/\b[XYZ]?\d{7,8}[A-Z]\b/i', '/(?<!\d|\d[.,])(?:\+?34[\s-]?)?[6789](?:[\s-]?\d){8}(?!\d|[.,]\d)/'],
            ['[correo]', '[cuenta]', '[documento]', '[teléfono]'],
            $text,
        );
    }

    /**
     * The facts' numbers written as the texts write them (thousands with «.», decimals with «,»), the shape
     * onlyKnownNumbers() expects: JSON's «2450.5» or «[60,90]» would otherwise be misread.
     *
     * @param  array<array-key, mixed>  $facts
     */
    public static function figures(array $facts): string
    {
        $lines = [];
        array_walk_recursive($facts, function (mixed $value) use (&$lines): void {
            if (is_int($value) || is_float($value)) {
                $plain = rtrim(rtrim(sprintf('%.6F', $value), '0'), '.');
                $decimals = str_contains($plain, '.') ? strlen(substr($plain, strpos($plain, '.') + 1)) : 0;
                $lines[] = number_format((float) $value, $decimals, ',', '.');
            } elseif (is_string($value)) {
                $lines[] = $value;
            }
        });

        return implode("\n", $lines);
    }

    private function provider(): string
    {
        return $this->ai instanceof AiClient
            ? (string) (AiSetting::query()->value('provider') ?? 'openrouter')
            : class_basename($this->ai);
    }
}
