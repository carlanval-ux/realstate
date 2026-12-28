<?php

declare(strict_types=1);

namespace App\Transfers;

use App\Intelligence\Analytics\Finance\Money;
use App\Intelligence\Analytics\Finance\Rate;
use App\Models\User;
use App\Transfers\Fees\Calculator;
use App\Transfers\Models\Payer;
use App\Transfers\Models\Quote;
use App\Transfers\Models\Transfer;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The fees of a transfer when its price moves: an estimate on the price the client asks for, then on the one we recommend
 * and, in the end, on the final one. Writing a price in the file changes no quote: proposal() says what would change and
 * apply() leaves it as a new version, which is issued and accepted as any other. The fees go by the price of the transfer,
 * never by the sale price, and with the fee schedule and the shares they had.
 *
 * @phpstan-type Fees array{sin_iva: int, con_iva: int}
 * @phpstan-type Proposal array{estado: string, quote: Quote, origen: string, precio: string, actual: Fees, nuevo: ?Fees, contratado: ?Fees, aviso: ?string}
 */
final class Repricing
{
    /** The quote that counts now, of those that person may see: the accepted one, the one offered or what is being worked on. */
    public static function current(Transfer $transfer, User $by): ?Quote
    {
        return self::pick(self::quotes($transfer, $by));
    }

    /**
     * What the price written in the file would change, or null when there is nothing to change. Its «estado»: «posible»;
     * «hecho», there is already a version with that price; «cerrado», its fees do not follow the price; «tramo», the price
     * falls in another bracket than the one contracted and which figure applies is for somebody to decide; «no», «aviso»
     * says why.
     *
     * @param  bool  $lock  to write afterwards: what others have just saved counts
     * @return ?Proposal «quote» is the one it is done on or, once done, the version
     */
    public static function proposal(Transfer $transfer, User $by, bool $lock = false): ?array
    {
        $quotes = self::quotes($transfer, $by, $lock);
        $current = self::pick($quotes);
        $basis = $transfer->basis();
        // ponytail: the last one accepted; should a transfer ever have two at once, the other is changed by hand.
        if ($current === null || $basis === null || $basis['origen'] === 'inicial') {
            return null;
        }
        $price = Money::euros($basis['precio'])->cents;
        $later = $quotes->filter(fn (Quote $one): bool => self::follows($one, $current));
        // An offer that is waiting to be accepted is the one that is replaced; what is only being worked on is left alone.
        $from = $later->firstWhere('estado', 'emitido') ?? $current;
        if (($price === (int) $current->resultado['precio'] && $price === (int) $from->resultado['precio']) || ($basis['origen'] === 'recomendado' && self::basisOf($current) === 'definitivo')) {
            return null;
        }
        $said = ['estado' => 'posible', 'quote' => $current, ...$basis, 'actual' => ['sin_iva' => $current->resultado['servicio']['base'], 'con_iva' => Deposits::due($current)], 'nuevo' => null, 'contratado' => null, 'aviso' => null];
        $contracted = $current->aceptado_at !== null ? $current : Quotes::acceptedBefore($current);
        if ($contracted !== null) {
            $now = Deposits::situation($transfer);
            if ($now['fijo'] && $now['encargo']->contains('id', $contracted->getKey())) {
                return [...$said, 'estado' => 'no', 'aviso' => __('traspasos_motivos.recalculo_liquidado')];
            }
        }

        $done = $later->first(fn (Quote $one): bool => (int) $one->resultado['precio'] === $price && self::basisOf($one) === $basis['origen']);
        if ($done !== null) {
            return [...$said, 'estado' => 'hecho', 'quote' => $done];
        }
        if (array_any(array_filter([$contracted, $from]), fn (Quote $one): bool => ! $one->editable() && $one->fixed())) {
            return [...$said, 'estado' => 'cerrado'];
        }
        $said['quote'] = $from;

        try {
            $result = Quotes::preview((int) $transfer->team_id, [
                ...self::priced($from, $basis), 'revision' => null, 'reparto' => ['tipo' => 'vendedor'], 'ajustes' => array_values(array_filter($from->entrada['ajustes'] ?? [], fn (array $row): bool => $row['sobre'] === 'servicio')),
            ], $from->editable() ? $from : (new Quote())->forceFill(['team_id' => $from->team_id, 'replaces_id' => $from->getKey()]), $by);
        } catch (TransferException $e) {
            return [...$said, 'estado' => 'no', 'aviso' => $e->getMessage()];
        }
        // The review stays as it is, but it shares the rounding of the VAT with whoever pays both.
        $review = (int) $from->payers->filter(fn (Payer $payer): bool => $payer->servicio_cents > 0)->sum('revision_cents');
        $said['nuevo'] = self::fees($result, $result['servicio']['base'], $review);
        $formula = $contracted?->resultado['servicio']['formula'] ?? null;
        if ($formula !== null && (int) $contracted->resultado['servicio']['tramo'] !== $result['servicio']['tramo']) {
            return [...$said, 'estado' => 'tramo', 'contratado' => self::fees($result, Calculator::applied($formula, $result['base_calculo']), $review)];
        }

        return ($from->entrada['reparto']['tipo'] ?? null) === 'importes' ? [...$said, 'estado' => 'no', 'aviso' => __('traspasos_motivos.recalculo_importes')] : $said;
    }

    /**
     * The version with the new price: the simulation itself or, once it was offered, another one that replaces it.
     * Pressing twice gives the same one.
     *
     * @throws TransferException
     */
    public static function apply(Transfer $transfer, User $by): Quote
    {
        return DB::transaction(function () use ($transfer, $by): Quote {
            Transfers::lock($transfer, $by);
            $proposal = self::proposal($transfer, $by, true);
            if ($proposal === null || ! in_array($proposal['estado'], ['posible', 'hecho'], true)) {
                throw new TransferException('recalculo_no_posible');
            }
            $quote = $proposal['quote'];
            if ($proposal['estado'] === 'hecho') {
                return $quote;
            }
            if (! $quote->editable()) {
                $quote = Quotes::revise($quote, $by, (string) __('traspasos_ficha.recalculo.motivo.'.$proposal['origen']));
            }

            return Quotes::save((int) $transfer->team_id, $by, ['entrada' => self::priced($quote, $proposal)], $quote);
        });
    }

    /** @return Collection<int, Quote> with a service calculated, the latest first */
    private static function quotes(Transfer $transfer, User $by, bool $lock = false): Collection
    {
        if (! TransferAccess::allows($by, $transfer->team_id, TransferAccess::CALCULATE)) {
            return new Collection();
        }

        return TransferAccess::limit(Quote::query(), $by, $transfer->team_id)->where('transfer_id', $transfer->getKey())->whereIn('estado', ['aceptado', 'emitido', 'simulacion'])->latest('id')->when($lock, fn ($query) => $query->lockForUpdate())->get()
            ->toBase()->filter(fn (Quote $quote): bool => ($quote->resultado['servicio'] ?? null) !== null);
    }

    /** @param  Collection<int, Quote>  $quotes */
    private static function pick(Collection $quotes): ?Quote
    {
        return $quotes->where('estado', 'aceptado')->sortByDesc(fn (Quote $quote): array => [$quote->aceptado_at?->getTimestamp(), $quote->getKey()])->first() ?? $quotes->firstWhere('estado', 'emitido') ?? $quotes->first();
    }

    private static function basisOf(Quote $quote): string
    {
        return $quote->entrada['origen_precio'] ?? 'inicial';
    }

    /** Whether it comes, directly or through others, from that one. A quote only replaces older ones, so this ends. */
    private static function follows(Quote $quote, Quote $former): bool
    {
        for ($id = $quote->replaces_id; $id !== null && (int) $id !== (int) $former->getKey(); $id = Quote::query()->whereKey($id)->value('replaces_id')) {
        }

        return $id !== null;
    }

    /**
     * @param  array{origen: string, precio: string, ...}  $basis
     * @return array<string, mixed>
     */
    private static function priced(Quote $quote, array $basis): array
    {
        return [...$quote->entrada, 'precio' => $basis['precio'], 'origen_precio' => $basis['origen']];
    }

    /**
     * @param  array<string, mixed>  $result  whose VAT it carries
     * @return Fees
     */
    private static function fees(array $result, int $base, int $review): array
    {
        $vat = fn (int $cents): int => Money::fromCents($cents)->times(Rate::percent((string) $result['iva_porcentaje']))->cents;

        return ['sin_iva' => $base, 'con_iva' => $base + $vat($base + $review) - $vat($review)];
    }
}
