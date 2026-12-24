<?php

declare(strict_types=1);

namespace App\Filament\Casafari;

use App\Casafari\Casafari;
use App\Casafari\CasafariException;
use App\Casafari\Models\Zone;
use App\Casafari\PrivateSellers;
use App\Casafari\Reports;
use App\Casafari\Spending;
use App\Filament\Pages\ServiceProviders;
use App\Intelligence\IntelligenceAccess;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Utilities\Get;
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
                Callout::make(fn (Get $get): string => __('casafari.gasto.coste', ['precio' => self::priceOf($kind, ['valoracion' => $get('valoracion'), 'dias' => $get('dias')])]))->info()
                    ->description(fn (Get $get): string => Spending::coverage(self::tokensOf($kind, ['valoracion' => $get('valoracion')])[1])),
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
                .' '.Spending::coverage(self::tokensOf((string) ($arguments['tipo'] ?? ''), (array) ($arguments['datos'] ?? []))[1]))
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
            Notification::make()->info()->title(PrivateSellers::run($zone(), $user))->persistent()->send();

            return null;
        }
        if ($kind === 'diaria') {
            $daily = $zone();
            $days = array_values(array_intersect([1, 2, 3, 4, 5], array_map(intval(...), (array) ($data['dias'] ?? []))));
            abort_if($days === [], 422);
            PrivateSellers::locate($daily);   // free: a town CASAFARI does not know is not turned on
            $daily->forceFill(['diaria' => true, 'dias' => $days])->save();
            Notification::make()->success()->title(__('casafari.zonas.diaria_activada'))->send();

            return null;
        }

        return ReportPage::getUrl(['informe' => match ($kind) {
            'anuncio' => Reports::fromLink((string) ($data['enlace'] ?? ''), (bool) ($data['valoracion'] ?? false), $team, $user),
            'cartera' => Reports::fromProperty(Property::query()->where('team_id', $team)->findOrFail($data['property_id'] ?? 0), $user),
            'zona' => Reports::fromPlace((int) ($data['location_id'] ?? 0), Casafari::placeName($data['location_id'] ?? null) ?? '#'.(int) ($data['location_id'] ?? 0),
                (string) ($data['operacion'] ?? 'sale'), (string) ($data['grupo'] ?? 'vivienda'), $team, $user),
        }]);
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
            'anuncio' => $fixed(Casafari::cost('resolver', 'inmueble') + (($data['valoracion'] ?? false) ? Casafari::cost('comparables') : 0)),
            'cartera' => $fixed(Casafari::cost('comparables')),
            'zona' => $fixed(Casafari::cost('evolucion', 'precios', 'tiempos')),
        };
    }

    /** @param array<string, mixed> $data */
    private static function priceOf(string $kind, array $data = []): string
    {
        [$min, $max] = self::tokensOf($kind, $data);
        $days = max(1, count((array) ($data['dias'] ?? [])));   // a month has 20 to 23 working days

        return $kind === 'diaria'
            ? __('casafari.gasto.precio_diario', ['dia' => Spending::price($min, $max), 'mes' => Spending::price($min * 4 * $days, $max * (int) ceil(4.6 * $days))])
            : Spending::price($min, $max);
    }

    private function missingKey(): Callout
    {
        return Callout::make(__('casafari.sin_clave.titulo'))->warning()->visible(fn (): bool => ! Casafari::configured())
            ->description(fn (): HtmlString => new HtmlString(e(__('casafari.sin_clave.texto')).(ServiceProviders::canAccess()
                ? ' <a class="underline text-primary-600" href="'.e(ServiceProviders::tabUrl('casafari')).'">'.e(__('casafari.sin_clave.enlace')).'</a>' : '')));
    }

    private function placeField(): Select
    {
        return Select::make('location_id')->label(__('casafari.zonas.lugar'))->helperText(__('casafari.zonas.lugar_ayuda'))->required()
            ->searchable()->searchDebounce(900)
            ->getSearchResultsUsing(function (string $search): array {
                try {
                    return Casafari::places($search);
                } catch (CasafariException $e) {
                    $this->refused($e);

                    return [];
                }
            })
            ->getOptionLabelUsing(fn (mixed $value): ?string => Casafari::placeName($value));
    }

    private function refused(CasafariException $e): void
    {
        Notification::make()->danger()->title($e->getMessage())->persistent()->send();
    }
}
