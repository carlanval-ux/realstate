<?php

declare(strict_types=1);

namespace App\Ai;

use App\Ai\Contracts\TextCompleter;
use App\Models\AiSetting;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * OpenAI-compatible chat client: OpenRouter by default, OpenAI directly as the alternative (the same
 * request format the existing GeneratePropertyDescription integration uses).
 */
final class AiClient implements TextCompleter
{
    public const OPENROUTER_URL = 'https://openrouter.ai/api/v1';

    /**
     * OpenCode Go, OpenAI-compatible chat endpoint (Bearer key from the OpenCode Console). Go models
     * (e.g. deepseek-v4.1-flash) need a session id and a client name; the «-free» ones only work inside OpenCode.
     */
    public const OPENCODE_URL = 'https://opencode.ai/inference/go/openai/v1/chat/completions';

    /**
     * OpenRouter answered «free-models-per-day»: its free models are not asked again until 00:00 UTC, when the daily
     * allowance resets, while OpenCode can answer instead (each refused call otherwise waits ~35 s in retries).
     */
    public const FREE_DAY_USED = 'clarto.ai.openrouter-gratis-agotado';

    public function __construct(private readonly AiSetting $settings) {}

    private static function isFreeOpenRouterModel(string $model): bool
    {
        return str_ends_with($model, ':free') || $model === 'openrouter/free';
    }

    public static function make(): self
    {
        return new self(AiSetting::current());
    }

    /** Same client for reading only: no settings row is created just to check (module status, buttons). */
    public static function forReading(): self
    {
        return new self(AiSetting::query()->first() ?? AiSetting::defaults());
    }

    public function missingConfiguration(): ?string
    {
        return blank($this->settings->apiKey())
            ? __('No AI provider key: AI drafting and translation are unavailable (texts can still be written by hand).')
            : null;
    }

    /**
     * «analysis» (Inteligencia inmobiliaria, app/Intelligence/Ai): the writing model unless the flow names one, a low
     * temperature, and OpenRouter is asked to report the call's cost. «writing» and «translation» send exactly what
     * they sent before; every answer now also carries the token counts and cost the provider reports (null if not).
     *
     * @param  'writing'|'translation'|'analysis'  $task
     * @return array{content: string, model: string, usage: array{entrada: ?int, salida: ?int, coste: ?float}}
     */
    public function complete(string $task, string $system, string $user, ?string $model = null, bool $paidFallback = true, ?int $timeout = null): array
    {
        $model ??= $task === 'translation' ? $this->settings->translation_model : $this->settings->writing_model;
        if (blank($model)) {
            throw new AiUnavailable(__('No AI model is configured for this task.'));
        }

        $temperature = match ($task) {
            'writing' => 0.5,
            'analysis' => 0.1,
            default => 0.2,
        };
        $usage = $task === 'analysis';
        try {
            if ($this->openCodeConfigured() && self::isFreeOpenRouterModel($model) && Cache::has(self::FREE_DAY_USED)) {
                throw new AiQuotaExceeded(__('The AI quota is used up (:what, HTTP :s). What was already generated is saved; try again later or choose another model.', ['what' => $model, 's' => 429]));
            }

            return $this->request($model, $system, $user, $temperature, $timeout, usage: $usage);
        } catch (AiQuotaExceeded|AiEmptyAnswer|AiModelNotFound $quota) {
            // 1st alternative: OpenCode (its API models; free ones only work inside the OpenCode client).
            if ($this->openCodeConfigured()) {
                try {
                    return $this->request((string) $this->settings->opencode_model, $system, $user, $temperature, $timeout, self::OPENCODE_URL, (string) $this->settings->opencode_api_key);
                } catch (AiEmptyAnswer $empty) {
                    $quota = $empty;   // a one-off empty answer, not a quota: callers keep using the AI for the next item
                } catch (AiQuotaExceeded) {
                    // falls through to the paid model
                }
            }
            // 2nd alternative: the authorized paid OpenRouter model.
            $fallback = $this->settings->paid_fallback_model;
            if ($paidFallback && $this->settings->paid_fallback_authorized && filled($fallback) && $fallback !== $model) {
                try {
                    return $this->request($fallback, $system, $user, $temperature, $timeout, usage: $usage);
                } catch (AiQuotaExceeded $paid) {
                    // An empty answer or a missing model stays one: the paid model without credits must not pause the whole import.
                    throw $quota instanceof AiQuotaExceeded ? $paid : $quota;
                }
            }
            throw $quota;
        }
    }

    /** OpenCode as alternative: its API key and a model id entered in Providers → AI. */
    public function openCodeConfigured(): bool
    {
        return filled($this->settings->opencode_api_key) && filled($this->settings->opencode_model);
    }

    /** @return list<string> human-readable lines */
    public function testConnection(): array
    {
        $lines = [__('Provider: :p', ['p' => AiSetting::PROVIDERS[$this->settings->provider] ?? $this->settings->provider])];

        if ($this->settings->provider === 'openrouter') {
            $key = $this->http()->get(self::OPENROUTER_URL.'/key');
            $this->guard($key, 'openrouter/key');
            $data = (array) $key->json('data');
            $lines[] = __('Key: :label · used :usage · limit :limit · free tier: :free', [
                'label' => $data['label'] ?? '—',
                'usage' => $data['usage'] ?? 0,
                'limit' => $data['limit'] ?? __('none'),
                'free' => ($data['is_free_tier'] ?? false) ? __('yes') : __('no'),
            ]);
        }

        foreach (['writing', 'translation'] as $task) {
            $reply = $this->complete($task, 'Reply with the single word OK.', 'OK?');
            $lines[] = __(':task: :model → :reply', ['task' => __($task === 'writing' ? 'Writing' : 'Translation'), 'model' => $reply['model'], 'reply' => mb_strimwidth(trim($reply['content']), 0, 40, '…')]);
        }
        if ($this->openCodeConfigured()) {
            try {
                $reply = $this->request((string) $this->settings->opencode_model, 'Reply with the single word OK.', 'OK?', 0.2, 30, self::OPENCODE_URL, (string) $this->settings->opencode_api_key);
                $lines[] = 'OpenCode: '.$reply['model'].' → '.mb_strimwidth(trim($reply['content']), 0, 40, '…');
            } catch (AiUnavailable $e) {
                $lines[] = 'OpenCode: '.$e->getMessage();
            }
        }

        return $lines;
    }

    /** @return array<string, string> OpenRouter free models (id => name), cached for an hour; empty if unreachable. */
    public static function freeModels(): array
    {
        return Cache::remember('clarto.ai.free-models', 3600, function (): array {
            try {
                $models = (array) Http::timeout(15)->get(self::OPENROUTER_URL.'/models')->json('data');
            } catch (ConnectionException) {
                return [];
            }

            return collect($models)
                ->filter(fn (array $m): bool => (string) data_get($m, 'pricing.prompt') === '0' && (string) data_get($m, 'pricing.completion') === '0')
                ->mapWithKeys(fn (array $m): array => [$m['id'] => $m['name'] ?? $m['id']])
                ->sortKeys()->all();
        });
    }

    /**
     * @param  int|null  $timeout  seconds; when given, one attempt only (a caller in a hurry, e.g. a queued job, prefers no answer to a late one)
     * @param  bool  $usage  ask OpenRouter for the call's cost (analysis only, so the other tasks' requests stay as they were)
     * @return array{content: string, model: string, usage: array{entrada: ?int, salida: ?int, coste: ?float}}
     */
    private function request(string $model, string $system, string $user, float $temperature, ?int $timeout = null, ?string $endpoint = null, ?string $key = null, bool $usage = false): array
    {
        $url = $endpoint ?? ($this->settings->provider === 'openai'
            ? (string) config('services.openai.endpoint', 'https://api.openai.com/v1/chat/completions')
            : self::OPENROUTER_URL.'/chat/completions');

        $body = [
            'model' => $model,
            'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]],
            'temperature' => $temperature,
            'max_tokens' => 4000,
        ];
        if ($endpoint === self::OPENCODE_URL) {
            // DeepSeek on OpenCode Go spent all 4000 tokens thinking and answered nothing (02/12/2026); writing needs no reasoning.
            $body['thinking'] = ['type' => 'disabled'];
        }
        if ($endpoint === null && $this->settings->provider === 'openrouter') {
            // Reasoning models would otherwise spend the answer thinking (empty content); ignored by the others.
            $body['reasoning'] = ['effort' => 'low', 'exclude' => true];
            if ($usage) {
                $body['usage'] = ['include' => true];
            }
        }

        // Free models are rate-limited per minute: wait and retry twice before reporting the quota as used up.
        $waits = $timeout === null ? [0, 10, 25] : [0];
        foreach ($waits as $attempt => $wait) {
            if ($wait > 0) {
                sleep($wait);
            }
            try {
                $http = $this->http($key);
                if ($endpoint === self::OPENCODE_URL) {
                    // Stable per kind of task (same system prompt), so OpenCode can route and cache it.
                    $http = $http->withHeaders(['User-Agent' => 'clarto-panel/1.0', 'x-opencode-session' => 'clarto-'.substr(md5($system), 0, 16)]);
                }
                $response = $http->connectTimeout(min(10, $timeout ?? 10))->timeout($timeout ?? 180)->post($url, $body);
            } catch (ConnectionException $e) {
                throw new AiUnavailable(__('The AI provider did not answer: :m', ['m' => $e->getMessage()]));
            }
            if ($endpoint === null && $response->status() === 429 && str_contains($response->body(), 'per-day')) {
                Cache::put(self::FREE_DAY_USED, true, now('UTC')->addDay()->startOfDay());   // a daily cap: retrying in seconds is useless

                break;
            }
            if ($response->status() !== 429 || $attempt === count($waits) - 1) {
                break;
            }
        }

        $this->guard($response, $model);
        $content = $response->json('choices.0.message.content');
        if (! is_string($content) || trim($content) === '') {
            throw new AiEmptyAnswer(__('The model :model returned an empty answer.', ['model' => $model]));
        }

        $number = fn (string $path): mixed => is_numeric($response->json($path)) ? $response->json($path) : null;

        return ['content' => $content, 'model' => (string) ($response->json('model') ?: $model), 'usage' => [
            'entrada' => ($n = $number('usage.prompt_tokens')) !== null ? (int) $n : null,
            'salida' => ($n = $number('usage.completion_tokens')) !== null ? (int) $n : null,
            'coste' => ($n = $number('usage.cost')) !== null ? (float) $n : null,
        ]];
    }

    private function http(?string $key = null)
    {
        $key ??= $this->settings->apiKey();
        if (blank($key)) {
            throw new AiUnavailable(__('The API key for :p is not configured (Platform settings → Artificial intelligence).', ['p' => AiSetting::PROVIDERS[$this->settings->provider] ?? $this->settings->provider]));
        }

        return Http::withToken((string) $key)->acceptJson()->withHeaders([
            'HTTP-Referer' => 'https://clarto.es',
            'X-Title' => 'CLARTO Gestion Inmobiliaria',
        ]);
    }

    private function guard(Response $response, string $what): void
    {
        if ($response->successful() && $response->json('error') === null) {
            return;
        }

        $status = $response->status();
        $message = (string) ($response->json('error.message') ?? $response->body());
        if (in_array($status, [402, 429], true) || preg_match('/rate.?limit|quota|credit|insufficient/i', $message)) {
            throw new AiQuotaExceeded(__('The AI quota is used up (:what, HTTP :s). What was already generated is saved; try again later or choose another model.', ['what' => $what, 's' => $status]));
        }

        $rejected = __('The AI provider rejected the request (:what, HTTP :s): :m', ['what' => $what, 's' => $status, 'm' => mb_strimwidth($message, 0, 200, '…')]);

        throw $status === 404 ? new AiModelNotFound($rejected) : new AiUnavailable($rejected);
    }
}
