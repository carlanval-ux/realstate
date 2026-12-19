<?php

declare(strict_types=1);

namespace App\Intelligence\Analytics\Valuation;

use App\Intelligence\Analytics\Market\Duplicates;
use App\Intelligence\Analytics\Market\Statistics;
use App\Intelligence\Data\Contracts\Provenance;
use App\Valuations\InHouseEstimator;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Commercial valuation by comparables (encargo §5, documento maestro §2.2). Deterministic: the same input gives the
 * same output and the same fingerprint, whatever the order of the comparables. Steps (README.md has the detail):
 *
 *  1. Surface used: the subject's built surface, else useful, else cadastral; every comparable is measured on the
 *     same one (never mixed). A comparable without it, without price, of another family (flat / house), for rent,
 *     dated after the valuation or that is not market data (estimated or projected) is excluded with its reason.
 *  2. Duplicates (Duplicates): one record per property; a closing beats an offer, then the most recent.
 *  3. Similarity (Similarity, 0–100) and adjustments (Adjustments). Excluded: similarity below 40, or adjustments
 *     beyond ±30 % (without the asking → closing step).
 *  4. Manual decisions: exclusion always applies; inclusion overrides rules 3 and 5, with reason and user.
 *  5. Outliers, with 5 or more candidates: adjusted €/m² outside Tukey's fences (Q1 − 1,5·IQR, Q3 + 1,5·IQR). With 3
 *     or 4, a statistical rule would be guesswork: a comparable more than 25 % from the median is kept
 *     but flagged «revisar», for the professional to decide by hand.
 *  6. Fewer than 3 comparables left → «datos insuficientes», no figure, and the official contrast if given.
 *  7. €/m² = mean of the adjusted €/m² weighted by similarity (halved for a comparable with discrepant surfaces).
 *  8. Confidence and interval (confidence()); three scenarios (scenarios()).
 *
 * It is a commercial valuation, not an official appraisal, and it gives no probability of sale (that is Phase 4).
 */
final class ComparablesValuation
{
    public const VERSION = 'comparables-1.0.0';

    public const MIN_SIMILARITY = 40.0;

    public const MIN_COMPARABLES = 3;

    public const MIN_FOR_OUTLIERS = 5;

    public const TUKEY_K = 1.5;

    /** With 3–4 comparables (no Tukey): one further than this from the median is flagged for review. */
    public const REVIEW_GAP = 0.25;

    /** Below this many included comparables the result carries the small-sample warning (manual samples: 3 to 15). */
    public const SMALL_SAMPLE = 6;

    /** Mean of known similarity components (of 9) below which the comparables are flagged as thin on data. */
    public const MIN_MEAN_DATA = 6;

    /** Interval half-width floor by confidence; the coefficient of variation widens it, up to MARGIN_MAX. */
    public const MARGIN = ['alta' => 0.05, 'media' => 0.08, 'baja' => 0.12];

    public const MARGIN_DISCREPANCY = 0.05;

    public const MARGIN_MAX = 0.25;

    private const SURFACES = ['construida', 'util', 'catastral'];

    /**
     * The official contrast (e.g. the estimate of InHouseEstimator) is shown beside the result, and instead of it when data is short.
     *
     * @param  list<Comparable>  $comparables
     * @param  list<ManualDecision>  $decisions
     * @param  array{valor: float, fuente: string, eur_m2?: float, fecha?: string, metodo?: string}|null  $contraste
     */
    public function value(Features $subject, array $comparables, DateTimeImmutable $date, array $decisions = [], ?array $contraste = null): ValuationResult
    {
        $date = $date->setTime(0, 0);
        usort($comparables, fn (Comparable $a, Comparable $b): int => strcmp($a->id, $b->id));
        $ids = array_map(fn (Comparable $c): string => $c->id, $comparables);
        if (count($ids) !== count(array_unique($ids))) {
            throw new InvalidArgumentException('Hay dos comparables con el mismo identificador.');
        }
        $manual = [];
        foreach ($decisions as $d) {
            if (! in_array($d->comparableId, $ids, true)) {
                throw new InvalidArgumentException("La decisión manual se refiere a un comparable que no está: {$d->comparableId}.");
            }
            if (isset($manual[$d->comparableId])) {
                throw new InvalidArgumentException("Hay dos decisiones manuales para el comparable {$d->comparableId}.");
            }
            $manual[$d->comparableId] = $d;
        }
        ksort($manual);
        if ($contraste !== null && ($contraste['valor'] <= 0 || trim($contraste['fuente']) === '')) {
            throw new InvalidArgumentException('El contraste oficial necesita valor y fuente.');
        }

        $kind = null;
        foreach (self::SURFACES as $k) {
            if ($subject->surface($k) !== null) {
                $kind = $k;
                break;
            }
        }

        $rows = [];
        foreach ($comparables as $c) {
            $rows[$c->id] = $this->row($subject, $c, $kind, $date, $manual[$c->id] ?? null);
        }
        $this->markDuplicates($rows, $comparables, $kind);
        $this->applyManual($rows);
        $fences = $this->markOutliers($rows);

        $input = [
            'metodo' => self::VERSION, 'ajustes' => Adjustments::VERSION, 'fecha' => $date->format('Y-m-d'),
            'inmueble' => $subject->toArray(), 'comparables' => array_map(fn (Comparable $c): array => $c->toArray(), $comparables),
            'decisiones' => array_map(fn (ManualDecision $d): array => $d->toArray(), array_values($manual)), 'contraste' => $contraste,
        ];

        return new ValuationResult($this->build($subject, $kind, $date, array_values($rows), $fences, $contraste), self::fingerprint($input));
    }

    /** @param  array<string, mixed>  $input */
    public static function fingerprint(array $input): string
    {
        return hash('sha256', json_encode($input, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    private function row(Features $subject, Comparable $c, ?string $kind, DateTimeImmutable $date, ?ManualDecision $decision): array
    {
        $m2 = $kind === null ? null : $c->caracteristicas->surface($kind);
        $row = [
            'id' => $c->id, 'tipo' => $c->tipo, 'fuente' => $c->fuente, 'procedencia' => $c->procedencia->value, 'simulado' => $c->simulado,
            'fecha' => $c->fecha->format('Y-m-d'), 'precio' => $c->precio,
            'superficie' => $m2 === null ? null : ['tipo' => $kind, 'm2' => $m2, 'origen' => $c->caracteristicas->surfaceOrigin($kind)],
            'eur_m2' => $m2 !== null && $c->precio !== null && $c->precio > 0 ? round($c->precio / $m2, 2) : null,
            'discrepancias' => $c->caracteristicas->discrepancies(),
            'incluido' => true, 'codigo' => null, 'motivo' => null, 'similitud' => null, 'ajustes' => null,
            'eur_m2_ajustado' => null, 'peso' => null, 'manual' => $decision?->toArray(), 'revisar' => null, 'regla_firme' => false,
        ];
        $family = $subject->family();
        $hard = match (true) {
            $c->operacion !== 'venta' => ['operacion', "Es una operación de {$c->operacion}, no de venta"],
            ! in_array($c->procedencia, [Provenance::Observado, Provenance::Oficial], true) => ['no_es_dato_de_mercado', 'Es un dato '.$c->procedencia->value.', no observado: no sirve de testigo'],
            $family !== null && $c->caracteristicas->family() !== null && $family !== $c->caracteristicas->family() => ['otra_tipologia', 'Es de otra tipología ('.$c->caracteristicas->tipologia.')'],
            $c->precio === null || $c->precio <= 0 => ['sin_precio', 'No tiene precio'],
            $kind === null => ['sin_superficie', 'El inmueble no tiene superficie con la que comparar'],
            $m2 === null => ['sin_superficie', "No tiene superficie {$kind}: no se mezcla con otra superficie"],
            $c->fecha > $date => ['fecha_posterior', 'Es posterior a la fecha de la valoración'],
            default => null,
        };
        if ($hard !== null) {
            return [...$row, 'incluido' => false, 'codigo' => $hard[0], 'motivo' => $hard[1], 'regla_firme' => true];
        }

        $sim = Similarity::score($subject, $c, $kind, $date);
        $adj = Adjustments::between($subject, $c, $kind);
        $row = [...$row, 'similitud' => $sim, 'ajustes' => $adj,
            'eur_m2_ajustado' => round($row['eur_m2'] * (1 + $adj['total']), 2),
            'peso' => round(max(0.01, $sim['puntuacion'] / 100) * ($row['discrepancias'] === [] ? 1 : 0.5), 4)];
        if ($sim['puntuacion'] < self::MIN_SIMILARITY) {
            return [...$row, 'incluido' => false, 'codigo' => 'poca_similitud', 'motivo' => 'Similitud '.Features::n($sim['puntuacion'], 1).' por debajo del mínimo ('.Features::n(self::MIN_SIMILARITY).')'];
        }
        if (abs($adj['total_sin_negociacion']) > Adjustments::LIMIT) {
            return [...$row, 'incluido' => false, 'codigo' => 'ajuste_excesivo', 'motivo' => 'Los ajustes suman '.Adjustments::pct($adj['total_sin_negociacion']).', más de ±'.Features::n(Adjustments::LIMIT * 100).' %: no es comparable'];
        }

        return $row;
    }

    /**
     * @param  array<string, array<string, mixed>>  $rows
     * @param  list<Comparable>  $comparables
     */
    private function markDuplicates(array &$rows, array $comparables, ?string $kind): void
    {
        $candidates = [];
        foreach ($comparables as $c) {
            if (! $rows[$c->id]['regla_firme']) {
                $candidates[] = [
                    'id' => $c->id, 'clave' => Duplicates::key($c->grupoDedup, $c->caracteristicas->referenciaCatastral), 'precio' => $c->precio,
                    'm2' => $kind === null ? null : $c->caracteristicas->surface($kind), 'dormitorios' => $c->caracteristicas->dormitorios,
                    'lat' => $c->caracteristicas->lat, 'lng' => $c->caracteristicas->lng,
                    'orden' => [$c->tipo === Comparable::CLOSING ? 0 : 1, -$c->fecha->getTimestamp()],
                ];
            }
        }
        foreach (Duplicates::find($candidates) as $id => $dup) {
            $rows[$id] = [...$rows[$id], 'incluido' => false, 'codigo' => 'duplicado', 'motivo' => "Es el mismo inmueble que {$dup['de']} ({$dup['motivo']})", 'regla_firme' => true];
        }
    }

    /** @param  array<string, array<string, mixed>>  $rows */
    private function applyManual(array &$rows): void
    {
        foreach ($rows as $id => $row) {
            $m = $row['manual'];
            if ($m === null) {
                continue;
            }
            if (! $m['incluir']) {
                $rows[$id] = [...$row, 'incluido' => false, 'codigo' => 'exclusion_manual', 'motivo' => 'Excluido a mano: '.$m['motivo']];
            } elseif ($row['regla_firme']) {
                $rows[$id]['motivo'] .= ' (no se puede incluir a mano)';
            } elseif (! $row['incluido']) {
                $rows[$id] = [...$row, 'incluido' => true, 'codigo' => 'inclusion_manual', 'motivo' => 'Incluido a mano pese a: '.mb_lcfirst((string) $row['motivo']).'. Motivo: '.$m['motivo']];
            }
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $rows
     * @return array{0: float, 1: float}|null
     */
    private function markOutliers(array &$rows): ?array
    {
        $candidates = array_filter($rows, fn (array $r): bool => $r['incluido']);
        if (count($candidates) < self::MIN_FOR_OUTLIERS) {
            $median = count($candidates) >= self::MIN_COMPARABLES ? Statistics::median(array_values(array_map(fn (array $r): float => $r['eur_m2_ajustado'], $candidates))) : null;
            foreach ($median === null ? [] : $candidates as $id => $r) {
                $gap = $r['eur_m2_ajustado'] / $median - 1;
                if (abs($gap) > self::REVIEW_GAP) {
                    $rows[$id]['revisar'] = sprintf('Su €/m² ajustado (%s) se aleja un %s %% de la mediana (%s): confirma que es comparable o exclúyelo a mano',
                        Features::n($r['eur_m2_ajustado']), Features::n(abs($gap) * 100, 1), Features::n($median));
                }
            }

            return null;
        }
        [$low, $high] = Statistics::tukeyFences(array_values(array_map(fn (array $r): float => $r['eur_m2_ajustado'], $candidates)), self::TUKEY_K);
        foreach ($candidates as $id => $r) {
            $x = $r['eur_m2_ajustado'];
            if (($x < $low || $x > $high) && ($r['manual']['incluir'] ?? false) !== true) {
                $rows[$id] = [...$r, 'incluido' => false, 'codigo' => 'atipico',
                    'motivo' => sprintf('€/m² ajustado de %s fuera de los límites [%s, %s] (regla de Tukey, %s × rango intercuartílico)',
                        Features::n($x), Features::n($low), Features::n($high), Features::n(self::TUKEY_K, 1))];
            }
        }

        return [round($low, 2), round($high, 2)];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array{0: float, 1: float}|null  $fences
     * @param  array<string, mixed>|null  $contraste
     * @return array<string, mixed>
     */
    private function build(Features $subject, ?string $kind, DateTimeImmutable $date, array $rows, ?array $fences, ?array $contraste): array
    {
        $included = array_values(array_filter($rows, fn (array $r): bool => $r['incluido']));
        $n = count($included);
        $warnings = $subject->discrepancies();
        if ($kind === 'catastral') {
            $warnings[] = 'El €/m² se calcula sobre la superficie catastral: no es la útil ni está verificada';
        }
        if (in_array($subject->ocupacion, ['ocupado', 'alquilado'], true)) {
            $warnings[] = "El inmueble está {$subject->ocupacion}: la valoración no descuenta la ocupación; revísalo antes de dar la cifra";
        }
        if ($included !== [] && array_filter($included, fn (array $r): bool => $r['tipo'] === Comparable::CLOSING) === []) {
            $warnings[] = 'Todos los comparables son ofertas: el precio de cierre se estima con la hipótesis de negociación ('.Adjustments::pct(InHouseEstimator::OFFER_TO_CLOSING).')';
        }
        if ($fences === null) {
            $warnings[] = 'Con menos de '.self::MIN_FOR_OUTLIERS.' comparables no se aplica la regla de atípicos: se marca para revisar el que se aleja más de un '.Features::n(self::REVIEW_GAP * 100).' % de la mediana';
        }
        foreach ($included as $r) {
            if ($r['revisar'] !== null) {
                $warnings[] = "Revisa {$r['id']}: ".mb_lcfirst($r['revisar']);
            }
        }
        if ($n >= self::MIN_COMPARABLES && $n < self::SMALL_SAMPLE) {
            $warnings[] = 'Muestra pequeña: '.$n.' comparables. La cifra es orientativa; con '.self::SMALL_SAMPLE.' o más, parecidos y poco dispersos, la confianza puede ser alta';
        }
        $meanData = $included === [] ? null : Statistics::mean(array_map(fn (array $r): float => (float) $r['similitud']['datos'], $included));
        if ($meanData !== null && $meanData < self::MIN_MEAN_DATA) {
            $warnings[] = 'Los comparables tienen pocos datos (de media '.Features::n($meanData, 1).' de 9 características conocidas): la similitud es orientativa; añade planta, estado, año o ubicación si los tienes';
        }
        $simulated = array_filter($included, fn (array $r): bool => $r['simulado']) !== [];
        if ($simulated) {
            $warnings[] = 'Incluye datos simulados: no se puede entregar a terceros';
        }

        $base = [
            'metodo' => 'comparables', 'version' => self::VERSION, 'ajustes_version' => Adjustments::VERSION.' ('.Adjustments::BASE.')',
            'fecha_valoracion' => $date->format('Y-m-d'), 'procedencia' => Provenance::Estimado->value,
            'inmueble' => [
                'superficies' => array_combine(self::SURFACES, array_map(fn (string $k): array => ['m2' => $subject->surface($k), 'origen' => $subject->surfaceOrigin($k)], self::SURFACES)),
                'superficie_usada' => $kind === null ? null : ['tipo' => $kind, 'm2' => $subject->surface($kind), 'origen' => $subject->surfaceOrigin($kind)],
                'discrepancias' => $subject->discrepancies(),
                'caracteristicas' => $subject->toArray(),
            ],
            'comparables' => array_map(fn (array $r): array => array_diff_key($r, ['regla_firme' => 1]), $rows),
            'resumen' => ['total' => count($rows), 'incluidos' => $n, 'excluidos' => array_count_values(array_filter(array_column(array_filter($rows, fn (array $r): bool => ! $r['incluido']), 'codigo')))],
            'atipicos' => ['regla' => 'Tukey, '.Features::n(self::TUKEY_K, 1).' × rango intercuartílico del €/m² ajustado, con '.self::MIN_FOR_OUTLIERS.' o más comparables', 'limites' => $fences],
            'simulado' => $simulated,
            'avisos' => $warnings,
        ];

        if ($n < self::MIN_COMPARABLES) {
            return [...$base, 'estado' => 'datos_insuficientes',
                'motivo' => 'Hay '.$n.' comparables válidos y hacen falta al menos '.self::MIN_COMPARABLES.': no se da cifra'.($contraste !== null ? '; consulta el contraste oficial' : ''),
                'resultado' => null, 'escenarios' => null, 'contraste_oficial' => $contraste === null ? null : [...$contraste, 'diferencia' => null]];
        }

        $values = array_map(fn (array $r): float => $r['eur_m2_ajustado'], $included);
        $weights = array_map(fn (array $r): float => $r['peso'], $included);
        $eurM2 = round(Statistics::weightedMean($values, $weights), 2);
        $cv = $eurM2 > 0 ? Statistics::weightedStdDev($values, $weights) / $eurM2 : 0.0;
        $meanSim = Statistics::mean(array_map(fn (array $r): float => $r['similitud']['puntuacion'], $included));
        [$level, $reasons] = self::confidence($n, $cv, $meanSim, (float) $meanData, $subject->discrepancies() !== []);
        $margin = min(self::MARGIN_MAX, max(self::MARGIN[$level], $cv)) + ($subject->discrepancies() !== [] ? self::MARGIN_DISCREPANCY : 0.0);
        $m2 = (float) $subject->surface((string) $kind);
        $value = $eurM2 * $m2;

        return [...$base, 'estado' => 'calculado', 'motivo' => null,
            'resultado' => [
                'eur_m2' => $eurM2, 'eur_m2_mediana' => round(Statistics::median($values), 2), 'valor' => round($value, 2), 'valor_redondeado' => self::round($value),
                'intervalo' => ['inferior' => self::round($value * (1 - $margin)), 'superior' => self::round($value * (1 + $margin)), 'margen' => round($margin, 4),
                    'regla' => 'Valor ± el mayor entre el margen mínimo por confianza ('.implode(', ', array_map(fn (string $k, float $v): string => $k.' '.Features::n($v * 100).' %', array_keys(self::MARGIN), self::MARGIN)).') y el coeficiente de variación, hasta '.Features::n(self::MARGIN_MAX * 100).' %; +'.Features::n(self::MARGIN_DISCREPANCY * 100).' puntos si las superficies del inmueble no cuadran'],
                'confianza' => ['nivel' => $level, 'motivos' => $reasons, 'muestra' => $n, 'coeficiente_variacion' => round($cv, 4), 'similitud_media' => round($meanSim, 1), 'datos_medios' => round((float) $meanData, 1)],
            ],
            'escenarios' => self::scenarios($value, $margin, $m2),
            'contraste_oficial' => $contraste === null ? null : [...$contraste, 'diferencia' => round(self::round($value) / (float) $contraste['valor'] - 1, 4)],
        ];
    }

    /**
     * Thought for manual samples of 3 to 15 comparables. alta: 6+ comparables, coefficient of variation ≤ 10 %, mean
     * similarity ≥ 70 and at least 6 of the 9 similarity features known on average; media: 4+, ≤ 20 % and ≥ 55; else
     * baja (always with 3). Discrepant surfaces on the subject lower it one step.
     *
     * @return array{0: string, 1: list<string>}
     */
    public static function confidence(int $n, float $cv, float $meanSimilarity, float $meanData, bool $discrepancy): array
    {
        $level = match (true) {
            $n >= self::SMALL_SAMPLE && $cv <= 0.10 && $meanSimilarity >= 70 && $meanData >= self::MIN_MEAN_DATA => 'alta',
            $n >= 4 && $cv <= 0.20 && $meanSimilarity >= 55 => 'media',
            default => 'baja',
        };
        $reasons = ["{$n} comparables", 'dispersión (coeficiente de variación) del '.Features::n($cv * 100, 1).' %', 'similitud media de '.Features::n($meanSimilarity, 1), Features::n($meanData, 1).' de 9 características conocidas de media'];
        if ($discrepancy) {
            $level = $level === 'alta' ? 'media' : 'baja';
            $reasons[] = 'las superficies del inmueble no cuadran: baja un nivel';
        }

        return [$level, $reasons];
    }

    /** @return array<string, array{precio: float, eur_m2: float, procedencia: string, regla: string}> */
    private static function scenarios(float $value, float $margin, float $m2): array
    {
        $make = fn (float $price, string $rule): array => ['precio' => self::round($price), 'eur_m2' => round(self::round($price) / $m2, 2), 'procedencia' => Provenance::Estimado->value, 'regla' => $rule];

        return [
            'venta_rapida' => $make($value * (1 - $margin), 'Precio de cierre en el límite inferior del intervalo: el más competitivo de la zona de valor'),
            'mercado' => $make($value, 'Precio de cierre central: media de los comparables ajustados, ponderada por similitud'),
            'salida_aspiracional' => $make($value / (1 + InHouseEstimator::OFFER_TO_CLOSING), 'Precio de salida que, con la negociación habitual ('.Adjustments::pct(InHouseEstimator::OFFER_TO_CLOSING).'), cerraría en el precio de mercado'),
        ];
    }

    /** To the nearest thousand euros. */
    public static function round(float $value): float
    {
        return round($value / 1000) * 1000;
    }
}
