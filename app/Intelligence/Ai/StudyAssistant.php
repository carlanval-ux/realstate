<?php

declare(strict_types=1);

namespace App\Intelligence\Ai;

use App\Intelligence\Data\Models\Study;
use App\Intelligence\IntelligenceAccess;
use App\Intelligence\Studies\MarketArea;
use App\Intelligence\Studies\StudyChange;
use App\Intelligence\Studies\StudyFlow;
use App\Models\User;
use App\Modules\ClartoModules;
use DomainException;
use Illuminate\Support\Carbon;

/**
 * The AI analyst inside the studies (block 6 on block 4's screens):
 *  - propose(): «pisos de 3 habitaciones en Russafa vendidos en el último año» → the study's own definition
 *    (MarketArea's shape) for the user to check and correct before creating or saving the study. The period comes from
 *    the user's words, read in PHP; what the study cannot filter yet is said, never silently dropped.
 *  - explain(): a comment on a calculated study written only from its stored figures, in the panel's language. It goes
 *    to the study's history (clarto_ii_study_changes) marked as AI text; the study itself (and its validated value) is
 *    never written.
 * Without AI (no key, limit reached, provider down, invalid answer) both say why and the study works by hand.
 */
final class StudyAssistant
{
    /** Paid data providers: never named in what the AI writes (the owner uses only direct sources). */
    public const PAID = '/\b(lystos|casafari|idealista)\b/i';

    /** The market part of a definition, replaced as a whole by a proposal (the rest, «sujeto» or «inversion», stays). */
    private const MARKET_KEYS = ['operacion', 'tipologia', 'ambito', 'municipio_ine', 'municipio', 'codigo_postal', 'distrito', 'barrio', 'direccion', 'zona', 'filtros'];

    /** Analyst type => study type; null = the study does not filter it that way. */
    private const TYPES = ['vivienda' => null, 'oficina' => null, 'terreno' => 'solar'];

    /** Panel locale => the language asked of the AI (null = the instructions' own, castellano). */
    private const LANGUAGES = ['es' => null, 'en' => 'inglés', 'va' => 'valenciano', 'ca' => 'valenciano', 'tr' => 'turco'];

    /**
     * @param  array<string, mixed>  $current  the definition in the form now
     * @return array{origen: string, consulta: string, definicion: array<string, mixed>, preguntas: list<string>, notas: list<string>, aviso: ?string, run_id: ?int}
     */
    public static function propose(string $query, ?User $user, int|string|null $teamId, array $current = []): array
    {
        ClartoModules::ensureEnabled(IntelligenceAccess::MODULE);
        StudyFlow::authorize($user, $teamId, IntelligenceAccess::CREATE);
        $proposal = StudyAnalyst::make()->propose($query, $user, $teamId);
        $out = ['origen' => $proposal->origen, 'consulta' => trim($query), 'definicion' => $current, 'aviso' => $proposal->aviso, 'run_id' => $proposal->runId,
            'preguntas' => array_values(array_filter($proposal->preguntas, fn (string $q): bool => ! preg_match(self::PAID, $q))), 'notas' => []];
        if ($proposal->origen !== 'ia') {
            return $out;
        }
        [$market, $out['notas']] = self::toStudy($proposal->definicion, $query);

        return [...$out, 'definicion' => [...array_diff_key($current, array_flip(self::MARKET_KEYS)), ...$market]];
    }

    /**
     * The analyst's definition (MarketQuery names) in the study's shape.
     *
     * @param  array<string, mixed>  $d
     * @return array{0: array<string, mixed>, 1: list<string>}
     */
    public static function toStudy(array $d, string $query): array
    {
        $notes = [];
        $type = $d['tipologia'] ?? null;
        if ($type !== null && array_key_exists($type, self::TYPES)) {
            $notes[] = __('inteligencia_pantallas.ia.nota_tipologia', ['tipo' => $type]);
            $type = self::TYPES[$type];
        }
        $scope = match (true) {
            filled($d['direccion'] ?? null) => 'radio',
            filled($d['barrio'] ?? null) => 'barrio',
            filled($d['distrito'] ?? null) => 'distrito',
            filled($d['codigoPostal'] ?? null) => 'codigo_postal',
            default => 'municipio',
        };
        if ($scope === 'radio') {
            $notes[] = __('inteligencia_pantallas.ia.nota_punto');
        }
        $f = (array) ($d['filtros'] ?? []);
        $filters = array_filter(array_intersect_key($f, array_flip(['dormitorios_min', 'dormitorios_max', 'banos_min', 'superficie_min', 'superficie_max', 'precio_max'])), fn ($v): bool => $v !== null);
        if (is_bool($f['ascensor'] ?? null)) {
            $filters['ascensor'] = $f['ascensor'] ? 'si' : 'no';
        }
        if (($since = self::since($query)) !== null) {
            $filters['desde'] = $since;
        }
        $unsupported = array_keys(array_filter(array_intersect_key($f, array_flip(['precio_min', 'terraza', 'garaje', 'trastero', 'piscina', 'exterior'])), fn ($v): bool => $v !== null));
        if ($unsupported !== []) {
            $notes[] = __('inteligencia_pantallas.ia.nota_sin_filtro', ['filtros' => implode(', ', array_map(fn (string $k): string => __('inteligencia_pantallas.ia.filtros.'.$k), $unsupported))]);
        }

        return [[
            'operacion' => $d['operacion'] ?? 'venta', 'tipologia' => $type, 'ambito' => $scope,
            'municipio_ine' => $d['municipioIne'] ?? null, 'municipio' => $d['municipio'] ?? null, 'codigo_postal' => $d['codigoPostal'] ?? null,
            'distrito' => $d['distrito'] ?? null, 'barrio' => $d['barrio'] ?? null, 'direccion' => $d['direccion'] ?? null,
            'zona' => ['radio_m' => (int) ($d['radioMetros'] ?? MarketArea::DEFAULT_RADIUS), 'poligono' => []],
            'filtros' => $filters,
        ], $notes];
    }

    /**
     * The start of the period the user's own words give («en el último año», «últimos 6 meses», «desde 2025»), as Y-m-d.
     * ponytail: the common phrasings in es/va/en; anything else is left for the user to set in «Desde».
     */
    public static function since(string $query, ?Carbon $today = null): ?string
    {
        $text = StudyDefinition::normalize($query);
        $today ??= Carbon::today();
        if (preg_match('/\b(?:desde|since|des de)\s+(?:el\s+|(?:el\s+)?ano\s+|any\s+)?(20\d\d)\b/', $text, $m)) {
            return $m[1].'-01-01';
        }
        if (! preg_match('/\b(?:ultim[oa]s?|darrers?|last|past)\s+(?:(\d+|[a-z]+)\s+)?(ano|anos|any|anys|year|years|mes|meses|mesos|month|months|semana|semanas|setmana|setmanes|week|weeks)\b/', $text, $m)) {
            return null;
        }
        $count = $m[1] === '' ? 1 : (is_numeric($m[1]) ? (int) $m[1] : (StudyDefinition::numbersIn($m[1])[0] ?? null));
        if ($count === null || $count < 1 || $count > 30) {
            return null;
        }
        $unit = $m[2];

        return (match (true) {
            in_array($unit, ['ano', 'anos', 'any', 'anys', 'year', 'years'], true) => $today->copy()->subYears((int) $count),
            in_array($unit, ['semana', 'semanas', 'setmana', 'setmanes', 'week', 'weeks'], true) => $today->copy()->subWeeks((int) $count),
            default => $today->copy()->subMonths((int) $count),
        })->toDateString();
    }

    /**
     * After the user accepted a proposal (created or saved the study): which query and which AI call it came from.
     *
     * @param  array{consulta: string, run_id: ?int}  $proposal
     */
    public static function logProposal(Study $study, array $proposal, User $user): void
    {
        StudyChange::log($study, 'ia', 'analista', null, ['consulta' => mb_strimwidth($proposal['consulta'], 0, 500, '…'), 'run' => $proposal['run_id']], $user->getKey());
    }

    public static function canExplain(Study $study, ?User $user): bool
    {
        return (array) $study->resultado !== [] && $study->estado !== 'calculando' && IntelligenceAccess::allows($user, $study->team_id, IntelligenceAccess::VIEW);
    }

    /**
     * «Explicar con IA». origen «ia»: the text, already in the history. Otherwise texto is empty and motivo says why.
     *
     * @throws DomainException no result to explain
     */
    public static function explain(Study $study, User $user): AiDraft
    {
        ClartoModules::ensureEnabled(IntelligenceAccess::MODULE);
        StudyFlow::authorize($user, $study->team_id, IntelligenceAccess::VIEW);
        if (! self::canExplain($study, $user)) {
            throw new DomainException(__('inteligencia_pantallas.ia.sin_resultado'));
        }
        $draft = StudyAnalyst::make()->explain(self::facts($study), '', $user, $study->team_id, self::LANGUAGES[app()->getLocale()] ?? null);
        $refused = match (true) {
            $draft->origen !== 'ia' => null,
            trim($draft->texto) === '' => ['La IA no devolvió texto.', __('inteligencia_pantallas.ia.motivo_vacio')],
            (bool) preg_match(self::PAID, $draft->texto) => ['El texto nombraba un proveedor de datos de pago.', __('inteligencia_pantallas.ia.motivo_proveedor')],
            default => null,
        };
        if ($refused !== null) {
            AiRun::query()->find($draft->runId)?->setAside('plantilla', $refused[0]);

            return new AiDraft('', 'plantilla', $refused[1], $draft->runId, $draft->aviso);
        }
        if ($draft->origen === 'ia') {
            StudyChange::log($study, 'ia', 'explicacion', null, ['texto' => $draft->texto, 'run' => $draft->runId, 'idioma' => app()->getLocale(),
                'calculado_en' => data_get($study->resultado, 'calculado_en')], $user->getKey());
        }

        return $draft;
    }

    /** The latest explanation of the result as it is now (one of an earlier calculation is not shown). */
    public static function latestExplanation(?Study $study): ?StudyChange
    {
        if ($study === null || (array) $study->resultado === []) {
            return null;
        }
        $change = StudyChange::query()->where('study_id', $study->getKey())->where('accion', 'ia')->where('campo', 'explicacion')->latest('id')->first();

        return $change !== null && ($change->despues['calculado_en'] ?? null) === data_get($study->resultado, 'calculado_en') ? $change : null;
    }

    /**
     * What the AI may read: the kind, the market asked for and the stored result. Long lists are cut (the figures left
     * out are then not allowed in the text either) and paid providers' names are not sent.
     *
     * @return array<string, mixed>
     */
    public static function facts(Study $study): array
    {
        /** @var array<string, mixed> $definition */
        $definition = (array) $study->definicion;

        return self::tidy([
            'tipo' => $study->tipo, 'estado' => $study->estado, 'simulado' => (bool) $study->simulado,
            'mercado' => [...array_intersect_key($definition, array_flip(['operacion', 'tipologia', 'ambito', 'municipio', 'distrito', 'barrio', 'codigo_postal'])),
                'filtros' => (array) ($definition['filtros'] ?? [])],
            'resultado' => (array) $study->resultado,
        ]);
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private static function tidy(array $data): array
    {
        if (array_is_list($data) && count($data) > 15) {
            $data = array_slice($data, 0, 15);
        }
        $out = [];
        foreach ($data as $key => $value) {
            if (in_array($key, ['huella', 'grupo_dedup', 'calculado_en'], true)) {
                continue;
            }
            $out[$key] = match (true) {
                is_array($value) => self::tidy($value),
                is_string($value) => (string) preg_replace(self::PAID, 'fuente externa', $value),
                default => $value,
            };
        }

        return $out;
    }
}
