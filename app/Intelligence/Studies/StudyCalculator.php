<?php

declare(strict_types=1);

namespace App\Intelligence\Studies;

use App\Intelligence\Analytics\Finance\InvalidFinanceInput;
use App\Intelligence\Data\Contracts\ClosedTransactionSource;
use App\Intelligence\Data\Contracts\ListingSource;
use App\Intelligence\Data\Models\Listing;
use App\Intelligence\Data\Models\Study;
use App\Intelligence\Data\Models\StudyItem;
use App\Intelligence\Data\Models\Transaction;
use App\Intelligence\Data\ProviderRegistry;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * What «Calcular» does (in the queue, RunStudy):
 *
 * - market study and valuation: asks the data engine for listings and closed sales of the market (ProviderRegistry,
 *   which says what was missing and why), then gathers the stored ones that belong to it (MarketArea): the team's and
 *   the shared market data, never another team's. They become the study's comparables, keeping the inclusions and
 *   exclusions a person already made. The indicators and the valuation come from the analytics engines (block 3) through
 *   extend(); while none is plugged in, the result says so and shows no figure;
 * - investment: the financial engine (block 1) with the inputs of the screen.
 *
 * Ends in «para_revisar», or «datos_insuficientes» with the reason (fewer than MIN_SAMPLE comparables, inputs missing).
 */
final class StudyCalculator
{
    /** Below this many included comparables the study is «datos insuficientes» (§5.1: never a figure without a sample). */
    public const MIN_SAMPLE = 3;

    /** @var array<string, list<Closure(Study, Collection<int, StudyItem>): array<string, mixed>>> study type => analysers */
    private static array $analyzers = [];

    /**
     * Plugs an analytics engine into a study type (one line in ClartoIntelligenceServiceProvider::boot()): it receives
     * the study and its included comparables and returns what goes under resultado.<its key>. Set once at boot.
     *
     * @param  Closure(Study, Collection<int, StudyItem>): array<string, mixed>  $analyzer
     */
    public static function extend(string $type, Closure $analyzer): void
    {
        self::$analyzers[$type][] = $analyzer;
    }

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

        $items = $study->items()->with(['listing', 'transaction'])->get();
        $included = $items->where('incluido', true)->values();
        $simulated = $simulated || $included->contains(fn (StudyItem $i): bool => (bool) ($i->listing?->simulado ?? $i->transaction?->simulado));
        $result = [
            'calculado_en' => now()->toIso8601String(),
            'comparables' => ['ofertas' => $listings->count(), 'cierres' => $sales->count(), 'incluidos' => $included->count()],
        ];
        foreach (self::$analyzers[$study->tipo] ?? [] as $analyzer) {
            $result = array_replace($result, $analyzer($study, $included));
        }
        if ($included->count() < self::MIN_SAMPLE) {
            $missing[] = ['source' => 'muestra', 'reason' => __('inteligencia_pantallas.calculo.muestra_corta', ['n' => $included->count(), 'minimo' => self::MIN_SAMPLE])];
        }

        $study->forceFill(['resultado' => $result, 'faltas' => $missing, 'simulado' => $simulated]);
        StudyFlow::moveTo($study, $included->count() < self::MIN_SAMPLE ? 'datos_insuficientes' : 'para_revisar', $user);
        $study->save();

        return $study;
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
