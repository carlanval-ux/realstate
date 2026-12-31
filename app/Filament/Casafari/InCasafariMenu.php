<?php

declare(strict_types=1);

namespace App\Filament\Casafari;

use App\Casafari\Alerts;
use App\Casafari\Casafari;
use App\Casafari\CasafariException;
use App\Casafari\Models\Feed;
use App\Casafari\Models\Zone;
use App\Casafari\PrivateSellers;
use App\Casafari\Reports;
use App\Casafari\Spending;
use App\Casafari\Territory;
use App\Casafari\Tools;
use App\Filament\Pages\ServiceProviders;
use App\Intelligence\IntelligenceAccess;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Tables\Contracts\HasTable;
use Illuminate\Support\HtmlString;
use Liberu\RealEstate\Properties\Models\Property;

/**
 * What the screens of the «CASAFARI» menu share. Their addresses hang from inteligencia/ so its roles reach them.
 *
 * Spending (owner, 24/12/2026): only administrators run anything that costs money, and always in two windows. The
 * first shows the price; accepting it opens «confirmarGasto», which reminds it and is the only one that runs.
 */
trait InCasafariMenu
{
    public static function getNavigationGroup(): ?string
    {
        return 'CASAFARI';
    }

    protected static function may(string $permission): bool
    {
        return IntelligenceAccess::menuVisible(auth()->user(), Filament::getTenant()?->getKey())
            && IntelligenceAccess::allows(auth()->user(), Filament::getTenant()?->getKey(), $permission);
    }

    protected static function mayRun(): bool
    {
        return Casafari::configured() && Casafari::mayRun(auth()->user(), Filament::getTenant()?->getKey());
    }

    /**
     * The first window: the form, what it costs and «Aceptar el precio».
     *
     * @param  list<mixed>  $fields
     * @param  (Closure(array<string, mixed>): array<string, mixed>)|null  $with  what to add to the form's data
     */
    private function paidAction(string $name, string $kind, array $fields = [], ?Closure $with = null): Action
    {
        return Action::make($name)->visible(fn (): bool => self::mayRun())
            ->modalHeading(__('casafari.gasto.tipos.'.$kind))->modalDescription(__('casafari.gasto.explicacion.'.$kind))
            ->modalSubmitActionLabel(__('casafari.gasto.aceptar'))
            ->schema([
                ...$fields,
                Callout::make(fn (Get $get): string => __('casafari.gasto.coste', ['precio' => self::priceOf($kind, ['valoracion' => $get('valoracion'), 'dias' => $get('dias'), 'tope' => $get('tope')])]))->info()
                    ->description(fn (Get $get): string => self::coverageOf($kind, ['valoracion' => $get('valoracion')])),
            ])
            ->action(function (array $data, Action $action) use ($kind, $with): void {
                $extra = $with !== null ? $action->evaluate($with, ['data' => $data]) : [];
                $this->replaceMountedAction('confirmarGasto', ['tipo' => $kind, 'datos' => [...$data, ...$extra]]);
            });
    }

    /** The second window: the reminder of what it costs. The only place that runs what is paid for. */
    public function confirmarGastoAction(): Action
    {
        return Action::make('confirmarGasto')->requiresConfirmation()->color('warning')->icon('heroicon-o-banknotes')
            ->modalHeading(__('casafari.gasto.recordatorio_titulo'))
            ->modalDescription(fn (array $arguments): string => __('casafari.gasto.recordatorio', ['precio' => self::priceOf((string) ($arguments['tipo'] ?? ''), (array) ($arguments['datos'] ?? []))])
                .' '.self::coverageOf((string) ($arguments['tipo'] ?? ''), (array) ($arguments['datos'] ?? [])))
            ->modalSubmitActionLabel(__('casafari.gasto.confirmar'))
            ->action(function (array $arguments, Action $action): void {
                abort_unless(self::mayRun(), 403);
                try {
                    $url = $this->runPaid((string) $arguments['tipo'], (array) $arguments['datos']);
                } catch (CasafariException $e) {
                    $this->refused($e);

                    return;
                }
                if ($url !== null) {
                    $action->redirect($url);
                } elseif ($this instanceof HasTable) {
                    $this->flushCachedTableRecords();
                }
            });
    }

    /** @param array<string, mixed> $data */
    private function runPaid(string $kind, array $data): ?string
    {
        $team = Filament::getTenant()?->getKey();
        $user = auth()->user();
        $zone = fn (): Zone => Zone::query()->where('team_id', $team)->findOrFail($data['zona_id'] ?? 0);

        if ($kind === 'particulares') {
            $once = $zone();
            PrivateSellers::refuseTwice($once);
            PrivateSellers::refuseToday($once);
            Notification::make()->info()->title(PrivateSellers::run($once, $user))->persistent()->send();

            return null;
        }
        if ($kind === 'diaria') {
            $daily = $zone();
            PrivateSellers::refuseTwice($daily);
            $days = array_values(array_intersect([1, 2, 3, 4, 5], array_map(intval(...), (array) ($data['dias'] ?? []))));
            abort_if($days === [], 422);
            PrivateSellers::locate($daily);   // free: a town CASAFARI does not know is not turned on
            $daily->forceFill(['diaria' => true, 'dias' => $days, 'fallos' => 0])->save();
            Notification::make()->success()->title(__('casafari.zonas.diaria_activada'))->send();

            return null;
        }
        if ($kind === 'corredor') {
            PrivateSellers::programCorridor((int) $team);
            Notification::make()->success()->title(__('casafari_captacion.corredor.activado'))->send();

            return null;
        }
        if ($kind === 'alerta') {
            $feed = self::feed($data, (int) $team);
            try {
                Alerts::start($feed, $user);
            } catch (CasafariException $e) {
                if ($feed->wasRecentlyCreated && in_array($e->reason, ['solape', 'lugar', 'limite'], true)) {
                    $feed->delete();   // refused before asking for it
                }
                throw $e;
            }
            Notification::make()->success()->title(__('casafari_captacion.alertas.creada'))->send();

            return null;
        }

        return ReportPage::getUrl(['informe' => match ($kind) {
            'anuncio' => Reports::fromLink((string) ($data['enlace'] ?? ''), (bool) ($data['valoracion'] ?? false), $team, $user),
            'cartera' => Reports::fromProperty(Property::query()->where('team_id', $team)->findOrFail($data['property_id'] ?? 0), $user),
            'zona' => Reports::fromPlace((int) ($data['location_id'] ?? 0), Casafari::placeName($data['location_id'] ?? null) ?? '#'.(int) ($data['location_id'] ?? 0),
                (string) ($data['operacion'] ?? 'sale'), (string) ($data['grupo'] ?? 'vivienda'), $team, $user),
            'herramienta' => Tools::run((string) ($data['h'] ?? ''), (array) ($data['datos'] ?? []), $team, $user),
        }]);
    }

    /**
     * The alert to start: one that was stopped, or a new one as it was written in the form.
     *
     * @param  array<string, mixed>  $data
     */
    private static function feed(array $data, int $team): Feed
    {
        if (isset($data['alerta_id'])) {
            return Feed::query()->where('team_id', $team)->whereNull('feed_id')->findOrFail($data['alerta_id']);
        }
        $events = array_values(array_intersect(Feed::EVENTS, (array) ($data['eventos'] ?? [])));
        $zones = Zone::query()->where('team_id', $team)->whereKey((array) ($data['zonas'] ?? []))->orderBy('nombre')->pluck('nombre', 'id');
        $limit = (int) round((float) ($data['tope'] ?? 0) / Spending::EUROS_PER_TOKEN);
        $operation = ($data['operacion'] ?? null) === 'rent' ? 'rent' : 'sale';
        abort_if($events === [] || $zones->isEmpty() || $limit < 1, 422);

        return Feed::query()->create(['team_id' => $team, 'operacion' => $operation, 'zonas' => $zones->keys()->all(), 'eventos' => $events, 'tope' => $limit,
            'nombre' => mb_strimwidth(__('casafari.operaciones.'.$operation).' · '.$zones->implode(', '), 0, 180, '…')]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: int, 1: int} the least and the most tokens it can take
     */
    private static function tokensOf(string $kind, array $data = []): array
    {
        $page = Casafari::cost('particulares');
        $fixed = fn (int $tokens): array => [$tokens, $tokens];

        return match ($kind) {
            'particulares', 'diaria' => [$page, $page * PrivateSellers::MAX_PAGES],
            'corredor' => self::corridorMonth(),
            'alerta' => $fixed(Casafari::cost('alerta_crear')),
            'anuncio' => $fixed(Casafari::cost('resolver', 'inmueble') + (($data['valoracion'] ?? false) ? Casafari::cost('comparables') : 0)),
            'cartera' => $fixed(Casafari::cost('comparables')),
            'zona' => $fixed(Casafari::cost('evolucion', 'precios', 'tiempos')),
            'herramienta' => $fixed(Tools::get((string) ($data['h'] ?? ''))['tokens']),
        };
    }

    /** @return array{0: int, 1: int} tokens a month of its five searches, low and high estimate */
    private static function corridorMonth(): array
    {
        $each = array_map(PrivateSellers::monthlyRange(...), PrivateSellers::corridor((int) Filament::getTenant()?->getKey()));

        return [array_sum(array_column($each, 0)), array_sum(array_column($each, 1))];
    }

    /** @param array<string, mixed> $data */
    private static function priceOf(string $kind, array $data = []): string
    {
        [$min, $max] = self::tokensOf($kind, $data);
        $days = max(1, count((array) ($data['dias'] ?? [])));   // a month has 20 to 23 working days

        if ($kind === 'corredor') {
            return __('casafari_captacion.corredor.precio', ['mes' => Spending::price($min, $max), 'primera' => Spending::euros(count(Territory::CORRIDOR) * Casafari::cost('particulares') * PrivateSellers::MAX_PAGES)]);
        }
        if ($kind === 'alerta') {
            return __('casafari_captacion.alertas.precio', ['alta' => Spending::price($min, $max), 'aviso' => Spending::euros(Casafari::cost('alerta')), 'tope' => number_format((float) ($data['tope'] ?? 0), 2, ',', '.').' €']);
        }

        return $kind === 'diaria'
            ? __('casafari.gasto.precio_diario', ['dia' => Spending::price($min, $max), 'mes' => Spending::price($min * 4 * $days, $max * (int) ceil(4.6 * $days))])
            : Spending::price($min, $max);
    }

    /**
     * Whether what is left covers it; for the corridor, which goes on month after month, for how many weeks.
     *
     * @param  array<string, mixed>  $data
     */
    private static function coverageOf(string $kind, array $data = []): string
    {
        [$min, $max] = self::tokensOf($kind, $data);
        $balance = Spending::balance();
        if ($kind !== 'corredor' || ! isset($balance['quedan']) || ! $balance['gratis']) {
            return Spending::coverage($max);
        }
        $weeks = array_unique(array_map(fn (int $month): int => (int) floor($balance['quedan'] / ($month * 12 / 52)), [$max, $min]));

        return __('casafari_captacion.corredor.saldo', ['quedan' => number_format($balance['quedan'], 0, ',', '.'), 'semanas' => implode('–', $weeks)]);
    }

    private function missingKey(): Callout
    {
        return Callout::make(__('casafari.sin_clave.titulo'))->warning()->visible(fn (): bool => ! Casafari::configured())
            ->description(fn (): HtmlString => new HtmlString(e(__('casafari.sin_clave.texto')).(ServiceProviders::canAccess()
                ? ' <a class="underline text-primary-600" href="'.e(ServiceProviders::tabUrl('casafari')).'">'.e(__('casafari.sin_clave.enlace')).'</a>' : '')));
    }

    private function placeField(): Select
    {
        return ToolForm::place('location_id')->label(__('casafari.zonas.lugar'))->required();
    }

    private function refused(CasafariException $e): void
    {
        Notification::make()->danger()->title($e->getMessage())->persistent()->send();
    }
}
