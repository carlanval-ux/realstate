<?php

declare(strict_types=1);

namespace App\Transfers;

use App\Models\User;
use App\Transfers\Fees\Calculator;
use App\Transfers\Models\Person;
use App\Transfers\Models\Transfer;
use App\Transfers\Models\TransferSignature;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Liberu\RealEstate\Parties\Models\Party;

/**
 * Who takes part in a transfer: the only way its screen writes them. As in App\Transfers\Transfers, each step checks the
 * company and the permission by itself, with the row of the transfer locked, and leaves a line in its history.
 */
final class People
{
    /**
     * Adds somebody, or changes as what they take part. Who it is does not change: that is another person.
     *
     * @param  array<string, mixed>  $datos  party_id (only when added), rol, representa_id and nota; when changed, only what is given
     *
     * @throws TransferException
     */
    public static function save(Transfer $transfer, User $by, array $datos, ?Person $person = null): Person
    {
        return DB::transaction(function () use ($transfer, $by, $datos, $person): Person {
            Transfers::lock($transfer, $by);
            $people = self::rows($transfer);
            $person = $person === null ? new Person(['transfer_id' => $transfer->getKey(), 'party_id' => self::contact($transfer, $datos['party_id'] ?? null)]) : self::row($people, $person);
            $datos = [...$person->only(['rol', 'representa_id', 'nota']), ...$datos];

            $person->rol = Transfers::value(Person::ROLES, $datos['rol']) ?? throw new TransferException('datos_no_validos');
            $person->nota = Calculator::text($datos['nota'], 1000);
            $person->representa_id = blank($datos['representa_id']) ? null
                : (self::representable($people, $person->party_id)->find(self::id($datos['representa_id'])) ?? throw new TransferException('traspasos_participantes.motivos.representa'))->getKey();
            if ($people->contains(fn (Person $one): bool => ! $one->is($person) && $one->party_id === $person->party_id && $one->rol === $person->rol)) {
                throw new TransferException('traspasos_participantes.motivos.repetido', ['nombre' => $person->label()]);
            }

            if ($person->isDirty()) {
                self::log($transfer, $by, $person->exists ? 'participante_cambiado' : 'participante_anadido', $person);
                $person->save();
            }

            return $person;
        });
    }

    /**
     * Takes somebody out, unless there are papers of theirs to be signed or signed.
     *
     * @param  bool  $warned  whoever does it has been told what warning() says
     *
     * @throws TransferException
     */
    public static function remove(Transfer $transfer, User $by, Person $person, bool $warned = false): void
    {
        DB::transaction(function () use ($transfer, $by, $person, $warned): void {
            Transfers::lock($transfer, $by);
            $people = self::rows($transfer);
            $person = self::row($people, $person);
            if (TransferSignature::query()->where('person_id', $person->getKey())->lockForUpdate()->exists()) {
                throw new TransferException('traspasos_participantes.motivos.con_firmas', ['nombre' => $person->label()]);
            }
            $warning = self::warning($people, $person);
            if ($warning !== null && ! $warned) {
                throw new TransferException('traspasos_participantes.motivos.sin_avisar', ['aviso' => $warning]);
            }
            self::log($transfer, $by, 'participante_quitado', $person);
            $person->delete();   // whoever represented them no longer does (the database empties it)
        });
    }

    /**
     * Whom that contact may act for: not themselves, as nothing else they are, nor somebody who already acts for them,
     * directly or through others.
     *
     * @param  Collection<int, Person>  $people  all those of the transfer
     * @return Collection<int, Person>
     */
    public static function representable(Collection $people, ?int $partyId): Collection
    {
        return $people->filter(function (Person $one) use ($people, $partyId): bool {
            for ($seen = [], $next = $one; $next !== null && ! isset($seen[$next->getKey()]); $next = $people->find($next->representa_id)) {
                if ($next->party_id === $partyId) {
                    return false;
                }
                $seen[$next->getKey()] = true;
            }

            return true;
        });
    }

    /**
     * Who is left without somebody to act for them, or with nobody to act for, once that person is taken out.
     *
     * @param  Collection<int, Person>  $people  all those of the transfer
     */
    public static function warning(Collection $people, Person $person): ?string
    {
        $represented = $people->find($person->representa_id);
        $agents = $people->where('representa_id', $person->getKey());

        return implode(' ', array_filter([
            $represented === null ? null : __('traspasos_participantes.avisos.representado', ['nombre' => $represented->label()]),
            $agents->isEmpty() ? null : __('traspasos_participantes.avisos.representantes', ['nombres' => $agents->map(fn (Person $one): string => $one->label())->implode(', ')]),
        ])) ?: null;
    }

    /** @return Collection<int, Person> as they are now, and nobody changes them meanwhile */
    private static function rows(Transfer $transfer): Collection
    {
        return $transfer->people()->with('party')->lockForUpdate()->get();
    }

    /** @param  Collection<int, Person>  $people */
    private static function row(Collection $people, Person $person): Person
    {
        return $people->find($person->getKey()) ?? throw new TransferException('traspasos_participantes.motivos.ya_no_esta');
    }

    private static function contact(Transfer $transfer, mixed $id): int
    {
        return Party::query()->where('team_id', $transfer->team_id)->whereKey(self::id($id))->first()?->getKey() ?? throw new TransferException('cliente_no_valido');
    }

    /** Zero, which is nobody, when it is not a number. */
    private static function id(mixed $value): int
    {
        return filter_var($value, FILTER_VALIDATE_INT) ?: 0;
    }

    private static function log(Transfer $transfer, User $by, string $que, Person $person): void
    {
        $transfer->log($que, $by, [...$person->only(['party_id', 'rol']), 'nota' => $person->label()]);
        $transfer->save();
    }
}
