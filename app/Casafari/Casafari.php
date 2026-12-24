<?php

declare(strict_types=1);

namespace App\Casafari;

use App\Casafari\Models\Call;
use App\Models\ImprovementRequest;
use App\Models\User;
use App\Support\ProviderSettings;
use App\Valuations\InHouseEstimator;
use App\Valuations\Municipalities;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

/**
 * The one door to CASAFARI's platform (https://developers.casafari.com/docs). Only an administrator, or the daily
 * search one of them turned on, may spend. Every call that costs tokens is written down (clarto_casafari_calls) and
 * refused once the month's own limit is reached. A paid call is never repeated on its own after a failure: it could be
 * charged twice.
 *
 * Its data can be asked for over REST or over MCP (JSON-RPC) with the same key. MCP is used wherever it is cheaper
 * (https://developers.casafari.com/pricing): the home behind a link costs 2 tokens instead of 25.
 */
final class Casafari
{
    private const BASE = 'https://platform.casafari.com/v1';

    private const MCP = 'https://platform.casafari.com/mcp';

    /** @var array<string, array{0: int, 1: string, 2: string}> operation => tokens (24/12/2026), method, path or MCP tool */
    private const CALLS = [
        'particulares' => [10, 'POST', '/private-sellers/search'],
        'comparables' => [25, 'POST', '/comparables/search'],
        'resolver' => [2, 'MCP', 'property-sourcing_resolve_listing'],
        'inmueble' => [2, 'MCP', 'property-sourcing_get_property'],
        'evolucion' => [5, 'MCP', 'area-insights_get_time_series_data'],
        'precios' => [5, 'MCP', 'area-insights_get_price_distribution'],
        'tiempos' => [5, 'MCP', 'area-insights_get_time_on_market_distribution'],
        'alerta_crear' => [25, 'POST', '/alerts/feeds'],
        'alerta' => [1, 'POST', ''],   // each notice CASAFARI sends: never asked for, only counted (App\Casafari\Alerts)
    ];

    public static function configured(): bool
    {
        return filled(config('services.casafari.key'));
    }

    /** Spending is for administrators only: the company's, or a super administrator. */
    public static function mayRun(?object $user, int|string|null $teamId): bool
    {
        return $user instanceof User && $teamId !== null && ($user->isSuperAdmin() || ImprovementRequest::isTeamAdmin($user, $teamId));
    }

    public static function cost(string ...$operations): int
    {
        return array_sum(array_map(fn (string $operation): int => self::CALLS[$operation][0], $operations));
    }

    /**
     * Plan, balance and usage windows. Free, and it does not count towards the request limits.
     *
     * @return array<string, mixed>
     */
    public static function account(): array
    {
        return self::free('/account');
    }

    /**
     * Places by name (Spain): free, but each new name counts as one of the day's places, so answers are kept a month.
     *
     * @return array<int, string> location id => name with its surroundings
     */
    public static function places(string $name): array
    {
        $places = array_map(self::describe(...), self::locations($name));
        foreach ($places as $id => $label) {
            Cache::put('casafari.lugar.'.$id, $label, now()->addDays(60));
        }

        return $places;
    }

    /**
     * The place of a municipality of the Comunitat Valenciana, or of one of its provinces: a city or province with one of
     * its official names («Sagunt/Sagunto») inside the region. Free. When it is not exactly one, somebody chooses it: the wrong town would be paid for.
     *
     * @throws CasafariException
     */
    public static function town(string $official, string $kind = 'city'): int
    {
        $keys = self::names($official);
        $found = [];
        foreach (array_reverse(explode('/', $official)) as $name) {
            foreach (self::locations($name) as $id => $row) {
                if (($row['kind'] ?? null) === $kind && array_intersect(self::names((string) ($row['name'] ?? '')), $keys) !== []) {
                    $found[$id] = $row;
                }
            }
            if ($found !== []) {
                break;
            }
        }
        $inside = array_keys(array_filter($found, fn (array $row, int $id): bool => self::inTheRegion($row) ?? self::inTheRegion(self::free('/locations/'.$id, ['lang' => 'es'])) ?? false, ARRAY_FILTER_USE_BOTH));
        // «València» is inside «València Ciudad», which also has its outlying villages: the wider one is the municipality.
        $inside = array_values(array_filter($inside, fn (int $id): bool => ! in_array((int) ($found[$id]['parent_id'] ?? 0), $inside, true)));
        if (count($inside) !== 1) {
            throw new CasafariException(__('casafari.errores.ciudad', ['ciudad' => $official]), 'ciudad');
        }

        return $inside[0];
    }

    /**
     * The town of a place («Centro» → «Burjassot»), with the name of the INE's list, and the place itself when it is
     * smaller than the town. Free, and asked for once: each place counts among the day's. Empty when CASAFARI does not say.
     *
     * @return array{ciudad: string, lugar: string}
     *
     * @throws CasafariException
     */
    public static function townOf(int $id): array
    {
        return Cache::remember(self::townKey($id), now()->addDays(180), function () use ($id): array {
            $row = self::free('/locations/'.$id, ['lang' => 'es']);
            $row = is_array($row['location'] ?? null) ? $row['location'] + $row : $row;
            // From the place itself outwards. «Puerto de Sagunto» is a town for CASAFARI and not for the INE: it keeps its name.
            $cities = collect([$row, ...array_reverse(self::parents($row))])->filter(fn ($place): bool => is_array($place) && ($place['kind'] ?? null) === 'city')
                ->map(fn (array $place): string => trim((string) ($place['name'] ?? '')))->filter()->values();
            $own = trim((string) ($row['name'] ?? ''));
            $answer = fn (string $town): array => ['ciudad' => mb_substr($town, 0, 120), 'lugar' => array_intersect(self::names($own), self::names($town)) === [] ? mb_substr($own, 0, 160) : ''];
            foreach ($cities as $name) {
                foreach (Municipalities::ine() as $ine => $official) {
                    if (in_array(substr((string) $ine, 0, 2), ['03', '12', '46'], true) && array_intersect(self::names($name), self::names($official)) !== []) {
                        return $answer($official);
                    }
                }
            }

            return $answer((string) $cities->first());
        });
    }

    /** @return array{ciudad: string, lugar: string}|null what townOf() already answered, without asking */
    public static function knownTown(mixed $id): ?array
    {
        return is_numeric($id) ? Cache::get(self::townKey((int) $id)) : null;
    }

    private static function townKey(int $id): string
    {
        return 'casafari.localidad.'.$id;
    }

    /** The day's places are used up: this one waits until tomorrow, so that the others go first. */
    public static function postponeTown(int $id): void
    {
        Cache::put(self::townKey($id), ['ciudad' => '', 'lugar' => ''], now()->addDay());
    }

    /**
     * The spellings of a place, to compare: CASAFARI says «Provincia de Valencia», «València Ciudad» or «Área de Canet».
     *
     * @return list<string>
     */
    private static function names(string $name): array
    {
        return array_map(InHouseEstimator::placeKey(...), explode('/', (string) preg_replace('/^(Provincia de|Área de|Área)\s+|\s+Ciudad$/iu', '', trim($name))));
    }

    /**
     * What a place is in, from the country down. The search calls it «breadcrumbs»; one place asked for apart, «parents».
     *
     * @param  array<string, mixed>  $row
     * @return list<mixed>
     */
    private static function parents(array $row): array
    {
        return array_values((array) ($row['parents'] ?? $row['breadcrumbs'] ?? $row['locations_structure'] ?? []));
    }

    /** @param array<string, mixed> $row */
    private static function inTheRegion(array $row): ?bool
    {
        $parents = self::parents($row);

        return $parents !== []
            ? preg_match('/Valencian|Alicante|Alacant|Castell[oó]n?\b|Val[eè]ncia/iu', json_encode($parents, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) === 1 : null;
    }

    /**
     * @return array<int, array<string, mixed>> location id => the place as CASAFARI gives it
     *
     * @throws CasafariException
     */
    private static function locations(string $name): array
    {
        $name = mb_strtolower(trim($name));
        if (mb_strlen($name) < 3 || ! self::configured()) {
            return [];
        }

        return Cache::remember('casafari.sitios.'.md5($name), now()->addDays(30), function () use ($name): array {
            $answer = self::free('/locations/search', ['query' => $name, 'country' => 'ES', 'lang' => 'es', 'size' => 10]);
            $rows = $answer['results'] ?? $answer['locations'] ?? $answer['data'] ?? (array_is_list($answer) ? $answer : []);

            return collect($rows)->filter(fn ($r): bool => is_array($r) && is_numeric($r['location_id'] ?? $r['id'] ?? null))
                ->mapWithKeys(fn (array $r): array => [(int) ($r['location_id'] ?? $r['id']) => $r])->all();
        });
    }

    /** Name of a place found with places(); null if it was never looked for. */
    public static function placeName(mixed $id): ?string
    {
        return is_numeric($id) ? Cache::get('casafari.lugar.'.(int) $id) : null;
    }

    /**
     * A call that costs tokens (or one of the free Tools). Without a user it is the daily search, which only the scheduler runs.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, int>  $for  what it is written down for (zone_id, feed_id)
     * @return array<string, mixed>
     *
     * @throws CasafariException
     */
    public static function paid(string $operation, array $data, int|string $teamId, ?User $user, array $for = []): array
    {
        if ($user !== null ? ! self::mayRun($user, $teamId) : ! app()->runningInConsole()) {
            throw new CasafariException(__('casafari.errores.solo_administradores'), 'solo_administradores');
        }
        [$cost, $method, $path] = self::CALLS[$operation] ?? [($tool = Tools::get($operation))['tokens'], $tool['method'], $tool['path']];
        // «/locations/{location_id}/children»: what goes in the address is not sent again.
        $path = (string) preg_replace_callback('/\{(\w+)\}/', function (array $m) use (&$data): string {
            $value = rawurlencode((string) ($data[$m[1]] ?? ''));
            unset($data[$m[1]]);

            return $value;
        }, $path);
        // ponytail: two people at the same instant may pass the limit by one call; take a lock if that ever matters.
        if ($cost > 0 && Spending::limit() > 0 && Spending::spent('mensual') + $cost > Spending::limit()) {
            throw new CasafariException(__('casafari.errores.limite', ['limite' => Spending::euros(Spending::limit()), 'gastado' => Spending::euros(Spending::spent('mensual'))]), 'limite');
        }
        $log = function (string $result, int $tokens, ?Response $response = null) use ($operation, $cost, $teamId, $user, $for): void {
            if ($tokens === 0 && $cost === 0) {
                return;   // free: nothing to write down
            }
            $left = (string) $response?->header('Casafari-Units-Remaining');
            Call::query()->create([...$for, 'team_id' => $teamId, 'user_id' => $user?->getKey(), 'operacion' => $operation, 'tokens' => $tokens,
                'saldo' => is_numeric($left) ? max(0, (int) $left) : null, 'resultado' => mb_strimwidth($result, 0, 60)]);
            Cache::forget('casafari.saldo');
            rescue(fn () => Spending::warn(), report: true);
        };

        try {
            $response = self::ask($method, $path, $data);
        } catch (ConnectionException) {
            $log('sin_respuesta', $cost);   // it may have been charged: count it
            throw new CasafariException(__('casafari.errores.sin_respuesta'), 'sin_respuesta');
        }
        $charged = $response->header('Casafari-Units-Charged');
        try {
            $answer = self::read($response, $path);
        } catch (CasafariException $e) {
            $log($e->reason, is_numeric($charged) ? (int) $charged : 0, $response);
            throw $e;
        }
        $log('ok', is_numeric($charged) ? (int) $charged : $cost, $response);

        return $answer;
    }

    /**
     * What manages the alerts and costs nothing: where they are sent and deleting one. Some answers come empty.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     *
     * @throws CasafariException
     */
    public static function manage(string $method, string $path, array $data = []): array
    {
        try {
            $response = self::ask($method, $path, $data);
        } catch (ConnectionException) {
            throw new CasafariException(__('casafari.errores.sin_respuesta'), 'sin_respuesta');
        }

        return $response->successful() && trim($response->body()) === '' ? [] : self::read($response, $path);
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private static function free(string $path, array $query = []): array
    {
        try {
            return self::read(self::ask('GET', $path, $query), $path);
        } catch (ConnectionException) {
            throw new CasafariException(__('casafari.errores.sin_respuesta'), 'sin_respuesta');
        }
    }

    /** @param array<string, mixed> $data */
    private static function ask(string $method, string $path, array $data): Response
    {
        if (! self::configured()) {
            throw new CasafariException(__('casafari.errores.sin_clave'), 'sin_clave');
        }
        $http = fn () => Http::withToken((string) config('services.casafari.key'))->connectTimeout(10)->timeout(60)->withoutRedirecting();
        $request = fn (): Response => match ($method) {
            'GET' => $http()->acceptJson()->get(self::BASE.$path, $data),
            'POST' => $http()->acceptJson()->post(self::BASE.$path, $data),
            'PUT' => $http()->acceptJson()->put(self::BASE.$path, $data),
            'DELETE' => $http()->acceptJson()->delete(self::BASE.$path),
            'MCP' => $http()->accept('application/json, text/event-stream')->post(self::MCP, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $path, 'arguments' => (object) $data]]),
        };
        $response = $request();
        // Refused before running, so not charged: too many requests this minute. Only the daily search may wait.
        if ($response->status() === 429 && app()->runningInConsole() && ($wait = (int) $response->header('Retry-After')) > 0 && $wait <= 65) {
            Sleep::for($wait)->seconds();
            $response = $request();
        }

        return $response;
    }

    /**
     * The answer, or the reason it was refused. An MCP answer comes as JSON or as a stream of events («data: {…}») and
     * says it failed inside a successful response.
     *
     * @return array<string, mixed>
     */
    private static function read(Response $response, string $path): array
    {
        $body = $response->json();
        if (! is_array($body) && preg_match_all('/^data:\s*(\{.*\})\s*$/m', $response->body(), $events)) {
            $body = json_decode((string) end($events[1]), true);
        }
        $failed = $response->failed();
        if (is_array($body) && isset($body['jsonrpc'])) {
            $text = (string) data_get($body, 'result.content.0.text');
            $content = data_get($body, 'result.structuredContent') ?? json_decode($text, true);
            $failed = $failed || isset($body['error']) || data_get($body, 'result.isError') === true;
            $body = $failed ? [...(array) data_get($body, 'error.data'), ...(is_array($content) ? $content : []), ...array_filter(['detail' => data_get($body, 'error.message') ?? $text])] : $content;
        }
        if (! $failed && is_array($body)) {
            return $body;
        }

        $code = (string) (is_scalar($body['code'] ?? null) ? $body['code'] : 'http_'.$response->status());
        $detail = is_scalar($body['detail'] ?? null) ? mb_strimwidth(ProviderSettings::redact((string) $body['detail']), 0, 300, '…') : '';
        Log::warning('CASAFARI rechaza la consulta', ['consulta' => $path, 'codigo' => $code, 'peticion' => $response->header('Casafari-Request-Id')]);
        $known = __('casafari.errores.'.$code);
        throw new CasafariException($known === 'casafari.errores.'.$code ? __('casafari.errores.otro', ['codigo' => $code, 'detalle' => $detail]) : $known, $code);
    }

    /** @param array<string, mixed> $row */
    private static function describe(array $row): string
    {
        $parents = collect(self::parents($row))->map(fn ($p): ?string => is_array($p) ? ($p['name'] ?? null) : (is_string($p) ? $p : null))
            ->filter()->reject(fn (string $p): bool => in_array($p, ['España', 'Spain', $row['name'] ?? ''], true))->unique()->reverse()->take(2)->implode(', ');
        $kind = $row['kind'] ?? null;
        $kind = $kind === 'region' && is_string($row['administrative_level'] ?? null) ? $row['administrative_level'] : (is_string($kind) && Lang::has('casafari.lugares.'.$kind) ? __('casafari.lugares.'.$kind) : '');

        return ($row['full_name'] ?? $row['name'] ?? '#'.($row['location_id'] ?? $row['id'])).($parents !== '' ? ' ('.$parents.')' : '').($kind !== '' ? ' · '.$kind : '');
    }
}
