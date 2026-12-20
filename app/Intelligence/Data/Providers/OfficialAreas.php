<?php

declare(strict_types=1);

namespace App\Intelligence\Data\Providers;

use App\Intelligence\Studies\MarketArea;
use App\Valuations\Provinces;
use Illuminate\Support\Facades\DB;

/**
 * Official districts and neighbourhoods with their polygons (clarto_ii_areas, loaded by clarto:inteligencia-valencia,
 * #220): a study delimited by a district or neighbourhood can tell, point in polygon (D7, in PHP), whether a comparable
 * lies in it, and the official series of a study can include its district. Today València only; another city is another
 * importer filling the same table.
 */
final class OfficialAreas
{
    public const TYPES = ['distrito', 'barrio'];

    /**
     * The scopes and codes of the official series that describe a study's market: municipality, postcode, province,
     * autonomous community (INE IPV), and the district and neighbourhood (named in the study, or where its point lies
     * when the study is delimited by district, neighbourhood, radius or polygon; a named neighbourhood brings its
     * district). District codes as the INE writes them: municipality + 2 digits (4625010); neighbourhood: municipality +
     * district + neighbourhood (46250104).
     *
     * @param  array<string, mixed>  $definition  a study's definicion
     * @return array<string, string> ambito => ambito_codigo
     */
    public static function scopes(array $definition): array
    {
        $ine = (string) ($definition['municipio_ine'] ?? '');
        $province = preg_match('/^\d{5}$/', $ine) ? substr($ine, 0, 2) : '';
        $scopes = array_filter([
            'municipio' => $ine, 'cp' => (string) ($definition['codigo_postal'] ?? ''), 'provincia' => $province,
            'ccaa' => $province === '' ? '' : (string) Provinces::ccaa($province),
        ]);
        if ($province === '') {
            return $scopes;
        }
        $zone = (array) ($definition['zona'] ?? []);
        $point = in_array($definition['ambito'] ?? null, ['distrito', 'barrio', 'radio', 'poligono'], true) && is_numeric($zone['lat'] ?? null) && is_numeric($zone['lng'] ?? null)
            ? self::locate($ine, (float) $zone['lat'], (float) $zone['lng']) : [];
        $barrio = filled($definition['barrio'] ?? null) ? self::find($ine, 'barrio', (string) $definition['barrio']) : ($point['barrio'] ?? null);
        $distrito = filled($definition['distrito'] ?? null) ? self::find($ine, 'distrito', (string) $definition['distrito'])
            : ($point['distrito'] ?? ($barrio?->distrito !== null ? self::find($ine, 'distrito', (string) $barrio->distrito) : null));

        return $scopes + array_filter(['distrito' => $distrito === null ? '' : $ine.$distrito->codigo, 'barrio' => $barrio === null ? '' : $ine.$barrio->codigo]);
    }

    /** @return array<string, string> code => official name, in code order */
    public static function names(string $ine, string $type): array
    {
        return collect(self::areas($ine, $type))->sortBy('codigo')->mapWithKeys(fn (object $a): array => [$a->codigo => $a->nombre])->all();
    }

    /**
     * Is the point inside the official district / neighbourhood named (or coded) $name? Null when that place has no
     * official polygon here: the caller then compares names, as before.
     */
    public static function contains(string $ine, string $type, string $name, float $lat, float $lng): ?bool
    {
        $area = self::find($ine, $type, $name);

        return $area === null ? null : self::inside($area, $lat, $lng);
    }

    /** @return array{distrito?: object, barrio?: object} the official district and neighbourhood a point lies in */
    public static function locate(string $ine, float $lat, float $lng): array
    {
        $out = [];
        foreach (self::TYPES as $type) {
            foreach (self::areas($ine, $type) as $area) {
                if (self::inside($area, $lat, $lng)) {
                    $out[$type] = $area;
                    break;
                }
            }
        }

        return $out;
    }

    /** The official area named or coded $name («Russafa», «RUZAFA», «093»), or null. */
    public static function find(string $ine, string $type, string $name): ?object
    {
        $key = MarketArea::place($name);

        return collect(self::areas($ine, $type))->first(fn (object $a): bool => $a->codigo === trim($name) || MarketArea::place($a->nombre) === $key);
    }

    /** Even-odd rule over every ring of every polygon (holes included). */
    public static function inside(object $area, float $lat, float $lng): bool
    {
        if ($lat < $area->lat_min || $lat > $area->lat_max || $lng < $area->lng_min || $lng > $area->lng_max) {
            return false;
        }
        foreach ($area->poligonos as $polygon) {
            $in = false;
            foreach ($polygon as $ring) {
                for ($i = 0, $j = count($ring) - 1; $i < count($ring); $j = $i++) {
                    [$xi, $yi] = $ring[$i];
                    [$xj, $yj] = $ring[$j];
                    if (($yi > $lat) !== ($yj > $lat) && $lng < ($xj - $xi) * ($lat - $yi) / (($yj - $yi) ?: 1e-12) + $xi) {
                        $in = ! $in;
                    }
                }
            }
            if ($in) {
                return true;
            }
        }

        return false;
    }

    /** @return list<object{codigo: string, nombre: string, distrito: ?string, lat_min: float, lat_max: float, lng_min: float, lng_max: float, poligonos: list<list<list<array{0: float, 1: float}>>>}> */
    private static function areas(string $ine, string $type): array
    {
        return once(fn (): array => DB::table('clarto_ii_areas')->where('municipio_ine', $ine)->where('tipo', $type)->get()
            ->map(function (object $a): object {
                $geometry = (array) json_decode((string) $a->geometria, true);

                return (object) ['codigo' => (string) $a->codigo, 'nombre' => (string) $a->nombre, 'distrito' => $a->distrito,
                    'lat_min' => (float) $a->lat_min, 'lat_max' => (float) $a->lat_max, 'lng_min' => (float) $a->lng_min, 'lng_max' => (float) $a->lng_max,
                    'poligonos' => ($geometry['type'] ?? null) === 'Polygon' ? [$geometry['coordinates']] : (array) ($geometry['coordinates'] ?? [])];
            })->all());
    }
}
