<?php

declare(strict_types=1);

namespace App\Valuations;

/**
 * The official municipality of a request, one criterion for everything: the web's autocomplete
 * (GET /api/v1/valoraciones/municipios), the server's check of the POST and the Catastro address search use the same
 * list and the same matching, so «puerto sagunto» or «Crevillente» end as Sagunt/Sagunto (46220) or Crevillent (03059).
 *
 * List and name: the INE's official list (resources/valoraciones/municipios-ine.json, every municipality of Spain with
 * accents and articles, foral provinces included; refreshed yearly with clarto:valoraciones-datos --municipios).
 * Catastro (ObtenerMunicipios, cached like every Catastro call) only adds its own spelling to match against and the
 * municipalities the INE file does not have yet, in title case (Catastro writes without accents and cuts at 30
 * characters). «foral» stays in the answer for the web, but the list is complete.
 *
 * Matching without accents, case, articles or «de» (InHouseEstimator::placeKey()) against every «/» part of both names,
 * the aliases of precios.json («Crevillente», «Alcira»), Catastro::MUNICIPALITY_ALIASES and the towns inside a
 * municipality (NUCLEOS, named in the answer). Exact > starts with > contains; a near spelling only when nothing closer.
 */
final class Municipalities
{
    /** Towns and districts people write as if they were the municipality. ponytail: hand list, extend when a request fails. */
    public const NUCLEOS = [
        'Puerto de Sagunto' => '46220', 'Port de Sagunt' => '46220', 'Grao de Sagunto' => '46220', 'Grau de Sagunt' => '46220',
        'Grao de Gandía' => '46131', 'Grau de Gandia' => '46131', 'Playa de Gandía' => '46131', 'Platja de Gandia' => '46131',
        'El Saler' => '46250', 'El Palmar' => '46250', 'El Perellonet' => '46250', 'Pinedo' => '46250',
    ];

    /** @var array<string, string>|null INE code => official name */
    private static ?array $ine = null;

    /** @param  bool  $withCatastro  false: the INE's list alone (complete; no call out), as App\Support\Places uses it */
    public function __construct(private readonly Catastro $catastro = new Catastro, private readonly bool $withCatastro = true) {}

    /**
     * The INE's list: code (5 digits) => official name («Sagunt/Sagunto», «El Poble Nou de Benitatxell/Benitachell»).
     *
     * @return array<string, string>
     */
    public static function ine(): array
    {
        if (self::$ine === null) {
            $path = resource_path('valoraciones/municipios-ine.json');
            self::$ine = is_file($path) ? (array) json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR) : [];
        }

        return self::$ine;
    }

    /** The official name of an INE code, or null. */
    public static function name(?string $ine): ?string
    {
        return filled($ine) ? (self::ine()[(string) $ine] ?? null) : null;
    }

    /**
     * The name to show: the INE's when the code is known; else Catastro's capitals in title case; else as written.
     * For records saved before the INE list (Catastro's «BENITACHELL/EL POBLE NOU DE BE»).
     */
    public static function label(?string $name, ?string $ine = null): string
    {
        $name = trim((string) $name);

        return self::name($ine) ?? ($name !== '' && $name === mb_strtoupper($name) && $name !== mb_strtolower($name) ? self::titleCase($name) : $name);
    }

    /**
     * Municipalities of a province (INE code).
     *
     * @return array{municipios: list<array{nombre: string, ine: string, catastro: ?string}>, parcial?: true, foral?: true}
     */
    public function all(string $province): array
    {
        $foral = Provinces::foral($province);
        $list = [];
        foreach (self::ine() as $code => $name) {
            if (str_starts_with((string) $code, $province)) {
                $list[(string) $code] = ['nombre' => $name, 'ine' => (string) $code, 'catastro' => null];
            }
        }
        if ($this->withCatastro && ! $foral && Provinces::catastroName($province) !== null) {
            try {
                foreach (self::entries($this->catastro->municipalities($province)) as $e) {
                    $list[$e['ine']] = isset($list[$e['ine']]) ? [...$list[$e['ine']], 'catastro' => $e['catastro']] : $e;
                }
            } catch (CatastroUnavailable) {
                // the INE's list alone is complete
            }
        }
        if ($list === []) {   // no INE file and no Catastro: the price areas, marked «parcial»
            $list = collect((array) (InHouseEstimator::data()['ambitos'] ?? []))->filter(fn (array $a, int|string $ine): bool => str_starts_with((string) $ine, $province))
                ->map(fn (array $a, int|string $ine): array => ['nombre' => self::officialName((string) $a['nombre']), 'ine' => (string) $ine, 'catastro' => null])->all();

            return ['municipios' => array_values($list), 'parcial' => true] + ($foral ? ['foral' => true] : []);
        }

        return ['municipios' => array_values($list)] + ($foral ? ['foral' => true] : []);
    }

    /**
     * Autocomplete: at most $limit, best first.
     *
     * @return array{municipios: list<array{nombre: string, ine: string, texto: string, nucleo?: string}>, parcial?: true, foral?: true}
     */
    public function search(string $province, string $text, int $limit = 15): array
    {
        $list = $this->all($province);
        $list['municipios'] = array_map(fn (array $h): array => array_filter([
            'nombre' => $h['nombre'], 'ine' => $h['ine'], 'texto' => $h['nucleo'] !== null ? "{$h['nombre']} ({$h['nucleo']})" : $h['nombre'], 'nucleo' => $h['nucleo'],
        ], fn ($v): bool => $v !== null), array_slice(self::matches($list['municipios'], $text), 0, $limit));

        return $list;
    }

    /**
     * The POST's municipality (ValoracionesController::store). With «municipio_ine» it must be a municipality of the
     * province; without it, the written name is resolved with the same matching. Saves municipio (official name),
     * municipio_ine and municipio_escrito (the client's text, if different). Error null = go on: when the list could not
     * be read whole («parcial»: no INE file and Catastro down) nothing is blocked and an unknown name is kept as written.
     *
     * @param  array<string, mixed>  $property
     * @return array{0: array<string, mixed>, 1: array{campo: string, mensaje: string, sugerencias: list<string>}|null}
     */
    public function apply(array $property): array
    {
        $written = trim((string) ($property['municipio'] ?? ''));
        $ine = filled($property['municipio_ine'] ?? null) ? (string) $property['municipio_ine'] : null;
        $chosen = filled($property['provincia'] ?? null) ? Provinces::code((string) $property['provincia']) : null;
        if (filled($property['provincia'] ?? null) && $chosen === null && $ine === null) {
            return [$property, null];   // a province we do not know: nothing to check against
        }

        if ($ine !== null) {
            $province = substr($ine, 0, 2);
            $list = Provinces::name($province) === null || ($chosen !== null && $chosen !== $province) ? null : $this->all($province);
            $found = collect($list['municipios'] ?? [])->firstWhere('ine', $ine);
            if ($list === null || ($found === null && ! isset($list['parcial']))) {
                return [$property, ['campo' => 'inmueble.municipio_ine', 'sugerencias' => [],
                    'mensaje' => __('clarto.valoraciones.municipio_fuera_de_provincia', ['provincia' => Provinces::name($chosen ?? $province) ?? $province])]];
            }

            return [self::keep($property, $written, (string) ($found['nombre'] ?? $written), $ine), null];
        }

        $province = $chosen ?? Provinces::code((string) ($property['codigo_postal'] ?? '')) ?? '46';
        $list = $this->all($province);
        $hits = self::matches($list['municipios'], $written);
        $one = self::best($list['municipios'], $written, $hits);
        if ($one !== null) {
            return [self::keep($property, $written, $one['nombre'], $one['ine']), null];
        }
        if (isset($list['parcial'])) {
            return [$property, null];
        }

        return [$property, ['campo' => 'inmueble.municipio', 'sugerencias' => array_values(array_unique(array_column(array_slice($hits, 0, 5), 'nombre'))),
            'mensaje' => __('clarto.valoraciones.municipio_no_encontrado', ['municipio' => $written, 'provincia' => Provinces::name($province)])]];
    }

    /**
     * The one municipality a written name clearly means: the only exact match, or the only match at all. Null if none
     * or several.
     *
     * @param  list<array<string, mixed>>  $entries
     * @param  list<array<string, mixed>>|null  $hits  matches() already computed
     * @return array<string, mixed>|null
     */
    public static function best(array $entries, string $text, ?array $hits = null): ?array
    {
        $hits ??= self::matches($entries, $text);
        $exact = array_values(array_filter($hits, fn (array $h): bool => $h['rango'] === 0));

        return match (true) {
            count($exact) === 1 => $exact[0],
            $exact === [] && count($hits) === 1 && $hits[0]['rango'] < 3 => $hits[0],
            default => null,
        };
    }

    /**
     * Entries matching a written name, best first, each with «rango» (0 exact, 1 starts with, 2 contains, 3 near spelling)
     * and «nucleo» (the town inside the municipality that matched, else null).
     *
     * @param  list<array{nombre: string, ine: string, catastro: ?string}>  $entries
     * @return list<array{nombre: string, ine: string, catastro: ?string, rango: int, nucleo: ?string}>
     */
    public static function matches(array $entries, string $text): array
    {
        $q = InHouseEstimator::placeKey($text);
        if (strlen($q) < 2) {
            return [];
        }
        $aliases = self::aliases($entries);
        $near = max(1, intdiv(strlen($q), 5));
        $hits = [];
        foreach ($entries as $e) {
            $best = null;
            foreach (array_fill_keys(self::keys($e), null) + ($aliases[$e['ine']] ?? []) as $key => $nucleo) {
                $key = (string) $key;
                $rank = match (true) {
                    $key === $q => 0,
                    str_starts_with($key, $q) => 1,
                    str_contains($key, $q) => 2,
                    abs(strlen($key) - strlen($q)) <= $near && levenshtein($key, $q) <= $near => 3,
                    default => null,
                };
                if ($rank !== null && ($best === null || [$rank, $nucleo !== null] < [$best['rango'], $best['nucleo'] !== null])) {
                    $best = ['rango' => $rank, 'nucleo' => $nucleo];
                }
            }
            if ($best !== null) {
                $hits[] = [...$e, ...$best];
            }
        }
        usort($hits, fn (array $a, array $b): int => [$a['rango'], $a['nombre']] <=> [$b['rango'], $b['nombre']]);
        $close = array_values(array_filter($hits, fn (array $h): bool => $h['rango'] < 3));

        return $close !== [] ? $close : $hits;
    }

    /**
     * Catastro's list as entries with the official name: the INE's, else precios.json's, else Catastro's in title case.
     *
     * @param  list<array{nm: string, ine: string}>  $catastro
     * @return list<array{nombre: string, ine: string, catastro: string}>
     */
    public static function entries(array $catastro): array
    {
        $areas = (array) (InHouseEstimator::data()['ambitos'] ?? []);

        return array_map(fn (array $m): array => [
            'nombre' => self::name($m['ine']) ?? (isset($areas[$m['ine']]['nombre']) ? self::officialName((string) $areas[$m['ine']]['nombre']) : self::titleCase($m['nm'])),
            'ine' => $m['ine'],
            'catastro' => $m['nm'],
        ], $catastro);
    }

    /** INE's «Puerto de Santa María, El» / «Vila Joiosa, la/Villajoyosa» → «El Puerto de Santa María» / «La Vila Joiosa/Villajoyosa». */
    public static function officialName(string $name): string
    {
        return implode('/', array_map(function (string $part): string {
            if (! preg_match("/^(.+), (\p{L}+'?)$/u", trim($part), $m)) {
                return trim($part);
            }

            return mb_strtoupper(mb_substr($m[2], 0, 1)).mb_substr($m[2], 1).(str_ends_with($m[2], "'") ? '' : ' ').$m[1];
        }, explode('/', $name)));
    }

    /** Catastro's «CANET D'EN BERENGUER», «SAGUNTO / SAGUNT», «EL REAL DE GANDIA» → «Canet d'En Berenguer», «Sagunto/Sagunt», «El Real de Gandia». */
    public static function titleCase(string $catastro): string
    {
        $name = mb_convert_case(mb_strtolower(str_replace(' / ', '/', trim($catastro))), MB_CASE_TITLE);
        $name = (string) preg_replace_callback("/(^|[\s\/])([dl])'(\p{L})/iu", fn (array $m): string => $m[1].($m[1] === '' || $m[1] === '/' ? mb_strtoupper($m[2]) : mb_strtolower($m[2]))."'".mb_strtoupper($m[3]), $name);

        return (string) preg_replace_callback('/(?<=\s)(De|Del|Dels|La|Las|Los|El|Els|Les|Y|I|En)(?=\s)/u', fn (array $m): string => mb_strtolower($m[1]), $name);
    }

    /**
     * @param  array<string, mixed>  $property
     * @return array<string, mixed>
     */
    private static function keep(array $property, string $written, string $name, string $ine): array
    {
        return [...$property, 'municipio' => $name, 'municipio_ine' => $ine] + ($written !== '' && $written !== $name ? ['municipio_escrito' => $written] : []);
    }

    /**
     * @param  array{nombre: string, catastro: ?string}  $entry
     * @return list<string>
     */
    private static function keys(array $entry): array
    {
        $names = [$entry['nombre'], ...explode('/', $entry['nombre']), (string) $entry['catastro'], ...explode('/', (string) $entry['catastro'])];

        return array_values(array_filter(array_unique(array_map(InHouseEstimator::placeKey(...), $names))));
    }

    /**
     * Other names by INE code: key => the town's name (NUCLEOS) or null (another name of the municipality itself).
     *
     * @param  list<array{nombre: string, ine: string, catastro: ?string}>  $entries
     * @return array<string, array<string, ?string>>
     */
    private static function aliases(array $entries): array
    {
        $out = [];
        foreach ((array) (InHouseEstimator::data()['alias'] ?? []) as $alias => $ine) {
            $out[(string) $ine][InHouseEstimator::placeKey((string) $alias)] = null;
        }
        foreach (Catastro::MUNICIPALITY_ALIASES as $alias => $target) {
            foreach ($entries as $e) {
                if (in_array(InHouseEstimator::placeKey($target), self::keys($e), true)) {
                    $out[$e['ine']][InHouseEstimator::placeKey($alias)] = null;
                }
            }
        }
        foreach (self::NUCLEOS as $town => $ine) {
            $out[$ine][InHouseEstimator::placeKey($town)] = $town;
        }

        return $out;
    }
}
