<?php

declare(strict_types=1);

namespace App\Capture;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/** Opening hours, always on the clock people here look at: the same hour before and after the time change. */
final class Clock
{
    public const TZ = 'Europe/Madrid';

    /** Days and hours to remind somebody of an appointment they have made: wider than those to offer them anything. */
    public const REMINDERS = [[1, 2, 3, 4, 5, 6], [['desde' => '10:00', 'hasta' => '20:30']]];

    /** Days and hours to send a notice to the team outside the panel. */
    public const TEAM = [[1, 2, 3, 4, 5], [['desde' => '10:00', 'hasta' => '20:00']]];

    /**
     * @param  list<int|string>  $days  1 is Monday
     * @param  list<array{desde: string, hasta: string}>  $windows
     */
    public static function open(CarbonInterface $at, array $days, array $windows): bool
    {
        $here = Carbon::instance($at)->setTimezone(self::TZ);
        if (! self::workingDay($here, $days)) {
            return false;
        }

        return array_any($windows, fn (array $w): bool => $here->format('H:i') >= $w['desde'] && $here->format('H:i') < $w['hasta']);
    }

    /**
     * That moment when it is open, or the next one that is; null when it never is.
     *
     * @param  list<int|string>  $days
     * @param  list<array{desde: string, hasta: string}>  $windows
     */
    public static function next(CarbonInterface $from, array $days, array $windows): ?Carbon
    {
        if (self::open($from, $days, $windows)) {
            return Carbon::instance($from)->copy();
        }
        $here = Carbon::instance($from)->setTimezone(self::TZ);
        $starts = array_column($windows, 'desde');
        sort($starts);
        for ($i = 0; $i < 30; $i++) {
            $day = $here->copy()->startOfDay()->addDays($i);
            foreach (self::workingDay($day, $days) ? $starts : [] as $start) {
                $at = Carbon::parse($day->toDateString().' '.$start, self::TZ);
                if ($at->greaterThan($here) && self::open($at, $days, $windows)) {
                    return $at->setTimezone((string) config('app.timezone'));
                }
            }
        }

        return null;
    }

    /**
     * That moment when it is open, or the last quarter of an hour before it that is; null when there is none in a fortnight.
     *
     * @param  list<int|string>  $days
     * @param  list<array{desde: string, hasta: string}>  $windows
     */
    public static function last(CarbonInterface $at, array $days, array $windows): ?Carbon
    {
        $when = Carbon::instance($at)->copy();
        for ($i = 0; $i < 14 * 96 && ! self::open($when, $days, $windows); $i++) {
            $when->subMinutes(15);
        }

        return self::open($when, $days, $windows) ? $when : null;
    }

    /**
     * The same hour some working days later.
     *
     * @param  list<int|string>  $days
     */
    public static function workingDaysAfter(CarbonInterface $from, int $n, array $days): Carbon
    {
        $here = Carbon::instance($from)->setTimezone(self::TZ);
        for ($guard = 0; $n > 0 && $guard < 60; $guard++) {
            $here = $here->addDay();
            $n -= self::workingDay($here, $days) ? 1 : 0;
        }

        return $here->setTimezone((string) config('app.timezone'));
    }

    /**
     * The same hour some working days earlier.
     *
     * @param  list<int|string>  $days
     */
    public static function workingDaysBefore(CarbonInterface $from, int $n, array $days): Carbon
    {
        $here = Carbon::instance($from)->setTimezone(self::TZ);
        for ($guard = 0; $n > 0 && $guard < 60; $guard++) {
            $here = $here->subDay();
            $n -= self::workingDay($here, $days) ? 1 : 0;
        }

        return $here->setTimezone((string) config('app.timezone'));
    }

    /**
     * The day an owner asks to be written to again, in their own words: «escríbeme el 20 de enero», «hablamos en febrero»,
     * «contáctame dentro de dos semanas». Only when both things are in the same sentence. Null when it is not clear, too near
     * for what is really an appointment, or more than half a year away.
     */
    public static function asked(string $text, CarbonInterface $now): ?Carbon
    {
        $today = Carbon::instance($now)->setTimezone(self::TZ)->startOfDay();
        $months = ['enero' => 1, 'febrero' => 2, 'marzo' => 3, 'abril' => 4, 'mayo' => 5, 'junio' => 6, 'julio' => 7, 'agosto' => 8, 'septiembre' => 9, 'setiembre' => 9, 'octubre' => 10, 'noviembre' => 11, 'diciembre' => 12];
        $names = implode('|', array_keys($months));
        $many = ['un' => 1, 'una' => 1, 'dos' => 2, 'un par de' => 2, 'tres' => 3, 'cuatro' => 4, 'seis' => 6];
        $date = fn (int $day, int $month, ?int $year = null): ?Carbon => ! checkdate($month, $day, $year ?? $today->year) ? null
            : tap(Carbon::create($year ?? $today->year, $month, $day, 0, 0, 0, self::TZ), fn (Carbon $at) => $year === null && $at->lt($today) ? $at->addYear() : null);
        $write = '/\b((escrib(e|es|is|as|ais|id|ir)|contact(a|ad|ar|as|ais|es|eis)|retom(amos|ar|emos)|volv(amos|ed|emos|er)|vuelve)(me|nos|lo)?)\b/';
        $talk = '/\b((habl(a|ad|amos|ar|emos)|llam(a|ad|ar|as|ais|es|eis)|avis(a|ad|as|ame|o))(me|nos|lo)?)\b/';
        foreach (preg_split('/[.,;!?\n]+|\bpero\b/', Str::lower(Str::ascii($text))) as $part) {
            $writes = preg_match($write, $part) === 1;
            if (! $writes && preg_match($talk, $part) !== 1) {
                continue;
            }
            $day = match (true) {
                preg_match('/\b(\d{1,2}) de ('.$names.')\b/', $part, $m) === 1 => $date((int) $m[1], $months[$m[2]]),
                preg_match('#\b(\d{1,2})[/-](\d{1,2})(?:[/-](20\d{2}))?\b#', $part, $m) === 1 => (int) $m[2] < 1 || (int) $m[2] > 12 ? null : $date((int) $m[1], (int) $m[2], isset($m[3]) ? (int) $m[3] : null),
                preg_match('/\b(principios|primeros|mediados|finales) de ('.$names.')\b/', $part, $m) === 1 => $date(['mediados' => 15, 'finales' => 25][$m[1]] ?? 1, $months[$m[2]]),
                preg_match('/\b(?:en|para|hasta|a partir de) ('.$names.')\b/', $part, $m) === 1 => $months[$m[1]] === $today->month ? null : $date(1, $months[$m[1]]),
                preg_match('/\b(?:dentro de|en|de aqui a) (\d{1,2}|'.implode('|', array_keys($many)).') (dia|semana|mes)(?:e?s)?\b/', $part, $m) === 1 => (fn (int $n): Carbon => match ($m[2]) {
                    'dia' => $today->copy()->addDays($n), 'semana' => $today->copy()->addWeeks($n), default => $today->copy()->addMonthsNoOverflow($n),
                })($many[$m[1]] ?? (int) $m[1]),
                preg_match('/\b(la semana que viene|la proxima semana)\b/', $part) === 1 => $today->copy()->addWeek()->startOfWeek(),
                preg_match('/\b(el mes que viene|el proximo mes)\b/', $part) === 1 => $today->copy()->addMonthNoOverflow()->startOfMonth(),
                preg_match('/\b(despues de|pasad[oa]s?) (los |las )?(reyes|fiestas|navidad|navidades)\b/', $part) === 1 => $date(7, 1),
                default => null,
            };
            // «Llámame el jueves 14» is an appointment: whoever carries the conversation gives it.
            $near = $writes && preg_match('/\ba las? \d/', $part) !== 1 ? 1 : 14;
            if ($day !== null && $today->diffInDays($day) >= $near && $day->lte($today->copy()->addMonths(6))) {
                return $day;
            }
        }

        return null;
    }

    public static function holiday(CarbonInterface $day): bool
    {
        return in_array($day->format('Y-m-d'), (array) config('valoraciones.nutricion_whatsapp.festivos'), true);
    }

    /** @param list<int|string> $days */
    private static function workingDay(CarbonInterface $day, array $days): bool
    {
        return in_array($day->dayOfWeekIso, array_map(intval(...), $days), true) && ! self::holiday($day);
    }
}
