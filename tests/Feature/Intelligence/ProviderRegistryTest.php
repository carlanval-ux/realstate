<?php

use App\Intelligence\Data\Contracts\ListingSource;
use App\Intelligence\Data\Contracts\MarketQuery;
use App\Intelligence\Data\Contracts\Observation;
use App\Intelligence\Data\Contracts\Provenance;
use App\Intelligence\Data\Contracts\ProviderMode;
use App\Intelligence\Data\Contracts\UsageLimitReached;
use App\Intelligence\Data\Models\Source;
use App\Intelligence\Data\Models\Usage;
use App\Intelligence\Data\ProviderRegistry;
use App\Models\ProviderSetting;
use App\Models\ProviderSettingEvent;
use App\Models\User;
use App\Support\ProviderSettings;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Liberu\Foundation\Organizations\Models\Team;

/** A fake provider for the tests: answers one listing, or fails the first $failures calls. */
final class IiFakeProvider implements ListingSource
{
    public int $calls = 0;

    public function __construct(private string $key, private bool $paid, private int $failures = 0, private string $error = 'timeout') {}

    public function key(): string
    {
        return $this->key;
    }

    public function isPaid(): bool
    {
        return $this->paid;
    }

    public function cost(string $capability): float
    {
        return $this->paid ? 0.25 : 0.0;
    }

    public function ping(ProviderMode $mode): string
    {
        return "{$this->key} ok ({$mode->value})";
    }

    public function listings(MarketQuery $query, ProviderMode $mode): array
    {
        if (++$this->calls <= $this->failures) {
            throw new RuntimeException($this->error);
        }

        return [new Observation($this->key, Observation::LISTING, Provenance::Observado, now(), ['precio' => 200000, 'municipio_ine' => $query->municipioIne], "{$this->key}-1")];
    }
}

/** The default order after #221: only direct sources, no paid API. */
const II_DIRECT_ORDER = ['catastro', 'mivau', 'ine', 'registradores', 'mvi', 'gva', 'valencia', 'notariado', 'clarto', 'manual'];

beforeEach(function () {
    Sleep::fake();
    $this->registry = new ProviderRegistry();
    $this->user = User::factory()->create();
    $this->team = Team::factory()->create(['user_id' => $this->user->id]);
    $this->query = new MarketQuery(tipologia: 'piso', municipioIne: '46250', filtros: ['dormitorios_min' => 2]);
    // No paid API is hired (#221). The registry still serves one if it ever is: idealista/data (its tab stays) and a
    // hypothetical future API, registered without touching the module.
    Source::query()->create(['clave' => 'api_futura', 'nombre' => 'API futura', 'tipo_dato' => 'anuncios', 'procedencia' => 'observado',
        'estado' => 'pendiente', 'usos' => array_fill_keys(Source::USES, 'pendiente')]);
    config(['inteligencia.idealista.modo' => 'http', 'inteligencia.idealista.limite_mensual' => null,
        'inteligencia.api_futura' => ['modo' => 'http', 'limite_mensual' => null]]);
    foreach ([['clarto', false], ['idealista', true], ['api_futura', true]] as [$key, $paid]) {
        $this->registry->register($this->{$key} = new IiFakeProvider($key, $paid));
    }
});

it('asks the direct sources first by default and a paid API only after them', function () {
    $result = $this->registry->query(ListingSource::class, $this->query, $this->team->id, $this->user);

    expect(config('inteligencia.orden'))->toBe(II_DIRECT_ORDER)
        ->and($this->registry->order())->toBe([...II_DIRECT_ORDER, 'idealista', 'api_futura'])
        ->and($this->registry->order())->not->toContain('lystos')->not->toContain('casafari')
        ->and($result->used)->toBe(['clarto', 'idealista', 'api_futura'])
        ->and(array_map(fn (Observation $o): string => $o->source, $result->observations))->toBe(['clarto', 'idealista', 'api_futura'])
        ->and($result->missing)->toBe([])
        ->and($result->simulado)->toBeFalse()
        ->and($result->observations[0]->atributos['municipio_ine'])->toBe('46250');

    config(['inteligencia.orden' => ['api_futura', 'idealista', 'clarto']]);
    expect($this->registry->query(ListingSource::class, $this->query, $this->team->id, $this->user)->used)->toBe(['api_futura', 'idealista', 'clarto']);
});

it('skips a provider that is off and marks simulated answers', function () {
    config(['inteligencia.api_futura.modo' => 'off', 'inteligencia.idealista.modo' => 'simulado']);
    $result = $this->registry->query(ListingSource::class, $this->query, $this->team->id, $this->user);

    expect($result->used)->toBe(['clarto', 'idealista'])
        ->and($this->api_futura->calls)->toBe(0)
        ->and($result->simulado)->toBeTrue()
        ->and($result->observations[0]->simulado)->toBeFalse()
        ->and($result->observations[1]->simulado)->toBeTrue()
        ->and(Usage::query()->where('source_id', Source::key('idealista')->id)->exists())->toBeFalse();
});

it('records queries and cost per provider, user and month', function () {
    $this->registry->query(ListingSource::class, $this->query, $this->team->id, $this->user);
    $this->registry->query(ListingSource::class, $this->query, $this->team->id, $this->user);

    $row = Usage::query()->where(['team_id' => $this->team->id, 'user_id' => $this->user->id, 'source_id' => Source::key('idealista')->id, 'mes' => now()->format('Y-m')])->first();
    expect($row->consultas)->toBe(2)->and($row->coste)->toBe(0.5)->and($row->fallos)->toBe(0)
        ->and(Usage::queriesThisMonth($this->team->id, $this->user->id, Source::key('clarto')->id))->toBe(2);
});

it('retries a failing provider three times with a growing wait and goes on without it, never logging the key', function () {
    config(['inteligencia.idealista.api_key' => 'ide-secret-key-9876']);
    Log::spy();
    $this->registry->register($failing = new IiFakeProvider('idealista', true, failures: 99, error: 'cURL error 28 https://api.idealista.test/?apikey=ide-secret-key-9876'));

    $result = $this->registry->query(ListingSource::class, $this->query, $this->team->id, $this->user);

    expect($failing->calls)->toBe(4)
        ->and($result->used)->toBe(['clarto', 'api_futura'])
        ->and($result->missing)->toHaveCount(1)
        ->and($result->missing[0]['source'])->toBe('idealista')
        ->and($result->missing[0]['reason'])->toContain('idealista/data')->not->toContain('ide-secret-key-9876')
        ->and(Usage::query()->where('source_id', Source::key('idealista')->id)->value('fallos'))->toBe(1);
    Sleep::assertSequence([Sleep::for(1)->seconds(), Sleep::for(2)->seconds(), Sleep::for(4)->seconds()]);
    Log::shouldHaveReceived('warning')->times(4)->withArgs(fn (string $message, array $context): bool => ! str_contains(json_encode($context), 'ide-secret-key-9876'));
});

it('uses a provider that recovers after a retry', function () {
    $this->registry->register($flaky = new IiFakeProvider('idealista', true, failures: 2));

    $result = $this->registry->query(ListingSource::class, $this->query, $this->team->id, $this->user);

    expect($flaky->calls)->toBe(3)->and($result->used)->toBe(['clarto', 'idealista', 'api_futura'])->and($result->missing)->toBe([]);
});

it('refuses a paid provider over its monthly limit and never falls silently to another paid one', function () {
    config(['inteligencia.idealista.limite_mensual' => 2]);
    Usage::record($this->team->id, $this->user->id, Source::key('idealista')->id, queries: 2);

    $result = $this->registry->query(ListingSource::class, $this->query, $this->team->id, $this->user);

    expect($this->idealista->calls)->toBe(0)
        ->and($this->api_futura->calls)->toBe(0)
        ->and($result->used)->toBe(['clarto'])
        ->and(array_column($result->missing, 'source'))->toBe(['idealista', 'api_futura'])
        ->and($result->missing[0]['reason'])->toBe(__('inteligencia.errores.limite', ['fuente' => 'idealista/data', 'limite' => 2]))
        ->and($result->missing[1]['reason'])->toContain('idealista/data');
    expect(fn () => $this->registry->ensureWithinLimit($this->idealista, $this->team->id, $this->user))->toThrow(UsageLimitReached::class);

    // Another person of the team still has their own quota.
    $colleague = User::factory()->create();
    expect($this->registry->query(ListingSource::class, $this->query, $this->team->id, $colleague)->used)->toBe(['clarto', 'idealista', 'api_futura']);
});

it('has no Lystos tab and tests idealista/data through the registry', function () {
    app()->instance(ProviderRegistry::class, $this->registry);

    expect(ProviderSettings::FIELDS)->not->toHaveKey('lystos')->toHaveKeys(['idealista_data', 'casafari', 'inteligencia'])
        ->and(ProviderSettings::INTELLIGENCE_TABS)->toBe(['idealista_data' => 'idealista'])
        ->and(config('inteligencia'))->not->toHaveKey('lystos')->not->toHaveKey('casafari')
        ->and(ProviderSettings::test('idealista_data', 'prueba@clarto.test'))->toBe(['ok' => true, 'lines' => ['idealista ok (http)']])
        ->and(ProviderSettings::test('lystos', 'prueba@clarto.test')['ok'])->toBeFalse()
        ->and(ProviderSettings::fields('idealista_data')['api_key']['type'])->toBe('secret');
    config(['inteligencia.idealista.modo' => 'off']);
    expect(ProviderSettings::test('idealista_data', 'prueba@clarto.test')['lines'])->toBe([__('inteligencia.registro.apagado')])
        ->and(__('proveedores.pestanas'))->not->toHaveKey('lystos');
});

it('keeps the CASAFARI key encrypted and checks it without spending tokens', function () {
    Http::preventStrayRequests();
    Http::fake(['platform.casafari.com/v1/account' => Http::sequence()
        ->push(['account_id' => 'a', 'plan' => ['label' => 'Free'], 'standing' => 'ok', 'can_call' => true])
        ->push(['account_id' => 'a', 'plan' => ['label' => 'Free'], 'standing' => 'ok', 'can_call' => false, 'blocked_reason' => 'no_tokens'])
        ->push(['status' => 401, 'code' => 'invalid_credential', 'detail' => 'Unknown key cf_sk_prueba_4321'], 401)]);

    expect(ProviderSettings::test('casafari', null))->toBe(['ok' => false, 'lines' => [__('proveedores.prueba.casafari_sin_clave')]]);
    Http::assertNothingSent();

    ProviderSettings::save('casafari', ['key' => 'cf_sk_prueba_4321'], 'prueba@clarto.test');
    $refused = null;
    expect(ProviderSetting::query()->where('key', 'services.casafari.key')->first()->getRawOriginal('value'))->not->toContain('cf_sk_prueba')
        ->and(ProviderSettings::formState()['casafari']['key'])->toBeNull()
        ->and(ProviderSettings::test('casafari', null))->toBe(['ok' => true, 'lines' => [__('proveedores.prueba.casafari_ok', ['plan' => 'Free'])]])
        ->and(ProviderSettings::test('casafari', null))->toBe(['ok' => false, 'lines' => [__('proveedores.prueba.casafari_bloqueada', ['motivo' => 'no_tokens'])]])
        ->and($refused = ProviderSettings::test('casafari', null))->toMatchArray(['ok' => false])
        ->and(implode(' ', $refused['lines']))->not->toContain('cf_sk_prueba');
    Http::assertSent(fn ($request): bool => $request->hasHeader('Authorization', 'Bearer cf_sk_prueba_4321') && ! str_contains($request->url(), 'cf_sk'));
});

it('saves the provider keys encrypted and never shows them', function () {
    ProviderSettings::save('idealista_data', ['api_key' => 'ide-panel-key-4321', 'modo' => 'simulado'], 'prueba@clarto.test');

    $stored = ProviderSetting::query()->where('key', 'inteligencia.idealista.api_key')->first();
    expect(config('inteligencia.idealista.api_key'))->toBe('ide-panel-key-4321')
        ->and(config('inteligencia.idealista.modo'))->toBe('simulado')
        ->and($stored->getRawOriginal('value'))->not->toContain('ide-panel-key-4321')
        ->and(ProviderSettings::formState()['idealista_data']['api_key'])->toBeNull()
        ->and(ProviderSettings::mask('idealista_data', 'api_key'))->toBe(__('proveedores.guardada', ['fin' => '4321']))
        ->and(ProviderSettingEvent::query()->where('provider', 'idealista_data')->pluck('detail')->implode(' '))->not->toContain('ide-panel-key-4321');
});
