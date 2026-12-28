<?php

declare(strict_types=1);

namespace App\Transfers;

use App\Models\User;
use App\Transfers\Fees\Calculator;
use App\Transfers\Models\Payer;
use App\Transfers\Models\Quote;
use App\Transfers\Models\Tariff;
use App\Transfers\Models\Transfer;
use App\Transfers\Models\TransferSignature;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Liberu\RealEstate\Parties\Models\Party;

/**
 * The life of a quote: a simulation that is worked on, issued with its price frozen, accepted by each one who pays, and
 * replaced by another one when something changes. Every step checks the company and the permission by itself, with the
 * quote's row locked, and leaves a line in its history. The price is always calculated here: amounts sent by a screen
 * other than those of `entrada` are ignored.
 */
final class Quotes
{
    private const CLIENT = ['nombre', 'nif', 'direccion', 'municipio', 'email', 'telefono', 'representante', 'representante_nif', 'facultades'];

    private const BUSINESS = ['nombre', 'actividad', 'titular', 'direccion', 'municipio', 'provincia', 'local', 'bienes', 'condiciones', 'fecha_limite'];

    /**
     * What it would cost, for that person or whoever is using the panel. It writes nothing.
     *
     * @param  array<string, mixed>  $entrada
     * @return array<string, mixed>
     *
     * @throws TransferException
     */
    public static function preview(int $teamId, array $entrada, ?Quote $quote = null, ?User $by = null): array
    {
        self::allow($teamId, $by ?? auth()->user());
        self::ofTeam($quote, $teamId);

        return Calculator::calculate(self::tariff($teamId, $quote)->valores, self::charged($entrada, $quote));
    }

    /**
     * Creates or changes a simulation. Of $datos, the title, the business and each client may be left out: they stay as they were.
     * The transfer it is for is only said when creating it; afterwards, attach(). It is of whoever carries that transfer, even
     * when somebody else creates it, or they would not see it.
     *
     * @param  array{titulo?: ?string, entrada: array<string, mixed>, negocio?: ?array<string, mixed>, clientes?: ?array<string, array<string, mixed>>, transfer_id?: ?int}  $datos
     *
     * @throws TransferException
     */
    public static function save(int $teamId, User $by, array $datos, ?Quote $quote = null): Quote
    {
        return DB::transaction(function () use ($teamId, $by, $datos, $quote): Quote {
            if ($quote === null) {
                self::allow($teamId, $by);
                $transfer = isset($datos['transfer_id']) ? Transfer::query()->find(self::transferOf($teamId, $by, $datos['transfer_id'])) : null;
                $quote = (new Quote())->forceFill(['team_id' => $teamId, 'user_id' => $transfer->user_id ?? $by->getKey(), 'transfer_id' => $transfer?->getKey()]);
            } else {
                self::ofTeam($quote, $teamId);
                self::lockEditable($quote, $by);
            }
            $new = ! $quote->exists;
            [$before, $named] = $new ? [null, []] : [self::parties($quote), self::named($quote)];

            $entrada = self::charged(self::listOf($datos['entrada'] ?? null), $quote);
            $tariff = self::tariff($teamId, $quote);
            $result = Calculator::calculate($tariff->valores, $entrada);
            $changed = ! $new && ($quote->resultado === null || (int) $quote->tariff_id !== (int) $tariff->getKey() || Calculator::clean($quote->entrada) !== $entrada);
            $clients = self::clients($quote, $result['pagadores'], self::listOf($datos['clientes'] ?? []));

            $quote->forceFill(['entrada' => $entrada, 'resultado' => $result, 'tariff_id' => $tariff->getKey(), 'total_cents' => $result['total']]);
            if (array_key_exists('titulo', $datos)) {
                $quote->titulo = Calculator::text($datos['titulo'], 160);
            }
            if (array_key_exists('negocio', $datos)) {
                $quote->negocio = self::business(self::listOf($datos['negocio'] ?? []));
            }
            $quote->log($new ? 'creado' : 'guardado', $by, ['total_cents' => $result['total']]);
            self::write($quote, $result['pagadores'], $clients);

            // What was approved was that price for those people, not this one or for others. A name that was missing may be filled in.
            if ($quote->aprobacion !== null && ($changed || array_diff_assoc($named, self::named($quote)) !== [])) {
                $quote->aprobacion = null;
                $quote->log('aprobacion_anulada', $by);
            }
            if ($quote->conflicto !== null && self::parties($quote) !== $before) {
                $quote->conflicto = null;
                $quote->log('conflicto_anulado', $by);
            }
            $quote->save();

            return $quote->refresh();
        });
    }

    /**
     * Links it to the file of its business, with the versions it comes from and those that came out of it, or the one that
     * counts could be left outside. Its price has nothing to do with it, so in any state. It is then of whoever carries the transfer.
     */
    public static function attach(Quote $quote, Transfer $transfer, User $by): Quote
    {
        return DB::transaction(function () use ($quote, $transfer, $by): Quote {
            self::lock($quote, $by);
            if ($quote->transfer_id !== null) {
                throw new TransferException('ya_vinculado');
            }
            $transfer = Transfer::query()->findOrFail(self::transferOf((int) $quote->team_id, $by, $transfer->getKey()));
            foreach (Quote::query()->whereKey(self::chain($quote))->whereNull('transfer_id')->lockForUpdate()->get() as $one) {
                $one = $one->is($quote) ? $quote : $one;
                $one->forceFill(['transfer_id' => $transfer->getKey(), 'user_id' => $transfer->user_id ?? $one->user_id]);
                $one->log('vinculado', $by, ['desde' => $transfer->referencia]);
                $one->save();
                TransferSignature::query()->where('quote_id', $one->getKey())->update(['transfer_id' => $transfer->getKey()]);
            }

            return $quote;
        });
    }

    /** @return list<int> the versions of one quote, itself included: a quote only replaces older ones, so this ends */
    private static function chain(Quote $quote): array
    {
        $first = $quote;
        while ($first->replaces !== null) {
            $first = $first->replaces;
        }
        for ($all = $level = [$first->getKey()]; $level !== []; $all = [...$all, ...$level]) {
            $level = Quote::query()->whereIn('replaces_id', $level)->pluck('id')->all();
        }

        return $all;
    }

    /** Another scenario with the same data, at today's fees and with one payer, whoever paid the other. In a transfer, it is of whoever carries it. */
    public static function duplicate(Quote $quote, User $by): Quote
    {
        return DB::transaction(function () use ($quote, $by): Quote {
            self::lock($quote, $by);

            return self::copy($quote, $by, 'duplicado', [
                'user_id' => $quote->transfer->user_id ?? $by->getKey(),
                'titulo' => mb_strimwidth((string) __('traspasos_motivos.copia_de', ['nombre' => $quote->titulo ?? $quote->referencia]), 0, 160, '…'),
            ]);
        });
    }

    /** A simulation that will replace it once issued (or once accepted, when this one already is: then with its own fees). */
    public static function revise(Quote $quote, User $by, string $motivo): Quote
    {
        return DB::transaction(function () use ($quote, $by, $motivo): Quote {
            self::lock($quote, $by);
            self::ensureState($quote, ['emitido', 'aceptado', 'rechazado'], evenExpired: true);

            return self::copy($quote, $by, 'revisado', ['user_id' => $quote->user_id, 'titulo' => $quote->titulo, 'replaces_id' => $quote->getKey(), 'motivo_cambio' => self::reason($motivo)]);
        });
    }

    /**
     * The same price shared in another way: a new quote, already issued, that each one who pays has to accept. Nobody takes
     * on what another had without accepting it, and until then an accepted quote is still the one that counts.
     *
     * @param  array<string, mixed>  $reparto
     * @param  array<string, array<string, mixed>>  $clientes
     */
    public static function resplit(Quote $quote, User $by, array $reparto, array $clientes, string $motivo): Quote
    {
        return DB::transaction(function () use ($quote, $by, $reparto, $clientes, $motivo): Quote {
            self::lock($quote, $by);
            self::ensureState($quote, ['emitido', 'aceptado']);
            if ($quote->resultado['servicio'] !== null && ! $quote->shared()) {
                throw new TransferException('no_se_reparte');
            }
            $motivo = self::reason($motivo);
            $result = Calculator::redistribute($quote->resultado, $reparto);
            $entrada = [...$quote->entrada, 'reparto' => $reparto];
            if ($result['revision'] !== null) {
                $entrada['revision'] = [...$entrada['revision'], 'contrata' => $result['revision']['contrata']];
            }

            $new = (new Quote())->forceFill([
                ...$quote->only(['team_id', 'transfer_id', 'user_id', 'titulo', 'negocio', 'tariff_id', 'total_cents', 'conflicto', 'aprobacion']),
                'entrada' => Calculator::clean($entrada), 'resultado' => $result, 'replaces_id' => $quote->getKey(), 'motivo_cambio' => $motivo,
            ]);
            $new->log('reparto', $by, ['desde' => $quote->referencia, 'motivo' => $motivo]);
            self::write($new, $result['pagadores'], self::clients($quote, $result['pagadores'], $clientes));
            self::publish($new, $by);
            self::ensureSameReview($quote, $new);

            return $new->refresh();
        });
    }

    /** Asks whoever may authorize them for the discounts and prices set by hand it has. */
    public static function requestApproval(Quote $quote, User $by, ?string $nota = null): Quote
    {
        return DB::transaction(function () use ($quote, $by, $nota): Quote {
            self::lockEditable($quote, $by);
            if (($quote->resultado['permisos'] ?? []) === []) {
                throw new TransferException('sin_aprobacion_necesaria');
            }
            if (in_array($quote->aprobacion['estado'] ?? null, ['pendiente', 'aprobada'], true)) {
                throw new TransferException('aprobacion_ya_pedida');
            }
            $quote->aprobacion = ['estado' => 'pendiente', 'pedida_por' => $by->getKey(), 'pedida_at' => now()->toIso8601String(), 'nota' => Calculator::text($nota, 1000),
                'resuelta_por' => null, 'resuelta_at' => null, 'respuesta' => null];
            $quote->log('aprobacion_pedida', $by, ['nota' => $quote->aprobacion['nota']]);
            $quote->save();

            return $quote;
        });
    }

    /** Answered by somebody who holds every permission it needs. */
    public static function resolveApproval(Quote $quote, User $by, bool $si, ?string $nota = null): Quote
    {
        return DB::transaction(function () use ($quote, $by, $si, $nota): Quote {
            self::lockEditable($quote, $by);
            if (($quote->aprobacion['estado'] ?? null) !== 'pendiente') {
                throw new TransferException('aprobacion_no_pendiente');
            }
            if (! self::authorizes($quote, $by)) {
                throw new TransferException('sin_permiso');
            }
            $quote->aprobacion = [...$quote->aprobacion, 'estado' => $si ? 'aprobada' : 'rechazada', 'resuelta_por' => $by->getKey(), 'resuelta_at' => now()->toIso8601String(),
                'respuesta' => Calculator::text($nota, 1000)];
            $quote->log($si ? 'aprobacion_aprobada' : 'aprobacion_rechazada', $by, ['nota' => $quote->aprobacion['respuesta']]);
            $quote->save();

            return $quote;
        });
    }

    /** Whether reviewing the business for one side is compatible with working on its transfer. */
    public static function checkConflict(Quote $quote, User $by, bool $sinConflicto, string $nota): Quote
    {
        return DB::transaction(function () use ($quote, $by, $sinConflicto, $nota): Quote {
            self::lockEditable($quote, $by);

            return self::noteConflict($quote, $by, $sinConflicto, $nota);
        });
    }

    /** The same with the quote already locked by whoever calls, in any state: App\Transfers\Reviews asks for it when a review is opened. */
    public static function noteConflict(Quote $quote, User $by, bool $sinConflicto, string $nota): Quote
    {
        $nota = self::reason($nota, 'falta_nota');
        $quote->conflicto = ['sin_conflicto' => $sinConflicto, 'nota' => $nota, 'user_id' => $by->getKey(), 'nombre' => $by->name, 'at' => now()->toIso8601String()];
        $quote->log('conflicto', $by, ['sin_conflicto' => $sinConflicto, 'nota' => $nota]);
        $quote->save();

        return $quote;
    }

    /** Whether we would be reviewing a business whose transfer we work on: both in this quote, or the other one in another quote on offer for the same transfer. */
    public static function bothServices(Quote $quote): bool
    {
        $has = fn (Quote $one, string $what): bool => ($one->resultado[$what] ?? null) !== null;
        [$service, $review] = [$has($quote, 'servicio'), $has($quote, 'revision')];
        if ($quote->transfer_id === null || $service === $review) {
            return $service && $review;
        }

        // A review already checked does not have to be checked again because of the service.
        return Quote::query()->where('transfer_id', $quote->transfer_id)->whereKeyNot($quote->getKey())->whereIn('estado', ['emitido', 'aceptado'])->get()
            ->contains(fn (Quote $one): bool => $review ? $has($one, 'servicio') : $has($one, 'revision') && ($one->conflicto['sin_conflicto'] ?? null) !== true);
    }

    /** Nobody has said yet, or not that there is none, about that conflict of interest. */
    public static function lacksConflictCheck(Quote $quote): bool
    {
        return ($quote->conflicto['sin_conflicto'] ?? null) !== true && self::bothServices($quote);
    }

    /** From here on its price does not change. */
    public static function issue(Quote $quote, User $by): Quote
    {
        return DB::transaction(function () use ($quote, $by): Quote {
            self::lockEditable($quote, $by);
            if ($quote->resultado === null) {
                throw new TransferException('sin_calcular');
            }
            if ($quote->shared() && ! self::mayShare($quote)) {
                throw new TransferException('reparto_antiguo');
            }
            // The fees moved after it was saved: saving it again shows the new price before anybody offers it.
            if ((int) $quote->tariff_id !== (int) self::tariff((int) $quote->team_id, $quote)->getKey()) {
                throw new TransferException('tarifa_cambiada');
            }
            if (! self::authorizes($quote, $by) && ($quote->aprobacion['estado'] ?? null) !== 'aprobada') {
                throw new TransferException('falta_aprobacion');
            }
            if (self::lacksConflictCheck($quote)) {
                throw new TransferException(isset($quote->conflicto['sin_conflicto']) ? 'hay_conflicto' : 'falta_conflicto');
            }
            self::publish($quote, $by);

            return $quote;
        });
    }

    /** One of those who pay says yes. With everybody's yes it is accepted; without it, nothing changes, the price least of all. */
    public static function accept(Payer $payer, User $by, ?string $nota = null): Quote
    {
        return DB::transaction(function () use ($payer, $by, $nota): Quote {
            $quote = Quote::query()->find($payer->quote_id) ?? throw new TransferException('sin_permiso');
            self::lock($quote, $by);
            self::ensureState($quote, ['emitido']);

            return self::says($quote, $payer, $by, Calculator::text($nota, 1000));
        });
    }

    /**
     * The same when everybody has signed all the papers of that payer. Nobody is asked who they are, because nobody decides
     * anything here: it only happens if the signatures kept say so, and on a quote that was still in force when the last one
     * was made, however late the news of it comes.
     *
     * @return bool whether it has accepted now; false while something is not signed, or when they had already accepted
     *
     * @throws TransferException when all is signed and the quote can no longer be accepted
     */
    public static function acceptSigned(Payer $payer): bool
    {
        return DB::transaction(function () use ($payer): bool {
            $quote = Quote::query()->lockForUpdate()->find($payer->quote_id);
            if ($quote === null || Payer::query()->whereKey($payer->getKey())->whereNull('aceptado_at')->doesntExist()) {
                return false;
            }
            self::ensureState($quote, ['emitido'], evenExpired: true);
            $signed = Signatures::signedAt($quote, $payer);
            if ($signed === null) {
                return false;
            }
            if ($quote->valido_hasta !== null && $signed->copy()->timezone('Europe/Madrid')->toDateString() > $quote->valido_hasta->toDateString()) {
                throw new TransferException('caducado');
            }
            self::says($quote, $payer, null, (string) trans('traspasos_firma.por_firma', [], 'es'));

            return true;
        });
    }

    /** One of those who pay says yes to a quote that is locked and may be accepted. */
    private static function says(Quote $quote, Payer $payer, ?User $by, ?string $nota): Quote
    {
        $payers = Payer::query()->where('quote_id', $quote->getKey())->orderBy('orden')->lockForUpdate()->get();
        $row = $payers->find($payer->getKey()) ?? throw new TransferException('sin_permiso');
        if ($row->total_cents <= 0) {
            throw new TransferException('no_paga');
        }
        if ($row->aceptado_at !== null) {
            throw new TransferException('ya_aceptado');
        }
        $former = self::acceptedBefore($quote, lock: true);
        if ($former?->estado === 'sustituido') {
            throw new TransferException('ya_sustituido');
        }

        $row->forceFill(['aceptado_at' => now(), 'aceptado_por' => $by?->getKey(), 'aceptacion_nota' => $nota])->save();
        $payer->setRawAttributes($row->getAttributes(), true);
        $quote->log('aceptado_pagador', $by, ['clave' => $row->clave, 'rol' => $row->rol, 'nota' => $row->aceptacion_nota]);
        if ($payers->every(fn (Payer $one): bool => $one->total_cents <= 0 || $one->aceptado_at !== null)) {
            $quote->forceFill(['estado' => 'aceptado', 'aceptado_at' => now()]);
            $quote->log('aceptado', $by);
            if ($former !== null) {
                self::supersede($former, $quote, $by);
            }
        }
        $quote->save();

        return $quote;
    }

    public static function reject(Quote $quote, User $by, string $motivo): Quote
    {
        return DB::transaction(function () use ($quote, $by, $motivo): Quote {
            self::lock($quote, $by);
            if ($quote->estado !== 'emitido') {
                throw new TransferException('no_emitido');
            }
            $motivo = self::reason($motivo);
            $quote->estado = 'rechazado';
            $quote->log('rechazado', $by, ['motivo' => $motivo]);
            $quote->save();
            DB::afterCommit(fn () => Signatures::withdraw($quote));

            return $quote;
        });
    }

    private static function allow(int $teamId, ?object $user): void
    {
        if (! TransferAccess::allows($user, $teamId, TransferAccess::CALCULATE)) {
            throw new TransferException('sin_permiso');
        }
    }

    private static function ofTeam(?Quote $quote, int $teamId): void
    {
        if ($quote !== null && (int) $quote->team_id !== $teamId) {
            throw new TransferException('sin_permiso');
        }
    }

    /** The number of a transfer that person may see in that company. */
    private static function transferOf(int $teamId, User $by, mixed $id): int
    {
        return TransferAccess::limit(Transfer::query(), $by, $teamId)->whereKey($id)->value('id') ?? throw new TransferException('sin_permiso');
    }

    /** Its row, locked and as it is now, if that person may touch it: theirs or, with the permission, anybody's. */
    private static function lock(Quote $quote, User $by): void
    {
        self::allow((int) $quote->team_id, $by);
        $row = TransferAccess::limit(Quote::query(), $by, $quote->team_id)->whereKey($quote->getKey())->lockForUpdate()->first();
        if ($row === null) {
            throw new TransferException('sin_permiso');
        }
        if ($quote->read !== null && $quote->read !== $row->changes()) {
            throw new TransferException('ha_cambiado');
        }
        $quote->setRawAttributes($row->getAttributes(), true)->unsetRelations();
    }

    private static function lockEditable(Quote $quote, User $by): void
    {
        self::lock($quote, $by);
        if (! $quote->editable()) {
            throw new TransferException('presupuesto_bloqueado');
        }
    }

    /** @param  list<string>  $states */
    private static function ensureState(Quote $quote, array $states, bool $evenExpired = false): void
    {
        if ($quote->estado === 'sustituido') {
            throw new TransferException('ya_sustituido');
        }
        if (! in_array($quote->estado, $states, true)) {
            throw new TransferException('no_emitido');
        }
        if ($quote->expired() && ! $evenExpired) {
            throw new TransferException('caducado');
        }
    }

    /** It replaces one that was already shared out: the only ones that may still be. */
    public static function mayShare(?Quote $quote): bool
    {
        return $quote?->replaces?->shared() === true;
    }

    /**
     * What was asked for, clean and charged to whom it may be: the seller pays all of A and one side, the seller unless
     * it is said, all of B. Another way of sharing it is put right and not refused: the screens show who pays before
     * saving, and a simulation from before could not be saved again. The version of a quote that was shared keeps its shares.
     *
     * @param  array<string, mixed>  $entrada
     * @return array<string, mixed>
     */
    private static function charged(array $entrada, ?Quote $quote): array
    {
        if (self::mayShare($quote)) {
            return Calculator::clean([...$entrada, 'reparto' => $entrada['reparto'] ?? $quote->entrada['reparto'] ?? null]);
        }
        $entrada = Calculator::clean($entrada);
        $split = $entrada['reparto'];
        $entrada['reparto'] = ['tipo' => $entrada['modalidad'] === 'B' && $split['tipo'] === 'comprador' ? 'comprador' : 'vendedor', 'pagadores' => []];
        if ($entrada['revision'] !== null) {
            $entrada['revision']['contrata'] = array_column($split['pagadores'], 'rol', 'clave')[$entrada['revision']['contrata']] ?? $entrada['revision']['contrata'];
        }

        return $entrada;
    }

    /** The fees it goes by: those of the accepted quote it changes or, otherwise, the ones in force. */
    private static function tariff(int $teamId, ?Quote $quote): Tariff
    {
        return ($quote === null ? null : self::acceptedBefore($quote)?->tariff) ?? Tariff::current($teamId) ?? throw new TransferException('sin_tarifa');
    }

    /** The nearest quote behind this one that was accepted. A quote only replaces older ones, so this ends. */
    public static function acceptedBefore(Quote $quote, bool $lock = false): ?Quote
    {
        $id = $quote->replaces_id;
        while ($id !== null) {
            $former = Quote::query()->when($lock, fn ($query) => $query->lockForUpdate())->find($id);
            if ($former === null || $former->aceptado_at !== null) {
                return $former;
            }
            $id = $former->replaces_id;
        }

        return null;
    }

    /**
     * A new simulation with what another one had. When it no longer adds up with its fees (a level that is gone, amounts
     * that made up another price) it is left without a price, to be put right.
     *
     * @param  array<string, mixed>  $fields
     */
    private static function copy(Quote $from, User $by, string $event, array $fields): Quote
    {
        $copy = (new Quote())->forceFill([...$from->only(['team_id', 'transfer_id', 'entrada', 'negocio']), ...$fields]);
        $copy->entrada = self::charged($from->entrada, $copy);
        // No longer shared, whoever pays is the first there was on that side.
        $clients = $copy->entrada['reparto'] == ($from->entrada['reparto'] ?? $copy->entrada['reparto']) ? []
            : $from->payers->reverse()->mapWithKeys(fn (Payer $payer): array => [$payer->rol => ['party_id' => $payer->party_id, ...($payer->cliente ?? [])]])->all();
        try {
            $tariff = self::tariff((int) $from->team_id, $copy);
            $result = Calculator::calculate($tariff->valores, $copy->entrada);
            $copy->forceFill(['resultado' => $result, 'tariff_id' => $tariff->getKey(), 'total_cents' => $result['total']]);
            $payers = $result['pagadores'];
        } catch (TransferException) {
            $payers = $from->payers->map(fn (Payer $payer): array => ['clave' => $payer->clave, 'rol' => $payer->rol, 'porcentaje' => null, 'servicio' => 0, 'revision' => 0, 'base' => 0, 'iva' => 0, 'total' => 0])->all();
        }
        $copy->log($event, $by, ['desde' => $from->referencia, 'motivo' => $copy->motivo_cambio]);
        self::write($copy, $payers, self::clients($from, $payers, $clients));

        return $copy->refresh();
    }

    /**
     * Saves a simulation and leaves its payers as they are in $payers.
     *
     * @param  list<array<string, mixed>>  $payers  as App\Transfers\Fees\Calculator gives them
     * @param  array<string, array{party_id: ?int, cliente: ?array<string, ?string>}>  $clients
     */
    private static function write(Quote $quote, array $payers, array $clients): void
    {
        $quote->save();
        Payer::query()->where('quote_id', $quote->getKey())->whereNotIn('clave', array_column($payers, 'clave'))->delete();
        foreach ($payers as $order => $payer) {
            Payer::query()->updateOrCreate(['quote_id' => $quote->getKey(), 'clave' => $payer['clave']], [
                'rol' => $payer['rol'], 'orden' => $order, 'porcentaje' => $payer['porcentaje'], 'servicio_cents' => $payer['servicio'], 'revision_cents' => $payer['revision'],
                'base_cents' => $payer['base'], 'iva_cents' => $payer['iva'], 'total_cents' => $payer['total'],
                ...($clients[$payer['clave']] ?? ['party_id' => null, 'cliente' => null]),
            ]);
        }
        $quote->unsetRelation('payers');
    }

    /** Offers it, frozen and with its last day, once nothing is missing. An offer it replaces is withdrawn. */
    private static function publish(Quote $quote, User $by): void
    {
        $former = $quote->replaces_id === null ? null : Quote::query()->lockForUpdate()->find($quote->replaces_id);
        if ($former?->estado === 'sustituido' || self::acceptedBefore($quote, lock: true)?->estado === 'sustituido') {
            throw new TransferException('ya_sustituido');
        }
        // Nothing withdraws a rejected one, so two quotes made from it could both end up accepted.
        if ($former?->estado === 'rechazado' && $former->replacements()->whereKeyNot($quote->getKey())->whereIn('estado', ['emitido', 'aceptado', 'sustituido'])->exists()) {
            throw new TransferException('ya_sustituido');
        }
        if ($quote->total_cents <= 0) {
            throw new TransferException('sin_importe');
        }
        $missing = blank($quote->negocio['nombre'] ?? null) ? [(string) __('traspasos_motivos.falta.negocio')] : [];
        foreach ($quote->payers as $payer) {
            if ($payer->total_cents > 0 && blank($payer->cliente['nombre'] ?? null)) {
                $missing[] = (string) __('traspasos_motivos.falta.'.$payer->rol, ['n' => $payer->orden + 1]);
            }
        }
        if ($missing !== []) {
            throw new TransferException('faltan_datos', ['lista' => implode(', ', $missing)]);
        }

        $until = now('Europe/Madrid')->addDays((int) $quote->resultado['vigencia_dias'])->toDateString();
        $quote->forceFill(['estado' => 'emitido', 'emitido_at' => now(), 'valido_hasta' => $until]);
        $quote->log('emitido', $by, ['total_cents' => $quote->total_cents, 'valido_hasta' => $until]);
        $quote->save();
        if ($former?->estado === 'emitido') {
            self::supersede($former, $quote, $by);
        }
    }

    private static function supersede(Quote $former, Quote $new, ?User $by): void
    {
        $former->estado = 'sustituido';
        $former->log('sustituido', $by, ['por' => $new->referencia]);
        $former->save();
        DB::afterCommit(fn () => Signatures::withdraw($former));
    }

    /** Holds every permission its price needs; with none needed, anybody does. */
    private static function authorizes(Quote $quote, User $by): bool
    {
        return array_all($quote->resultado['permisos'] ?? [], fn (string $permission): bool => TransferAccess::allows($by, $quote->team_id, $permission));
    }

    /**
     * With an independent review, sharing the service again may neither pass the review on to another person nor bring in
     * somebody whose conflict of interest was never looked at. That is a revision.
     */
    private static function ensureSameReview(Quote $from, Quote $to): void
    {
        if ($to->resultado['revision'] === null) {
            return;
        }
        $names = fn (Quote $quote, Closure $of): array => $quote->payers->filter($of)->map(fn (Payer $payer): string => mb_strtolower((string) ($payer->cliente['nombre'] ?? '')))->values()->all();
        $orders = fn (Payer $payer): bool => $payer->revision_cents > 0;
        if ($names($from, $orders) !== $names($to, $orders) || array_diff($names($to, fn (Payer $payer): bool => $payer->total_cents > 0), $names($from, fn (): bool => true)) !== []) {
            throw new TransferException('revision_cambia');
        }
    }

    /**
     * What a check of conflicts looked at: the services and who is on each side.
     *
     * @return list<mixed>
     */
    private static function parties(Quote $quote): array
    {
        return [$quote->entrada['modalidad'] ?? null, $quote->entrada['revision']['contrata'] ?? null,
            ...$quote->payers->map(fn (Payer $payer): array => [$payer->clave, $payer->rol, $payer->party_id, $payer->cliente['nombre'] ?? null])->all()];
    }

    /** @return array<string, string> the business and each payer that have a name, by whose it is */
    private static function named(Quote $quote): array
    {
        return array_filter(['negocio' => $quote->negocio['nombre'] ?? null, ...$quote->payers->mapWithKeys(fn (Payer $payer): array => ['pagador:'.$payer->clave => $payer->cliente['nombre'] ?? null])->all()], filled(...));
    }

    /**
     * Who is behind each payer: as given or, when nothing is said, as it was for the same payer on the same side.
     *
     * @param  list<array<string, mixed>>  $payers
     * @param  array<string, mixed>  $given
     * @return array<string, array{party_id: ?int, cliente: ?array<string, ?string>}>
     */
    private static function clients(Quote $quote, array $payers, array $given): array
    {
        $clients = [];
        foreach ($payers as $payer) {
            $key = $payer['clave'];
            $before = $quote->exists ? $quote->payers->first(fn (Payer $one): bool => $one->clave === $key && $one->rol === $payer['rol']) : null;
            if (! array_key_exists($key, $given)) {
                $clients[$key] = ['party_id' => $before?->party_id, 'cliente' => $before?->cliente];

                continue;
            }
            $client = self::listOf($given[$key]);
            $party = $client['party_id'] ?? null;
            if (blank($party)) {
                $party = null;
            } elseif (! (is_int($party) || (is_string($party) && ctype_digit($party))) || ! Party::query()->where('team_id', $quote->team_id)->whereKey((int) $party)->exists()) {
                throw new TransferException('cliente_no_valido');
            }
            $clients[$key] = ['party_id' => $party === null ? null : (int) $party, 'cliente' => self::texts($client, self::CLIENT)];
        }

        return $clients;
    }

    /**
     * @param  array<string, mixed>  $business
     * @return ?array<string, ?string>
     */
    private static function business(array $business): ?array
    {
        $texts = self::texts($business, self::BUSINESS);
        if (isset($texts['fecha_limite']) && ! Carbon::hasFormat($texts['fecha_limite'], 'Y-m-d')) {
            throw new TransferException('fecha_no_valida');
        }

        return $texts;
    }

    /**
     * Those keys and no others, or null when all of them are empty.
     *
     * @param  array<string, mixed>  $values
     * @param  list<string>  $keys
     * @return ?array<string, ?string>
     */
    private static function texts(array $values, array $keys): ?array
    {
        $texts = [];
        foreach ($keys as $key) {
            $texts[$key] = Calculator::text($values[$key] ?? null, 2000);
        }

        return array_filter($texts, fn (?string $text): bool => $text !== null) === [] ? null : $texts;
    }

    /** @return array<string, mixed> */
    private static function listOf(mixed $value): array
    {
        return is_array($value) ? $value : throw new TransferException('datos_no_validos');
    }

    private static function reason(string $text, string $missing = 'falta_motivo'): string
    {
        return Calculator::text($text, 1000) ?? throw new TransferException($missing);
    }
}
