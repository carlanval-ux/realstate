<?php

declare(strict_types=1);

namespace App\Casafari;

use App\Casafari\Models\Report;
use App\Models\User;
use Illuminate\Support\Facades\Storage;

/**
 * The rest of CASAFARI's API, one tool per question. What each one asks for and costs is in herramientas.json, made from
 * CASAFARI's own definitions with scripts/casafari-catalogo.mjs; its texts are in lang/…/casafari_api.php.
 *
 * Left out because they would answer nothing here: registered closing prices (France, Italy, Poland and Portugal), the
 * Italian zone quotations, the German plots and parcels, and the brochures, which CASAFARI keeps for its own assistant.
 */
final class Tools
{
    /** @var array<string, array{0: string, 1: list<string>}> family => icon, tools in the order they are shown */
    public const FAMILIES = [
        'inmuebles' => ['heroicon-o-home-modern', ['buscar_inmuebles', 'contar_inmuebles', 'inmueble_por_enlace', 'ficha_inmueble']],
        'valorar' => ['heroicon-o-scale', ['valorar_comparables', 'valorar_obra_nueva', 'valor_referencia', 'valores_municipio']],
        'mercado' => ['heroicon-o-chart-bar', ['analisis_zona', 'evolucion_zona', 'tendencia_zona', 'precios_zona', 'dormitorios_zona', 'tiempos_zona', 'mapa_zona', 'muestra_zona']],
        'captar' => ['heroicon-o-arrow-trending-down', ['bajadas_precio', 'bajada_ficha', 'anuncio_particular']],
        'agencias' => ['heroicon-o-building-storefront', ['agencias_zona', 'cuota_mercado', 'buscar_agencia', 'ficha_agencia', 'territorio_agencia', 'cambios_agencias', 'filtrar_agencias', 'red_franquicia', 'cobertura_agencias']],
        'comision' => ['heroicon-o-user-group', ['compartir_comision', 'agencias_comision']],
        'locales' => ['heroicon-o-shopping-bag', ['buscar_locales', 'afinar_locales', 'ficha_local', 'comparar_locales', 'mercado_locales', 'ubicacion_local', 'leer_requisitos']],
        'catastro' => ['heroicon-o-map', ['catastro_buscar', 'catastro_ficha', 'urbanismo_parcela']],
        'clientes' => ['heroicon-o-share', ['ficha_compartida', 'estudio_mercado', 'fichas_compartidas', 'visitas_ficha', 'guardar_carpeta']],
        'lugares' => ['heroicon-o-map-pin', ['lugares', 'lugares_dentro', 'lugar_punto', 'webs_zona', 'agencias_nombre']],
    ];

    /** Where a file waits between the form and the question. */
    public const FILES = 'casafari-archivos';

    /** @return array<string, array{method: string, path: string, tokens: int, inside?: string, next?: string, first: list<string>, schema: array<string, mixed>}> */
    public static function all(): array
    {
        static $tools = null;   // the file ships with the code: the same for every request

        return $tools ??= json_decode((string) file_get_contents(__DIR__.'/herramientas.json'), true, 64, JSON_THROW_ON_ERROR);
    }

    /**
     * @return array{method: string, path: string, tokens: int, inside?: string, next?: string, first: list<string>, schema: array<string, mixed>}
     *
     * @throws CasafariException
     */
    public static function get(string $key): array
    {
        return self::all()[$key] ?? throw new CasafariException(__('casafari_api.errores.herramienta'), 'herramienta');
    }

    public static function name(string $key): string
    {
        return __('casafari_api.herramientas.'.$key.'.0');
    }

    /**
     * What is sent, from what was written in the form: only what the tool knows, with its types. Spain and Spanish are
     * always the ones asked for.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     *
     * @throws CasafariException when something needed is missing: nothing has been spent
     */
    public static function arguments(string $key, array $data): array
    {
        $schema = self::get($key)['schema'];
        $known = $schema['properties'];
        if (isset($known['content_base64'])) {
            return self::file((string) ($data['content_base64'] ?? ''));
        }
        foreach (['country' => 'ES', 'lang' => 'es'] as $field => $value) {
            if (! isset($data['cursor']) && isset($known[$field]) && (! isset($known[$field]['enum']) || in_array($value, $known[$field]['enum'], true))) {
                $data[$field] = $value;
            }
        }
        // CASAFARI wants a label for the series: any will do.
        if (isset($known['segment']['properties']['alias'])) {
            $data['segment']['alias'] = 'zona';
        }

        return self::clean($schema, $data) ?? [];
    }

    /**
     * Asks and keeps the answer as a report. The price has been accepted before getting here.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws CasafariException
     */
    public static function run(string $key, array $data, int|string $teamId, User $user): Report
    {
        $tool = self::get($key);
        $asked = $sent = self::arguments($key, $data);
        if (isset($sent['content_base64'])) {
            $sent['content_base64'] = base64_encode((string) Storage::disk('local')->get($sent['content_base64']));
        }
        $answer = Casafari::paid($key, isset($tool['inside']) ? [$tool['inside'] => $sent] : $sent, $teamId, $user);
        if (isset($asked['content_base64'])) {
            Storage::disk('local')->delete($asked['content_base64']);
            unset($asked['content_base64']);
        }

        return Report::query()->create(['team_id' => $teamId, 'user_id' => $user->getKey(), 'tipo' => 'consulta', 'tokens' => $tool['tokens'],
            'titulo' => mb_strimwidth(implode(' · ', array_filter([self::name($key), self::about($asked)])), 0, 300, '…'),
            'datos' => ['h' => $key, 'argumentos' => $asked, 'respuesta' => Answer::withoutContacts($answer, str_starts_with($tool['path'], 'agencygraph'))]]);
    }

    /**
     * The next page of an answer, which is another question at its own price; null when there is no more.
     *
     * @return array{h: string, datos: array<string, mixed>}|null
     */
    public static function next(Report $report): ?array
    {
        $key = (string) ($report->datos['h'] ?? '');
        $tool = self::all()[$key] ?? [];
        $answer = (array) ($report->datos['respuesta'] ?? []);
        $asked = (array) ($report->datos['argumentos'] ?? []);
        if (! isset($tool['next'])) {
            return null;
        }
        $cursor = $answer['next'] ?? $answer['next_cursor'] ?? $answer['cursor'] ?? data_get($answer, 'pagination.next_cursor');
        if (is_string($cursor) && $cursor !== '') {
            // CASAFARI wants the mark of the next page alone, except where it says otherwise.
            $same = $tool['next'] !== $key ? [] : ($key === 'bajadas_precio' ? array_intersect_key($asked, ['page_size' => 1]) : $asked);

            return ['h' => $tool['next'], 'datos' => ['cursor' => $cursor] + $same];
        }
        $known = $tool['schema']['properties'];
        $size = $asked['size'] ?? $asked['limit'] ?? $known['size']['default'] ?? $known['limit']['default'] ?? null;
        $rows = count(Answer::mainList($answer));

        return isset($known['offset']) && $size !== null && $rows >= $size && $rows > 0
            ? ['h' => $key, 'datos' => ['offset' => ($asked['offset'] ?? 0) + $rows] + $asked] : null;
    }

    /** A list of points of a map: written in the form as «39.67, -0.23», one a line. @param array<string, mixed> $node */
    public static function isPoints(array $node): bool
    {
        return $node['type'] === 'array' && (isset($node['items']['properties']['latitude']) || isset($node['items']['properties']['lat']));
    }

    /**
     * @param  array<string, mixed>  $node
     *
     * @throws CasafariException
     */
    private static function clean(array $node, mixed $value, string $name = ''): mixed
    {
        if ($value === null || $value === '' || $value === []) {
            $value = $node['type'] === 'object' ? [] : null;
        }
        if ($node['type'] === 'object') {
            $out = [];
            foreach ($node['properties'] ?? [] as $field => $inner) {
                $part = self::clean($inner, is_array($value) ? ($value[$field] ?? null) : null, $field);
                if ($part !== null) {
                    $out[$field] = $part;
                }
            }
            if ($out !== [] && isset($node['properties']['country_code'])) {
                $out['country_code'] = 'ES';
            }
            $missing = array_diff($node['required'] ?? [], array_keys($out));
            // An empty part is not sent; half a part would be a filter left out without saying so.
            if ($missing !== [] && ($out !== [] || $name === '')) {
                throw new CasafariException(__('casafari_api.errores.faltan', ['campos' => implode(', ', array_map(Answer::label(...), $missing))]), 'faltan');
            }

            return $out === [] ? null : $out;
        }
        if ($value === null) {
            return null;
        }
        if ($node['type'] === 'array') {
            if (is_string($value)) {
                $value = self::points($node, $value);
            }
            $out = array_values(array_filter(array_map(fn (mixed $v): mixed => self::clean($node['items'], $v, $name), (array) $value), fn (mixed $v): bool => $v !== null));

            return $out === [] ? null : array_slice($out, 0, $node['maxItems'] ?? 100);
        }
        if (! is_scalar($value)) {
            return null;
        }
        $value = match ($node['type']) {
            'boolean' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
            'integer' => is_numeric($value) ? (int) round((float) $value) : null,
            'number' => is_numeric($value) ? (float) $value : null,
            default => mb_substr(trim((string) $value), 0, $node['maxLength'] ?? 4000),
        };
        if ($node['date'] ?? false) {
            $value = preg_match('/^\d{4}-\d{2}-\d{2}/', (string) $value, $day) === 1 ? $day[0] : null;
        }

        return isset($node['enum']) && ! in_array($value, $node['enum'], true) ? null : $value;
    }

    /**
     * The points written in the form. CASAFARI wants outlines closed: the first point again at the end.
     *
     * @param  array<string, mixed>  $node
     * @return list<mixed>
     *
     * @throws CasafariException
     */
    private static function points(array $node, string $text): array
    {
        if (! self::isPoints($node)) {   // several outlines, with an empty line between them
            return array_map(fn (string $part): array => self::points($node['items'], $part), preg_split('/\R\s*\R/', trim($text)) ?: []);
        }
        [$lat, $lng] = array_keys($node['items']['properties']);
        $points = [];
        foreach (preg_split('/\R/', trim($text)) ?: [] as $line) {
            if (preg_match('/^\s*(-?\d+(?:\.\d+)?)\s*[,;\s]\s*(-?\d+(?:\.\d+)?)\s*$/', $line, $m) !== 1) {
                throw new CasafariException(__('casafari_api.errores.puntos'), 'puntos');
            }
            $points[] = [$lat => (float) $m[1], $lng => (float) $m[2]];
        }
        if (count($points) < 3) {
            throw new CasafariException(__('casafari_api.errores.puntos'), 'puntos');
        }

        return $points[0] === end($points) ? $points : [...$points, $points[0]];
    }

    /**
     * @return array{content_base64: string, media_type: string, filename: string} the first one still as its path
     *
     * @throws CasafariException
     */
    private static function file(string $path): array
    {
        $disk = Storage::disk('local');
        if (preg_match('#^'.self::FILES.'/[A-Za-z0-9_-]+\.[A-Za-z0-9]+$#', $path) !== 1 || ! $disk->exists($path)) {
            throw new CasafariException(__('casafari_api.errores.archivo'), 'archivo');
        }

        return ['content_base64' => $path, 'media_type' => (string) $disk->mimeType($path), 'filename' => basename($path)];
    }

    /** What an answer is about, for its title: the place, the address, the reference… @param array<string, mixed> $asked */
    private static function about(array $asked): string
    {
        $boundary = $asked['custom_location_boundary'] ?? $asked['location_boundary'] ?? data_get($asked, 'segment.custom_location_boundary') ?? [];
        $places = array_filter(array_map(Casafari::placeName(...), array_slice([...(array) ($asked['location_ids'] ?? $boundary['location_ids'] ?? []), ...(array) ($asked['location_id'] ?? [])], 0, 3)));
        $text = data_get($boundary, 'circle.target_point.address');
        foreach (['address', 'url', 'reference', 'q', 'query', 'name', 'brand', 'municipality', 'ref', 'cadastral_ref', 'brief', 'question', 'change', 'title', 'folder'] as $field) {
            $text ??= is_string($asked[$field] ?? null) ? $asked[$field] : null;
        }

        return implode(', ', $places) ?: mb_strimwidth((string) $text, 0, 120, '…');
    }
}
