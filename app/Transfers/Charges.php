<?php

declare(strict_types=1);

namespace App\Transfers;

use App\Albaranes\Albaran;
use App\Http\Middleware\AdminScreenFence;
use App\Intelligence\Analytics\Finance\Money;
use App\Intelligence\Analytics\Finance\Rate;
use App\Models\User;
use App\Transfers\Fees\Calculator;
use App\Transfers\Fees\TariffRules;
use App\Transfers\Models\Charge;
use App\Transfers\Models\Deposit;
use App\Transfers\Models\Payment;
use App\Transfers\Models\Quote;
use App\Transfers\Models\Transfer;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Liberu\RealEstate\Parties\Models\Party;

/**
 * What of the fees is to be billed, what has been invoiced and what has come in. Somebody says that a milestone has been
 * reached; nothing does it alone. The most it makes is the draft of an albarán: it sends, charges, pays and invoices
 * nothing. Every step checks the company and the permission by itself with the row of the transfer locked, and leaves a
 * line in its history, which who may not see this reads as well: of the review it says neither amounts nor reasons.
 *
 * An account is what one side owes for the service, or for the review, of one engagement: an accepted quote and those it
 * comes from. Each charge is what the milestones reached so far come to less what is already marked in that account, so
 * the next one makes up for a change in the fees and all of them add up to what was agreed. What comes in and is given back
 * belongs to one account as well: that of one engagement never pays for another.
 *
 * The VAT of each charge is that of its albarán, so all of them together may be a cent or two away from that of the quote.
 * That difference is neither owed nor given back.
 *
 * @phpstan-type Line array{concepto: string, rol: string, quote_id: int, referencia: ?string, acordado: int, marcado: int, facturado: int, cobrado: int, arras: int, pendiente: int, devolver: int, cobrable: int, devolvible: int, en_arras: ?string}
 * @phpstan-type Step array{marca: string, concepto: string, rol: string, quote_id: int, deposit_id: ?int, orden: int, hito: string, base: int, iva: int, desde: string, referencia: string}
 * @phpstan-type Account array{concepto: string, raiz: int, quote: Quote, deposit: ?Deposit, desde: string, aparte: bool, roles: array<string, array{base: int, total: int}>}
 * @phpstan-type Summary array{lineas: array<string, Line>, total: array<string, int>, pasos: list<Step>, avisos: list<string>, ultimos: list<int>, apuntes: array<int, string>, desde: ?string, marca: string}
 */
final class Charges
{
    /** What the summary adds up, in cents and with VAT. */
    public const SUMS = ['acordado', 'marcado', 'facturado', 'cobrado', 'pendiente', 'devolver'];

    /**
     * How the money of a transfer stands, for that person or whoever is using the panel, by account («servicio|vendedor|12»:
     * concept, payer and first quote of the engagement) and in all:
     * «acordado», the fees of the quotes that count, or the fixed one once it is owed; «marcado», what is marked to be
     * billed; «facturado», what of it has an invoice; «cobrado», with the deposits and less what was given back;
     * «pendiente», what is already owed and has not come in; «devolver», what has come in and is not ours. And «pasos»,
     * what may be marked now; «cobrable» and «devolvible», the most that may be written down; «ultimos», the charges that may
     * be annulled; «apuntes», the account of each payment; «marca», which changes when any of it does.
     *
     * @return Summary
     *
     * @throws TransferException
     */
    public static function summary(Transfer $transfer, ?User $by = null): array
    {
        $by ??= auth()->user();
        if (! TransferAccess::allows($by, $transfer->team_id, TransferAccess::BILLING) || TransferAccess::limit(Transfer::query(), $by, $transfer->team_id)->whereKey($transfer->getKey())->doesntExist()) {
            throw new TransferException('sin_permiso');
        }

        return self::books($transfer);
    }

    /**
     * SUMS of every transfer that person may see, as they are now.
     *
     * ponytail: it goes through the accounts of each one with money. With thousands of them, keep their sums.
     *
     * @return array<string, int>
     *
     * @throws TransferException
     */
    public static function totals(int $teamId, User $by): array
    {
        if (! TransferAccess::allows($by, $teamId, TransferAccess::BILLING)) {
            throw new TransferException('sin_permiso');
        }
        $sums = array_fill_keys(self::SUMS, 0);
        TransferAccess::limit(Transfer::query(), $by, $teamId)
            ->where(fn (Builder $query): Builder => $query->whereHas('quotes', fn (Builder $quote): Builder => $quote->where('estado', 'aceptado'))->orWhereHas('charges')->orWhereHas('payments')->orWhereHas('deposits'))
            ->each(function (Transfer $transfer) use (&$sums): void {
                foreach (self::books($transfer)['total'] as $sum => $cents) {
                    $sums[$sum] += $cents;
                }
            });

        return $sums;
    }

    /** Makes albaranes, which is asked for apart: the same that opens their screens. */
    public static function mayNote(User $by, int|string $teamId): bool
    {
        return AdminScreenFence::allows($by, (string) $teamId, 'albaranes');
    }

    /**
     * A milestone has been reached, the fixed fee is owed or the fees have changed with all of them reached.
     *
     * @param  string  $step  the «marca» of one of «pasos»: it says which and how much, so pressing twice or an old screen finds nothing
     *
     * @throws TransferException
     */
    public static function reach(Transfer $transfer, User $by, string $step, string $date): Charge
    {
        return DB::transaction(function () use ($transfer, $by, $step, $date): Charge {
            $found = array_find(self::open($transfer, $by)['pasos'], fn (array $one): bool => $one['marca'] === $step) ?? throw self::no('ha_cambiado');
            $charge = Charge::query()->create([
                'transfer_id' => $transfer->getKey(), 'quote_id' => $found['quote_id'], 'deposit_id' => $found['deposit_id'], 'concepto' => $found['concepto'], 'rol' => $found['rol'],
                'orden' => $found['orden'], 'hito' => $found['hito'], 'base_cents' => $found['base'], 'iva_cents' => $found['iva'], 'alcanzado_el' => self::day($date, $found['desde']), 'user_id' => $by->getKey(),
            ]);
            self::log($transfer, $by, 'cobro_marcado', $charge, $charge->base_cents + $charge->iva_cents, $charge->hito);

            return $charge;
        });
    }

    /**
     * It should not have been marked. It stays in the list and counts for nothing. The last one goes first, or there would
     * be gaps; and with an albarán it stays, or that would be billed with nothing behind it.
     */
    public static function annul(Charge $charge, User $by, string $reason): Charge
    {
        return DB::transaction(function () use ($charge, $by, $reason): Charge {
            [$transfer, $row] = self::row($charge, $by);
            $note = self::note($row);
            if ($note !== null) {
                throw self::no($note->status === Albaran::DRAFT ? 'con_borrador' : 'con_albaran', ['numero' => $note->number]);
            }
            if (! in_array($row->getKey(), self::books($transfer, true)['ultimos'], true)) {
                throw self::no('hay_posterior');
            }
            $row->fill(['anulado_at' => now(), 'anulado_motivo' => self::reason($reason)])->save();
            self::log($transfer, $by, 'cobro_marcado_anulado', $row, $row->base_cents + $row->iva_cents, $row->anulado_motivo);

            return $row;
        });
    }

    /**
     * The draft of its albarán, with one line, for the contact who takes part in the transfer as that payer. It is looked
     * over and sent from «Albaranes». Once deleted there, another one may be made.
     */
    public static function prepare(Charge $charge, User $by): Albaran
    {
        return DB::transaction(function () use ($charge, $by): Albaran {
            [$transfer, $row] = self::row($charge, $by);
            if (! self::mayNote($by, $transfer->team_id)) {
                throw self::no('albaran_permiso');
            }
            if ($row->base_cents <= 0) {
                throw self::no('abono');
            }
            $former = self::note($row);
            if ($former !== null) {
                throw self::no('albaran_ya', ['numero' => $former->number]);
            }
            $quote = $row->quote ?? throw self::no('ha_cambiado');
            $payers = $quote->payers->where('rol', $row->rol)->where($row->concepto === 'revision' ? 'revision_cents' : 'servicio_cents', '>', 0);
            $people = $transfer->people()->where('rol', $row->rol)->get();
            $role = ['rol' => mb_strtolower((string) __('traspasos_participantes.roles.'.$row->rol))];
            if ($payers->count() > 1 || $people->count() > 1) {
                throw self::no('varios_participantes', $role);
            }
            $party = Party::query()->where('team_id', $transfer->team_id)->find($people->first()?->party_id) ?? throw self::no('sin_participante', $role);
            // The quote was for another contact: whoever pays is not guessed.
            if (! in_array($payers->first()?->party_id, [null, $party->getKey()], true)) {
                throw self::no('participante_distinto', $role);
            }

            $note = Albaran::query()->create(['team_id' => $transfer->team_id, 'created_by' => $by->getKey(), 'party_id' => $party->getKey(), 'service_date' => $row->alcanzado_el, ...Albaran::clientDataFor($party)]);
            $note->lines()->create([
                'description' => mb_strimwidth((string) trans('traspasos_cobros.albaran.'.$row->concepto, ['hito' => $row->hito, 'referencia' => $transfer->referencia], 'es'), 0, 500, '…'),
                'quantity' => 1, 'unit_price' => Money::fromCents($row->base_cents)->toString(), 'discount_pct' => 0, 'vat_pct' => (string) $quote->resultado['iva_porcentaje'],
            ]);
            $row->fill(['albaran_id' => $note->getKey()])->save();
            self::log($transfer, $by, 'cobro_albaran', $row, $row->base_cents + $row->iva_cents, $note->number);

            return $note->refresh();
        });
    }

    /**
     * Money that has already come in, apart from the deposits.
     *
     * @param  string  $account  the key of one of «lineas»
     * @param  string  $amount  in euros with a point, VAT included
     * @param  string  $mark  the «marca» of the summary on screen
     *
     * @throws TransferException
     */
    public static function collect(Transfer $transfer, User $by, string $account, string $amount, string $date, ?string $note, string $mark): Payment
    {
        return self::move($transfer, $by, $account, $amount, $date, $note, $mark, 1);
    }

    /** Money that has already been given back: never more than what came in. */
    public static function refund(Transfer $transfer, User $by, string $account, string $amount, string $date, ?string $note, string $mark): Payment
    {
        return self::move($transfer, $by, $account, $amount, $date, $note, $mark, -1);
    }

    /** It should not have been written. It stays in the list and counts for nothing. */
    public static function annulPayment(Payment $payment, User $by, string $reason): Payment
    {
        return DB::transaction(function () use ($payment, $by, $reason): Payment {
            [$transfer, $row] = self::row($payment, $by);
            $books = self::books($transfer, true);
            if ($row->cents > 0 && $row->cents > $books['lineas'][$books['apuntes'][$row->getKey()]]['devolvible']) {
                throw self::no('devolucion_posterior');
            }
            $row->fill(['anulado_at' => now(), 'anulado_motivo' => self::reason($reason)])->save();
            self::log($transfer, $by, 'cobro_apunte_anulado', $row, $row->cents, $row->anulado_motivo);

            return $row;
        });
    }

    private static function move(Transfer $transfer, User $by, string $account, string $amount, string $date, ?string $note, string $mark, int $sign): Payment
    {
        return DB::transaction(function () use ($transfer, $by, $account, $amount, $date, $note, $mark, $sign): Payment {
            $books = self::open($transfer, $by);
            if ($mark !== $books['marca']) {
                throw self::no('ha_cambiado');
            }
            $line = $books['lineas'][$account] ?? throw self::no('sin_cuenta');
            if ($line['en_arras'] === ($sign > 0 ? 'pendiente_cobrado_el' : 'devuelto_el')) {
                throw self::no('en_arras');
            }
            $cents = TariffRules::isAmount($amount) ? Money::euros($amount)->cents : 0;
            if ($cents <= 0) {
                throw new TransferException('traspasos_arras.motivos.importe_no_valido');
            }
            $most = $line[$sign > 0 ? 'cobrable' : 'devolvible'];
            if ($cents > $most) {
                throw self::no($sign > 0 ? 'cobro_mayor' : 'devolucion_mayor', ['importe' => Documents::euros($most)]);
            }
            $payment = Payment::query()->create(['transfer_id' => $transfer->getKey(), ...Arr::only($line, ['quote_id', 'concepto', 'rol']), 'cents' => $sign * $cents,
                'fecha' => self::day($date, $books['desde']), 'nota' => Calculator::text($note, 1000), 'user_id' => $by->getKey()]);
            self::log($transfer, $by, $sign > 0 ? 'cobro_cobrado' : 'cobro_devuelto', $payment, $cents, $payment->nota);

            return $payment;
        });
    }

    /**
     * Everything worked out, without asking who wants it.
     *
     * @param  bool  $lock  to write afterwards: what others have just saved counts
     * @return Summary
     */
    private static function books(Transfer $transfer, bool $lock = false): array
    {
        $rows = fn (HasMany $query): Collection => $query->when($lock, fn ($query) => $query->lockForUpdate())->orderBy('id')->get()->keyBy('id');
        /** @var Collection<int, Quote> $quotes */
        $quotes = $rows($transfer->quotes()->with('payers'));
        /** @var Collection<int, Charge> $charges */
        $charges = $rows($transfer->charges()->whereNull('anulado_at')->with('albaran'));
        /** @var Collection<int, Payment> $payments */
        $payments = $rows($transfer->payments()->whereNull('anulado_at'));
        /** @var Collection<int, Deposit> $deposits */
        $deposits = $rows($transfer->deposits()->whereNull('anulado_at'));

        $root = fn (?int $id): int => Deposits::root($quotes, $id);
        $of = fn (Deposit $deposit): int => $root($deposit->cierre_quote_id ?? $deposit->quote_id);
        $accepted = $quotes->where('estado', 'aceptado')->sortByDesc(fn (Quote $quote): array => [$quote->aceptado_at?->getTimestamp(), $quote->getKey()]);
        // As in App\Transfers\Deposits, the service is that of the open deposit or, without one, the last accepted. Each
        // review, on the other hand, is work of its own.
        $services = $accepted->filter(fn (Quote $quote): bool => $quote->resultado['servicio'] !== null);
        $open = $deposits->first(fn (Deposit $deposit): bool => $deposit->desenlace === null);
        $current = ($open === null ? null : $services->first(fn (Quote $quote): bool => $root($quote->getKey()) === $root($open->quote_id))) ?? $services->first();

        $accounts = [];
        foreach ($deposits as $deposit) {
            $quote = $deposit->fijo_cents === null ? null : $quotes->get((int) $deposit->cierre_quote_id);
            if ($quote !== null) {
                $accounts[] = self::account('servicio', $root($quote->getKey()), $quote, $deposit->caida_el, $deposit);
            }
        }
        $ended = array_column($accounts, 'raiz');
        $others = $services->reject(fn (Quote $quote): bool => $quote->is($current) || in_array($root($quote->getKey()), $ended, true));
        if ($current !== null && ! in_array($root($current->getKey()), $ended, true)) {
            $accounts[] = self::account('servicio', $root($current->getKey()), $current, $quotes->get($root($current->getKey()))?->emitido_at);
        }
        // Of the others, only what there already is: what was marked is still owed, and what came in stays there.
        $used = [...$charges->filter(fn (Charge $charge): bool => self::side($charge) === 'servicio')->pluck('quote_id'), ...$payments->where('concepto', 'servicio')->pluck('quote_id'), ...$deposits->pluck('quote_id')];
        $used = array_map($root, $used);
        foreach ($others->filter(fn (Quote $quote): bool => in_array($root($quote->getKey()), $used, true)) as $quote) {
            $accounts[] = ['aparte' => true] + self::account('servicio', $root($quote->getKey()), $quote, null);
        }
        foreach ($accepted->filter(fn (Quote $quote): bool => $quote->resultado['revision'] !== null) as $quote) {
            $accounts[] = self::account('revision', $root($quote->getKey()), $quote, $quotes->get($root($quote->getKey()))?->emitido_at);
        }

        $lines = [];
        $add = function (string $concept, string $role, int $root, array $sums, ?Quote $quote = null) use (&$lines, $quotes): void {
            $key = $concept.'|'.$role.'|'.$root;
            $quote ??= $quotes->get($root);
            $lines[$key] ??= ['concepto' => $concept, 'rol' => $role, 'raiz' => $root, 'quote_id' => $quote?->getKey(), 'referencia' => $quote?->referencia,
                'acordado' => 0, 'marcado' => 0, 'facturado' => 0, 'arras' => 0, 'debido' => 0, 'techo' => 0, 'neto' => 0, 'vuelve' => 0, 'en_arras' => null];
            foreach ($sums as $sum => $value) {
                $lines[$key][$sum] = $sum === 'en_arras' ? $value : $lines[$key][$sum] + $value;
            }
        };
        $total = fn (Collection $marks): int => (int) $marks->sum('base_cents') + (int) $marks->sum('iva_cents');
        $steps = $seen = $counted = [];
        foreach ($accounts as $account) {
            $marks = $charges->filter(fn (Charge $charge): bool => self::side($charge) === $account['concepto'] && $root($charge->quote_id) === $account['raiz']);
            $seen = [...$seen, ...$marks->modelKeys()];
            $counted = [...$counted, ...($account['aparte'] ? [] : $marks->modelKeys())];
            // Also who paid in a former version and no longer does: what was marked for them is given back.
            foreach (array_unique([...array_keys($account['roles']), ...$marks->pluck('rol')->all()]) as $role) {
                $mine = $marks->where('rol', $role);
                ['base' => $base, 'total' => $agreed] = $account['roles'][$role] ?? ['base' => 0, 'total' => 0];
                $marked = $total($mine);
                $add($account['concepto'], $role, $account['raiz'], $account['aparte'] ? ['acordado' => $marked, 'marcado' => $marked, 'debido' => $marked, 'techo' => max($marked, $agreed)] : [
                    'acordado' => $agreed, 'marcado' => $marked, 'debido' => $account['deposit'] === null ? min($marked, $agreed) : $agreed,
                    // With all of it marked, what the albaranes add up to may be asked for, even if it is a cent more.
                    'techo' => (int) $mine->sum('base_cents') === $base ? max($marked, $agreed) : $agreed,
                ], $account['quote']);
                $step = $account['aparte'] ? null : self::step($account, $role, $base, $mine);
                if ($step !== null) {
                    $steps[] = $step;
                }
            }
        }
        // Of a quote that is no longer accepted in any version, too.
        foreach ($charges->except($seen) as $charge) {
            $add(self::side($charge), $charge->rol, $root($charge->quote_id), array_fill_keys(['acordado', 'marcado', 'debido', 'techo'], $charge->base_cents + $charge->iva_cents));
        }
        foreach ($charges->filter(fn (Charge $charge): bool => $charge->albaran?->status === Albaran::INVOICED) as $charge) {
            $add(self::side($charge), $charge->rol, $root($charge->quote_id), ['facturado' => $charge->base_cents + $charge->iva_cents]);
        }

        $shared = false;
        foreach ($deposits as $deposit) {
            $quote = $quotes->get((int) ($deposit->cierre_quote_id ?? $deposit->quote_id));
            $roles = $quote === null ? [] : self::account('servicio', 0, $quote, null, $deposit->fijo_cents === null ? null : $deposit)['roles'];
            $shared = $shared || count($roles) > 1;
            $back = $deposit->awaits() === 'devuelto_el' ? (int) $deposit->devolucion_cents : 0;
            $kept = (int) $deposit->cobrado_cents - (int) $deposit->devolucion_cents + ($deposit->pendiente_cobrado_el === null ? 0 : (int) $deposit->pendiente_cents);
            $weights = $roles === [] ? ['vendedor' => 1] : array_map(fn (array $role): int => $role['total'], $roles);
            [$keeps, $backs] = [self::shares($kept, $weights), self::shares($back, $weights)];
            foreach (array_keys($weights) as $role) {
                $add('servicio', $role, $of($deposit), ['neto' => $keeps[$role], 'vuelve' => $backs[$role], 'arras' => $keeps[$role] + $backs[$role], ...($deposit->awaits() === null ? [] : ['en_arras' => $deposit->awaits()])]);
            }
        }
        $entries = [];
        foreach ($payments as $payment) {
            $add($payment->concepto, $payment->rol, $root($payment->quote_id), ['neto' => $payment->cents]);
            $entries[$payment->getKey()] = $payment->concepto.'|'.$payment->rol.'|'.$root($payment->quote_id);
        }

        $order = fn (array $line): array => [$line['concepto'] === 'revision', array_search($line['rol'], Calculator::ROLES, true), $line['raiz']];
        uasort($lines, fn (array $one, array $other): int => $order($one) <=> $order($other));
        $ready = array_map(function (array $sums): array {
            // What was given back from here comes off what the deposits still say is to be given back.
            $already = max(0, min(-$sums['neto'], $sums['vuelve']));
            [$net, $back] = [$sums['neto'] + $already, $sums['vuelve'] - $already];

            return [
                ...Arr::only($sums, ['concepto', 'rol', 'quote_id', 'referencia', 'acordado', 'marcado', 'facturado']), 'cobrado' => $net + $back, 'arras' => $sums['arras'],
                'pendiente' => max(0, $sums['debido'] - $net), 'devolver' => $back + max(0, $net - $sums['techo']),
                'cobrable' => max(0, $sums['techo'] - $net), 'devolvible' => max(0, $net), 'en_arras' => $sums['en_arras'],
            ];
        }, $lines);

        $say = fn (string $key, array $replace = []): string => (string) __('traspasos_cobros.avisos.'.$key, $replace);
        // Written down, or annulled, after the operation ended with its amounts.
        $moved = $deposits->contains(fn (Deposit $deposit): bool => $deposit->awaits() !== null && Deposits::moved($transfer, $quotes->filter(fn (Quote $quote): bool => $root($quote->getKey()) === $of($deposit))->modelKeys(), $lock) !== 0);
        // All of it goes back, but what had been marked by then is still there to be collected.
        $undone = $deposits->groupBy($of)->contains(fn (Collection $all, int $one): bool => $all->last()->desenlace === 'republicado' && $charges->contains(fn (Charge $charge): bool => $charge->concepto === 'servicio'
            && $root($charge->quote_id) === $one && $charge->alcanzado_el <= $all->last()->caida_el));

        return [
            'lineas' => $ready,
            'total' => array_combine(self::SUMS, array_map(fn (string $sum): int => array_sum(array_column($ready, $sum)), self::SUMS)),
            'pasos' => $steps,
            'avisos' => array_values(array_filter([
                array_any($ready, fn (array $line): bool => $line['cobrado'] < 0) ? $say('descuadre') : null,
                $moved ? $say('arras_y_apuntes') : null,
                $others->isEmpty() ? null : $say('otro_presupuesto', ['lista' => $others->pluck('referencia')->implode(', '), 'cuenta' => $current->referencia]),
                $charges->except($counted)->isEmpty() ? null : $say('encargo_anterior'),
                $undone ? $say('republicado_con_hitos') : null,
                // Written down again, that fee is owed all the same.
                $charges->contains(fn (Charge $charge): bool => $charge->concepto === 'fijo' && ! in_array($root($charge->quote_id), $ended, true)) ? $say('fijo_anulado') : null,
                $shared ? $say('arras_repartidas') : null,
            ])),
            'ultimos' => $charges->groupBy(fn (Charge $charge): string => implode('|', [self::side($charge), $root($charge->quote_id), $charge->rol]))->map(fn ($marks): int => $marks->last()->getKey())->values()->all(),
            'apuntes' => $entries,
            'desde' => $quotes->whereNotNull('emitido_at')->min('emitido_at')?->copy()->timezone('Europe/Madrid')->toDateString(),
            'marca' => sha1((string) json_encode([$ready, $charges->modelKeys(), $payments->modelKeys()])),
        ];
    }

    /**
     * What each side owes for a service or a review: that of the quote or, when that is how it ended, the fixed fee, which
     * the seller owes.
     *
     * @return Account
     */
    private static function account(string $concept, int $root, Quote $quote, ?Carbon $from, ?Deposit $deposit = null): array
    {
        $roles = [];
        foreach ($quote->payers as $payer) {
            $base = $concept === 'servicio' ? $payer->servicio_cents : $payer->revision_cents;
            if ($base > 0) {
                $payer->setRelation('quote', $quote);
                $roles[$payer->rol]['base'] = ($roles[$payer->rol]['base'] ?? 0) + $base;
                $roles[$payer->rol]['total'] = ($roles[$payer->rol]['total'] ?? 0) + ($concept === 'servicio' ? $payer->serviceTotal() : $base + $payer->reviewVat());
            }
        }
        if ($deposit !== null) {
            $roles = [isset($roles['vendedor']) ? 'vendedor' : array_key_first($roles) ?? 'vendedor' => ['base' => $deposit->fijo_cents, 'total' => $deposit->fixed()]];
        }

        return ['concepto' => $concept, 'raiz' => $root, 'quote' => $quote, 'deposit' => $deposit, 'desde' => (string) $from?->copy()->timezone('Europe/Madrid')->toDateString(), 'aparte' => false, 'roles' => $roles];
    }

    /**
     * What may be marked now in an account: the next milestone or, with all of them reached, what the fees have changed.
     * Negative when it is given back. Null when there is nothing.
     *
     * @param  Account  $account
     * @param  int  $agreed  before VAT
     * @param  Collection<int, Charge>  $marks  those of that side in the account
     * @return ?Step
     */
    private static function step(array $account, string $role, int $agreed, Collection $marks): ?array
    {
        ['quote' => $quote, 'deposit' => $deposit] = $account;
        $concept = $deposit === null ? $account['concepto'] : 'fijo';
        $name = fn (string $key): string => (string) trans('traspasos_cobros.hitos.'.$key, [], 'es');
        $milestones = $deposit === null ? $quote->resultado['hitos'][$concept] : [['nombre' => $name('fijo'), 'porcentaje' => '100']];
        $reached = (int) $marks->where('concepto', $concept)->max('orden');
        $marked = (int) $marks->sum('base_cents');
        $next = $agreed > 0 ? $milestones[$reached] ?? null : null;
        if ($next === null && $marked === $agreed) {
            return null;
        }
        $share = Rate::zero();
        foreach (array_slice($milestones, 0, $reached + 1) as $milestone) {
            $share = $share->plus(Rate::percent((string) $milestone['porcentaje']));
        }
        $base = ($next === null ? $agreed : Money::fromCents($agreed)->times($share)->cents) - $marked;
        $vat = Money::fromCents($base)->times(Rate::percent((string) $quote->resultado['iva_porcentaje']))->cents;
        $order = $next === null ? $reached : $reached + 1;

        return [
            'marca' => implode('|', [$concept, $role, $quote->getKey(), $deposit?->getKey(), $order, $base, $vat, $marks->last()?->getKey()]),
            'concepto' => $concept, 'rol' => $role, 'quote_id' => $quote->getKey(), 'deposit_id' => $deposit?->getKey(), 'orden' => $order,
            'hito' => mb_strimwidth($next === null ? $name('ajuste') : $next['nombre'], 0, 500, '…'), 'base' => $base, 'iva' => $vat,
            'desde' => max($account['desde'], (string) $marks->max('alcanzado_el')?->toDateString()), 'referencia' => $quote->referencia,
        ];
    }

    /**
     * Cents shared by weight; the last one takes what is left, so they always add up.
     *
     * @param  non-empty-array<string, int>  $weights
     * @return array<string, int>
     */
    private static function shares(int $cents, array $weights): array
    {
        $shares = [];
        foreach ($weights as $role => $weight) {
            $shares[$role] = $role === array_key_last($weights) ? $cents - array_sum($shares)
                : BigDecimal::of($cents)->multipliedBy($weight)->dividedBy(array_sum($weights), 0, RoundingMode::HalfUp)->toInt();
        }

        return $shares;
    }

    /** The fixed fee takes the place of those of the service. */
    private static function side(Charge $charge): string
    {
        return $charge->concepto === 'revision' ? 'revision' : 'servicio';
    }

    /** Its albarán, locked, unless it has been deleted. */
    private static function note(Charge $charge): ?Albaran
    {
        return $charge->albaran()->lockForUpdate()->first();
    }

    /** @return Summary to write on it: allowed, locked and as it is now */
    private static function open(Transfer $transfer, User $by): array
    {
        self::lock($transfer, $by);

        return self::books($transfer, true);
    }

    private static function lock(Transfer $transfer, User $by): void
    {
        if (! TransferAccess::allows($by, $transfer->team_id, TransferAccess::BILLING)) {
            throw new TransferException('sin_permiso');
        }
        Transfers::lock($transfer, $by);
    }

    /**
     * One that is not annulled, locked.
     *
     * @template T of Charge|Payment
     *
     * @param  T  $of
     * @return array{Transfer, T}
     */
    private static function row(Charge|Payment $of, User $by): array
    {
        $transfer = $of->transfer()->first() ?? throw new TransferException('sin_permiso');
        self::lock($transfer, $by);
        $row = $of->newQuery()->lockForUpdate()->findOrFail($of->getKey());

        return $row->anulado_at === null ? [$transfer, $row] : throw new TransferException('traspasos_arras.motivos.ya_anulado');
    }

    /** Whoever carries the transfer reads its history: that something of the review has been done, and nothing else. */
    private static function log(Transfer $transfer, User $by, string $que, Charge|Payment $of, int $cents, ?string $note): void
    {
        $review = $of->concepto === 'revision';
        $transfer->log($review ? $que.'_revision' : $que, $by, $review ? [] : ['total_cents' => $cents, 'nota' => $note]);
        $transfer->save();
    }

    /** A day that has already come and is not before the other one, as Y-m-d. */
    private static function day(string $date, ?string $from): string
    {
        if (! Carbon::hasFormat($date, 'Y-m-d') || Carbon::parse($date)->toDateString() !== $date) {
            throw new TransferException('traspasos_arras.motivos.fecha_no_valida');
        }
        if ($date > now('Europe/Madrid')->toDateString()) {
            throw new TransferException('traspasos_arras.motivos.fecha_futura');
        }

        return $date >= (string) $from ? $date : throw self::no('fecha_anterior', ['fecha' => Carbon::parse($from)->format('d/m/Y')]);
    }

    private static function reason(string $text): string
    {
        return Calculator::text($text, 1000) ?? throw new TransferException('falta_motivo');
    }

    /** @param  array<string, string>  $replace */
    private static function no(string $reason, array $replace = []): TransferException
    {
        return new TransferException('traspasos_cobros.motivos.'.$reason, $replace);
    }
}
