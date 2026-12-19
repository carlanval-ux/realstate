<?php

declare(strict_types=1);

namespace App\Intelligence\History;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Visits and offers of CLARTO's properties in one list (#187), whichever of the panel's two places recorded them:
 * the agenda and offers of the packages (real_estate_viewings, real_estate_offers) and the property follow-up
 * (clarto_property_updates, kind visita / oferta). Read only, always current: nothing is copied.
 *
 * The same visit or offer written in both places counts once: a follow-up visit on the same day as an agenda visit of
 * the same property, or a follow-up offer of the same amount within OFFER_DAYS of a registered one, is merged into it
 * (tambien_en says where else it was written).
 */
final class OwnActivity
{
    /** Days apart within which two offers of the same amount on the same property are the same offer. */
    public const OFFER_DAYS = 7;

    /**
     * @return array{visitas: list<array<string, mixed>>, ofertas: list<array<string, mixed>>}
     */
    public static function for(int $teamId, ?int $propertyId = null): array
    {
        $scope = fn ($q) => $q->where('team_id', $teamId)->whereNotNull('property_id')->when($propertyId !== null, fn ($q) => $q->where('property_id', $propertyId));
        $updates = $scope(DB::table('clarto_property_updates'))->whereIn('kind', ['visita', 'oferta'])->orderBy('id')->get();

        $visits = $scope(DB::table('real_estate_viewings'))->whereNull('deleted_at')->orderBy('starts_at')->get()
            ->map(fn ($v): array => ['property_id' => (int) $v->property_id, 'fecha' => CarbonImmutable::parse($v->starts_at), 'estado' => $v->no_show ? 'no_presentado' : (string) $v->status,
                'user_id' => $v->created_by, 'origen' => 'agenda', 'id' => (int) $v->id, 'tambien_en' => []])->all();
        foreach ($updates->where('kind', 'visita') as $u) {
            $when = CarbonImmutable::parse($u->visit_at ?? $u->created_at);
            $same = self::find($visits, fn (array $v): bool => $v['property_id'] === (int) $u->property_id && $v['fecha']->isSameDay($when));
            if ($same === null) {
                $visits[] = ['property_id' => (int) $u->property_id, 'fecha' => $when, 'estado' => $u->visit_status, 'user_id' => $u->created_by, 'origen' => 'seguimiento', 'id' => (int) $u->id, 'tambien_en' => []];
            } else {
                $visits[$same]['tambien_en'][] = ['origen' => 'seguimiento', 'id' => (int) $u->id];
            }
        }

        $offers = $scope(DB::table('real_estate_offers'))->whereNull('deleted_at')->orderBy('id')->get()
            ->map(fn ($o): array => ['property_id' => (int) $o->property_id, 'fecha' => CarbonImmutable::parse($o->offered_at ?? $o->created_at), 'importe' => (float) $o->amount,
                'estado' => (string) $o->status, 'user_id' => $o->created_by, 'origen' => 'ofertas', 'id' => (int) $o->id, 'tambien_en' => []])->all();
        foreach ($updates->where('kind', 'oferta') as $u) {
            $when = CarbonImmutable::parse($u->created_at);
            $amount = $u->price === null ? null : (float) $u->price;
            $same = $amount === null ? null : self::find($offers, fn (array $o): bool => $o['property_id'] === (int) $u->property_id
                && abs($o['importe'] - $amount) < 1 && abs($o['fecha']->diffInDays($when)) <= self::OFFER_DAYS);
            if ($same === null) {
                $offers[] = ['property_id' => (int) $u->property_id, 'fecha' => $when, 'importe' => $amount, 'estado' => $u->status, 'user_id' => $u->created_by, 'origen' => 'seguimiento', 'id' => (int) $u->id, 'tambien_en' => []];
            } else {
                $offers[$same]['tambien_en'][] = ['origen' => 'seguimiento', 'id' => (int) $u->id];
            }
        }

        $sort = fn (array $rows): array => collect($rows)->sortBy(fn (array $r): string => $r['fecha']->toIso8601String())->values()->all();

        return ['visitas' => $sort($visits), 'ofertas' => $sort($offers)];
    }

    /** @param list<array<string, mixed>> $rows */
    private static function find(array $rows, \Closure $match): ?int
    {
        foreach ($rows as $i => $row) {
            if ($match($row)) {
                return $i;
            }
        }

        return null;
    }
}
