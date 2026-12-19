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

beforeEach(function () {
    Sleep::fake();
    $this->registry = new ProviderRegistry();
    $this->user = User::factory()->create();
    $this->team = Team::factory()->create(['user_id' => $this->user->id]);
    $this->query = new MarketQuery(tipologia: 'piso', municipioIne: '46250', filtros: ['dormitorios_min' => 2]);
    config(['inteligencia.lystos.modo' => 'http', 'inteligencia.idealista.modo' => 'http', 'inteligencia.casafari.modo' => 'http',
        'inteligencia.lystos.limite_mensual' => null, 'inteligencia.casafari.limite_mensual' => null]);
    foreach ([['clarto', false], ['casafari', true], ['lystos', true]] as [$key, $paid]) {
        $this->registry->register($this->{$key} = new IiFakeProvider($key, $paid));
    }
});

it('asks the providers in priority order, Lystos first by default', function () {
    $result = $this->registry->query(ListingSource::class, $this->query, $this->team->id, $this->user);

    expect(array_slice($this->registry->order(), 0, 3))->toBe(['lystos', 'idealista', 'casafari'])
        ->and($result->used)->toBe(['lystos', 'casafari', 'clarto'])
        ->and(array_map(fn (Observation $o): string => $o->source, $result->observations))->toBe(['lystos', 'casafari', 'clarto'])
        ->and($result->missing)->toBe([])
        ->and($result->simulado)->toBeFalse()
        ->and($result->observations[0]->atributos['municipio_ine'])->toBe('46250');

    config(['inteligencia.orden' => ['clarto', 'casafari', 'lystos']]);
    expect($this->registry->query(ListingSource::class, $this->query, $this->team->id, $this->user)->used)->toBe(['clarto', 'casafari', 'lystos']);
});

it('skips a provider that is off and marks simulated answers', function () {
    config(['inteligencia.casafari.modo' => 'off', 'inteligencia.lystos.modo' => 'simulado']);
    $result = $this->registry->query(ListingSource::class, $this->query, $this->team->id, $this->user);

    expect($result->used)->toBe(['lystos', 'clarto'])
        ->and($this->casafari->calls)->toBe(0)
        ->and($result->simulado)->toBeTrue()
        ->and($result->observations[0]->simulado)->toBeTrue()
        ->and($result->observations[1]->simulado)->toBeFalse()
        ->and(Usage::query()->where('source_id', Source::key('lystos')->id)->exists())->toBeFalse();
});

it('records queries and cost per provider, user and month', function () {
    $this->registry->query(ListingSource::class, $this->query, $this->team->id, $this->user);
    $this->registry->query(ListingSource::class, $this->query, $this->team->id, $this->user);

    $row = Usage::query()->where(['team_id' => $this->team->id, 'user_id' => $this->user->id, 'source_id' => Source::key('lystos')->id, 'mes' => now()->format('Y-m')])->first();
    expect($row->consultas)->toBe(2)->and($row->coste)->toBe(0.5)->and($row->fallos)->toBe(0)
        ->and(Usage::queriesThisMonth($this->team->id, $this->user->id, Source::key('clarto')->id))->toBe(2);
});

it('retries a failing provider three times with a growing wait and goes on without it, never logging the key', function () {
    config(['inteligencia.lystos.api_key' => 'lys-secret-key-9876']);
    Log::spy();
    $this->registry->register($failing = new IiFakeProvider('lystos', true, failures: 99, error: 'cURL error 28 https://api.lystos.test/?api_key=lys-secret-key-9876'));

    $result = $this->registry->query(ListingSource::class, $this->query, $this->team->id, $this->user);

    expect($failing->calls)->toBe(4)
        ->and($result->used)->toBe(['casafari', 'clarto'])
        ->and($result->missing)->toHaveCount(1)
        ->and($result->missing[0]['source'])->toBe('lystos')
        ->and($result->missing[0]['reason'])->toContain('Lystos')->not->toContain('lys-secret-key-9876')
        ->and(Usage::query()->where('source_id', Source::key('lystos')->id)->value('fallos'))->toBe(1);
    Sleep::assertSequence([Sleep::for(1)->seconds(), Sleep::for(2)->seconds(), Sleep::for(4)->seconds()]);
    Log::shouldHaveReceived('warning')->times(4)->withArgs(fn (string $message, array $context): bool => ! str_contains(json_encode($context), 'lys-secret-key-9876'));
});

it('uses a provider that recovers after a retry', function () {
    $this->registry->register($flaky = new IiFakeProvider('lystos', true, failures: 2));

    $result = $this->registry->query(ListingSource::class, $this->query, $this->team->id, $this->user);

    expect($flaky->calls)->toBe(3)->and($result->used)->toBe(['lystos', 'casafari', 'clarto'])->and($result->missing)->toBe([]);
});

it('refuses a paid provider over its monthly limit and never falls silently to another paid one', function () {
    config(['inteligencia.lystos.limite_mensual' => 2]);
    Usage::record($this->team->id, $this->user->id, Source::key('lystos')->id, queries: 2);

    $result = $this->registry->query(ListingSource::class, $this->query, $this->team->id, $this->user);

    expect($this->lystos->calls)->toBe(0)
        ->and($this->casafari->calls)->toBe(0)
        ->and($result->used)->toBe(['clarto'])
        ->and(array_column($result->missing, 'source'))->toBe(['lystos', 'casafari'])
        ->and($result->missing[0]['reason'])->toBe(__('inteligencia.errores.limite', ['fuente' => 'Lystos', 'limite' => 2]))
        ->and($result->missing[1]['reason'])->toContain('Lystos');
    expect(fn () => $this->registry->ensureWithinLimit($this->lystos, $this->team->id, $this->user))->toThrow(UsageLimitReached::class);

    // Another person of the team still has their own quota.
    $colleague = User::factory()->create();
    expect($this->registry->query(ListingSource::class, $this->query, $this->team->id, $colleague)->used)->toBe(['lystos', 'casafari', 'clarto']);
});

it('tests the connection from «Proveedores de servicios» through the registry', function () {
    app()->instance(ProviderRegistry::class, $this->registry);

    expect(ProviderSettings::test('lystos', 'prueba@clarto.test'))->toBe(['ok' => true, 'lines' => ['lystos ok (http)']])
        ->and(ProviderSettings::test('idealista_data', 'prueba@clarto.test')['ok'])->toBeFalse();
    config(['inteligencia.casafari.modo' => 'off']);
    expect(ProviderSettings::test('casafari', 'prueba@clarto.test')['lines'])->toBe([__('inteligencia.registro.apagado')])
        ->and(ProviderSettings::fields('lystos'))->toHaveKeys(['modo', 'url', 'api_key', 'limite_mensual'])
        ->and(ProviderSettings::fields('lystos')['api_key']['type'])->toBe('secret');
});

it('saves the provider keys encrypted and never shows them', function () {
    ProviderSettings::save('lystos', ['api_key' => 'lys-panel-key-4321', 'modo' => 'simulado'], 'prueba@clarto.test');

    $stored = ProviderSetting::query()->where('key', 'inteligencia.lystos.api_key')->first();
    expect(config('inteligencia.lystos.api_key'))->toBe('lys-panel-key-4321')
        ->and(config('inteligencia.lystos.modo'))->toBe('simulado')
        ->and($stored->getRawOriginal('value'))->not->toContain('lys-panel-key-4321')
        ->and(ProviderSettings::formState()['lystos']['api_key'])->toBeNull()
        ->and(ProviderSettings::mask('lystos', 'api_key'))->toBe(__('proveedores.guardada', ['fin' => '4321']))
        ->and(ProviderSettingEvent::query()->where('provider', 'lystos')->pluck('detail')->implode(' '))->not->toContain('lys-panel-key-4321');
});
