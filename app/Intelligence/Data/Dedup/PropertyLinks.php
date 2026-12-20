<?php

declare(strict_types=1);

namespace App\Intelligence\Data\Dedup;

use App\Intelligence\Data\Models\Listing;
use App\Intelligence\Data\Models\Transaction;
use App\Intelligence\IntelligenceAccess;
use App\Intelligence\Studies\StudyFlow;
use App\Models\User;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Deduplication between direct sources (#205): the same property or sale arriving as a manual comparable, an MVI
 * witness, the own inventory, imported stock or an own closing counts once. Joins without deleting: every record stays
 * as it was, with its provenance; a pair row (PropertyLink) says they are one, why (DuplicateScore) and who decided.
 *
 * - refresh(): automatic matching over the team's and the shared records, by municipality (or postcode). Never touches
 *   what a person decided (joined or separated by hand).
 * - join() / separate(): a salesperson joins a possible duplicate, or undoes a join («no es el mismo»), with the
 *   permission «inteligencia.comparables». A separated pair is never joined again automatically.
 * - duplicatesAmong(): for the engines, which records of a set are the same property as another of the set, and which
 *   one counts (the principal: a closing before an offer; the best evidence; own inventory before a manual or imported
 *   offer; the record with more data; the oldest).
 * - soldOffers(): the offer each closing was sold from, for the asking vs closing price gap and the time on market.
 *
 * Teams never see each other's joins: every pair belongs to the team that looks at it.
 */
final class PropertyLinks
{
    public const JOINED = 'unido';

    public const POSSIBLE = 'posible';

    public const SEPARATED = 'separado';

    public const AUTOMATIC = 'automatico';

    public const MANUAL = 'manual';

    /** Two records further apart in surface than this are never compared (DuplicateScore calls them different). */
    private const SURFACE_WINDOW = 1 / 0.75;

    /**
     * Automatic matching. With $only (keys), only the pairs that touch one of those records, in their municipalities.
     *
     * @param  list<string>|null  $only
     * @return array{unidos: int, posibles: int, quitados: int}
     */
    public static function refresh(int|string $teamId, ?array $only = null): array
    {
        $records = self::candidates($teamId, $only);
        $existing = PropertyLink::query()->where('team_id', $teamId)->get()->keyBy(fn (PropertyLink $l): string => $l->registro_a.'|'.$l->registro_b);
        $onlySet = $only === null ? null : array_flip($only);
        $counts = ['unidos' => 0, 'posibles' => 0, 'quitados' => 0];
        $seen = [];
        foreach (self::blocks($records) as $block) {
            $n = count($block);
            for ($i = 0; $i < $n; $i++) {
                for ($j = $i + 1; $j < $n; $j++) {
                    [$a, $b] = [$block[$i], $block[$j]];
                    if ($a->superficie !== null && $b->superficie !== null && $b->superficie > $a->superficie * self::SURFACE_WINDOW) {
                        break;   // sorted by surface: the rest are larger still
                    }
                    if ($onlySet !== null && ! isset($onlySet[$a->key]) && ! isset($onlySet[$b->key])) {
                        continue;
                    }
                    $pair = self::pair($a->key, $b->key);
                    $seen[$pair] = true;
                    $row = $existing->get($pair);
                    if ($row !== null && ($row->origen === self::MANUAL || $row->estado === self::SEPARATED)) {
                        continue;   // a person's decision stands
                    }
                    $score = DuplicateScore::score($a, $b);
                    $state = match (true) {
                        $score['puntuacion'] >= DuplicateScore::JOIN => self::JOINED,
                        $score['puntuacion'] >= DuplicateScore::SUGGEST => self::POSSIBLE,
                        default => null,
                    };
                    if ($state === null) {
                        if ($row !== null) {
                            $row->delete();
                            $counts['quitados']++;
                        }

                        continue;
                    }
                    [$first, $second] = explode('|', $pair);
                    PropertyLink::query()->updateOrCreate(['team_id' => $teamId, 'registro_a' => $first, 'registro_b' => $second], [
                        'estado' => $state, 'origen' => self::AUTOMATIC, 'puntuacion' => $score['puntuacion'], 'criterios' => $score['criterios'],
                        'version' => DuplicateScore::VERSION, 'user_id' => null, 'motivo' => null,
                    ]);
                    $counts[$state === self::JOINED ? 'unidos' : 'posibles']++;
                }
            }
        }
        // Automatic pairs whose records are gone or were not compared any more (data changed, out of the window).
        $inScope = array_flip(array_map(fn (Record $r): string => $r->key, $records));
        foreach ($existing as $pair => $row) {
            $gone = ! self::exists($row->registro_a) || ! self::exists($row->registro_b);
            $stale = $row->origen === self::AUTOMATIC && $row->estado !== self::SEPARATED && ! isset($seen[$pair])
                && isset($inScope[$row->registro_a], $inScope[$row->registro_b])
                && ($onlySet === null || isset($onlySet[$row->registro_a]) || isset($onlySet[$row->registro_b]));
            if ($gone || $stale) {
                $row->delete();
                $counts['quitados']++;
            }
        }

        return $counts;
    }

    /** A person joins two records as the same property (or an offer and the closing of its sale). */
    public static function join(int|string $teamId, string $a, string $b, User $user, ?string $reason = null): PropertyLink
    {
        StudyFlow::authorize($user, $teamId, IntelligenceAccess::COMPARABLES);
        [$ra, $rb] = [self::record($teamId, $a), self::record($teamId, $b)];
        $score = DuplicateScore::score($ra, $rb);
        if ($score['distinto'] !== null && blank($reason)) {
            throw new DomainException(__('inteligencia_duplicados.unir_distinto', ['motivo' => $score['distinto']]));
        }

        return self::decide($teamId, $a, $b, self::JOINED, $score, $user, $reason);
    }

    /** A person says two records are not the same property: undoes a join or discards a possible duplicate. */
    public static function separate(int|string $teamId, string $a, string $b, User $user, ?string $reason = null): PropertyLink
    {
        StudyFlow::authorize($user, $teamId, IntelligenceAccess::COMPARABLES);
        $score = DuplicateScore::score(self::record($teamId, $a), self::record($teamId, $b));

        return self::decide($teamId, $a, $b, self::SEPARATED, $score, $user, $reason);
    }

    /**
     * Records of $keys that are the same property as another of $keys (joined pairs, also through a third record):
     * each one with the record that counts in its place and why. The principal of each group is chosen among the
     * records present, so a group whose best record is outside the set still counts once.
     *
     * $sameKind: only offers joined to offers and closings joined to closings (the same listing or the same sale seen
     * twice), for the market figures, which count an offer and the closing of its sale each in its own place.
     *
     * @param  list<string>  $keys
     * @return array<string, array{de: string, relacion: string, motivo: string}>
     */
    public static function duplicatesAmong(int|string $teamId, array $keys, bool $sameKind = false): array
    {
        if (count($keys) < 2) {
            return [];
        }
        $kind = fn (string $k): string => strtok($k, ':');
        $all = PropertyLink::query()->where('team_id', $teamId)->where('estado', self::JOINED)->get()
            ->filter(fn (PropertyLink $l): bool => ! $sameKind || $kind($l->registro_a) === $kind($l->registro_b));
        $links = $all->filter(fn (PropertyLink $l): bool => in_array($l->registro_a, $keys, true) || in_array($l->registro_b, $keys, true));
        if ($links->isEmpty()) {
            return [];
        }
        $groups = self::groups($all);
        $present = array_flip($keys);
        $out = [];
        foreach ($groups as $members) {
            $here = array_values(array_filter($members, fn (string $k): bool => isset($present[$k])));
            if (count($here) < 2) {
                continue;
            }
            $records = collect($here)->map(fn (string $k): ?Record => self::record($teamId, $k, strict: false))->filter()
                ->sortBy(fn (Record $r): array => $r->orden)->values();
            $principal = $records->first();
            foreach ($records->slice(1) as $r) {
                $link = $links->first(fn (PropertyLink $l): bool => in_array($r->key, [$l->registro_a, $l->registro_b], true)
                    && in_array($principal->key, [$l->registro_a, $l->registro_b], true));
                $how = $link === null ? 'por unión con otro registro del mismo inmueble'
                    : ($link->origen === self::MANUAL ? 'unido a mano' : "unión automática, {$link->puntuacion} puntos: ".DuplicateScore::explain($link->criterios));
                $sold = $r->tipo === Record::OFFER && $principal->tipo === Record::CLOSING;
                $out[$r->key] = [
                    'de' => $principal->key, 'relacion' => $sold ? 'venta' : 'mismo_inmueble',
                    'motivo' => ($sold ? "Vendido: cuenta su cierre {$principal->key}" : "Mismo inmueble que {$principal->key}")." ({$principal->via}; {$how})",
                ];
            }
        }
        ksort($out);

        return $out;
    }

    /**
     * The offer each closing was sold from: the listing joined to it (or recorded in its `listing_id`).
     *
     * @param  list<int>  $transactionIds
     * @return array<int, list<int>> transaction id => listing ids
     */
    public static function soldOffers(int|string $teamId, array $transactionIds): array
    {
        if ($transactionIds === []) {
            return [];
        }
        $out = [];
        foreach (Transaction::query()->whereIn('id', $transactionIds)->whereNotNull('listing_id')->pluck('listing_id', 'id') as $id => $listing) {
            $out[(int) $id] = [(int) $listing];
        }
        $groups = self::groups(PropertyLink::query()->where('team_id', $teamId)->where('estado', self::JOINED)->get());
        foreach ($groups as $members) {
            $listings = array_map(fn (string $k): int => (int) substr($k, 8), array_filter($members, fn (string $k): bool => str_starts_with($k, 'listing:')));
            foreach ($members as $k) {
                if (str_starts_with($k, 'transaction:') && in_array($id = (int) substr($k, 12), $transactionIds, true) && $listings !== []) {
                    $out[$id] = array_values(array_unique([...($out[$id] ?? []), ...$listings]));
                }
            }
        }
        ksort($out);

        return $out;
    }

    /**
     * Pairs of a record that a person can see and act on: joined, possible and separated, with the other record.
     *
     * @return Collection<int, PropertyLink>
     */
    public static function linksOf(int|string $teamId, string $key): Collection
    {
        return PropertyLink::query()->where('team_id', $teamId)
            ->where(fn (Builder $q) => $q->where('registro_a', $key)->orWhere('registro_b', $key))
            ->orderByRaw("case estado when 'unido' then 0 when 'posible' then 1 else 2 end")->orderByDesc('puntuacion')->get();
    }

    /** The record behind a key, if the team may see it (its own or shared data). */
    public static function model(int|string $teamId, string $key): Listing|Transaction|null
    {
        [$kind, $id] = array_pad(explode(':', $key, 2), 2, '');
        $class = ['listing' => Listing::class, 'transaction' => Transaction::class][$kind] ?? null;

        return $class === null || ! ctype_digit($id) ? null
            : $class::query()->whereKey((int) $id)->where(fn (Builder $q) => $q->whereNull('team_id')->orWhere('team_id', $teamId))->first();
    }

    public static function pair(string $a, string $b): string
    {
        return strcmp($a, $b) <= 0 ? "{$a}|{$b}" : "{$b}|{$a}";
    }

    /**
     * Connected records through joined pairs (union-find), each group sorted.
     *
     * @param  iterable<PropertyLink>  $links
     * @return list<list<string>>
     */
    private static function groups(iterable $links): array
    {
        $parent = [];
        $find = function (string $k) use (&$parent, &$find): string {
            $parent[$k] ??= $k;

            return $parent[$k] === $k ? $k : ($parent[$k] = $find($parent[$k]));
        };
        foreach ($links as $l) {
            [$x, $y] = [$find($l->registro_a), $find($l->registro_b)];
            if ($x !== $y) {
                $parent[max($x, $y)] = min($x, $y);
            }
        }
        $groups = [];
        foreach (array_keys($parent) as $k) {
            $groups[$find($k)][] = $k;
        }
        $groups = array_map(function (array $g): array {
            sort($g);

            return $g;
        }, array_values($groups));

        return $groups;
    }

    /** @param array{puntuacion: int, distinto: ?string, criterios: list<array{criterio: string, puntos: int, detalle: string}>} $score */
    private static function decide(int|string $teamId, string $a, string $b, string $state, array $score, User $user, ?string $reason): PropertyLink
    {
        if ($a === $b) {
            throw new DomainException(__('inteligencia_duplicados.mismo_registro'));
        }
        [$first, $second] = explode('|', self::pair($a, $b));
        $criteria = $score['distinto'] !== null ? [['criterio' => 'distinto', 'puntos' => 0, 'detalle' => $score['distinto']]] : $score['criterios'];

        return PropertyLink::query()->updateOrCreate(['team_id' => $teamId, 'registro_a' => $first, 'registro_b' => $second], [
            'estado' => $state, 'origen' => self::MANUAL, 'puntuacion' => $score['puntuacion'], 'criterios' => $criteria,
            'version' => DuplicateScore::VERSION, 'user_id' => $user->getKey(), 'motivo' => filled($reason) ? mb_substr(trim((string) $reason), 0, 255) : null,
        ]);
    }

    private static function record(int|string $teamId, string $key, bool $strict = true): ?Record
    {
        $model = self::model($teamId, $key);
        if ($model === null && $strict) {
            throw new DomainException(__('inteligencia_duplicados.no_existe', ['registro' => $key]));
        }

        return $model === null ? null : Record::fromModel($model);
    }

    private static function exists(string $key): bool
    {
        [$kind, $id] = array_pad(explode(':', $key, 2), 2, '0');

        return match ($kind) {
            'listing' => Listing::query()->whereKey((int) $id)->exists(),
            'transaction' => Transaction::query()->whereKey((int) $id)->exists(),
            default => false,
        };
    }

    /**
     * The team's and the shared records to compare: all of them, or those in the municipalities (or postcodes) of $only.
     *
     * @param  list<string>|null  $only
     * @return list<Record>
     */
    private static function candidates(int|string $teamId, ?array $only): array
    {
        $visible = fn (Builder $q): Builder => $q->where(fn (Builder $w) => $w->whereNull('team_id')->orWhere('team_id', $teamId));
        $places = null;
        if ($only !== null) {
            $seeds = array_values(array_filter(array_map(fn (string $k) => self::model($teamId, $k), $only)));
            $places = ['ine' => array_values(array_unique(array_filter(array_map(fn ($m) => $m->municipio_ine, $seeds)))),
                'cp' => array_values(array_unique(array_filter(array_map(fn ($m) => $m->codigo_postal, $seeds)))),
                'rc' => array_values(array_unique(array_filter(array_map(fn ($m) => $m->referencia_catastral, $seeds))))];
        }
        $out = [];
        foreach ([Listing::class, Transaction::class] as $class) {
            $query = $visible($class::query()->with('source'));
            if ($places !== null) {
                $query->where(fn (Builder $q) => $q->whereIn('municipio_ine', $places['ine'] ?: ['-'])->orWhereIn('codigo_postal', $places['cp'] ?: ['-'])
                    ->orWhereIn('referencia_catastral', $places['rc'] ?: ['-']));
            }
            foreach ($query->orderBy('id')->lazy(500) as $model) {
                $out[] = Record::fromModel($model);
            }
        }

        return $out;
    }

    /**
     * Records that may be the same property: same municipality (or postcode, or cadastral reference when neither is
     * known), sorted by surface so that the comparison stops at a surface 25 % larger. Records without surface go first
     * and meet everyone in their block.
     *
     * @param  list<Record>  $records
     * @return list<list<Record>>
     */
    private static function blocks(array $records): array
    {
        $blocks = [];
        foreach ($records as $r) {
            $place = $r->municipioIne !== null ? 'ine:'.$r->municipioIne : ($r->codigoPostal !== null ? 'cp:'.$r->codigoPostal
                : ($r->referenciaCatastral !== null && strlen($r->referenciaCatastral) >= 14 ? 'rc:'.substr($r->referenciaCatastral, 0, 14) : null));
            if ($place !== null) {
                $blocks[$place][] = $r;
            }
        }
        ksort($blocks);

        // ponytail: blocks by municipality; records with only a postcode never meet records with only a municipality code.
        return array_values(array_map(function (array $block): array {
            usort($block, fn (Record $x, Record $y): int => [$x->superficie !== null, $x->superficie, $x->key] <=> [$y->superficie !== null, $y->superficie, $y->key]);

            return $block;
        }, $blocks));
    }
}
