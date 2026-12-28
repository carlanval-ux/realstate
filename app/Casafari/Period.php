<?php

declare(strict_types=1);

namespace App\Casafari;

use Carbon\CarbonImmutable;
use Closure;
use Throwable;

/**
 * The time a screen of figures looks at, on Madrid's clock: one of the usual ones or two dates. It says in how many steps
 * it is drawn and which time goes before it, so that both can be compared step by step.
 */
final class Period
{
    public const PRESETS = ['hoy', 'semana', 'mes', 'trimestre', 'ano'];

    public const CUSTOM = 'fechas';

    private const TZ = 'Europe/Madrid';

    private const MAX_YEARS = 3;

    /** @param list<CarbonImmutable> $starts */
    private function __construct(public readonly string $preset, public readonly CarbonImmutable $from, public readonly CarbonImmutable $to, public readonly string $step, public readonly array $starts) {}

    /** What does not make sense (another word, half a date, a future day) falls back to something that does. */
    public static function of(string $preset, ?string $from = null, ?string $to = null): self
    {
        $today = CarbonImmutable::now(self::TZ)->endOfDay();
        [$first, $last] = [self::day($from), self::day($to)];
        if ($preset === self::CUSTOM && $first !== null && $last !== null) {
            [$first, $last] = $first->lte($last) ? [$first, $last] : [$last, $first];
            $last = $last->endOfDay()->min($today);

            return self::make(self::CUSTOM, $first->max($last->subYears(self::MAX_YEARS))->min($last)->startOfDay(), $last);
        }
        $start = $today->startOfDay();

        return match ($preset) {
            'hoy' => self::make('hoy', $start, $today),
            'semana' => self::make('semana', $start->subDays(6), $today),
            'trimestre' => self::make('trimestre', $start->subMonthsNoOverflow(3), $today),
            'ano' => self::make('ano', $start->startOfMonth()->subMonths(11), $today),
            default => self::make('mes', $start->subMonthNoOverflow(), $today),
        };
    }

    private static function make(string $preset, CarbonImmutable $from, CarbonImmutable $to): self
    {
        $days = self::length($from, $to);
        $step = $days <= 45 ? 'dia' : ($days <= 200 ? 'semana' : 'mes');
        $starts = [];
        for ($i = 0; ($at = self::shift($from, $step, $i))->lte($to); $i++) {
            $starts[] = $at;
        }

        return new self($preset, $from, $to, $step, $starts);
    }

    /** Whole days, whatever the clock change does to one of them. */
    private static function length(CarbonImmutable $from, CarbonImmutable $to): int
    {
        return (int) round($from->startOfDay()->diffInDays($to->startOfDay())) + 1;
    }

    private static function day(?string $day): ?CarbonImmutable
    {
        if ($day === null || preg_match('/^(19|20)\d\d-\d\d-\d\d$/', $day) !== 1) {
            return null;
        }
        try {
            return CarbonImmutable::parse($day, self::TZ);
        } catch (Throwable) {
            return null;
        }
    }

    private static function shift(CarbonImmutable $at, string $step, int $n): CarbonImmutable
    {
        return match ($step) {
            'dia' => $at->addDays($n), 'semana' => $at->addWeeks($n), default => $at->addMonthsNoOverflow($n),
        };
    }

    /** The one just before, with the same steps. */
    public function previous(): self
    {
        $n = count($this->starts);
        $days = self::length($this->from, $this->to);
        $back = fn (CarbonImmutable $at): CarbonImmutable => $this->step === 'mes' ? $at->subMonthsNoOverflow($n) : $at->subDays($days);

        return new self($this->preset, $back($this->from), $back($this->to), $this->step, array_map($back, $this->starts));
    }

    /** @return list<string> */
    public function labels(): array
    {
        $months = $this->step === 'mes' && $this->from->day === 1;

        return array_map(fn (CarbonImmutable $at): string => $months ? $at->locale(app()->getLocale())->isoFormat('MMM YY') : $at->format($this->step === 'mes' ? 'd/m/y' : 'd/m'), $this->starts);
    }

    /**
     * What falls in each step, added up.
     *
     * @param  iterable<array{0: mixed, 1: int|float}>  $rows  when (as the database keeps it) and how much
     * @return list<int|float>
     */
    public function fill(iterable $rows): array
    {
        $starts = array_map(fn (CarbonImmutable $at): string => $at->toDateString(), $this->starts);
        $end = $this->to->toDateString();
        $sums = array_fill(0, count($starts), 0);
        foreach ($rows as [$at, $amount]) {
            $day = CarbonImmutable::parse($at, (string) config('app.timezone'))->setTimezone(self::TZ)->toDateString();
            for ($i = $day > $end ? -1 : count($starts) - 1; $i >= 0; $i--) {
                if ($day >= $starts[$i]) {
                    $sums[$i] += $amount;
                    break;
                }
            }
        }

        return $sums;
    }

    /** «3 más que antes», in words: with few cases a percentage would only mislead. */
    public static function change(int|float $now, int|float $before, ?Closure $format = null): string
    {
        $difference = round($now - $before, 2);
        $n = $format === null ? number_format(abs($difference), 0, ',', '.') : $format(abs($difference));

        return $difference == 0 ? __('casafari.periodo.igual') : __('casafari.periodo.'.($difference > 0 ? 'mas' : 'menos'), ['n' => $n]);
    }
}
