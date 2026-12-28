<?php

declare(strict_types=1);

namespace App\Transfers;

use App\Models\User;
use App\Transfers\Models\Quote;
use App\Transfers\Models\Transfer;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;

/**
 * How the transfers go, for whoever asks: those they carry or, with ADJUST, those of the company and of each one. Nothing
 * is kept: it is worked out from what there is. What there is nothing to work out from is null, never a zero.
 *
 * @phpstan-type Results array{generados: int, aceptados: int, sin_respuesta: int, rechazados: int, aceptacion: ?int, cerrados: int, dias: ?int}
 */
final class Indicators
{
    public const PERIODS = ['mes', 'trimestre', 'anio', 'todo'];

    /**
     * «estados», how many there are now in each; «periodo», what has been quoted and closed in it; «personas», the same for
     * each one who carries any, or null; «dinero», the sums of App\Transfers\Charges as they are now, or null.
     *
     * @return array{estados: array<string, int>, periodo: Results, personas: ?list<array{nombre: ?string, en_curso: int, ...}>, dinero: ?array<string, int>}
     *
     * @throws TransferException
     */
    public static function of(int $teamId, User $by, string $period): array
    {
        if (! TransferAccess::allows($by, $teamId, TransferAccess::CALCULATE)) {
            throw new TransferException('sin_permiso');
        }
        $from = self::from($period);
        $transfers = TransferAccess::limit(Transfer::query(), $by, $teamId)->get(['id', 'team_id', 'user_id', 'estado', 'historial', 'created_at']);
        $quotes = TransferAccess::limit(Quote::query(), $by, $teamId)->get(['id', 'user_id', 'replaces_id', 'estado', 'emitido_at', 'aceptado_at'])->keyBy('id');
        // All the versions of a quote are one: what the client was offered, whatever it took.
        $offers = $quotes->whereNotNull('emitido_at')->groupBy(fn (Quote $quote): int => Deposits::root($quotes, $quote->getKey()))
            ->filter(fn (Collection $versions): bool => $from === null || $versions->min('emitido_at') >= $from);
        $closed = $transfers->where('estado', 'cerrado')->map(fn (Transfer $transfer): array => ['user_id' => $transfer->user_id, 'desde' => $transfer->created_at, 'el' => self::closedAt($transfer)])
            ->filter(fn (array $one): bool => $from === null || $one['el'] >= $from);

        $people = null;
        if (TransferAccess::allows($by, $teamId, TransferAccess::ADJUST)) {
            $ids = $transfers->pluck('user_id')->merge($offers->map(fn (Collection $versions): ?int => $versions->last()->user_id))->unique();
            $names = User::query()->whereKey($ids->filter())->pluck('name', 'id');
            $people = $ids->map(fn (?int $id): array => [
                'nombre' => $names[$id] ?? null,
                'en_curso' => $transfers->where('user_id', $id)->whereNotIn('estado', ['cerrado', 'descartado'])->count(),
                ...self::results($offers->filter(fn (Collection $versions): bool => $versions->last()->user_id === $id), $closed->where('user_id', $id)),
            ])->sortBy([['en_curso', 'desc'], ['nombre', 'asc']])->values()->all();
        }

        return [
            'estados' => array_map(fn (string $state): int => $transfers->where('estado', $state)->count(), array_combine(Transfer::STATES, Transfer::STATES)),
            'periodo' => self::results($offers, $closed),
            'personas' => $people,
            'dinero' => TransferAccess::allows($by, $teamId, TransferAccess::BILLING) ? Charges::totals($teamId, $by) : null,
        ];
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Collection<int, Quote>>  $offers
     * @param  \Illuminate\Support\Collection<int, array{user_id: ?int, desde: Carbon, el: Carbon}>  $closed
     * @return Results
     */
    private static function results(\Illuminate\Support\Collection $offers, \Illuminate\Support\Collection $closed): array
    {
        $accepted = $offers->filter(fn (Collection $versions): bool => $versions->contains(fn (Quote $quote): bool => $quote->aceptado_at !== null))->count();
        $waiting = $offers->filter(fn (Collection $versions): bool => $versions->every(fn (Quote $quote): bool => $quote->aceptado_at === null) && $versions->contains('estado', 'emitido'))->count();

        return [
            'generados' => $offers->count(), 'aceptados' => $accepted, 'sin_respuesta' => $waiting, 'rechazados' => $offers->count() - $accepted - $waiting,
            'aceptacion' => $offers->isEmpty() ? null : (int) round($accepted * 100 / $offers->count()),
            'cerrados' => $closed->count(), 'dias' => $closed->isEmpty() ? null : (int) round($closed->avg(fn (array $one): float => max(0, $one['desde']->diffInDays($one['el'])))),
        ];
    }

    /** When it was last put as closed. */
    private static function closedAt(Transfer $transfer): Carbon
    {
        $line = array_find(array_reverse($transfer->historial ?? []), fn (array $line): bool => ($line['datos']['estado'] ?? null) === 'cerrado');

        return Carbon::parse($line['at'] ?? $transfer->created_at);
    }

    private static function from(string $period): ?Carbon
    {
        $now = Carbon::now('Europe/Madrid');

        return match ($period) {
            'mes' => $now->startOfMonth(),
            'trimestre' => $now->startOfQuarter(),
            'anio' => $now->startOfYear(),
            default => null,
        };
    }
}
