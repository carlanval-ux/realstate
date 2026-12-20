<?php

declare(strict_types=1);

namespace App\Console\Commands\Intelligence;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Official neighbourhoods (88) and districts (19) of València from the Ajuntament's open data (geoportal.valencia.es,
 * ArcGIS REST, GeoJSON in WGS 84; CC BY 4.0), #220, into clarto_ii_areas: the scopes a study can be delimited by
 * (OfficialAreas). A place drawn in several pieces (Poblats del Nord) is one MultiPolygon. Places are updated or added,
 * never deleted: a study that named one keeps finding it.
 */
final class ImportValencia extends OfficialImport
{
    public const INE = '46250';

    public const LAYERS = [
        'barrio' => 'https://geoportal.valencia.es/server/rest/services/OPENDATA/UrbanismoEInfraestructuras/MapServer/224/query?where=1%3D1&outFields=*&outSR=4326&f=geojson',
        'distrito' => 'https://geoportal.valencia.es/server/rest/services/OPENDATA/UrbanismoEInfraestructuras/MapServer/225/query?where=1%3D1&outFields=*&outSR=4326&f=geojson',
    ];

    /** Fewer than these means a partial or changed layer: nothing is written. */
    private const MINIMUM = ['barrio' => 80, 'distrito' => 19];

    protected $signature = 'clarto:inteligencia-valencia';

    protected $description = 'Importa los barrios y distritos oficiales de València (datos abiertos del Ajuntament) para delimitar estudios';

    protected function sourceKey(): string
    {
        return 'valencia';
    }

    protected function import(): string
    {
        $areas = [];
        foreach (self::LAYERS as $type => $url) {
            $areas[$type] = $this->areas($type, $this->fetchJson($url));
            if (count($areas[$type]) < self::MINIMUM[$type]) {
                throw new RuntimeException("Capa de {$type}s de València con ".count($areas[$type]).' lugares (se esperaban al menos '.self::MINIMUM[$type].'): formato cambiado.');
            }
        }
        $today = CarbonImmutable::today()->toDateString();
        DB::transaction(function () use ($areas, $today): void {
            foreach ($areas as $type => $places) {
                foreach ($places as $code => $place) {
                    $key = ['municipio_ine' => self::INE, 'tipo' => $type, 'codigo' => $code];
                    $values = ['source_id' => $this->source->id, 'nombre' => $place['nombre'], 'distrito' => $place['distrito'], 'geometria' => json_encode($place['geometria']), ...$place['caja']];
                    $old = DB::table('clarto_ii_areas')->where($key)->first();
                    if ($old === null) {
                        DB::table('clarto_ii_areas')->insert([...$key, ...$values, 'obtenido_en' => $today, 'created_at' => now(), 'updated_at' => now()]);
                        $this->counts['nuevas']++;
                    } elseif ($old->nombre !== $values['nombre'] || $old->distrito !== $values['distrito'] || json_decode((string) $old->geometria, true) != $place['geometria']) {
                        DB::table('clarto_ii_areas')->where('id', $old->id)->update([...$values, 'obtenido_en' => $today, 'updated_at' => now()]);
                        $this->counts['actualizadas']++;
                    } else {
                        $this->counts['sin_cambios']++;
                    }
                }
            }
        });

        return sprintf('València: %d barrios y %d distritos oficiales; %d nuevos, %d actualizados, %d sin cambios.',
            count($areas['barrio']), count($areas['distrito']), $this->counts['nuevas'], $this->counts['actualizadas'], $this->counts['sin_cambios']);
    }

    /**
     * @param  array<mixed>  $geojson
     * @return array<string, array{nombre: string, distrito: ?string, geometria: array{type: string, coordinates: list<mixed>}, caja: array<string, float>}>
     */
    private function areas(string $type, array $geojson): array
    {
        if (($geojson['type'] ?? null) !== 'FeatureCollection') {
            throw new RuntimeException("La capa de {$type}s de València no es GeoJSON (".json_encode(array_slice($geojson, 0, 1)).').');
        }
        $out = [];
        foreach ((array) ($geojson['features'] ?? []) as $feature) {
            $p = (array) ($feature['properties'] ?? []);
            $g = (array) ($feature['geometry'] ?? []);
            $district = str_pad(trim((string) ($p['coddistrit'] ?? '')), 2, '0', STR_PAD_LEFT);
            $code = $type === 'distrito' ? $district : str_pad(trim((string) ($p['coddistbar'] ?? '')), 3, '0', STR_PAD_LEFT);
            $polygons = match ($g['type'] ?? null) {
                'Polygon' => [$g['coordinates']],
                'MultiPolygon' => $g['coordinates'],
                default => [],
            };
            if (! ctype_digit($code) || (int) $code === 0 || trim((string) ($p['nombre'] ?? '')) === '' || $polygons === []) {
                continue;
            }
            // The layer repeats a code for two neighbourhoods (175: Mahuella-Tauladella and Rafalell-Vistabella, 2026):
            // the second keeps its own place under the code plus a letter rather than merging into the first.
            for ($suffix = 'b'; isset($out[$code]) && $out[$code]['nombre'] !== trim((string) $p['nombre']); $suffix++) {
                $code = substr($code, 0, 3).$suffix;
            }
            $out[$code] ??= ['nombre' => trim((string) $p['nombre']), 'distrito' => $type === 'barrio' ? $district : null, 'poligonos' => []];
            array_push($out[$code]['poligonos'], ...$polygons);
        }
        foreach ($out as $code => $place) {
            $points = array_merge(...array_merge(...$place['poligonos']));
            $lngs = array_map(fn (array $pt): float => (float) $pt[0], $points);
            $lats = array_map(fn (array $pt): float => (float) $pt[1], $points);
            if (min($lats) < 39.2 || max($lats) > 39.8 || min($lngs) < -0.6 || max($lngs) > -0.2) {
                throw new RuntimeException("{$place['nombre']} queda fuera de València: las coordenadas no son WGS 84 (formato cambiado).");
            }
            $out[$code] = ['nombre' => $place['nombre'], 'distrito' => $place['distrito'], 'geometria' => ['type' => 'MultiPolygon', 'coordinates' => $place['poligonos']],
                'caja' => ['lat_min' => min($lats), 'lat_max' => max($lats), 'lng_min' => min($lngs), 'lng_max' => max($lngs)]];
        }

        return $out;
    }
}
