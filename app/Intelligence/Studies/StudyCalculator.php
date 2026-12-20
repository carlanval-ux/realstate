<?php

declare(strict_types=1);

namespace App\Intelligence\Studies;

use App\Intelligence\Analytics\Finance\InvalidFinanceInput;
use App\Intelligence\Analytics\Market\IndicatorSheet;
use App\Intelligence\Analytics\Market\MarketIndicators;
use App\Intelligence\Analytics\Market\MarketSample;
use App\Intelligence\Analytics\Market\OfficialPoint;
use App\Intelligence\Analytics\Valuation\Comparable;
use App\Intelligence\Analytics\Valuation\ComparablesValuation;
use App\Intelligence\Analytics\Valuation\Features;
use App\Intelligence\Analytics\Valuation\ManualDecision;
use App\Intelligence\Data\Contracts\ClosedTransactionSource;
use App\Intelligence\Data\Contracts\ListingSource;
use App\Intelligence\Data\Dedup\PropertyLinks;
use App\Intelligence\Data\Models\Indicator;
use App\Intelligence\Data\Models\Listing;
use App\Intelligence\Data\Models\Study;
use App\Intelligence\Data\Models\StudyItem;
use App\Intelligence\Data\Models\Transaction;
use App\Intelligence\Data\ProviderRegistry;
use App\Intelligence\Documents\StudyReport;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * What «Calcular» does (in the queue, RunStudy):
 *
 * - market study and valuation: asks the data engine for listings and closed sales of the market (ProviderRegistry,
 *   which says what was missing and why), then gathers the stored ones that belong to it (MarketArea): the team's and
 *   the shared market data, never another team's. They become the study's comparables, keeping the inclusions and
 *   exclusions a person already made. A valuation runs the comparables valuation (block 3), which decides which
 *   comparables enter and why, with a person's choice as a manual decision; every study gets the market indicators
 *   (block 3) of its included comparables and the official series of its place. No figure without the engine's verdict;
 * - investment: the financial engine (block 1) with the inputs of the screen.
 *
 * Ends in «para_revisar», or «datos_insuficientes» with the reason (fewer than MIN_SAMPLE comparables, inputs missing).
 */
final class StudyCalculator
{
    /** Below this many included comparables the study is «datos insuficientes» (§5.1: never a figure without a sample). */
    public const MIN_SAMPLE = 3;

    public static function run(Study $study, ?User $user = null): Study
    {
        $definition = (array) $study->definicion;
        if ($study->tipo === 'inversion') {
            return self::investment($study, $definition, $user);
        }

        $query = MarketArea::query($definition);
        $registry = app(ProviderRegistry::class);
        $missing = [];
        $simulated = false;
        foreach ([ListingSource::class, ClosedTransactionSource::class] as $capability) {
            $answer = $registry->query($capability, $query, $study->team_id, $user);
            $missing = [...$missing, ...$answer->missing];
            $simulated = $simulated || $answer->simulado;
        }

        $within = fn (Builder $q): Builder => MarketArea::prefilter($q, $definition)
            ->where(fn (Builder $w) => $w->whereNull('team_id')->orWhere('team_id', $study->team_id));
        $listings = $within(Listing::query())->get()->filter(fn (Listing $l): bool => MarketArea::contains($definition, $l));
        $sales = $within(Transaction::query())->get()->filter(fn (Transaction $t): bool => MarketArea::contains($definition, $t));
        self::syncItems($study, $listings->modelKeys(), $sales->modelKeys());

        // The same property or sale arriving by several ways counts once (#205): match the market's records, then
        // every record joined to a better one of the market stays in the table, excluded with the reason.
        $keys = [...$listings->map(fn (Listing $l): string => 'listing:'.$l->getKey()), ...$sales->map(fn (Transaction $t): string => 'transaction:'.$t->getKey())];
        PropertyLinks::refresh($study->team_id, $keys);
        $duplicates = PropertyLinks::duplicatesAmong($study->team_id, $keys, sameKind: $study->tipo !== 'valoracion');

        $items = $study->items()->with(['listing.source', 'listing.events', 'transaction.source'])->get();
        $result = ['calculado_en' => now()->toIso8601String()];
        if ($study->tipo === 'valoracion') {
            // Without the records that never count in a value (Lystos), so that a property they share counts through another.
            $valued = $items->filter(fn (StudyItem $i): bool => self::withheldFromValue($i) === null)->map(fn (StudyItem $i): string => self::comparableId($i))->values()->all();
            $result['valoracion'] = self::valuation($definition, $items, PropertyLinks::duplicatesAmong($study->team_id, $valued));
            $included = $items->filter(fn (StudyItem $i): bool => (bool) data_get(collect($result['valoracion']['comparables'])->firstWhere('id', self::comparableId($i)), 'incluido'))->values();
        } else {
            // A market study counts an offer and the closing of its sale apart (offer and closing figures): only the
            // same listing or the same sale seen twice is left out.
            foreach ($items->whereNull('user_id') as $item) {
                $twin = $duplicates[self::comparableId($item)] ?? null;
                $reason = $twin !== null ? Str::limit($twin['motivo'], 250) : null;
                $item->forceFill(['incluido' => $reason === null, 'motivo' => $reason]);
                if ($item->isDirty()) {
                    $item->save();
                }
            }
            $included = $items->where('incluido', true)->values();
        }
        $simulated = $simulated || $included->contains(fn (StudyItem $i): bool => (bool) ($i->listing?->simulado ?? $i->transaction?->simulado));
        $result['comparables'] = ['ofertas' => $listings->count(), 'cierres' => $sales->count(), 'incluidos' => $included->count()]
            + ($duplicates !== [] ? ['duplicados' => count($duplicates)] : []);
        $result['indicadores'] = self::indicators($study, $definition, $included);
        $short = true;
        if ($included->count() < self::MIN_SAMPLE) {
            $missing[] = ['source' => 'muestra', 'reason' => __('inteligencia_pantallas.calculo.muestra_corta', ['n' => $included->count(), 'minimo' => self::MIN_SAMPLE])];
        } elseif (($result['valoracion']['estado'] ?? null) === 'datos_insuficientes') {
            $missing[] = ['source' => 'valoracion', 'reason' => (string) $result['valoracion']['motivo']];
        } else {
            $short = false;
        }

        $study->forceFill(['resultado' => $result, 'faltas' => $missing, 'simulado' => $simulated,
            'metodologia_version' => $study->tipo === 'valoracion' ? ComparablesValuation::VERSION : MarketIndicators::VERSION]);
        StudyFlow::moveTo($study, $short ? 'datos_insuficientes' : 'para_revisar', $user);
        $study->save();

        return $study;
    }

    /** Why a comparable never counts in a valuation figure (a provenance not allowed for clients, owner 20/12/2026), or null. */
    public static function withheldFromValue(StudyItem $item): ?string
    {
        $provenance = StudyReport::restrictedProvenance($item);

        return $provenance === null ? null : __('inteligencia_pantallas.calculo.uso_interno', ['fuente' => Str::ucfirst($provenance)]);
    }

    /**
     * The comparables valuation (block 3) of the study's subject with all its comparables: the engine decides which
     * enter and why (similarity, adjustments, outliers, duplicates), keeping a person's inclusion or exclusion as a
     * manual decision with its reason. Rows nobody touched take the engine's verdict; every row gets its similarity and
     * adjustments. A comparable from a provenance not allowed for clients (StudyReport::restrictedProvenance) never reaches the
     * engine: it stays in the table, excluded with the reason. Returns ValuationResult::toArray() (kept in resultado.valoracion).
     *
     * @param  array<string, mixed>  $definition
     * @param  Collection<int, StudyItem>  $items
     * @param  array<string, array{de: string, relacion: string, motivo: string}>  $duplicates  PropertyLinks::duplicatesAmong()
     * @return array<string, mixed>
     */
    private static function valuation(array $definition, Collection $items, array $duplicates = []): array
    {
        $comparables = [];
        $decisions = [];
        $restricted = [];
        foreach ($items as $item) {
            if (($reason = self::withheldFromValue($item)) !== null) {
                $restricted[$item->id] = $reason;

                continue;   // a provenance not allowed for clients never counts in the figure (owner, 20/12/2026)
            }
            if ($item->user_id === null && isset($duplicates[self::comparableId($item)])) {
                $restricted[$item->id] = Str::limit($duplicates[self::comparableId($item)]['motivo'], 250);

                continue;   // the same property counts once (#205): its principal record is valued in its place
            }
            try {
                $comparables[] = $item->listing ? Comparable::fromListing($item->listing) : Comparable::fromTransaction($item->transaction);
            } catch (InvalidArgumentException) {
                continue;   // a closing without proof of the sale is not a comparable
            }
            if ($item->user_id !== null) {
                $decisions[] = new ManualDecision(self::comparableId($item), (bool) $item->incluido,
                    (string) ($item->motivo ?: __('inteligencia_pantallas.comparables.incluido_a_mano')), (int) $item->user_id);
            }
        }
        $valuation = (new ComparablesValuation())->value(self::subject($definition), $comparables, CarbonImmutable::today(), $decisions)->toArray();

        $rows = collect($valuation['comparables'])->keyBy('id');
        foreach ($items as $item) {
            if (isset($restricted[$item->id])) {
                $item->forceFill(['incluido' => false, 'motivo' => $restricted[$item->id], 'puntuacion' => null, 'ajustes' => null])->save();

                continue;
            }
            $row = $rows->get(self::comparableId($item));
            if ($row === null) {
                continue;
            }
            $item->forceFill(['puntuacion' => $row['similitud']['puntuacion'] ?? null, 'ajustes' => $row['ajustes']]
                + ($item->user_id === null ? ['incluido' => (bool) $row['incluido'], 'motivo' => $row['motivo']] : []))->save();
        }

        return $valuation;
    }

    /**
     * The market indicators (block 3) of the included comparables, with the official series of the study's municipality,
     * postcode and province (team's or shared). Each sheet says whether it could be calculated and why not. Public for the
     * client documents (block 5), which recompute them without the comparables a client may not see.
     *
     * @param  array<string, mixed>  $definition
     * @param  Collection<int, StudyItem>  $included
     * @return array<string, array<string, mixed>>
     */
    public static function indicators(Study $study, array $definition, Collection $included): array
    {
        // The offer each closing was sold from (#205/#206), for the asking vs closing gap and the time on market. An
        // offer of a provenance not allowed for clients (Lystos) is never used: the pair would carry it into a document.
        $sold = PropertyLinks::soldOffers($study->team_id, $included->pluck('transaction_id')->filter()->map(fn ($id): int => (int) $id)->values()->all());
        $offers = $sold === [] ? collect() : Listing::query()->with('source')->whereIn('id', array_merge(...array_values($sold)))->get()
            ->reject(fn (Listing $l): bool => StudyReport::restrictedProvenance((new StudyItem())->setRelation('listing', $l)->setRelation('transaction', null)) !== null)
            ->keyBy('id');
        $samples = [];
        foreach ($included as $item) {
            try {
                if ($item->listing) {
                    $samples[] = MarketSample::fromListing($item->listing);

                    continue;
                }
                $offer = collect($sold[(int) $item->transaction_id] ?? [])->map(fn (int $id): ?Listing => $offers->get($id))->filter()
                    ->sortByDesc(fn (Listing $l): string => (string) $l->publicado_en)->first();
                $samples[] = MarketSample::fromTransaction($item->transaction, $offer);
            } catch (InvalidArgumentException) {
                continue;
            }
        }
        $ine = (string) ($definition['municipio_ine'] ?? '');
        $scopes = array_filter(['municipio' => $ine, 'cp' => (string) ($definition['codigo_postal'] ?? ''), 'provincia' => substr($ine, 0, 2)]);
        $official = $scopes === [] ? [] : Indicator::query()->with('source')
            ->where(fn (Builder $q) => $q->whereNull('team_id')->orWhere('team_id', $study->team_id))
            ->where(fn (Builder $q) => collect($scopes)->each(fn (string $code, string $scope) => $q->orWhere(fn (Builder $w) => $w->where('ambito', $scope)->where('ambito_codigo', $code))))
            ->get()->map(fn (Indicator $i): OfficialPoint => OfficialPoint::fromIndicator($i))->all();

        return array_map(fn (IndicatorSheet $s): array => $s->toArray(), (new MarketIndicators())->compute($samples, $official, CarbonImmutable::today()));
    }

    /**
     * The study's subject as the valuation engine reads it: the property file's data kept in definicion.sujeto, and the
     * place of the study (point, postcode, municipality, neighbourhood).
     *
     * @param  array<string, mixed>  $definition
     */
    private static function subject(array $definition): Features
    {
        $s = (array) ($definition['sujeto'] ?? []);
        $num = fn (mixed $v): ?float => is_numeric($v) ? (float) $v : null;
        $int = fn (mixed $v): ?int => is_numeric($v) ? (int) $v : null;
        $yes = fn (mixed $v): ?bool => match ($v) {
            'si', true => true, 'no', false => false, default => null
        };
        $views = $s['vistas'] ?? null;

        return new Features(
            superficieConstruida: $num($s['superficie_construida'] ?? null), superficieConstruidaOrigen: $s['superficie_construida_origen'] ?? null,
            superficieUtil: $num($s['superficie_util'] ?? null), superficieUtilOrigen: $s['superficie_util_origen'] ?? null,
            superficieCatastral: $num($s['superficie_catastral'] ?? null), superficieCatastralOrigen: $s['superficie_catastral_origen'] ?? null,
            tipologia: $definition['tipologia'] ?? null, dormitorios: $int($s['dormitorios'] ?? null), banos: $int($s['banos'] ?? null),
            planta: Features::floor($s['planta'] ?? null), ascensor: $yes($s['ascensor'] ?? null),
            conservacion: in_array($s['estado'] ?? null, Features::STATES, true) ? $s['estado'] : null, anoConstruccion: $int($s['ano_construccion'] ?? null),
            garaje: is_numeric($s['garajes'] ?? null) ? (int) $s['garajes'] > 0 : null, trastero: $yes($s['trastero'] ?? null),
            vistas: $views === null ? null : array_diff((array) $views, ['interior']) !== [], eficiencia: $s['clase_energetica'] ?? null,
            ocupacion: $s['ocupacion'] ?? null, lat: $num(data_get($definition, 'zona.lat')), lng: $num(data_get($definition, 'zona.lng')),
            codigoPostal: $definition['codigo_postal'] ?? null, municipioIne: $definition['municipio_ine'] ?? null, barrio: $definition['barrio'] ?? null,
            referenciaCatastral: $s['referencia_catastral'] ?? null,
        );
    }

    /** The id the analytics engines give a study item's listing or closing. */
    public static function comparableId(StudyItem $item): string
    {
        return $item->listing_id !== null ? 'listing:'.$item->listing_id : 'transaction:'.$item->transaction_id;
    }

    /** @param array<string, mixed> $definition */
    private static function investment(Study $study, array $definition, ?User $user): Study
    {
        if (! InvestmentInputs::available()) {
            return self::insufficient($study, $user, [['source' => 'motor_financiero', 'reason' => __('inteligencia_pantallas.inversion.sin_motor')]]);
        }
        try {
            $analysis = InvestmentInputs::analyze((array) ($definition['inversion'] ?? []));
        } catch (InvalidFinanceInput $e) {
            return self::insufficient($study, $user, [['source' => 'entradas', 'reason' => $e->getMessage()]]);
        }
        $study->forceFill(['resultado' => ['calculado_en' => now()->toIso8601String(), 'inversion' => $analysis], 'faltas' => [],
            'metodologia_version' => $analysis['base']['metodologia'] ?? null, 'simulado' => false]);
        StudyFlow::moveTo($study, 'para_revisar', $user);
        $study->save();

        return $study;
    }

    /** @param list<array{source: string, reason: string}> $missing */
    private static function insufficient(Study $study, ?User $user, array $missing): Study
    {
        $study->forceFill(['resultado' => null, 'faltas' => $missing]);
        StudyFlow::moveTo($study, 'datos_insuficientes', $user);
        $study->save();

        return $study;
    }

    /**
     * Comparables of the market as study items. Rows already there keep a person's choice (included or excluded, and
     * why); rows that left the market go, unless a person chose them.
     *
     * @param  list<int>  $listingIds
     * @param  list<int>  $saleIds
     */
    private static function syncItems(Study $study, array $listingIds, array $saleIds): void
    {
        $existing = $study->items()->get();
        foreach ($existing as $item) {
            $stillIn = $item->listing_id !== null ? in_array($item->listing_id, $listingIds, true) : in_array($item->transaction_id, $saleIds, true);
            if (! $stillIn && $item->user_id === null) {
                $item->delete();
            }
        }
        $have = $existing->pluck('listing_id')->filter()->all();
        $haveSales = $existing->pluck('transaction_id')->filter()->all();
        foreach (array_diff($listingIds, $have) as $id) {
            $study->items()->create(['listing_id' => $id, 'incluido' => true]);
        }
        foreach (array_diff($saleIds, $haveSales) as $id) {
            $study->items()->create(['transaction_id' => $id, 'incluido' => true]);
        }
    }
}
