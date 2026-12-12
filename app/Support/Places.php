<?php

declare(strict_types=1);

namespace App\Support;

use App\Owners\SpanishIds;
use App\Valuations\Municipalities;
use App\Valuations\Provinces;
use Illuminate\Support\Str;
use Liberu\RealEstate\Properties\Models\City;
use Liberu\RealEstate\Properties\Models\Region;

/**
 * Municipalities in the INE's standard form (App\Valuations\Municipalities: the official list, the matching the web's
 * valuations use). What someone writes («puerto sagunto», «VALENCIA», «gilet») becomes the official municipality
 * («Sagunt/Sagunto» 46220, «València» 46250, «Gilet»), and the panel's City is that one: found by its INE code or name,
 * or created with the official name under its province. Prod, 12/12/2026: «Gilet» was not in the panel, the property
 * was left without a town and the contract could not be sent.
 */
final class Places
{
    /**
     * The official municipality for what was written (or chosen: $ine) in the province of the postcode, or the reason it
     * is not one. [null, null] when the list could not be read whole: nothing is blocked then.
     *
     * @return array{0: array{nombre: string, ine: string}|null, 1: string|null}
     */
    public static function official(?string $written, ?string $ine = null, ?string $postcode = null, ?string $province = null): array
    {
        $written = trim((string) $written);
        $ine = preg_match('/^\d{5}$/', (string) $ine) ? (string) $ine : null;
        if ($written === '' && $ine === null) {
            return [null, null];
        }
        $province = preg_match('/^\d{5}$/', trim((string) $postcode)) ? Provinces::code(trim((string) $postcode)) : ($province !== null ? Provinces::code($province) : null);
        [$found, $error] = self::list()->apply(array_filter(['municipio' => $written, 'municipio_ine' => $ine, 'provincia' => $province]));

        return filled($found['municipio_ine'] ?? null) && $error === null
            ? [['nombre' => (string) $found['municipio'], 'ine' => (string) $found['municipio_ine']], null]
            : [null, $error['mensaje'] ?? null];
    }

    /**
     * Autocomplete over the INE's list: the postcode's province, or all of Spain without one. Code => «Name (Province)».
     *
     * @return array<string, string>
     */
    public static function search(string $text, ?string $postcode = null, int $limit = 30): array
    {
        $province = preg_match('/^\d{5}$/', trim((string) $postcode)) ? Provinces::code(trim((string) $postcode)) : null;
        $entries = $province !== null ? self::list()->all($province)['municipios']
            : array_map(fn (string $name, int|string $ine): array => ['nombre' => $name, 'ine' => (string) $ine, 'catastro' => null], Municipalities::ine(), array_keys(Municipalities::ine()));
        $options = [];
        foreach (array_slice(Municipalities::matches($entries, $text), 0, $limit) as $hit) {
            $options[$hit['ine']] ??= self::label($hit['ine']).($hit['nucleo'] !== null ? ' — '.$hit['nucleo'] : '');
        }

        return $options;
    }

    /**
     * The panel's lookup (route clarto.municipios, Google Places): like /alta/{codigo}/municipios.
     *
     * @return list<array{nombre: string, ine: string, texto: string}>
     */
    public static function lookup(string $text, ?string $postcode = null): array
    {
        $found = self::search(mb_substr(trim($text), 0, 80), $postcode, 12);

        return array_map(fn (int|string $ine): array => ['nombre' => (string) Municipalities::name((string) $ine), 'ine' => (string) $ine, 'texto' => $found[$ine]], array_keys($found));
    }

    /** «Sagunt/Sagunto (Valencia/València)»: how a chosen municipality is shown. */
    public static function label(?string $ine): ?string
    {
        $name = Municipalities::name($ine);

        return $name === null ? null : $name.' ('.self::province($ine).')';
    }

    /** The official name of a town: «VALENCIA» → «València»; as written when it is not a municipality of the list. */
    public static function officialName(?string $written, ?string $postcode = null): ?string
    {
        return self::official($written, null, $postcode)[0]['nombre'] ?? (filled($written) ? trim((string) $written) : null);
    }

    /** Province name (INE spelling, «Valencia/València») of a municipality code. */
    public static function province(?string $ine): ?string
    {
        return preg_match('/^\d{5}$/', (string) $ine) ? (SpanishIds::PROVINCES[substr((string) $ine, 0, 2)] ?? null) : null;
    }

    /**
     * The panel's City for a town: the official municipality's (by INE code, else by name, which then gets the code),
     * created with the official name under its province when the panel lacks it. A town that is not a municipality of
     * the list is only found by name, never created.
     */
    public static function city(?string $town, ?string $postcode = null, bool $create = true, ?string $ine = null, ?string $province = null): ?City
    {
        [$official] = self::official($town, $ine, $postcode, $province);
        if ($official === null) {
            $wanted = self::slugs($town);

            return $wanted === [] ? null : City::query()->orderBy('id')->get()->first(fn (City $c): bool => array_intersect(self::slugs($c->name), $wanted) !== []);
        }
        $city = City::query()->where('ine_code', $official['ine'])->first();
        if ($city === null) {
            $region = self::region(substr($official['ine'], 0, 2), $create);
            $wanted = self::slugs($official['nombre']);
            $city = City::query()->whereNull('ine_code')->when($region, fn ($q) => $q->where('region_id', $region->getKey()))->orderBy('id')->get()
                ->first(fn (City $c): bool => array_intersect([(string) $c->slug, ...self::slugs($c->name)], $wanted) !== []);
            $city?->forceFill(['ine_code' => $official['ine']])->save();   // the panel's «Sagunto» is the INE's Sagunt/Sagunto
            if ($city === null && $create && $region !== null) {
                $slug = Str::slug($official['nombre']);
                $city = City::query()->create(['region_id' => $region->getKey(), 'name' => $official['nombre'], 'ine_code' => $official['ine'],
                    'slug' => City::query()->where('region_id', $region->getKey())->where('slug', $slug)->exists() ? $slug.'-'.$official['ine'] : $slug]);
            }
        }

        return $city;
    }

    /** The town to show and put in documents: the INE's official name when the City has its code. */
    public static function cityName(?City $city): ?string
    {
        return $city === null ? null : (Municipalities::name($city->ine_code) ?? $city->name);
    }

    /** The INE's list alone: complete, and resolving a town never calls out (Catastro's names only help its own searches). */
    private static function list(): Municipalities
    {
        return new Municipalities(withCatastro: false);
    }

    /** The panel's Region for a province (INE code, «46»), created under its Castilian name when missing. */
    public static function region(string $province, bool $create = true): ?Region
    {
        $names = array_values(array_filter(array_map('trim', explode('/', (string) (SpanishIds::PROVINCES[$province] ?? '')))));
        if ($names === []) {
            return null;
        }
        $wanted = array_map(fn (string $n): string => Str::slug($n), $names);
        $found = Region::query()->orderBy('id')->get()->first(fn (Region $r): bool => in_array($r->slug, $wanted, true) || in_array(Str::slug((string) $r->name), $wanted, true));

        return $found ?? ($create ? Region::query()->create(['name' => $names[0], 'slug' => $wanted[0]]) : null);
    }

    /** @return list<string> slugs of every «/» spelling («Sagunt/Sagunto» → sagunt, sagunto) */
    private static function slugs(?string $name): array
    {
        return array_values(array_filter(array_map(fn (string $n): string => Str::slug(trim($n)), explode('/', (string) $name))));
    }
}
