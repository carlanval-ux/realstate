<?php

declare(strict_types=1);

namespace App\Intelligence\Documents;

use App\Intelligence\Analytics\Market\IndicatorSheet;
use App\Intelligence\Analytics\Market\OfficialPoint;
use App\Intelligence\Data\Contracts\Provenance;
use App\Intelligence\Data\Models\Indicator;
use App\Intelligence\Data\Models\Source;
use App\Intelligence\Data\Models\Study;
use App\Intelligence\Data\Models\StudyItem;
use App\Intelligence\Studies\StudyCalculator;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * What a document may say about a study, read once and checked (docs/clarto/inteligencia-inmobiliaria.md §5.1, §9):
 * only a VALIDATED study, every figure taken from it (its `resultado`, its comparables and the sources' catalogue), and
 * nothing a source's licence does not allow for that audience. Nothing here calculates a new figure: the €/m² of a
 * comparable is its own price over its own surface, and the histogram groups those same values.
 *
 * What the documents read is a VIEW built from what the study flow (block 4) stores, never written back:
 *
 *     resultado.valoracion   ValuationResult::toArray() of the comparables engine (block 3)  → cifras, confianza, superficies
 *     resultado.valor        the validated rounded value, a NUMBER (block 2 reads it)         → cifras.central
 *     resultado.indicadores  MarketIndicators sheets by key (block 3)                         → mercado.indicadores, limitations
 *     definicion             subject (sujeto), address, municipality and area (ambito, zona)  → inmueble, mercado.ambito
 *     clarto_ii_study_items  the comparables, with the engine's `puntuacion` (0–100) and `ajustes` (Adjustments::between())
 *
 * Where the professional wrote no text, the view uses deterministic texts built from those figures (conclusion, key
 * points, methodology). A study may also store any of the view's own keys in `resultado` and they win: free texts are a
 * string or a map locale => string (`es` is the fallback). The view's keys:
 *
 *     confianza   alta | media | baja                                                                valuation
 *     conclusion  text
 *     claves      list<text>, 1–5
 *     cifras      {min, central, max, eur_m2, escenarios: {venta_rapida, mercado, aspiracional}}      valuation documents
 *     simulador   list<{precio, plazo_meses, probabilidad?}>                                         optional
 *     inmueble    {direccion, municipio, datos: list<{campo, valor, origen}>,
 *                  superficies: {construida|util|catastral: {valor, origen}}, discrepancias: list<text>,
 *                  foto?: {ruta (local disk), autorizada: bool}, lat?, lng?}                          valuation documents
 *     mercado     {ambito: {descripcion, radio_m?}, indicadores: list<{nombre, valor, unidad, procedencia, fuente (clave
 *                  or list of claves), periodo, muestra?, fiabilidad, definicion}>, evolucion?: {nombre, unidad, fuente,
 *                  procedencia, serie: list<{periodo, valor}>}, micromercados?: list<{nombre, valor, unidad, muestra?, fuente}>}
 *     metodologia {descripcion, limitaciones: list<text>}
 */
final class StudyReport
{
    /** document => study types that produce it */
    public const DOCUMENTS = [
        'estudio_mercado' => ['mercado', 'valoracion'],
        'informe_valoracion' => ['valoracion'],
        'dosier_propietario' => ['valoracion'],
    ];

    public const LOCALES = ['es', 'va', 'en', 'tr'];

    /** The team reviewing it in the panel (simulated data allowed, marked) / a third party (never simulated). */
    public const TEAM = 'equipo';

    public const THIRD_PARTY = 'terceros';

    /** @var array<string, mixed> */
    public readonly array $r;

    /** @var list<array<string, mixed>> */
    public readonly array $included;

    /** @var list<array<string, mixed>> */
    public readonly array $excluded;

    /** @var array<string, Source> clave => source used anywhere in the document */
    public readonly array $sources;

    public readonly bool $simulated;

    public readonly ?string $validator;

    /** Comparables from a provenance not allowed in client documents (config inteligencia.documentos.procedencias_no_cliente): left out of a third-party document, counted in the team one. */
    public readonly int $withheld;

    private function __construct(public readonly Study $study, public readonly string $document, public readonly string $locale, public readonly string $audience)
    {
        [$included, $excluded, $simulated, $withheld, $kept] = [[], [], (bool) $study->simulado, 0, new EloquentCollection()];
        foreach ($study->items()->with(['listing.source', 'transaction.source'])->orderByDesc('puntuacion')->orderBy('id')->get() as $item) {
            $row = self::comparable($item);
            $simulated = $simulated || $row['simulado'];
            if (self::clientRestricted($row) !== null) {
                $withheld++;
                if ($audience === self::THIRD_PARTY) {
                    continue;
                }
            }
            if ($item->incluido) {
                $included[] = $row;
                $kept->push($item);
            } else {
                $excluded[] = $row;
            }
        }
        $this->included = $included;
        $this->excluded = $excluded;
        $this->simulated = $simulated;
        $this->withheld = $withheld;
        // The stored indicators were computed with every included comparable: a client document recomputes them without the withheld ones.
        $indicators = $audience === self::THIRD_PARTY && $withheld > 0 ? StudyCalculator::indicators($study, (array) $study->definicion, $kept) : null;
        $this->r = self::view($study, count($included), $indicators);
        $this->validator = $study->validado_por !== null ? User::query()->whereKey($study->validado_por)->value('name') : null;
        $this->sources = $this->usedSources();
    }

    /** @throws DocumentRefused */
    public static function from(Study $study, string $document, string $locale, string $audience = self::THIRD_PARTY): self
    {
        $t = fn (string $key, array $replace = []): string => __('inteligencia_informes.errores.'.$key, $replace, in_array($locale, self::LOCALES, true) ? $locale : 'es');
        if (! isset(self::DOCUMENTS[$document])) {
            throw new DocumentRefused($t('documento', ['documento' => $document]));
        }
        if (! in_array($locale, self::LOCALES, true)) {
            throw new DocumentRefused($t('idioma', ['idioma' => $locale]));
        }
        if (! in_array($study->tipo, self::DOCUMENTS[$document], true)) {
            throw new DocumentRefused($t('tipo', ['tipo' => __('inteligencia.tipos.'.$study->tipo, [], $locale), 'documento' => __('inteligencia_informes.documentos.'.$document, [], $locale)]));
        }
        if (! in_array($study->estado, ['validado', 'compartido'], true) || $study->validado_en === null || $study->validado_por === null) {
            throw new DocumentRefused($t('no_validado', ['estado' => __('inteligencia.estados.'.$study->estado, [], $locale)]));
        }
        $report = new self($study, $document, $locale, $audience);
        if ($audience === self::THIRD_PARTY && $report->simulated) {
            throw new DocumentRefused($t('simulado'));
        }
        if ($audience === self::THIRD_PARTY && $report->isValuation() && $report->included === [] && $report->withheld > 0) {
            throw new DocumentRefused($t('solo_no_cliente', ['n' => $report->withheld]));
        }
        if (($missing = $report->missing()) !== []) {
            throw new DocumentRefused($t('incompleto', ['faltan' => implode(', ', $missing)]));
        }
        $use = $audience === self::THIRD_PARTY ? 'pdf_terceros' : 'mostrar_equipo';
        $refused = array_filter($report->sources, fn (Source $source): bool => ! $source->allows($use));
        if ($refused !== []) {
            throw new DocumentRefused($t('licencia', ['fuentes' => implode(', ', array_map(fn (Source $s): string => $s->nombre, $refused)),
                'uso' => $t($audience === self::THIRD_PARTY ? 'uso_terceros' : 'uso_equipo')]));
        }

        return $report;
    }

    /**
     * The valuation part of the view from a comparables valuation (`ValuationResult::toArray()`, block 3): `cifras`,
     * `confianza` and the surfaces of `inmueble`. Empty when the valuation was not calculated.
     *
     * @param  array<string, mixed>  $valuation
     * @return array<string, mixed>
     */
    public static function fromValuation(array $valuation): array
    {
        if (($valuation['estado'] ?? null) !== 'calculado') {
            return [];
        }
        $res = $valuation['resultado'];
        $price = fn (string $k): mixed => data_get($valuation, "escenarios.$k.precio");

        return [
            'confianza' => data_get($res, 'confianza.nivel'),
            'cifras' => ['min' => data_get($res, 'intervalo.inferior'), 'central' => $res['valor_redondeado'], 'max' => data_get($res, 'intervalo.superior'),
                'eur_m2' => $res['eur_m2'], 'escenarios' => ['venta_rapida' => $price('venta_rapida'), 'mercado' => $price('mercado'), 'aspiracional' => $price('salida_aspiracional')]],
            'inmueble' => [
                'superficies' => array_map(fn (?array $s): ?array => $s === null ? null : ['valor' => $s['m2'] ?? null, 'origen' => $s['origen'] ?? null], (array) data_get($valuation, 'inmueble.superficies', [])),
                'discrepancias' => (array) data_get($valuation, 'inmueble.discrepancias', []),
            ],
        ];
    }

    /**
     * The market part of this contract from the market indicators (`MarketIndicators::compute()`, block 3) and the
     * official points behind them: the calculated indicators with a single value for the table (an official series
     * gives its last value and its change), the longest official series for the evolution chart, and one limitation
     * line per indicator that could not be calculated («no calculable», «requiere fuente»). Percentiles and the
     * distribution stay in their sheets: the document draws its own from the comparables. Sources go by key
     * (clarto_ii_sources.clave), found by the name the sheets carry, so their licence is checked. The study flow adds
     * `mercado.ambito` and, if any, `micromercados`, and merges `limitaciones` into `metodologia.limitaciones`.
     *
     * @param  iterable<IndicatorSheet|array<string, mixed>>  $sheets
     * @param  list<OfficialPoint>  $official
     * @return array{indicadores: list<array<string, mixed>>, evolucion?: array<string, mixed>, limitaciones: list<string>}
     */
    public static function fromIndicators(iterable $sheets, array $official = []): array
    {
        $sheets = array_values(array_map(fn (mixed $s): array => $s instanceof IndicatorSheet ? $s->toArray() : (array) $s, [...$sheets]));
        $names = array_unique([...array_merge(...array_map(fn (array $s): array => (array) ($s['fuentes'] ?? []), $sheets ?: [[]])), ...array_map(fn (OfficialPoint $p): string => $p->fuente, $official)]);
        $keys = $names === [] ? [] : Source::query()->whereIn('nombre', $names)->pluck('clave', 'nombre')->all();
        $key = fn (string $name): string => $keys[$name] ?? $name;

        $out = ['indicadores' => [], 'limitaciones' => []];
        foreach ($sheets as $s) {
            if (($s['estado'] ?? null) !== IndicatorSheet::CALCULATED) {
                $out['limitaciones'][] = rtrim($s['nombre'].': '.($s['motivo'] ?? $s['estado']), '.').'.';

                continue;
            }
            $row = ['procedencia' => $s['tipo'], 'fuente' => array_values(array_unique(array_map($key, (array) $s['fuentes']))),
                'muestra' => $s['muestra'] ?: null, 'fiabilidad' => $s['fiabilidad'], 'definicion' => $s['definicion'], 'unidad' => (string) ($s['unidad'] ?? '')];
            $value = $s['valor'];
            if (is_int($value) || is_float($value)) {
                $out['indicadores'][] = $row + ['nombre' => $s['nombre'], 'valor' => $value, 'periodo' => $s['periodo'] ?? $s['fecha']];
            } elseif (is_array($value) && isset($value['ultimo'])) {
                $out['indicadores'][] = $row + ['nombre' => $s['nombre'], 'valor' => $value['ultimo'], 'periodo' => $value['periodo']];
                if ($value['variacion'] !== null) {
                    $out['indicadores'][] = ['nombre' => ($value['interanual'] ? 'Variación interanual · ' : 'Variación · ').$s['nombre'], 'valor' => round($value['variacion'] * 100, 1),
                        'unidad' => '%', 'periodo' => $value['periodo_anterior'].' – '.$value['periodo']] + $row;
                }
            }
        }

        $series = [];
        foreach ($official as $p) {
            $series["{$p->indicador}|{$p->ambito}|{$p->ambitoCodigo}|{$p->fuente}"][$p->periodo] = $p;
        }
        uasort($series, fn (array $a, array $b): int => count($b) <=> count($a));
        $longest = reset($series);
        if ($longest !== false && count($longest) >= 2) {
            ksort($longest);
            $last = end($longest);
            $out['evolucion'] = ['nombre' => str_replace('_', ' ', $last->indicador)." ($last->ambito)", 'unidad' => (string) ($last->unidad ?? ''), 'fuente' => $key($last->fuente), 'procedencia' => Provenance::Oficial->value,
                'serie' => array_values(array_map(fn (OfficialPoint $p): array => ['periodo' => $p->periodo, 'valor' => $p->valor], $longest))];
        }

        return $out;
    }

    /**
     * The view of a study the documents read (see the class docblock): block 3's valuation and indicators as block 4
     * stores them, the place and subject of `definicion`, deterministic texts where the professional wrote none, and
     * any view key the study stores itself on top (an assoc value replaces key by key; a list or scalar, whole).
     *
     * @param  array<string, array<string, mixed>>|null  $indicators  sheets to use instead of the stored ones (a client document without its withheld comparables)
     * @return array<string, mixed>
     */
    private static function view(Study $study, int $comparables, ?array $indicators = null): array
    {
        $stored = (array) ($study->getAttribute('resultado') ?? []);
        if ($indicators !== null) {
            $stored['indicadores'] = $indicators;
        }
        $definition = (array) ($study->getAttribute('definicion') ?? []);
        $view = self::fromValuation((array) ($stored['valoracion'] ?? []));
        if (is_numeric($stored['valor'] ?? null) && isset($view['cifras'])) {
            $view['cifras']['central'] = $stored['valor'];   // the validated figure (block 2 reads it there)
        }
        if (is_array($stored['indicadores'] ?? null) && $stored['indicadores'] !== []) {
            $market = self::fromIndicators($stored['indicadores'], self::officialPoints($study, $definition));
            $view['mercado'] = array_diff_key($market, ['limitaciones' => 1]);
            $main = array_key_first(array_filter($market['indicadores'], fn (array $i): bool => str_starts_with($i['unidad'], '€')));   // the headline: a price, not a count
            if ($main !== null) {
                $view['mercado']['indicadores'] = [$market['indicadores'][$main], ...array_values(array_diff_key($market['indicadores'], [$main => 1]))];
            }
            $view['metodologia']['limitaciones'] = $market['limitaciones'];
        }

        $subject = (array) ($definition['sujeto'] ?? []);
        $fields = ['referencia_catastral' => 'referencia_catastral', 'dormitorios' => 'dormitorios', 'banos' => 'banos', 'planta' => 'planta', 'ascensor' => 'ascensor',
            'ano_construccion' => 'anio_construccion', 'terraza' => 'terraza', 'garajes' => 'garaje', 'trastero' => 'trastero'];
        $data = filled($definition['tipologia'] ?? null) ? [['campo' => 'tipologia', 'valor' => Str::ucfirst(str_replace('_', ' ', (string) $definition['tipologia'])), 'origen' => 'ficha']] : [];
        foreach ($fields as $from => $field) {
            if (! in_array($subject[$from] ?? null, [null, ''], true)) {
                $data[] = ['campo' => $field, 'valor' => $subject[$from], 'origen' => $from === 'referencia_catastral' ? 'catastro' : 'ficha'];
            }
        }
        $view['inmueble'] = array_filter(['direccion' => $definition['direccion'] ?? null, 'municipio' => $definition['municipio'] ?? null, 'datos' => $data,
            'lat' => data_get($definition, 'zona.lat'), 'lng' => data_get($definition, 'zona.lng')], fn (mixed $v): bool => $v !== null) + ($view['inmueble'] ?? []);
        $place = implode(', ', array_filter([$definition['barrio'] ?? null, $definition['distrito'] ?? null, $definition['codigo_postal'] ?? null, $definition['municipio'] ?? null]));
        $view['mercado']['ambito'] = array_filter(['descripcion' => $place, 'radio_m' => ($definition['ambito'] ?? null) === 'radio' ? data_get($definition, 'zona.radio_m') : null], fn (mixed $v): bool => $v !== null);

        $texts = fn (string $key, callable $replace): array => array_combine(self::LOCALES, array_map(fn (string $l): string => __('inteligencia_informes.textos.'.$key, $replace($l), $l), self::LOCALES));
        $eur = fn (string $l, mixed $v): string => $l === 'en' ? '€'.number_format((float) $v) : number_format((float) $v, 0, ',', '.').' €';
        $indicators = count((array) data_get($view, 'mercado.indicadores', []));
        if (isset($view['cifras'])) {
            $c = $view['cifras'];
            $view['conclusion'] = $texts('conclusion_valoracion', fn (string $l): array => ['valor' => $eur($l, $c['central']), 'min' => $eur($l, $c['min']), 'max' => $eur($l, $c['max'])]);
            $view['metodologia']['descripcion'] = $texts('metodologia_valoracion', fn (): array => []);
        } else {
            $view['conclusion'] = $texts('conclusion_mercado', fn (): array => ['ambito' => $place, 'n' => $comparables, 'm' => $indicators]);
            $view['metodologia']['descripcion'] = $texts('metodologia_mercado', fn (): array => []);
        }
        $view['claves'] = array_values(array_filter([
            $comparables > 0 && isset($view['cifras']) ? $texts('clave_comparables', fn (): array => ['n' => $comparables]) : null,
            $indicators > 0 ? $texts('clave_indicadores', fn (): array => ['n' => $indicators]) : null,
            isset($view['mercado']['evolucion']) ? $texts('clave_oficial', fn (): array => ['nombre' => $view['mercado']['evolucion']['nombre']]) : null,
        ]));
        $view['metodologia']['limitaciones'] ??= [];
        if (! isset($view['confianza']) && isset($view['mercado']['indicadores'][0])) {   // a market study: the reliability of its main indicator
            $view['confianza'] = in_array($r = $view['mercado']['indicadores'][0]['fiabilidad'], ['alta', 'media'], true) ? $r : 'baja';
        }

        foreach (array_diff_key($stored, array_flip(['valor', 'valoracion', 'indicadores', 'comparables', 'calculado_en', 'inversion'])) as $key => $value) {
            $view[$key] = is_array($value) && ! array_is_list($value) && is_array($view[$key] ?? null) ? array_replace($view[$key], $value) : $value;
        }

        return $view;
    }

    /**
     * The official points of the study's municipality, postcode and province (team's or shared) for the evolution chart:
     * the same series block 4 gives the indicators engine.
     *
     * @param  array<string, mixed>  $definition
     * @return list<OfficialPoint>
     */
    private static function officialPoints(Study $study, array $definition): array
    {
        $ine = (string) ($definition['municipio_ine'] ?? '');
        $scopes = array_filter(['municipio' => $ine, 'cp' => (string) ($definition['codigo_postal'] ?? ''), 'provincia' => substr($ine, 0, 2)]);

        // ponytail: same query as StudyCalculator::indicators() (block 4, private); share it if a third reader appears
        return $scopes === [] ? [] : Indicator::query()->with('source')
            ->where(fn (Builder $q) => $q->whereNull('team_id')->orWhere('team_id', $study->team_id))
            ->where(fn (Builder $q) => collect($scopes)->each(fn (string $code, string $scope) => $q->orWhere(fn (Builder $w) => $w->where('ambito', $scope)->where('ambito_codigo', $code))))
            ->get()->map(fn (Indicator $i): OfficialPoint => OfficialPoint::fromIndicator($i))->values()->all();
    }

    public function isValuation(): bool
    {
        return $this->document !== 'estudio_mercado';
    }

    /** A free text of the study in the document's language (map locale => text, or one text). */
    public function text(mixed $value): string
    {
        if (is_array($value)) {
            $value = $value[$this->locale] ?? $value['es'] ?? reset($value);
        }

        return trim((string) $value);
    }

    /** @return list<string> */
    public function texts(mixed $values): array
    {
        return array_values(array_filter(array_map(fn (mixed $v): string => $this->text($v), (array) $values), fn (string $v): bool => $v !== ''));
    }

    /** SHA-256 of what the document shows (study version, result and comparables): printed and kept with the link. */
    public function fingerprint(): string
    {
        return hash('sha256', (string) json_encode([$this->study->getKey(), $this->study->version, $this->r, $this->included, $this->excluded]));
    }

    /** @return list<string> the result keys this document needs and the study lacks */
    private function missing(): array
    {
        $need = ['confianza', 'conclusion', 'claves', 'mercado.ambito.descripcion', 'mercado.indicadores', 'metodologia.descripcion'];
        if ($this->isValuation()) {
            $need = [...$need, 'cifras.min', 'cifras.central', 'cifras.max', 'cifras.eur_m2', 'cifras.escenarios.venta_rapida', 'cifras.escenarios.mercado',
                'cifras.escenarios.aspiracional', 'inmueble.direccion', 'inmueble.municipio', 'inmueble.superficies'];
        }
        $missing = array_values(array_filter($need, fn (string $key): bool => in_array(data_get($this->r, $key), [null, '', []], true)));
        if ($this->texts($this->r['claves'] ?? []) === [] && ! in_array('claves', $missing, true)) {
            $missing[] = 'claves';
        }
        if ($this->isValuation() && $this->included === []) {
            $missing[] = 'comparables';
        }
        foreach ((array) data_get($this->r, 'mercado.indicadores', []) as $i => $indicator) {
            foreach (['nombre', 'valor', 'procedencia', 'fuente', 'periodo', 'fiabilidad', 'definicion'] as $field) {
                if (in_array($indicator[$field] ?? null, [null, ''], true)) {
                    $missing[] = "mercado.indicadores.{$i}.{$field}";
                }
            }
            if (Provenance::tryFrom((string) ($indicator['procedencia'] ?? '')) === null && isset($indicator['procedencia'])) {
                $missing[] = "mercado.indicadores.{$i}.procedencia";
            }
        }

        return array_values(array_unique($missing));
    }

    /**
     * Sources whose data the document shows: comparables, indicators, series, micro-markets and the property's
     * fields that come from Catastro. A key not in the catalogue is refused as a licence (no unknown data in a PDF).
     *
     * @return array<string, Source>
     */
    private function usedSources(): array
    {
        $keys = [];
        foreach ([...$this->included, ...$this->excluded] as $row) {
            if ($row['fuente'] instanceof Source) {
                $keys[$row['fuente']->clave] = $row['fuente'];
            }
        }
        $named = array_merge([], ...array_map(fn (mixed $f): array => (array) $f, array_column((array) data_get($this->r, 'mercado.indicadores', []), 'fuente')));   // a key or a list of keys
        $named[] = data_get($this->r, 'mercado.evolucion.fuente');
        $named = [...$named, ...array_column((array) data_get($this->r, 'mercado.micromercados', []), 'fuente')];
        $origins = [...array_column((array) data_get($this->r, 'inmueble.datos', []), 'origen'), ...array_column((array) data_get($this->r, 'inmueble.superficies', []), 'origen')];
        if (in_array('catastro', $origins, true)) {
            $named[] = 'catastro';
        }
        $named = array_diff(array_unique(array_filter(array_map('strval', $named))), array_keys($keys));
        if ($named !== []) {
            $found = Source::query()->whereIn('clave', $named)->get()->keyBy('clave');
            foreach ($named as $clave) {
                $keys[$clave] = $found[$clave] ?? new Source(['clave' => $clave, 'nombre' => $clave, 'usos' => []]);
            }
        }
        ksort($keys);

        return $keys;
    }

    /** @return array<string, mixed> */
    /** @param array<string, mixed> $row a comparable whose source or citation is in the provenances not allowed for clients */
    private static function clientRestricted(array $row): ?string
    {
        $names = array_map(fn (mixed $name): string => Str::lower(Str::ascii((string) $name)), [$row['cita']['nombre'], $row['fuente']?->clave, $row['fuente']?->nombre]);
        foreach ((array) config('inteligencia.documentos.procedencias_no_cliente', []) as $term) {
            $term = Str::lower(Str::ascii(trim((string) $term)));
            if ($term !== '' && array_filter($names, fn (string $name): bool => str_contains($name, $term)) !== []) {
                return $term;
            }
        }

        return null;
    }

    /**
     * The provenance not allowed for clients (config inteligencia.documentos.procedencias_no_cliente) a comparable comes from,
     * matched against its source and citation; null when clients may see it. The valuation (StudyCalculator) leaves these out
     * of the figure too.
     */
    public static function restrictedProvenance(StudyItem $item): ?string
    {
        return self::clientRestricted(self::comparable($item));
    }

    /**
     * How the comparable is cited, as it was recorded: the source a salesperson typed for a manual comparable (block 4,
     * `atributos.fuente`, e.g. «Lystos») or the citation of an import (block 2, `atributos.cita`, e.g. the MVI), else the
     * source's name. `manual`: it comes from a person's consultation (typed by hand, or exported on `fecha_consulta`).
     *
     * @return array{nombre: string, manual: bool}
     */
    private static function citation(?Model $data): array
    {
        $attributes = $data?->getAttribute('atributos');
        $attributes = is_array($attributes) ? $attributes : [];
        $manual = ($attributes['alta'] ?? null) === 'manual';
        $name = $attributes['cita'] ?? ($manual ? ($attributes['fuente'] ?? null) : null) ?? $data?->getRelationValue('source')?->getAttribute('nombre');

        return ['nombre' => trim((string) ($name ?? '')) ?: '—', 'manual' => $manual || filled($attributes['fecha_consulta'] ?? null)];
    }

    private static function comparable(StudyItem $item): array
    {
        $listing = $item->listing;
        $sale = $item->transaction;
        $data = $sale ?? $listing;
        $surface = $data?->superficie_construida !== null ? (float) $data->superficie_construida : null;
        $surfaceOrigin = $data?->superficie_construida_origen;
        if ($surface === null && $data?->superficie_util !== null) {
            [$surface, $surfaceOrigin] = [(float) $data->superficie_util, $data->superficie_util_origen];
        }
        $price = $data?->precio !== null ? (float) $data->precio : null;
        $adjustments = [];
        $raw = $item->getAttribute('ajustes');
        $raw = is_array($raw) ? $raw : [];
        if (is_array($raw['ajustes'] ?? null)) {
            $raw = $raw['ajustes'];   // block 3: Adjustments::between(), each {factor, valor as a fraction, motivo}
        }
        foreach ($raw as $key => $value) {
            if (is_array($value) && isset($value['factor'])) {
                $adjustments[] = ['factor:'.$value['factor'], round((float) ($value['valor'] ?? 0) * 100, 2)];
            } elseif (is_array($value) && isset($value['concepto'])) {
                $adjustments[] = [(string) $value['concepto'], (float) ($value['porcentaje'] ?? 0)];
            } elseif (is_string($key) && is_numeric($value)) {
                $adjustments[] = [$key, (float) $value];
            }
        }

        return [
            'id' => $item->getKey(),
            'incluido' => (bool) $item->incluido,
            'motivo' => (string) ($item->motivo ?? ''),
            'puntuacion' => $item->puntuacion,
            'ajustes' => $adjustments,
            'tipo' => $sale !== null ? 'cierre' : ($listing?->estado === 'retirado' ? 'oferta_retirada' : 'oferta'),
            'precio' => $price,
            'superficie' => $surface,
            'superficie_origen' => $surfaceOrigin,
            'eur_m2' => $price !== null && $surface !== null && $surface > 0 ? $price / $surface : null,
            'fecha' => $sale !== null ? $sale->fecha_cierre : ($listing->publicado_en ?? $listing?->getAttribute('obtenido_en')),
            'zona' => (string) ($listing?->barrio ?: $listing?->distrito ?: $data?->codigo_postal ?: ''),
            'dormitorios' => $listing?->dormitorios,
            'fuente' => $data?->source,
            'cita' => self::citation($data),
            'procedencia' => $data?->procedencia,
            'lat' => $data?->lat !== null ? (float) $data->lat : null,
            'lng' => $data?->lng !== null ? (float) $data->lng : null,
            'simulado' => (bool) $data?->getAttribute('simulado'),
        ];
    }
}
