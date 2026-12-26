<?php

declare(strict_types=1);

namespace App\Filament\Capture;

use App\Capture\CaptureAccess;
use App\Capture\CaptureException;
use App\Capture\Clock;
use App\Capture\Models\Settings;
use App\Casafari\Models\Area;
use Closure;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TimePicker;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Callout;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;

/**
 * What the screens of «Captación automatizada» share. Each one says in NEEDS which permissions open it (any of them) and
 * in GROUP under which heading of the strip it goes.
 */
trait InCapture
{
    protected static ?string $cluster = CaptureCluster::class;

    public static function getNavigationLabel(): string
    {
        return __('captacion.pantallas.'.static::$slug.'.nombre');
    }

    public function getTitle(): string
    {
        return __('captacion.pantallas.'.static::$slug.'.nombre');
    }

    public function getSubheading(): ?string
    {
        return __('captacion.pantallas.'.static::$slug.'.ayuda');
    }

    public static function getNavigationGroup(): ?string
    {
        return static::GROUP === null ? null : __('captacion.grupos.'.static::GROUP);
    }

    public static function canAccess(): bool
    {
        return self::may(...static::NEEDS);
    }

    /** On every step, not only on opening it: whoever loses the permission stops there. */
    public function hydrateInCapture(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    protected static function may(string ...$permissions): bool
    {
        return CaptureAccess::allows(auth()->user(), Filament::getTenant()?->getKey(), ...$permissions);
    }

    protected static function team(): int
    {
        return (int) Filament::getTenant()?->getKey();
    }

    protected static function settings(): Settings
    {
        return Settings::forTeam(self::team());
    }

    /** Does it and says so, or says why it cannot be done. */
    protected static function attempt(Closure $work, ?string $done = null): bool
    {
        try {
            $work();
        } catch (CaptureException $e) {
            Notification::make()->danger()->title($e->getMessage())->persistent()->send();

            return false;
        }
        if ($done !== null) {
            Notification::make()->success()->title($done)->send();
        }

        return true;
    }

    /** @return array<int, string> the commercial areas in use */
    protected static function areas(): array
    {
        return Area::query()->where('team_id', self::team())->where('activa', true)->orderBy('id')->pluck('nombre', 'id')->all();
    }

    /** @return array<int, string> */
    protected static function weekdays(): array
    {
        return collect(range(1, 7))->mapWithKeys(fn (int $day): array => [$day => ucfirst(Carbon::now()->startOfWeek()->addDays($day - 1)->translatedFormat('l'))])->all();
    }

    protected static function daysField(string $name = 'dias'): CheckboxList
    {
        return CheckboxList::make($name)->label(__('captacion.campos.dias'))->options(self::weekdays())->columns(['default' => 2, 'md' => 4])->required();
    }

    /** @param  bool  $perDay  each one says of which day it is */
    protected static function hoursField(string $name = 'ventanas'): Repeater
    {
        return Repeater::make($name)->label(__('captacion.campos.ventanas'))->helperText(__('captacion.campos.ventanas_ayuda'))->minItems(1)->maxItems(6)->reorderable(false)->columns(2)
            ->addActionLabel(__('captacion.campos.ventana_nueva'))->schema(self::fromTo());
    }

    /** @return list<TimePicker> */
    protected static function fromTo(): array
    {
        return [
            TimePicker::make('desde')->label(__('captacion.campos.desde'))->seconds(false)->format('H:i')->native()->required(),
            TimePicker::make('hasta')->label(__('captacion.campos.hasta'))->seconds(false)->format('H:i')->native()->required()->after('desde'),
        ];
    }

    /**
     * What the form brings, as it is kept.
     *
     * @param  array<int|string, array<string, mixed>>|null  $windows
     * @return list<array{desde: string, hasta: string}>
     */
    protected static function windows(?array $windows): array
    {
        return array_values(array_map(fn (array $w): array => [...$w, 'desde' => substr((string) $w['desde'], 0, 5), 'hasta' => substr((string) $w['hasta'], 0, 5)], $windows ?? []));
    }

    /** @param  array<int|string>|null  $values
     * @return list<int>
     */
    protected static function numbers(?array $values): array
    {
        return array_values(array_map(intval(...), $values ?? []));
    }

    public static function moment(?Carbon $at, string $format = 'd/m/Y H:i'): string
    {
        return $at === null ? '—' : $at->copy()->setTimezone(Clock::TZ)->format($format);
    }

    /** Off, simulating or stopped: said at the top of every screen that could make somebody think otherwise. */
    protected static function banner(): Callout
    {
        $state = function (): string {
            $settings = self::settings();

            return match (true) {
                $settings->stopped() => 'parada',
                ! $settings->get('analisis') && ! $settings->get('comunicacion') => 'apagada',
                (bool) $settings->get('simulacion') => 'simulacion',
                default => 'real',
            };
        };

        return Callout::make(fn (): string => __('captacion.banda.'.$state().'.titulo'))
            ->description(fn (): string => __('captacion.banda.'.$state().'.texto', ['motivo' => (string) self::settings()->parada_motivo]))
            ->status(fn (): string => ['parada' => 'danger', 'apagada' => 'info', 'simulacion' => 'info', 'real' => 'success'][$state()])
            ->icon(fn (): Heroicon => ['parada' => Heroicon::OutlinedStopCircle, 'apagada' => Heroicon::OutlinedPauseCircle, 'simulacion' => Heroicon::OutlinedBeaker, 'real' => Heroicon::OutlinedSignal][$state()]);
    }
}
