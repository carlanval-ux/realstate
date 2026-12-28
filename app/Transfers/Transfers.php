<?php

declare(strict_types=1);

namespace App\Transfers;

use App\Models\User;
use App\Owners\Responsible;
use App\Transfers\Fees\Calculator;
use App\Transfers\Fees\TariffRules;
use App\Transfers\Models\Person;
use App\Transfers\Models\Quote;
use App\Transfers\Models\Transfer;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Liberu\RealEstate\Properties\Models\Property;

/**
 * The only way to write the file of a transfer. Every step checks the company and the permission by itself, with the row
 * locked, and leaves a line in its history. What somebody may not see they cannot change, and it stays as it was.
 */
final class Transfers
{
    /** Its plain texts => how long they may be. */
    private const TEXTS = ['nombre' => 200, 'razon_social' => 200, 'nif' => 20, 'actividad' => 200, 'cnae' => 20, 'direccion' => 300, 'municipio' => 120, 'municipio_ine' => 5, 'provincia' => 120, 'notas' => 5000];

    /**
     * Creates or changes the file. Of $datos only what is given changes, also inside each group (precios, local, economia,
     * laboral). «economia» and «laboral» are left alone without FINANCE, and «user_id» without ADJUST.
     *
     * @param  array<string, mixed>  $datos  the attributes of Transfer; amounts as decimal strings and those of economia as {valor, grado}
     *
     * @throws TransferException
     */
    public static function save(int $teamId, User $by, array $datos, ?Transfer $transfer = null): Transfer
    {
        return DB::transaction(function () use ($teamId, $by, $datos, $transfer): Transfer {
            if ($transfer === null) {
                if (! TransferAccess::allows($by, $teamId, TransferAccess::CALCULATE)) {
                    throw new TransferException('sin_permiso');
                }
                $transfer = (new Transfer())->forceFill(['team_id' => $teamId, 'user_id' => $by->getKey()]);
            } else {
                if ((int) $transfer->team_id !== $teamId) {
                    throw new TransferException('sin_permiso');
                }
                self::lock($transfer, $by);
            }

            $new = ! $transfer->exists;
            $before = $transfer->only(['estado', 'user_id', 'precios']);
            $changes = self::changes($transfer, $by, $datos);
            $transfer->forceFill($changes);
            if (blank($transfer->getAttribute('nombre'))) {
                throw new TransferException('ficha_sin_nombre');
            }
            if ($new) {
                $transfer->log('creado', $by);
            } elseif ($changes !== []) {
                $transfer->log('guardado', $by, ['cambios' => array_keys($changes), 'antes' => Arr::only($before, array_keys($changes)), ...Arr::only($changes, 'estado')]);
            }
            $transfer->save();
            // Its quotes go with it, or whoever carries it now would not see them.
            if (! $new && isset($changes['user_id'])) {
                $transfer->quotes()->where('user_id', $before['user_id'])->update(['user_id' => $changes['user_id']]);
            }

            return $transfer;
        });
    }

    /** The file of the business of a quote, with what the quote already knows, and the quote linked to it. */
    public static function fromQuote(Quote $quote, User $by): Transfer
    {
        return DB::transaction(function () use ($quote, $by): Transfer {
            $business = $quote->negocio ?? [];
            $transfer = self::save((int) $quote->team_id, $by, [
                ...Arr::only($business, ['actividad', 'direccion', 'municipio', 'provincia']),
                'nombre' => $business['nombre'] ?? $quote->titulo ?? $quote->referencia, 'razon_social' => $business['titular'] ?? null,
                'precios' => [Transfer::ORIGINS[$quote->entrada['origen_precio'] ?? 'inicial'] => $quote->entrada['precio'] ?? null],
                'local' => ['tenencia' => ['cesion' => 'alquiler', 'nuevo' => 'alquiler', 'propiedad' => 'propiedad'][$business['local'] ?? ''] ?? null],
            ]);
            // Of whoever carries the quote, even when somebody else creates it.
            $transfer->forceFill(['user_id' => $quote->user_id ?? $by->getKey()])->save();
            foreach ($quote->payers->whereNotNull('party_id') as $payer) {
                Person::query()->firstOrCreate(['transfer_id' => $transfer->getKey(), 'party_id' => $payer->party_id, 'rol' => $payer->rol]);
            }
            Quotes::attach($quote, $transfer, $by);

            return $transfer;
        });
    }

    /**
     * Its row, locked and as it is now, if that person may touch it. For whatever changes the file or adds a line to its
     * history, inside a transaction.
     *
     * @throws TransferException
     */
    public static function lock(Transfer $transfer, User $by): void
    {
        $row = TransferAccess::allows($by, $transfer->team_id, TransferAccess::CALCULATE)
            ? TransferAccess::limit(Transfer::query(), $by, $transfer->team_id)->whereKey($transfer->getKey())->lockForUpdate()->first() : null;
        if ($row === null) {
            throw new TransferException('sin_permiso');
        }
        if ($transfer->read !== null && $transfer->read !== $row->changes()) {
            throw new TransferException('ficha_ha_cambiado');
        }
        $transfer->setRawAttributes($row->getAttributes(), true)->unsetRelations();
    }

    /**
     * One value as it is kept, or null when there is none.
     *
     * @param  string|list<string>  $kind  as in Transfer::PREMISES: «importe», «saldo» (it may be a loss), «numero», «fecha», «texto», «largo» or what can be chosen
     *
     * @throws TransferException when it is not one
     */
    public static function value(string|array $kind, mixed $value): ?string
    {
        $text = Calculator::text($value, $kind === 'largo' ? 2000 : 300);
        $good = $text === null || match (true) {
            is_array($kind) => in_array($text, $kind, true),
            $kind === 'importe', $kind === 'numero' => TariffRules::isAmount($text),
            $kind === 'saldo' => TariffRules::isAmount(str_starts_with($text, '-') ? substr($text, 1) : $text),
            $kind === 'fecha' => Carbon::hasFormat($text, 'Y-m-d'),
            default => true,
        };

        return $good ? $text : throw new TransferException('ficha_dato_no_valido', ['valor' => mb_strimwidth($text, 0, 40, '…')]);
    }

    /**
     * What of $datos is new, checked and ready to be kept.
     *
     * @param  array<string, mixed>  $datos
     * @return array<string, mixed>
     */
    private static function changes(Transfer $transfer, User $by, array $datos): array
    {
        $team = (int) $transfer->team_id;
        $set = [];
        foreach (array_intersect_key(self::TEXTS, $datos) as $key => $max) {
            $set[$key] = Calculator::text($datos[$key], $max);
        }
        if (array_key_exists('estado', $datos)) {
            $set['estado'] = self::value(Transfer::STATES, $datos['estado']) ?? throw new TransferException('datos_no_validos');
        }
        if (array_key_exists('procedencia', $datos)) {
            $set['procedencia'] = self::value(Transfer::SOURCES, $datos['procedencia']);
        }
        if (array_key_exists('property_id', $datos)) {
            $set['property_id'] = self::id($datos['property_id']);
            if ($set['property_id'] !== null && $set['property_id'] !== $transfer->property_id && ! Property::query()->where('team_id', $team)->whereKey($set['property_id'])->exists()) {
                throw new TransferException('inmueble_no_valido');
            }
        }
        if (array_key_exists('user_id', $datos) && TransferAccess::allows($by, $team, TransferAccess::ADJUST)) {
            $set['user_id'] = self::id($datos['user_id']);
            if ($set['user_id'] !== $transfer->user_id && ! array_key_exists((int) $set['user_id'], Responsible::options($team))) {
                throw new TransferException('responsable_no_valido');
            }
        }
        $set = array_filter($set, fn (mixed $value, string $key): bool => $value !== $transfer->getAttribute($key), ARRAY_FILTER_USE_BOTH);

        $groups = ['precios' => Transfer::PRICES, 'local' => Transfer::PREMISES];
        if (TransferAccess::allows($by, $team, TransferAccess::FINANCE)) {
            $groups += ['economia' => Transfer::ECONOMY, 'laboral' => Transfer::STAFF];
        }
        foreach (array_intersect_key($groups, $datos) as $group => $fields) {
            $given = $datos[$group] ?? [];
            $before = $transfer->getAttribute($group);
            $after = self::merge($fields, is_array($given) ? $given : throw new TransferException('datos_no_validos'), $before, $group === 'economia');
            if ($after !== self::merge($fields, [], $before, $group === 'economia')) {
                $set[$group] = $after;
            }
        }

        return $set;
    }

    /**
     * What a group had with what is given over it, always in the same order.
     *
     * @param  array<string, string|list<string>>  $fields
     * @param  array<string, mixed>  $given
     * @param  ?array<string, mixed>  $before
     * @return ?array<string, mixed>
     */
    private static function merge(array $fields, array $given, ?array $before, bool $graded): ?array
    {
        $kept = [];
        foreach ($fields as $name => $kind) {
            $kept[$name] = match (true) {
                ! array_key_exists($name, $given) => $before[$name] ?? null,
                $graded => self::graded($kind, $given[$name]),
                default => self::value($kind, $given[$name]),
            };
        }

        return array_filter($kept, fn (mixed $value): bool => $value !== null) ?: null;
    }

    /** @return ?array{valor: string, grado: string} a figure and how far it can be relied on */
    private static function graded(string $kind, mixed $given): ?array
    {
        $value = is_array($given) || $given === null ? self::value($kind, $given['valor'] ?? null) : throw new TransferException('datos_no_validos');

        return $value === null ? null : ['valor' => $value, 'grado' => self::value(Transfer::GRADES, $given['grado'] ?? null) ?? Transfer::GRADES[0]];
    }

    private static function id(mixed $value): ?int
    {
        $id = blank($value) ? null : filter_var($value, FILTER_VALIDATE_INT);

        return $id === false ? throw new TransferException('datos_no_validos') : $id;
    }
}
