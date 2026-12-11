<?php

declare(strict_types=1);

namespace App\Support;

use App\Owners\SpanishIds;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Liberu\RealEstate\Properties\Models\City;
use Liberu\RealEstate\Properties\Models\Region;

/**
 * The panel's municipality (City) for a town someone typed: found without caring about capitals, accents or the
 * bilingual spelling («sagunto», «Sagunto/Sagunt», «Sagunt»), and created under its province (from the postcode) when
 * the panel lacks it, so a property never loses the town that was written (prod, 12/12/2026: «Gilet» was dropped
 * and the contract could not be sent).
 */
final class Places
{
    public static function city(?string $town, ?string $postcode = null, bool $create = true): ?City
    {
        $names = self::names($town);
        if ($names === []) {
            return null;
        }
        $wanted = array_map(fn (string $n): string => Str::slug($n), $names);
        $region = self::region($postcode, $create);
        $pool = City::query()->when($region, fn ($q) => $q->where('region_id', $region->getKey()))->orderBy('id')->get();

        $exact = $pool->filter(fn (City $c): bool => array_intersect(self::keys($c), $wanted) !== []);
        if ($exact->count() === 1 || ($exact->isNotEmpty() && $region !== null)) {
            return $exact->first();
        }
        // One letter apart in the same province: the Valencian / Castilian spelling («Sagunt» → Sagunto).
        // ponytail: edit distance 1 on names of 5+ letters, unique match only; an alias list if two towns ever collide.
        $near = $region === null ? new Collection : $pool->filter(fn (City $c): bool => collect(self::keys($c))
            ->crossJoin($wanted)->contains(fn (array $p): bool => min(strlen($p[0]), strlen($p[1])) >= 5 && levenshtein($p[0], $p[1]) <= 1));
        if ($near->count() === 1) {
            return $near->first();
        }
        if ($region === null || ! $create || $exact->isNotEmpty()) {
            return null;
        }

        return City::query()->create(['region_id' => $region->getKey(), 'name' => self::display($names[0]), 'slug' => $wanted[0]]);
    }

    /** The province of a Spanish postcode as the panel's Region, created under its Castilian name when missing. */
    public static function region(?string $postcode, bool $create = true): ?Region
    {
        $names = self::names(SpanishIds::provinceForPostalCode($postcode));
        if ($names === []) {
            return null;
        }
        $wanted = array_map(fn (string $n): string => Str::slug($n), $names);
        $found = Region::query()->orderBy('id')->get()->first(fn (Region $r): bool => in_array($r->slug, $wanted, true) || in_array(Str::slug((string) $r->name), $wanted, true));

        return $found ?? ($create ? Region::query()->create(['name' => $names[0], 'slug' => $wanted[0]]) : null);
    }

    /** @return list<string> the spellings of a bilingual name («Sagunto/Sagunt»), trimmed. */
    private static function names(?string $name): array
    {
        return array_values(array_filter(array_map('trim', explode('/', (string) $name)), fn (string $n): bool => Str::slug($n) !== ''));
    }

    /** @return list<string> */
    private static function keys(City $city): array
    {
        return array_values(array_unique([(string) $city->slug, ...array_map(fn (string $n): string => Str::slug($n), self::names((string) $city->name))]));
    }

    /** As typed, except a town written all in capitals or all in lower case: «GILET», «gilet» → «Gilet». */
    private static function display(string $name): string
    {
        return in_array($name, [mb_strtolower($name), mb_strtoupper($name)], true) ? mb_convert_case(mb_strtolower($name), MB_CASE_TITLE) : $name;
    }
}
