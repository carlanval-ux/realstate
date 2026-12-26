<?php

declare(strict_types=1);

namespace App\Capture;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/** Opening hours, always on the clock people here look at: the same hour before and after the time change. */
final class Clock
{
    public const TZ = 'Europe/Madrid';

    /** Days and hours to remind somebody of an appointment they have made: wider than those to offer them anything. */
    public const REMINDERS = [[1, 2, 3, 4, 5, 6], [['desde' => '09:00', 'hasta' => '20:30']]];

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
