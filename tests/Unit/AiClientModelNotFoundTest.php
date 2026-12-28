<?php

declare(strict_types=1);

use App\Ai\AiClient;
use App\Ai\AiQuotaExceeded;
use App\Ai\AiUnavailable;
use App\Models\AiSetting;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/** @param array<string, mixed> $settings */
function aiClientWith(array $settings = []): AiClient
{
    return new AiClient((new AiSetting())->forceFill([
        'provider' => 'openrouter',
        'openrouter_api_key' => 'clave-ficticia',
        'writing_model' => 'prueba/retirado:free',
        ...$settings,
    ]));
}

const WITH_OPENCODE = ['opencode_api_key' => 'clave-ficticia', 'opencode_model' => 'alternativo'];
const WITH_PAID = ['paid_fallback_model' => 'prueba/pago', 'paid_fallback_authorized' => true];

/** @param array<string, array{int, string}> $answers model => [status, text]; a model not listed must not be called */
function fakeModels(array $answers): void
{
    Http::preventStrayRequests();
    Http::fake(function (Request $request) use ($answers) {
        [$status, $text] = $answers[$request['model']];

        return $status === 200
            ? Http::response(['model' => $request['model'], 'choices' => [['message' => ['content' => $text]]]])
            : Http::response(['error' => ['message' => $text]], $status);
    });
}

/** @return list<string> */
function askedModels(): array
{
    return Http::recorded()->map(fn (array $pair): string => $pair[0]['model'])->all();
}

// timeout: one attempt only, so the 429 cases do not wait between retries.
function completeWriting(AiClient $client, bool $paidFallback = true): string
{
    return $client->complete('writing', 'sistema', 'texto ficticio', paidFallback: $paidFallback, timeout: 5)['content'];
}

it('uses the configured alternative when the model is not available', function (): void {
    fakeModels(['prueba/retirado:free' => [404, 'No endpoints found'], 'alternativo' => [200, 'respuesta']]);

    expect(completeWriting(aiClientWith([...WITH_OPENCODE, ...WITH_PAID])))->toBe('respuesta')
        ->and(askedModels())->toBe(['prueba/retirado:free', 'alternativo']);
});

it('reports the model and the 404 when there is no alternative', function (): void {
    fakeModels(['prueba/retirado:free' => [404, 'No endpoints found']]);

    try {
        completeWriting(aiClientWith());
        $this->fail('A 404 without an alternative must be reported.');
    } catch (AiUnavailable $e) {
        expect($e)->not->toBeInstanceOf(AiQuotaExceeded::class)
            ->and($e->getMessage())->toContain('prueba/retirado:free', 'HTTP 404', 'No endpoints found');
    }
    expect(askedModels())->toBe(['prueba/retirado:free']);
});

it('uses the paid model after a 404 only when it is authorized', function (): void {
    fakeModels(['prueba/retirado:free' => [404, 'No endpoints found'], 'prueba/pago' => [200, 'de pago']]);

    expect(completeWriting(aiClientWith(WITH_PAID)))->toBe('de pago');
});

it('never calls the paid model after a 404 without authorization', function (array $settings, bool $paidFallback): void {
    fakeModels(['prueba/retirado:free' => [404, 'No endpoints found'], 'prueba/pago' => [200, 'de pago']]);

    expect(fn () => completeWriting(aiClientWith($settings), $paidFallback))->toThrow(AiUnavailable::class, 'HTTP 404')
        ->and(askedModels())->toBe(['prueba/retirado:free']);
})->with([
    'not authorized in the settings' => [[...WITH_PAID, 'paid_fallback_authorized' => false], true],
    'refused by the caller' => [WITH_PAID, false],
]);

it('still reports the 404, not a used-up quota, when the alternatives have no quota', function (): void {
    fakeModels(['prueba/retirado:free' => [404, 'No endpoints found'], 'alternativo' => [429, 'rate limit'], 'prueba/pago' => [402, 'credits']]);

    expect(fn () => completeWriting(aiClientWith([...WITH_OPENCODE, ...WITH_PAID])))->toThrow(AiUnavailable::class, 'HTTP 404');
});

it('keeps the used-up quota as it was', function (int $status): void {
    fakeModels(['prueba/retirado:free' => [$status, 'x'], 'alternativo' => [200, 'respuesta'], 'prueba/pago' => [402, 'y']]);

    expect(completeWriting(aiClientWith(WITH_OPENCODE)))->toBe('respuesta')
        ->and(fn () => completeWriting(aiClientWith()))->toThrow(AiQuotaExceeded::class, 'prueba/retirado:free')
        ->and(fn () => completeWriting(aiClientWith(WITH_PAID)))->toThrow(AiQuotaExceeded::class, 'prueba/pago');
})->with([402, 429]);

it('does not use the alternatives for other errors', function (): void {
    fakeModels(['prueba/retirado:free' => [503, 'caído'], 'alternativo' => [200, 'respuesta']]);

    expect(fn () => completeWriting(aiClientWith(WITH_OPENCODE)))->toThrow(AiUnavailable::class, 'HTTP 503')
        ->and(askedModels())->toBe(['prueba/retirado:free']);
});
