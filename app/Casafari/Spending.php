<?php

declare(strict_types=1);

namespace App\Casafari;

use App\Casafari\Models\Call;
use App\Models\User;
use Carbon\CarbonInterface;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;

/**
 * What CASAFARI costs: what is spent by day, week and month, what the plan still covers and when to warn. The plans
 * (24/12/2026): Free, 1,000 tokens in all; AI Agent, 49 € a month with 1,500 tokens. Beyond the plan only tokens
 * bought beforehand are spent, at 0.04 € each (20 € at least): nothing is billed afterwards.
 */
final class Spending
{
    public const EUROS_PER_TOKEN = 0.04;

    public const PERIODS = ['diario', 'semanal', 'mensual'];

    public static function euros(int|float $tokens): string
    {
        return number_format($tokens * self::EUROS_PER_TOKEN, 2, ',', '.').' €';
    }

    /** «0,40 € (10 tokens)», or «entre 0,40 € y 1,60 €…» when it depends on how much there is. */
    public static function price(int $min, int $max): string
    {
        return $min === $max ? __('casafari.gasto.precio', ['euros' => self::euros($max), 'tokens' => $max])
            : __('casafari.gasto.precio_entre', ['min' => self::euros($min), 'max' => self::euros($max), 'tokens' => $min.'–'.$max]);
    }

    /** Tokens spent in the current day, week (from Monday) or month, in Spanish time. */
    public static function spent(string $period): int
    {
        return (int) Call::query()->where('created_at', '>=', self::start($period)->utc())->sum('tokens');
    }

    public static function start(string $period): CarbonInterface
    {
        $now = now('Europe/Madrid');

        return match ($period) {
            'diario' => $now->startOfDay(),
            'semanal' => $now->startOfWeek(CarbonInterface::MONDAY),
            'mensual' => $now->startOfMonth(),
        };
    }

    /** Tokens the panel may spend in a month (set in euros); 0 = no limit of our own. */
    public static function limit(): int
    {
        return self::tokensFor('limite_mensual');
    }

    /** Tokens from which a period gets a warning; 0 = none. */
    public static function threshold(string $period): int
    {
        return self::tokensFor('aviso_'.$period);
    }

    /**
     * The plan and the tokens left, as CASAFARI tells them (free).
     *
     * @return array{plan: string, gratis: bool, quedan: ?int, parada: ?string}|null null if it cannot be asked now
     */
    public static function balance(): ?array
    {
        if (! Casafari::configured()) {
            return null;
        }

        return Cache::remember('casafari.saldo', now()->addMinutes(2), function (): ?array {
            try {
                $account = Casafari::account();
            } catch (CasafariException) {
                return null;
            }
            $plan = (string) (data_get($account, 'plan.label') ?? data_get($account, 'plan.id') ?? '—');
            // Free: «remaining» is only what may be used in the current three hours, not what is left of the trial.
            $trial = data_get($account, 'units.trial');
            $left = is_numeric($trial['total'] ?? null) && is_numeric($trial['used'] ?? null) ? $trial['total'] - $trial['used'] + (int) data_get($account, 'units.prepaid.balance') : null;
            $left ??= collect(['remaining', 'available', 'balance'])->map(fn (string $key): mixed => data_get($account, 'units.'.$key))->first(fn ($v): bool => is_numeric($v))
                ?? Call::query()->whereNotNull('saldo')->latest('id')->value('saldo');

            return ['plan' => $plan, 'gratis' => str_contains(mb_strtolower($plan.' '.data_get($account, 'plan.id')), 'free'),
                'quedan' => is_numeric($left) ? max(0, (int) $left) : null,
                'parada' => ($account['can_call'] ?? true) === false ? (string) ($account['blocked_reason'] ?? '—') : null];
        });
    }

    /** Whether an execution comes out of the plan or has to be paid apart. */
    public static function coverage(int $tokens): string
    {
        $balance = self::balance();
        $left = $balance['quedan'] ?? null;
        $data = ['quedan' => number_format((int) $left, 0, ',', '.'), 'plan' => $balance['plan'] ?? '—', 'aparte' => self::euros($tokens - (int) $left)];

        return __('casafari.gasto.'.match (true) {
            $left === null => 'saldo_desconocido',
            $tokens <= $left => 'cubierto',
            $balance['gratis'] => 'gratis_agotado',
            default => 'aparte',
        }, $data);
    }

    /** Day the tokens run out at the pace of the last seven days; null if nothing was spent or the balance is unknown. */
    public static function runsOutOn(): ?CarbonInterface
    {
        $left = self::balance()['quedan'] ?? null;
        $week = (int) Call::query()->where('created_at', '>=', now()->subDays(7))->sum('tokens');

        return $left === null || $week === 0 ? null : now('Europe/Madrid')->addDays(min(3650, (int) floor($left / ($week / 7))));
    }

    /**
     * Every hour: what was spent outside the panel (Claude, CASAFARI's own console) is the drop in the balance the
     * panel's calls do not explain. It is written down as one more call, so the control and the warnings count it.
     */
    public static function watch(): void
    {
        Cache::forget('casafari.saldo');
        $left = self::balance()['quedan'] ?? null;
        if ($left === null) {
            return;
        }
        $last = (int) Call::query()->max('id');
        $before = Cache::get('casafari.saldo_previo');
        if (is_array($before)) {
            $outside = $before['quedan'] - $left - (int) Call::query()->where('id', '>', $before['ultima'])->sum('tokens');
            if ($outside > 0) {   // negative: the plan was renewed or tokens were bought
                $last = Call::query()->create(['operacion' => 'fuera_del_panel', 'tokens' => $outside, 'saldo' => $left, 'resultado' => 'ok'])->getKey();
            }
        }
        Cache::forever('casafari.saldo_previo', ['quedan' => $left, 'ultima' => $last]);
        self::warn();
    }

    /** Warns the administrators, once per period, of each threshold passed. */
    public static function warn(): void
    {
        foreach (self::PERIODS as $period) {
            $spent = self::spent($period);
            if (self::threshold($period) > 0 && $spent >= self::threshold($period)) {
                self::notify($period, self::start($period)->toDateString(), ['gastado' => self::euros($spent), 'tokens' => $spent, 'aviso' => self::euros(self::threshold($period))]);
            }
        }
        if (self::limit() > 0 && self::limit() - self::spent('mensual') < 10) {   // not even the cheapest search fits
            self::notify('limite', self::start('mensual')->toDateString(), ['limite' => self::euros(self::limit())]);
        }
        $balance = self::balance();
        $low = (int) config('services.casafari.aviso_saldo');
        if (($balance['quedan'] ?? null) !== null && $balance['quedan'] <= $low) {
            $kind = $balance['quedan'] >= 10 ? 'saldo' : ($balance['gratis'] ? 'gratis_agotado' : 'agotado');
            self::notify($kind, self::start('semanal')->toDateString(), ['quedan' => $balance['quedan'], 'plan' => $balance['plan']]);
        }
    }

    /** @param array<string, mixed> $data */
    private static function notify(string $kind, string $period, array $data): void
    {
        if (! Cache::add("casafari.aviso.{$kind}.{$period}", true, now()->addDays(40))) {
            return;
        }
        self::tellAdmins(__("casafari.avisos.{$kind}.titulo", $data), __("casafari.avisos.{$kind}.texto", $data));
    }

    /** The bell of whoever may spend, and the address chosen for the warnings. */
    public static function tellAdmins(string $title, string $body): void
    {
        $admins = User::query()->whereNull('disabled_at')->get()->filter(fn (User $u): bool => collect($u->allTeams())->contains(fn ($team): bool => Casafari::mayRun($u, $team->getKey())));
        foreach ($admins as $user) {
            rescue(fn () => Notification::make()->warning()->icon('heroicon-o-banknotes')->title($title)->body($body)->sendToDatabase($user), report: true);
        }
        if (filled($email = config('services.casafari.avisos_correo')) && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            rescue(fn () => Mail::raw($body, fn ($m) => $m->to($email)->subject($title)), report: true);
        }
    }

    private static function tokensFor(string $setting): int
    {
        return (int) round(max(0, (int) config('services.casafari.'.$setting)) / self::EUROS_PER_TOKEN);
    }
}
