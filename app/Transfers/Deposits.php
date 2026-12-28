<?php

declare(strict_types=1);

namespace App\Transfers;

use App\Intelligence\Analytics\Finance\Money;
use App\Intelligence\Analytics\Finance\Rate;
use App\Models\User;
use App\Transfers\Fees\Calculator;
use App\Transfers\Fees\TariffRules;
use App\Transfers\Models\Deposit;
use App\Transfers\Models\Payer;
use App\Transfers\Models\Quote;
use App\Transfers\Models\Transfer;
use App\Transfers\Models\TransferSignature;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Writes down what is collected as a deposit and how it ends: it comes to nothing and the business goes back on offer, so
 * all of it is given back, or the fixed fee is owed. It charges, pays and invoices nothing. Every step checks the company
 * and the permission by itself with the row of the transfer locked, so two at once go one after the other, and leaves a
 * line in its history. One engagement is the accepted quote and those it comes from: a new one starts with a new quote.
 *
 * @phpstan-type Situation array{quote: ?Quote, vivo: ?Deposit, encargo: Collection<int, Quote>, movido: int, desde: ?string, hasta: ?string, fijo: bool, marca: string}
 * @phpstan-type Sums array{cobrado: ?int, fijo: ?int, fijo_iva: ?int, iva: string, retenido: int, devolucion: int, pendiente: int}
 */
final class Deposits
{
    /** How long the seller works only with us, from the day the engagement is signed. */
    public const MONTHS = 6;

    /** How it may end => the state the transfer is left in. The fixed fee is owed in all of them but the first. */
    public const OUTCOMES = ['republicado' => 'disponible', 'retirado' => 'descartado', 'venta_propia' => 'cerrado', 'incumplimiento' => 'descartado', 'terminacion' => 'descartado'];

    /** Those that only make sense once a deposit was collected. The others may happen without one, while the exclusivity lasts. */
    public const AFTER_DEPOSIT = ['republicado', 'retirado'];

    /**
     * Where a transfer stands: the accepted quote that counts, the deposit whose operation is still open, what has come in
     * apart from it (moved()), from when and until when it is exclusive, whether that engagement already ended with its
     * fixed fee, and «marca», which changes when what an amount was worked out with does.
     *
     * @param  bool  $lock  to write afterwards: what others have just saved counts
     * @return Situation
     */
    public static function situation(Transfer $transfer, bool $lock = false): array
    {
        $live = $transfer->deposits()->whereNull('anulado_at')->whereNull('desenlace')->when($lock, fn ($query) => $query->lockForUpdate())->first();
        $accepted = $transfer->quotes()->where('estado', 'aceptado')->where('entrada->modalidad', 'A')->latest('aceptado_at')->latest('id')->when($lock, fn ($query) => $query->lockForUpdate())->get();
        $quote = $accepted->first();
        $engagement = self::engagement($quote);
        // A deposit goes by the last version of its own engagement, even if another quote has been accepted since.
        if ($live?->quote !== null && ! $engagement->contains('id', $live->quote_id)) {
            $quote = $accepted->first(fn (Quote $one): bool => self::engagement($one)->contains('id', $live->quote_id)) ?? $live->quote;
            $engagement = self::engagement($quote);
        }
        $from = self::signedOn($engagement);
        $moved = self::moved($transfer, $engagement->pluck('id')->all(), $lock);

        return [
            'quote' => $quote, 'vivo' => $live, 'encargo' => $engagement, 'movido' => $moved,
            'desde' => $from?->toDateString(), 'hasta' => $from?->addMonthsNoOverflow(self::MONTHS)->toDateString(),
            'fijo' => $transfer->deposits()->whereNull('anulado_at')->whereNotNull('fijo_cents')->whereIn('cierre_quote_id', $engagement->pluck('id'))->when($lock, fn ($query) => $query->lockForUpdate())->first() !== null,
            'marca' => $quote?->getKey().':'.$live?->getKey().':'.$moved,
        ];
    }

    /**
     * What has come in for the service of an engagement apart from its deposits, less what was given back
     * (App\Transfers\Charges), that no operation that ended has settled yet: each one froze what it kept, gave back and left
     * owing out of all there was. The money of another engagement has nothing to do with it.
     *
     * @param  list<int>  $quotes  those of the engagement
     */
    public static function moved(Transfer $transfer, array $quotes, bool $lock = false): int
    {
        $rows = fn ($query) => $query->whereIn('quote_id', $quotes)->whereNull('anulado_at')->when($lock, fn ($query) => $query->lockForUpdate())->get();

        return (int) $rows($transfer->payments()->where('concepto', 'servicio'))->sum('cents')
            - (int) $rows($transfer->deposits()->whereNotNull('desenlace'))->sum(fn (Deposit $one): int => (int) $one->fixed() - $one->pendiente_cents + $one->devolucion_cents - (int) $one->cobrado_cents);
    }

    /**
     * The first version of a quote, which stands for its engagement. A quote only replaces older ones, so this ends.
     *
     * @param  Collection<int, Quote>  $quotes  those of the transfer, by their number
     */
    public static function root(Collection $quotes, ?int $id): int
    {
        for ($id = (int) $id; $quotes->get($id)?->replaces_id !== null; $id = (int) $quotes->get($id)->replaces_id) {
        }

        return $id;
    }

    /** The most a deposit may be: the fees of the service with their VAT. The independent review is charged apart, for the work done, whatever becomes of the deal. */
    public static function due(Quote $quote): int
    {
        return (int) $quote->payers->sum(fn (Payer $payer): int => $payer->serviceTotal());
    }

    /**
     * What may still come in as a deposit: what was collected in «Cobros» for that engagement is not asked for again.
     *
     * @param  Situation  $now
     */
    public static function left(array $now): int
    {
        return $now['quote'] === null ? 0 : max(0, self::due($now['quote']) - max(0, $now['movido']));
    }

    /**
     * What would be kept, given back or still owed if it ended like that on that day. It writes nothing and asks for no
     * permission: whoever shows it does.
     *
     * @return Sums in cents; «fijo» is null when no fixed fee is owed
     *
     * @throws TransferException when it cannot be, and why
     */
    public static function preview(Transfer $transfer, string $outcome, string $date): array
    {
        return self::sums($transfer, self::situation($transfer), $outcome, self::day($date));
    }

    /**
     * A deposit has been collected.
     *
     * @param  string  $amount  in euros with a point, VAT included
     * @param  ?string  $mark  the «marca» of what was on screen, to refuse it if it is no longer so
     *
     * @throws TransferException
     */
    public static function collect(Transfer $transfer, User $by, string $amount, string $date, ?string $mark = null): Deposit
    {
        return DB::transaction(function () use ($transfer, $by, $amount, $date, $mark): Deposit {
            $now = self::open($transfer, $by, $mark);
            if ($now['vivo'] !== null) {
                throw self::no('ya_cobrado');
            }
            $quote = $now['quote'] ?? throw self::no('sin_presupuesto');
            if ($now['fijo']) {
                throw self::no('fijo_ya');
            }
            $cents = TariffRules::isAmount($amount) ? Money::euros($amount)->cents : 0;
            if ($cents <= 0) {
                throw self::no('importe_no_valido');
            }
            $most = self::left($now);
            if ($cents > $most) {
                throw self::no('importe_mayor', ['importe' => str_replace('.', ',', Money::fromCents($most)->toString()).' €']);
            }
            $date = self::day($date);
            if ($date < $now['encargo']->last()->emitido_at?->timezone('Europe/Madrid')->toDateString()) {
                throw self::no('antes_del_presupuesto');
            }
            $deposit = Deposit::query()->create(['transfer_id' => $transfer->getKey(), 'quote_id' => $quote->getKey(), 'cobrado_el' => $date, 'cobrado_cents' => $cents, 'user_id' => $by->getKey()]);
            self::log($transfer, $by, 'arras_cobradas', ['total_cents' => $cents, 'desde' => $quote->referencia]);

            return $deposit;
        });
    }

    /**
     * How it ended, with its amounts frozen: of the deposit collected, if there is one.
     *
     * @throws TransferException
     */
    public static function settle(Transfer $transfer, User $by, string $outcome, string $date, string $reason, ?string $mark = null): Deposit
    {
        return DB::transaction(function () use ($transfer, $by, $outcome, $date, $reason, $mark): Deposit {
            $now = self::open($transfer, $by, $mark);
            $date = self::day($date);
            $sums = self::sums($transfer, $now, $outcome, $date);
            $reason = self::reason($reason);
            $deposit = $now['vivo'] ?? new Deposit(['transfer_id' => $transfer->getKey(), 'quote_id' => $now['quote']->getKey(), 'user_id' => $by->getKey()]);
            $deposit->fill([
                'cierre_quote_id' => $now['quote']->getKey(), 'caida_el' => $date, 'desenlace' => $outcome, 'motivo' => $reason, 'estado_antes' => $transfer->estado,
                'fijo_cents' => $sums['fijo'], 'fijo_iva_cents' => $sums['fijo_iva'], 'devolucion_cents' => $sums['devolucion'], 'pendiente_cents' => $sums['pendiente'],
            ])->save();
            Transfers::save((int) $transfer->team_id, $by, ['estado' => self::OUTCOMES[$outcome]], $transfer);
            self::log($transfer, $by, 'arras_'.$outcome, ['total_cents' => $deposit->fixed() ?? $sums['devolucion'], 'motivo' => $reason, 'desde' => $now['quote']->referencia, ...$sums]);

            return $deposit;
        });
    }

    /** What was left over has been given back or what was still owed has been collected, whichever it is. */
    public static function complete(Deposit $deposit, User $by, string $date): Deposit
    {
        return DB::transaction(function () use ($deposit, $by, $date): Deposit {
            [$transfer, $row] = self::row($deposit, $by);
            $field = $row->awaits() ?? throw self::no('nada_pendiente');
            $date = self::day($date);
            if ($date < $row->caida_el->toDateString()) {
                throw self::no('antes_del_final');
            }
            $row->fill([$field => $date])->save();
            self::log($transfer, $by, 'arras_'.$field, ['total_cents' => $field === 'devuelto_el' ? $row->devolucion_cents : $row->pendiente_cents]);

            return $row;
        });
    }

    /** It should not have been written. It stays in the list, counting for nothing, and the transfer goes back to the state it had if nothing has moved it since. */
    public static function annul(Deposit $deposit, User $by, string $reason): Deposit
    {
        return DB::transaction(function () use ($deposit, $by, $reason): Deposit {
            [$transfer, $row] = self::row($deposit, $by);
            if ($row->anulado_at !== null) {
                throw self::no('ya_anulado');
            }
            $reason = self::reason($reason);
            $row->fill(['anulado_at' => now(), 'anulado_motivo' => $reason])->save();
            $quotes = $transfer->quotes()->get()->keyBy('id');
            $engagement = $quotes->filter(fn (Quote $one): bool => self::root($quotes, $one->getKey()) === self::root($quotes, $row->quote_id));
            // Part of it was given back in «Cobros»: without it, that money would have come from nowhere.
            if ($row->cobrado_cents !== null && self::moved($transfer, $engagement->modelKeys(), true) < 0) {
                throw self::no('devolucion_posterior');
            }
            $last = $transfer->deposits()->whereNull('anulado_at')->where('id', '>', $row->getKey())->lockForUpdate()->first() === null;
            if ($last && $row->estado_antes !== null && $transfer->estado === self::OUTCOMES[$row->desenlace]) {
                Transfers::save((int) $transfer->team_id, $by, ['estado' => $row->estado_antes], $transfer);
            }
            self::log($transfer, $by, 'arras_anuladas', ['total_cents' => $row->cobrado_cents ?? $row->fixed(), 'motivo' => $reason]);

            return $row;
        });
    }

    /**
     * @param  Situation  $now
     * @return Sums
     */
    private static function sums(Transfer $transfer, array $now, string $outcome, string $date): array
    {
        ['quote' => $quote, 'vivo' => $live] = $now;
        if (! isset(self::OUTCOMES[$outcome])) {
            throw new TransferException('datos_no_validos');
        }
        if ($quote === null) {
            throw self::no('sin_presupuesto');
        }
        if ($now['fijo']) {
            throw self::no('fijo_ya');
        }
        // Closed with us, all of the fees are owed; the fixed one would come on top.
        if ($transfer->estado === 'cerrado') {
            throw self::no('cerrado');
        }
        if (in_array($outcome, self::AFTER_DEPOSIT, true)) {
            if ($live === null) {
                throw self::no('sin_cobro');
            }
            if ($date < $live->cobrado_el->toDateString()) {
                throw self::no('antes_del_cobro');
            }
        } elseif ($date < $now['desde'] || $date > $now['hasta']) {
            throw self::no('fuera_de_plazo', ['desde' => self::shown($now['desde']), 'hasta' => self::shown($now['hasta'])]);
        }
        // All that is here of the service, not only the deposit: what was given back before is not given back twice.
        $collected = $live === null && $now['movido'] <= 0 ? null : max(0, (int) $live?->cobrado_cents + $now['movido']);
        $rate = (string) $quote->resultado['iva_porcentaje'];
        if ($outcome === 'republicado') {
            return ['cobrado' => $collected, 'fijo' => null, 'fijo_iva' => null, 'iva' => $rate, 'retenido' => 0, 'devolucion' => $collected, 'pendiente' => 0];
        }
        $fixed = Calculator::fixedPart($quote->resultado) ?? throw self::no('sin_fijo');
        // When the fixed fee is all of the fees, its VAT is the one they carry, which rounding with the review may leave a cent away.
        $vat = $fixed === (int) $quote->resultado['servicio']['base'] ? self::due($quote) - $fixed : Money::fromCents($fixed)->times(Rate::percent($rate))->cents;
        $kept = min($collected ?? 0, $fixed + $vat);

        return ['cobrado' => $collected, 'fijo' => $fixed, 'fijo_iva' => $vat, 'iva' => $rate, 'retenido' => $kept, 'devolucion' => ($collected ?? 0) - $kept, 'pendiente' => $fixed + $vat - $kept];
    }

    /** @return Collection<int, Quote> that quote and those it comes from, the first one at the end. A quote only replaces older ones, so this ends. */
    private static function engagement(?Quote $quote): Collection
    {
        $all = new Collection();
        for (; $quote !== null; $quote = $quote->replaces) {
            $all->push($quote);
        }

        return $all;
    }

    /**
     * The day the engagement began: when its first paper was signed or, with no signature registered, when its quote was
     * accepted. A later version changes its fees, not its time.
     *
     * @param  Collection<int, Quote>  $engagement
     */
    private static function signedOn(Collection $engagement): ?Carbon
    {
        $first = $engagement->last(fn (Quote $one): bool => $one->aceptado_at !== null && ($one->entrada['modalidad'] ?? null) === 'A');
        $signed = $first === null ? null : TransferSignature::query()->where('quote_id', $first->getKey())->where('tipo', 'encargo-vendedor')
            ->whereHas('request', fn ($query) => $query->where('status', 'completada')->whereNotNull('completed_at'))->with('request')->get()->min('request.completed_at');

        return ($signed ?? $first?->aceptado_at)?->copy()->timezone('Europe/Madrid')->startOfDay();
    }

    /**
     * To write on it: allowed, locked and as it was seen.
     *
     * @return Situation
     */
    private static function open(Transfer $transfer, User $by, ?string $mark): array
    {
        self::lock($transfer, $by);
        $now = self::situation($transfer, lock: true);
        if ($mark !== null && $mark !== $now['marca']) {
            throw self::no('ha_cambiado');
        }

        return $now;
    }

    private static function lock(Transfer $transfer, User $by): void
    {
        if (! TransferAccess::allows($by, $transfer->team_id, TransferAccess::ADJUST)) {
            throw new TransferException('sin_permiso');
        }
        Transfers::lock($transfer, $by);
    }

    /** @return array{Transfer, Deposit} */
    private static function row(Deposit $deposit, User $by): array
    {
        $transfer = $deposit->transfer()->first() ?? throw new TransferException('sin_permiso');
        self::lock($transfer, $by);

        return [$transfer, $transfer->deposits()->whereKey($deposit->getKey())->lockForUpdate()->firstOrFail()];
    }

    /** @param  array<string, mixed>  $datos */
    private static function log(Transfer $transfer, User $by, string $que, array $datos): void
    {
        $transfer->log($que, $by, $datos);
        $transfer->save();
    }

    /** A day that has already come, as Y-m-d. */
    private static function day(string $date): string
    {
        if (! Carbon::hasFormat($date, 'Y-m-d') || Carbon::parse($date)->toDateString() !== $date) {
            throw self::no('fecha_no_valida');
        }

        return $date <= now('Europe/Madrid')->toDateString() ? $date : throw self::no('fecha_futura');
    }

    private static function reason(string $text): string
    {
        return Calculator::text($text, 1000) ?? throw new TransferException('falta_motivo');
    }

    private static function shown(string $date): string
    {
        return Carbon::parse($date)->format('d/m/Y');
    }

    /** @param  array<string, string>  $replace */
    private static function no(string $reason, array $replace = []): TransferException
    {
        return new TransferException('traspasos_arras.motivos.'.$reason, $replace);
    }
}
