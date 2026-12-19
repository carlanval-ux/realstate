<?php

declare(strict_types=1);

namespace App\Intelligence\History;

use App\Intelligence\Data\Contracts\Provenance;
use App\Intelligence\Data\Models\Listing;
use App\Intelligence\Data\Models\ListingEvent;
use App\Intelligence\Data\Models\Source;
use App\Intelligence\Data\Models\Transaction;
use App\Intelligence\Data\Providers\ClartoInventory;
use App\Intelligence\IntelligenceAccess;
use App\Models\DealClosing;
use App\Modules\ClartoModules;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Liberu\RealEstate\Properties\Domain\PropertyStatus;
use Liberu\RealEstate\Properties\Models\Property;
use Liberu\RealEstate\Properties\Models\PropertyHistory;

/**
 * CLARTO's own history from day one (#187, docs/clarto/inteligencia-inmobiliaria.md §8), built only from what the panel
 * already records — nobody types anything twice:
 *
 *  - real_estate_property_history (written by the panel's own edit and status actions) → clarto_ii_listing_events:
 *    alta (first time on the market, at the price it went out with), precio (each change while on the market, with
 *    the previous price), retirada (off the market: withdrawn, archived, sold, let or deleted) and reaparicion, each with
 *    its date and author;
 *  - clarto_deal_closings with a deed (completion_on) and a final price, not forfeited → clarto_ii_transactions
 *    (origen clarto, evidencia cierre_clarto) with the starting price, the published one, the final one, the dates and
 *    the days to the arras and to the sale. A listing «retirada» alone is never a sale (§3).
 *
 * The property is referenced, not copied: its clarto_ii_listings row only carries property_id, operation, type, state
 * and current price. syncProperty() rebuilds a property's events from its history each time, so live recording
 * (observers below) and the reload command (`clarto:inteligencia-historico`) always agree and are idempotent.
 */
final class OwnHistory
{
    public const LICENCE = ClartoInventory::LICENCE_OWN;

    /** clarto_ii_listings.id_externo of a property of the portfolio. */
    public static function externalId(int $propertyId): string
    {
        return 'property:'.$propertyId;
    }

    /** Is a property with this status on the market (published, available, under offer…)? */
    public static function isOnMarket(?string $status): bool
    {
        return PropertyStatus::tryFrom((string) $status)?->isPublic() ?? false;
    }

    /**
     * Live recording: every new line of a property's history and every saved closing updates its record. Never breaks
     * the panel action that caused it (an error is reported and the nightly reload catches up), and does nothing while
     * the module is switched off (the reload rebuilds everything from the panel's history when it is switched on).
     */
    public static function observe(): void
    {
        PropertyHistory::created(fn (PropertyHistory $h) => self::safely(fn () => self::syncProperty((int) $h->property_id)));
        DealClosing::saved(fn (DealClosing $c) => self::safely(fn () => self::syncProperty((int) $c->property_id)));
    }

    /**
     * Rebuilds one property's listing, events and own transactions from the panel.
     *
     * @return array{eventos: int, operaciones: int}
     */
    public static function syncProperty(int $propertyId): array
    {
        $property = Property::withTrashed()->with('city')->find($propertyId);
        if ($property === null) {
            return ['eventos' => 0, 'operaciones' => 0];
        }
        $history = PropertyHistory::query()->where('property_id', $propertyId)->orderBy('created_at')->orderBy('id')->get();
        $events = self::events($property, $history);
        $closings = DealClosing::query()->where('property_id', $propertyId)->orderBy('id')->get();
        $source = Source::key('clarto');

        return DB::transaction(function () use ($property, $events, $closings, $source): array {
            $listing = Listing::query()->where(['source_id' => $source->id, 'id_externo' => self::externalId((int) $property->getKey())])->first();
            if ($events === [] && $listing === null && $closings->isEmpty()) {
                return ['eventos' => 0, 'operaciones' => 0];   // never on the market and never closed: nothing to record
            }
            $last = end($events) ?: null;
            $first = $events[0] ?? null;
            $listing ??= new Listing(['source_id' => $source->id, 'id_externo' => self::externalId((int) $property->getKey())]);
            $listing->fill([
                'team_id' => $property->team_id, 'property_id' => $property->getKey(),
                'operacion' => ClartoInventory::attributes($property, null, null)['operacion'], 'tipologia' => ClartoInventory::type($property),
                'estado' => match ($last['tipo'] ?? null) {
                    'retirada' => 'retirado', 'reaparicion' => 'reaparecido', default => 'activo'
                },
                'precio' => $property->price, 'publicado_en' => $first['fecha'] ?? null,
                'retirado_en' => ($last['tipo'] ?? null) === 'retirada' ? $last['fecha'] : null,
                'procedencia' => Provenance::Observado, 'obtenido_en' => $first['registrado'] ?? now(), 'licencia' => self::LICENCE, 'simulado' => false,
            ])->save();

            ListingEvent::query()->where('listing_id', $listing->getKey())->delete();
            foreach ($events as $e) {
                ListingEvent::query()->create([
                    'listing_id' => $listing->getKey(), 'team_id' => $property->team_id, 'tipo' => $e['tipo'], 'fecha' => $e['fecha'],
                    'precio' => $e['precio'], 'precio_anterior' => $e['precio_anterior'], 'user_id' => $e['user_id'],
                    'procedencia' => Provenance::Observado, 'obtenido_en' => $e['registrado'], 'licencia' => self::LICENCE,
                ]);
            }

            return ['eventos' => count($events), 'operaciones' => self::closings($property, $listing, $first, $closings, $source)];
        });
    }

    /**
     * The market events of a property from its panel history, in order.
     *
     * @param  Collection<int, PropertyHistory>  $history
     * @return list<array{tipo: string, fecha: string, precio: ?float, precio_anterior: ?float, user_id: ?int, registrado: CarbonImmutable}>
     */
    public static function events(Property $property, Collection $history): array
    {
        $at = fn (PropertyHistory $h): CarbonImmutable => CarbonImmutable::parse($h->created_at);
        $priceChanges = $history->filter(fn (PropertyHistory $h): bool => $h->event === 'updated' && is_array($h->changes['price'] ?? null));
        // The price at a moment: the one a later change started from, else today's.
        $priceAt = function (CarbonImmutable $moment) use ($priceChanges, $at, $property): ?float {
            $next = $priceChanges->first(fn (PropertyHistory $h): bool => $at($h)->greaterThan($moment));
            $price = $next === null ? $property->price : $next->changes['price']['from'];

            return is_numeric($price) ? (float) $price : null;
        };

        $events = [];
        $onMarket = false;
        $published = false;
        $add = function (string $type, CarbonImmutable $when, ?float $price, ?float $previous, mixed $user) use (&$events): void {
            $events[] = ['tipo' => $type, 'fecha' => $when->toDateString(), 'precio' => $price, 'precio_anterior' => $previous, 'user_id' => is_numeric($user) ? (int) $user : null, 'registrado' => $when];
        };
        // Published before the panel kept status history (or loaded without it): its alta is the publication date.
        $status = $property->status instanceof \BackedEnum ? $property->status->value : (string) $property->status;
        $fallback = ! $history->contains(fn (PropertyHistory $h): bool => $h->event === 'status_changed' && self::isOnMarket($h->changes['to'] ?? null))
            && ($property->published_at !== null || self::isOnMarket($status)) ? CarbonImmutable::parse($property->published_at ?? $property->created_at) : null;
        foreach ($history as $h) {
            $when = $at($h);
            if ($fallback !== null && $when->greaterThanOrEqualTo($fallback)) {
                $add('alta', $fallback, $priceAt($fallback), null, $property->created_by);
                $onMarket = $published = true;
                $fallback = null;
            }
            if ($h->event === 'status_changed') {
                $to = (string) ($h->changes['to'] ?? '');
                if (self::isOnMarket($to) && ! $onMarket) {
                    $add($published ? 'reaparicion' : 'alta', $when, $priceAt($when), null, $h->actor_id);
                    $onMarket = $published = true;
                } elseif (! self::isOnMarket($to) && $onMarket) {
                    $add('retirada', $when, $priceAt($when), null, $h->actor_id);
                    $onMarket = false;
                }
            } elseif ($h->event === 'updated' && $onMarket && is_array($h->changes['price'] ?? null)) {
                $from = $h->changes['price']['from'] ?? null;
                $to = $h->changes['price']['to'] ?? null;
                if (is_numeric($to) && (float) $to !== (is_numeric($from) ? (float) $from : null)) {
                    $add('precio', $when, (float) $to, is_numeric($from) ? (float) $from : null, $h->actor_id);
                }
            } elseif ($h->event === 'deleted' && $onMarket) {
                $add('retirada', $when, $priceAt($when), null, $h->actor_id);
                $onMarket = false;
            }
        }

        if ($fallback !== null) {
            $add('alta', $fallback, $priceAt($fallback), null, $property->created_by);
        }

        return $events;
    }

    /** Every property of a team (or of all teams), rebuilt. @return array{inmuebles: int, eventos: int, operaciones: int} */
    public static function syncAll(?int $teamId = null): array
    {
        $totals = ['inmuebles' => 0, 'eventos' => 0, 'operaciones' => 0];
        Property::withTrashed()->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId))->orderBy('id')->pluck('id')
            ->each(function (int $id) use (&$totals): void {
                $done = self::syncProperty($id);
                $totals['inmuebles']++;
                $totals['eventos'] += $done['eventos'];
                $totals['operaciones'] += $done['operaciones'];
            });

        return $totals;
    }

    /**
     * Closings with a deed and a final price become own transactions; a forfeited or unfinished one leaves none.
     *
     * @param  array<string, mixed>|null  $alta
     * @param  Collection<int, DealClosing>  $closings
     */
    private static function closings(Property $property, Listing $listing, ?array $alta, Collection $closings, Source $source): int
    {
        $done = 0;
        $terms = DB::table('clarto_property_terms')->where('property_id', $property->getKey())->first(['cadastral_reference', 'sale_price']);
        $attributes = ClartoInventory::attributes($property, $terms?->cadastral_reference, null);
        foreach ($closings as $c) {
            $closed = $c->forfeited_on === null && $c->completion_on !== null && $c->final_price !== null;
            if (! $closed) {
                Transaction::query()->where('deal_closing_id', $c->getKey())->where('origen', 'clarto')->delete();

                continue;
            }
            $start = $alta['precio'] ?? (is_numeric($terms?->sale_price) ? (float) $terms->sale_price : ($c->listed_price === null ? null : (float) $c->listed_price));
            $startDate = $alta === null ? null : CarbonImmutable::parse($alta['fecha']);
            $final = (float) $c->final_price;
            $days = fn ($date): ?int => $startDate === null || $date === null ? null : (int) $startDate->diffInDays(CarbonImmutable::parse($date)->startOfDay(), false);
            $row = Transaction::query()->firstOrNew(['deal_closing_id' => $c->getKey(), 'origen' => 'clarto']);
            $row->fill([
                'team_id' => $property->team_id, 'source_id' => $source->id, 'evidencia' => 'cierre_clarto', 'listing_id' => $listing->getKey(),
                'property_id' => $property->getKey(), 'operacion' => $c->operation === DealClosing::RENT ? 'alquiler' : 'venta', 'tipologia' => $attributes['tipologia'],
                'precio' => $final, 'fecha_cierre' => $c->completion_on,
                ...collect($attributes)->only(['superficie_construida', 'superficie_construida_origen', 'superficie_util', 'superficie_util_origen', 'referencia_catastral', 'codigo_postal', 'municipio_ine', 'lat', 'lng'])->all(),
                'atributos' => [
                    'precio_salida' => $start, 'fecha_salida' => $startDate?->toDateString(),
                    'precio_publicado' => $c->listed_price === null ? null : (float) $c->listed_price,
                    'fecha_arras' => $c->deposit_on?->toDateString(),
                    'dias_hasta_arras' => $days($c->deposit_on), 'dias_hasta_venta' => $days($c->completion_on),
                    'diferencia_salida' => $start ? round(($final - $start) / $start, 4) : null,
                ],
                'procedencia' => Provenance::Observado, 'obtenido_en' => $c->updated_at ?? now(), 'licencia' => self::LICENCE, 'simulado' => false,
            ])->save();
            $done++;
        }

        return $done;
    }

    private static function safely(Closure $work): void
    {
        if (ClartoModules::enabled(IntelligenceAccess::MODULE)) {
            rescue($work);
        }
    }
}
