<?php

declare(strict_types=1);

namespace App\Intelligence\Data;

use App\Intelligence\Data\Contracts\AvmSource;
use App\Intelligence\Data\Contracts\CadastreSource;
use App\Intelligence\Data\Contracts\ClosedTransactionSource;
use App\Intelligence\Data\Contracts\DataProvider;
use App\Intelligence\Data\Contracts\ListingSource;
use App\Intelligence\Data\Contracts\MarketIndicatorSource;
use App\Intelligence\Data\Contracts\MarketQuery;
use App\Intelligence\Data\Contracts\Observation;
use App\Intelligence\Data\Contracts\ProviderMode;
use App\Intelligence\Data\Contracts\ProviderResult;
use App\Intelligence\Data\Contracts\UsageLimitReached;
use App\Intelligence\Data\Models\Source;
use App\Intelligence\Data\Models\Usage;
use App\Intelligence\IntelligenceAccess;
use App\Models\User;
use App\Support\ProviderSettings;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use InvalidArgumentException;
use Throwable;

/**
 * The data engine's entry to providers (docs/clarto/inteligencia-inmobiliaria.md §4, D5). Adapters register here
 * (one line per block in ClartoIntelligenceServiceProvider::boot()) and the registry decides, for every query:
 *
 *  - order: config('inteligencia.orden'), official sources first by default (no paid API, #221), editable by
 *    «inteligencia.proveedores»;
 *  - mode per provider: off (skipped), simulado (answers marked simulated) or http; sources without a settings tab
 *    (official, our own) are http;
 *  - limit per paid provider, user and month (clarto_ii_usage): once reached the query to it is refused with a clear
 *    reason and no other PAID provider is queried in its place; free sources go on;
 *  - failures: logged without keys, retried up to config('inteligencia.reintentos') times with a growing wait
 *    (1 s, 2 s, 4 s), and the query goes on with the other sources, saying what was missing.
 */
final class ProviderRegistry
{
    /** Capability interface => adapter method. */
    public const CAPABILITIES = [
        ListingSource::class => 'listings',
        ClosedTransactionSource::class => 'closedTransactions',
        MarketIndicatorSource::class => 'indicators',
        AvmSource::class => 'valuation',
        CadastreSource::class => 'cadastre',
    ];

    /** @var array<string, DataProvider> */
    private array $providers = [];

    public function register(DataProvider $provider): void
    {
        $this->providers[$provider->key()] = $provider;
    }

    public function get(string $key): ?DataProvider
    {
        return $this->providers[$key] ?? null;
    }

    /** @return list<string> priority order: the configured one, then registered providers it does not name */
    public function order(): array
    {
        $order = array_values(array_unique(array_filter(array_map('trim', (array) config('inteligencia.orden', [])))));

        return [...$order, ...array_values(array_diff(array_keys($this->providers), $order))];
    }

    public function mode(string $key): ProviderMode
    {
        $settings = config("inteligencia.{$key}");

        return is_array($settings) && array_key_exists('modo', $settings) ? ProviderMode::fromConfig($settings['modo']) : ProviderMode::Http;
    }

    /** @return list<DataProvider> registered providers of a capability, in priority order, not switched off */
    public function providers(string $capability): array
    {
        $this->method($capability);

        return array_values(array_filter(
            array_map(fn (string $key): ?DataProvider => $this->providers[$key] ?? null, $this->order()),
            fn (?DataProvider $p): bool => $p instanceof $capability && $this->mode($p->key()) !== ProviderMode::Off,
        ));
    }

    /** Monthly limit of a provider per user (0 = none). */
    public function limit(string $key): int
    {
        return max(0, (int) config("inteligencia.{$key}.limite_mensual"));
    }

    /** @throws UsageLimitReached */
    public function ensureWithinLimit(DataProvider $provider, int|string $teamId, ?User $user): void
    {
        $limit = $this->limit($provider->key());
        $source = Source::key($provider->key());
        if ($provider->isPaid() && $limit > 0 && $source !== null
            && Usage::queriesThisMonth($teamId, $user?->getKey(), $source->id) >= $limit) {
            throw new UsageLimitReached($source->nombre, $limit);
        }
    }

    /** Asks every provider of the capability, in order, and gathers what they answer. */
    public function query(string $capability, MarketQuery $query, int|string $teamId, ?User $user = null): ProviderResult
    {
        $method = $this->method($capability);
        $observations = $used = $missing = [];
        $simulated = false;
        $paidRefused = null;

        foreach ($this->providers($capability) as $provider) {
            $key = $provider->key();
            $mode = $this->mode($key);
            $source = Source::key($key);

            if ($provider->isPaid() && $mode === ProviderMode::Http) {
                if ($paidRefused !== null) {
                    $missing[] = ['source' => $key, 'reason' => __('inteligencia.registro.no_otro_de_pago', ['fuente' => $paidRefused])];

                    continue;
                }
                try {
                    $this->ensureWithinLimit($provider, $teamId, $user);
                } catch (UsageLimitReached $e) {
                    $paidRefused = $e->source;
                    $missing[] = ['source' => $key, 'reason' => $e->getMessage()];

                    continue;
                }
            }

            $answer = $this->attempt($provider, $method, $query, $mode, $error);
            $count = $mode === ProviderMode::Http && $source !== null;
            if ($answer === null) {
                $missing[] = ['source' => $key, 'reason' => __('inteligencia.registro.fallo', ['fuente' => $source->nombre ?? $key, 'error' => $error])];
                if ($count) {
                    Usage::record($teamId, $user?->getKey(), $source->id, queries: 0, failures: 1);
                }

                continue;
            }
            if ($count) {
                Usage::record($teamId, $user?->getKey(), $source->id, cost: $provider->cost($capability));
            }
            if ($mode === ProviderMode::Simulado) {
                $simulated = true;
                $answer = array_map(fn (Observation $o): Observation => $o->simulado ? $o : new Observation($o->source, $o->kind, $o->procedencia, $o->obtenidoEn, $o->atributos, $o->idExterno, $o->licencia, true, $o->conservarHasta), $answer);
            }
            $used[] = $key;
            array_push($observations, ...$answer);
        }

        return new ProviderResult($observations, $used, $missing, $simulated);
    }

    /**
     * Saves a new priority order (also editable as a list in «Proveedores de servicios» → Inteligencia).
     *
     * @param  list<string>  $keys
     *
     * @throws AuthorizationException without «inteligencia.proveedores»
     */
    public function setOrder(array $keys, User $user, int|string $teamId): void
    {
        if (! IntelligenceAccess::allows($user, $teamId, IntelligenceAccess::PROVIDERS)) {
            throw new AuthorizationException(__('inteligencia.errores.sin_permiso_proveedores'));
        }
        $known = $this->order();
        $keys = array_values(array_unique(array_map('trim', $keys)));
        if (($unknown = array_diff($keys, $known)) !== []) {
            throw new InvalidArgumentException(__('inteligencia.errores.fuente_desconocida', ['fuentes' => implode(', ', $unknown)]));
        }
        ProviderSettings::save('inteligencia', ['orden' => implode(',', [...$keys, ...array_diff($known, $keys)])], $user->email);
    }

    /**
     * «Probar conexión» of a provider tab.
     *
     * @return array{0: bool, 1: list<string>}
     */
    public function probe(string $key): array
    {
        $mode = $this->mode($key);
        $provider = $this->get($key);

        return match (true) {
            $provider === null => [false, [__('inteligencia.registro.sin_adaptador')]],
            $mode === ProviderMode::Off => [false, [__('inteligencia.registro.apagado')]],
            default => [true, [$provider->ping($mode)]],
        };
    }

    /** @return list<Observation>|null null after the last failed attempt ($error says why, without keys) */
    private function attempt(DataProvider $provider, string $method, MarketQuery $query, ProviderMode $mode, ?string &$error): ?array
    {
        $retries = max(0, (int) config('inteligencia.reintentos', 3));
        for ($attempt = 0; ; $attempt++) {
            try {
                return array_values($provider->{$method}($query, $mode));
            } catch (Throwable $e) {
                $error = mb_strimwidth(ProviderSettings::redact($e->getMessage()), 0, 300, '…');
                Log::warning('Inteligencia: fallo del proveedor', ['proveedor' => $provider->key(), 'capacidad' => $method, 'intento' => $attempt + 1, 'error' => $error]);
                if ($attempt >= $retries) {
                    return null;
                }
                Sleep::for(2 ** $attempt)->seconds();
            }
        }
    }

    private function method(string $capability): string
    {
        return self::CAPABILITIES[$capability] ?? throw new InvalidArgumentException("Unknown capability [{$capability}].");
    }
}
