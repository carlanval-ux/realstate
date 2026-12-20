<?php

declare(strict_types=1);

namespace App\Intelligence\Ai;

use App\Valuations\Municipalities;
use Illuminate\Support\Str;

/**
 * Validates in PHP what the AI proposes for a study (issue #198). A field survives only if the user's own words
 * support it: every number must appear in the query (in figures or words), every place name must be written in it,
 * every yes/no feature and type must be named. The rest is dropped and turned into a question: the AI interprets,
 * it never fills a gap. Unknown keys are ignored.
 *
 * The result uses MarketQuery's names (the data engine's contract, block 0) plus «municipio», the official name:
 *   operacion, tipologia, municipio, municipioIne, codigoPostal, distrito, barrio, direccion, radioMetros,
 *   filtros{dormitorios_min, dormitorios_max, banos_min, superficie_min, superficie_max, precio_min, precio_max,
 *           ascensor, terraza, garaje, trastero, piscina, exterior}
 * Absent = null (operacion null means «not said»; MarketQuery then uses venta).
 */
final class StudyDefinition
{
    public const TYPES = ['vivienda', 'piso', 'casa', 'atico', 'duplex', 'estudio', 'local', 'oficina', 'garaje', 'trastero', 'terreno', 'edificio'];

    /** @var array<string, array{0: int, 1: int, 2: string}> filter => [min, max, label] */
    public const NUMBERS = [
        'dormitorios_min' => [0, 20, 'dormitorios mínimos'],
        'dormitorios_max' => [0, 20, 'dormitorios máximos'],
        'banos_min' => [0, 10, 'baños mínimos'],
        'superficie_min' => [5, 100000, 'superficie mínima (m²)'],
        'superficie_max' => [5, 100000, 'superficie máxima (m²)'],
        'precio_min' => [100, 1000000000, 'precio mínimo (€)'],
        'precio_max' => [100, 1000000000, 'precio máximo (€)'],
    ];

    /** @var array<string, string> feature => words that name it (ASCII, lower case) */
    public const FEATURES = [
        'ascensor' => 'ascensor|ascensors|elevator|lift',
        'terraza' => 'terraza|terrazas|terrassa|terrace|balcon',
        'garaje' => 'garaje|garatge|parking|aparcamiento|garage|plaza de garaje',
        'trastero' => 'trastero|traster|storage',
        'piscina' => 'piscina|pool',
        'exterior' => 'exterior|exteriores',
    ];

    /** @var array<string, string> type => words that name it */
    private const TYPE_WORDS = [
        'vivienda' => 'vivienda|viviendas|habitatge|habitatges|home|homes|housing|residencial|residential',
        'piso' => 'piso|pisos|pis|apartamento|apartamentos|apartament|apartaments|flat|flats|apartment|apartments',
        'casa' => 'casa|casas|chalet|chalets|xalet|adosado|adosados|unifamiliar|unifamiliares|house|houses|villa|villas',
        'atico' => 'atico|aticos|atic|penthouse|penthouses',
        'duplex' => 'duplex',
        'estudio' => 'estudio|estudios|estudi|studio|studios',
        'local' => 'local|locales|bajo comercial|commercial',
        'oficina' => 'oficina|oficinas|office|offices',
        'garaje' => 'garaje|garajes|garatge|parking|plaza de aparcamiento|plazas de garaje',
        'trastero' => 'trastero|trasteros|traster|storage',
        'terreno' => 'terreno|terrenos|solar|solares|parcela|parcelas|terreny|land|plot',
        'edificio' => 'edificio|edificios|edifici|building',
    ];

    private const OPERATIONS = [
        'venta' => 'venta|ventas|vender|vende|vendido|vendidos|vendida|vendidas|compra|comprar|venda|venut|venuts|venuda|venudes|sale|sales|sold|buy|buying',
        'alquiler' => 'alquiler|alquileres|alquilar|alquila|alquilado|alquilados|alquilada|alquiladas|arrendamiento|lloguer|llogar|llogat|llogats|rent|rental|rented|renting|let',
    ];

    /** Number words (es, va, en). «un/una/one» only count before a room word, or «un piso» would justify 1. */
    private const WORDS = [
        'dos' => 2, 'tres' => 3, 'cuatro' => 4, 'cinco' => 5, 'seis' => 6, 'siete' => 7, 'ocho' => 8, 'nueve' => 9, 'diez' => 10,
        'quatre' => 4, 'cinc' => 5, 'sis' => 6, 'set' => 7, 'vuit' => 8, 'deu' => 10,
        'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9, 'ten' => 10,
    ];

    private const PLACE_LABELS = ['municipio' => 'el municipio', 'distrito' => 'el distrito', 'barrio' => 'el barrio', 'direccion' => 'la dirección'];

    /**
     * @param  array<string, mixed>  $raw  the AI's JSON (snake_case keys, see StudyAnalyst::QUERY_INSTRUCTIONS)
     * @return array{definicion: array<string, mixed>, preguntas: list<string>, descartados: list<string>}
     */
    public static function fromAi(array $raw, string $query): array
    {
        $text = self::normalize($query);
        $known = self::numbersIn($query);
        $questions = [];
        $dropped = [];
        $definition = ['operacion' => null, 'tipologia' => null, 'municipio' => null, 'municipioIne' => null, 'codigoPostal' => null,
            'distrito' => null, 'barrio' => null, 'direccion' => null, 'radioMetros' => null, 'filtros' => []];

        // Operation and type: from the list and named in the query.
        $operation = self::choice($raw['operacion'] ?? null, array_keys(self::OPERATIONS));
        if ($operation !== null) {
            if (self::names($text, self::OPERATIONS[$operation])) {
                $definition['operacion'] = $operation;
            } else {
                $dropped[] = 'operacion';
                $questions[] = "¿El estudio es de {$operation}? No lo he visto en tu consulta.";
            }
        }
        $type = self::choice($raw['tipologia'] ?? null, self::TYPES);
        if ($type !== null) {
            if (self::names($text, self::TYPE_WORDS[$type])) {
                $definition['tipologia'] = $type;
            } else {
                $dropped[] = 'tipologia';
                $questions[] = "¿Qué tipo de inmueble quieres analizar? La propuesta era «{$type}», pero no lo dice tu consulta.";
            }
        }

        // Places: written in the query, as written.
        foreach (self::PLACE_LABELS as $field => $label) {
            $value = self::text($raw[$field] ?? null);
            if ($value === null) {
                continue;
            }
            if (mb_strlen($value) >= 2 && str_contains($text, self::normalize($value))) {
                $definition[$field] = $value;
            } else {
                $dropped[] = $field;
                $questions[] = "¿Cuál es {$label}? La propuesta era «{$value}», pero no aparece en tu consulta.";
            }
        }
        $postcode = self::text($raw['codigo_postal'] ?? null);
        if ($postcode !== null) {
            if (preg_match('/^\d{5}$/', $postcode) && str_contains($query, $postcode)) {
                $definition['codigoPostal'] = $postcode;
            } else {
                $dropped[] = 'codigo_postal';
            }
        }
        if ($definition['municipio'] !== null) {
            [$definition, $question] = self::resolveMunicipality($definition);
            if ($question !== null) {
                $questions[] = $question;
            }
        }

        // Numbers: each one said in the query, inside its range.
        foreach (self::NUMBERS as $field => [$min, $max, $label]) {
            $value = $raw[$field] ?? null;
            if ($value === null || $value === '') {
                continue;
            }
            if (! is_numeric($value) || (float) $value < $min || (float) $value > $max || ! self::isKnown((float) $value, $known)) {
                $dropped[] = $field;
                $questions[] = "¿Qué {$label} quieres? No he encontrado «{$value}» en tu consulta.";

                continue;
            }
            $definition['filtros'][$field] = (float) $value === floor((float) $value) ? (int) $value : (float) $value;
        }
        $radius = $raw['radio_metros'] ?? null;
        if ($radius !== null && $radius !== '') {
            if (is_numeric($radius) && (float) $radius >= 50 && (float) $radius <= 50000 && self::isKnown((float) $radius, $known)) {
                $definition['radioMetros'] = (float) $radius;
            } else {
                $dropped[] = 'radio_metros';
            }
        }
        foreach (['dormitorios', 'superficie', 'precio'] as $pair) {
            $low = $definition['filtros'][$pair.'_min'] ?? null;
            $high = $definition['filtros'][$pair.'_max'] ?? null;
            if ($low !== null && $high !== null && $low > $high) {
                unset($definition['filtros'][$pair.'_min'], $definition['filtros'][$pair.'_max']);
                $dropped[] = $pair;
                $questions[] = "El mínimo y el máximo de {$pair} están al revés: revísalos en el formulario.";
            }
        }

        // Features: only true or false when the query names them.
        foreach (self::FEATURES as $feature => $words) {
            $value = $raw[$feature] ?? null;
            if (! is_bool($value)) {
                continue;
            }
            if (self::names($text, $words)) {
                $definition['filtros'][$feature] = $value;
            } else {
                $dropped[] = $feature;
            }
        }

        if ($definition['municipio'] === null && $definition['municipioIne'] === null && $definition['distrito'] === null && $definition['barrio'] === null
            && $definition['codigoPostal'] === null && $definition['direccion'] === null) {
            $questions[] = '¿En qué zona quieres el estudio (municipio, barrio, código postal o dirección)?';
        } elseif ($definition['municipio'] === null && $definition['codigoPostal'] === null && ! in_array('municipio', $dropped, true)
            && ($definition['barrio'] !== null || $definition['distrito'] !== null)) {
            $questions[] = '¿En qué municipio está '.($definition['barrio'] ?? $definition['distrito']).'? Indícalo para buscar en el sitio correcto.';
        }

        foreach ((array) ($raw['preguntas'] ?? []) as $question) {
            if (is_string($question) && ($question = trim($question)) !== '' && count($questions) < 8) {
                $questions[] = mb_strimwidth($question, 0, 200, '…');
            }
        }

        return ['definicion' => $definition, 'preguntas' => array_values(array_unique($questions)), 'descartados' => $dropped];
    }

    /**
     * Every number the query states, in figures («250.000», «1,5 millones», «300k», «2 km») or words («dos»).
     *
     * @return list<float>
     */
    public static function numbersIn(string $query): array
    {
        $text = self::normalize($query);
        $text = (string) preg_replace('/m\s?[2²]\b|m²/u', 'm', $text);
        $found = [];
        preg_match_all('/(\d{1,3}(?:[.\s]\d{3})+|\d+)(?:,(\d+))?\s*(k\b|mil\b|millon(?:es)?\b|km\b)?/', $text, $matches, PREG_SET_ORDER);
        foreach ($matches as $m) {
            $value = (float) (preg_replace('/[.\s]/', '', $m[1]).(isset($m[2]) && $m[2] !== '' ? '.'.$m[2] : ''));
            $found[] = $value;
            $found[] = match ($m[3] ?? '') {
                'k', 'mil', 'km' => $value * 1000,
                'millon', 'millones' => $value * 1000000,
                default => $value,
            };
        }
        foreach (self::WORDS as $word => $value) {
            if (preg_match('/\b'.$word.'\b/', $text)) {
                $found[] = (float) $value;
            }
        }
        if (preg_match('/\b(un|una|uno|one|a)\s+(dormitorio|habitacion|bano|habitacio|bany|bedroom|bathroom|room)/', $text)) {
            $found[] = 1.0;
        }

        return array_values(array_unique($found, SORT_REGULAR));
    }

    /** Lower case, no accents, single spaces: what «is written in the query» is compared with. */
    public static function normalize(string $text): string
    {
        return trim((string) preg_replace('/\s+/', ' ', Str::lower(Str::ascii($text))));
    }

    /** @param  list<float>  $known */
    private static function isKnown(float $value, array $known): bool
    {
        foreach ($known as $number) {
            if (abs($number - $value) < 0.0001) {
                return true;
            }
        }

        return false;
    }

    private static function names(string $text, string $words): bool
    {
        return (bool) preg_match('/\b('.$words.')\b/', $text);
    }

    /** @param  list<string>  $allowed */
    private static function choice(mixed $value, array $allowed): ?string
    {
        $value = is_string($value) ? self::normalize($value) : null;

        return in_array($value, $allowed, true) ? $value : null;
    }

    private static function text(mixed $value): ?string
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }
        $value = trim((string) $value);

        return $value === '' || in_array(Str::lower($value), ['null', 'none', 'n/a', '-'], true) ? null : mb_substr($value, 0, 120);
    }

    /**
     * The written municipality against the INE's list (Municipalities, shared with the free valuation, read only).
     *
     * @param  array<string, mixed>  $definition
     * @return array{0: array<string, mixed>, 1: ?string}
     */
    private static function resolveMunicipality(array $definition): array
    {
        $entries = array_map(fn (string $name, int|string $ine): array => ['nombre' => $name, 'ine' => (string) $ine, 'catastro' => null], Municipalities::ine(), array_keys(Municipalities::ine()));
        $hits = Municipalities::matches($entries, (string) $definition['municipio']);
        $best = Municipalities::best($entries, (string) $definition['municipio'], $hits);
        if ($best !== null) {
            $definition['municipioIne'] = $best['ine'];
            $definition['municipio'] = $best['nombre'];

            return [$definition, null];
        }
        $options = array_slice(array_map(fn (array $h): string => $h['nombre'].' ('.$h['ine'].')', array_filter($hits, fn (array $h): bool => $h['rango'] === 0) ?: array_slice($hits, 0, 3)), 0, 5);

        return [$definition, $options === []
            ? "No encuentro «{$definition['municipio']}» en la lista de municipios del INE: revisa cómo se escribe."
            : "¿Qué municipio es «{$definition['municipio']}»? Puede ser: ".implode(', ', $options).'.'];
    }
}
