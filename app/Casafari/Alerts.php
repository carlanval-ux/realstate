<?php

declare(strict_types=1);

namespace App\Casafari;

use App\Casafari\Models\Call;
use App\Casafari\Models\Feed;
use App\Casafari\Models\Lead;
use App\Casafari\Models\Zone;
use App\Models\User;
use App\Support\ProviderSettings;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * CASAFARI's alerts (REST, https://developers.casafari.com/docs/alerts): private sellers only, in the places already
 * chosen. Creating one costs 25 tokens and each notice 1, sent without asking: so each feed has its own monthly limit,
 * and it is deleted there when it or the panel's limit is reached.
 */
final class Alerts
{
    /** Seconds a delivery's date may be off (Standard Webhooks). */
    private const WINDOW = 300;

    /** How the names of ours start at CASAFARI, with our number after it. */
    private const MARK = 'CLARTO #';

    /** Ids of alerts of ours the panel lost track of: they are deleted there. */
    private const STRAY = 'casafari.alertas_sueltas';

    /** Creates it and, the first time, tells CASAFARI where to send the notices (free). */
    public static function start(Feed $feed, User $user): void
    {
        $lock = Cache::lock('casafari.alerta.'.$feed->getKey(), 120);
        if (! $lock->get()) {
            throw new CasafariException(__('casafari.errores.en_marcha'), 'en_marcha');
        }
        try {
            self::create($feed->refresh(), $user, wasHere: ! $feed->wasRecentlyCreated);
        } finally {
            $lock->release();
        }
    }

    /** @param bool $wasHere it was tried before: CASAFARI may have it already although it did not answer */
    private static function create(Feed $feed, User $user, bool $wasHere): void
    {
        if ($feed->feed_id !== null) {
            return;
        }
        $zones = Zone::query()->where('team_id', $feed->team_id)->findMany($feed->zonas);
        if ($zones->isEmpty()) {
            throw new CasafariException(__('casafari_captacion.alertas.sin_lugar'), 'lugar');
        }
        // What a search already brings would be paid for twice.
        $searched = in_array('new', $feed->eventos, true) ? $zones->first(fn (Zone $zone): bool => Territory::clash($zone->replicate()->forceFill(['operacion' => $feed->operacion])) !== null) : null;
        if ($searched !== null) {
            throw new CasafariException(__('casafari_captacion.alertas.ya_se_busca', ['lugar' => $searched->nombre]), 'solape');
        }
        $places = $zones->map(PrivateSellers::locate(...))->unique()->values()->all();
        if (blank(config('services.casafari.webhook_secret'))) {
            self::connect($user);
        }
        $name = self::MARK.$feed->getKey().' · '.$feed->nombre;
        $there = $wasHere ? collect(Casafari::manage('GET', '/alerts/feeds')['feeds'] ?? [])->firstWhere('feed_name', $name) : null;
        $answer = $there ?? Casafari::paid('alerta_crear', ['feed_name' => $name, 'filters' => [
            'business_type' => $feed->operacion, 'location_ids' => $places, 'private' => true, 'alert_subtypes' => $feed->eventos,
        ]], $feed->team_id, $user, ['feed_id' => $feed->getKey()]);
        $feed->forceFill(['feed_id' => (int) ($answer['feed_id'] ?? $answer['id'] ?? 0) ?: null, 'parada_por' => null])->save();
        if ($feed->feed_id === null) {
            throw new CasafariException(__('casafari_captacion.alertas.sin_numero'), 'sin_numero');
        }
    }

    /** A live alert that already brings the new adverts of a place. */
    public static function covering(Zone $zone): ?Feed
    {
        return Feed::query()->where('team_id', $zone->team_id)->whereNotNull('feed_id')->get()
            ->first(fn (Feed $feed): bool => in_array('new', $feed->eventos, true) && in_array($zone->operacion, [null, $feed->operacion], true)
                && Zone::query()->findMany($feed->zonas)->contains(fn (Zone $other): bool => Territory::overlap($zone, $other->replicate()->forceFill(['operacion' => $feed->operacion]))));
    }

    /** Free. CASAFARI has no pause: it is deleted there and what it brought stays here. */
    public static function stop(Feed $feed, string $why): void
    {
        if ($feed->feed_id !== null) {
            try {
                Casafari::manage('DELETE', '/alerts/feeds/'.$feed->feed_id);
            } catch (CasafariException $e) {
                if ($e->reason !== 'not_found') {
                    throw $e;
                }
            }
        }
        $feed->forceFill(['feed_id' => null, 'parada_por' => $why])->save();
    }

    /** Every few minutes: whichever has reached its limit, or the panel's, is stopped. What fails is tried again. */
    public static function enforceLimits(): void
    {
        $over = Spending::limit() > 0 && Spending::spent('mensual') >= Spending::limit();
        foreach (Feed::query()->whereNotNull('feed_id')->get() as $feed) {
            if ($over || $feed->spentThisMonth() >= $feed->tope) {
                rescue(fn () => self::stop($feed, $over ? 'limite' : 'tope'), report: true);
                if ($feed->feed_id === null) {
                    Spending::tellAdmins(__('casafari_captacion.alertas.parada_titulo', ['nombre' => $feed->nombre]), __('casafari_captacion.alertas.parada_por.'.($over ? 'limite' : 'tope')));
                }
            }
        }
        foreach (array_diff(Cache::pull(self::STRAY, []), Feed::query()->whereNotNull('feed_id')->pluck('feed_id')->all()) as $stray) {
            rescue(fn () => Casafari::manage('DELETE', '/alerts/feeds/'.$stray), report: true);   // if it fails, its next notice brings it back here
        }
        DB::table('clarto_casafari_deliveries')->where('created_at', '<', now()->subDays(30))->delete();
    }

    /** @return array{0: int, 1: string} HTTP status and what was done with one delivery */
    public static function receive(string $body, ?string $id, ?string $timestamp, ?string $signature): array
    {
        if (! self::signed($body, (string) $id, (string) $timestamp, (string) $signature)) {
            return [401, 'firma'];
        }
        $alert = json_decode($body, true);
        if (! is_array($alert)) {
            return [422, 'cuerpo'];
        }

        return DB::transaction(function () use ($alert, $id): array {
            if (DB::table('clarto_casafari_deliveries')->insertOrIgnore(['webhook_id' => mb_substr((string) $id, 0, 190), 'created_at' => now()]) === 0) {
                return [200, 'repetida'];
            }
            $matched = collect((array) ($alert['matched_feeds'] ?? []))->filter(fn (mixed $one): bool => is_array($one));
            $feeds = Feed::query()->whereIn('feed_id', $matched->pluck('feed_id')->map(intval(...)))->orderBy('id')->get();
            $feed = $feeds->first();
            $new = $feed !== null ? self::keep($feed, $alert) : null;
            foreach ($feeds->where('team_id', '!==', $feed?->team_id)->unique('team_id') as $other) {
                self::keep($other, $alert);   // another company of ours that follows the same: the notice is paid for once
            }
            // One token for each notice, whatever it brings.
            Call::query()->create(['team_id' => $feed?->team_id, 'operacion' => 'alerta', 'tokens' => 1, 'resultado' => 'ok', 'feed_id' => $feed?->getKey(), 'nuevos' => $new === true ? 1 : 0, 'repetidos' => $new === false ? 1 : 0]);
            if ($feed === null) {
                Log::warning('CASAFARI: alert of a feed the panel does not know');
                $strays = $matched->filter(fn (array $one): bool => is_string($one['feed_name'] ?? null) && str_starts_with($one['feed_name'], self::MARK))->pluck('feed_id')->map(intval(...))->all();
                if ($strays !== []) {
                    Cache::forever(self::STRAY, array_values(array_unique([...Cache::get(self::STRAY, []), ...$strays])));
                }

                return [200, 'desconocida'];
            }
            $feed->forceFill(['recibidas' => $feed->recibidas + 1, 'ultima_en' => now()])->save();

            return [200, $new === true ? 'nuevo' : 'anotada'];
        });
    }

    /**
     * What happened, on the advert it is about. Only new ones and price cuts bring adverts we did not have.
     *
     * @param  array<string, mixed>  $alert
     * @return bool|null as PrivateSellers::store()
     */
    private static function keep(Feed $feed, array $alert): ?bool
    {
        if (($alert['is_private_property'] ?? null) !== true) {
            return null;
        }
        $event = (string) ($alert['alert_subtype'] ?? '');
        $text = fn (mixed $value): ?string => is_scalar($value) ? (string) $value : null;
        $url = (string) $text($alert['url'] ?? null);
        $zip = $alert['zip_code'] ?? null;
        $row = [
            'id' => 'alerta_'.(int) ($alert['listing_id'] ?? 0), 'url' => $url, 'portal' => $text($alert['source_name'] ?? null),
            'first_seen' => mb_substr((string) $text($alert['created_at'] ?? null), 0, 10), 'operation' => $feed->operacion,
            'property_type' => $text($alert['type'] ?? $alert['type_group'] ?? null), 'price' => $alert[$feed->operacion.'_price'] ?? $alert[$feed->operacion.'_price_base'] ?? null,
            'area' => $alert['total_area'] ?? $alert['living_area'] ?? null, 'bedrooms' => $alert['bedrooms'] ?? null, 'bathrooms' => $alert['bathrooms'] ?? null,
            'location_id' => data_get($alert, 'location.location_id'), 'coordinates' => ['lat' => data_get($alert, 'coordinates.latitude'), 'lon' => data_get($alert, 'coordinates.longitude')],
            'title' => $text($alert['title'] ?? null), 'contact' => (array) ($alert['contacts_info'] ?? []), 'zip' => $text(is_array($zip) ? reset($zip) : $zip),
            'price_before' => $event === 'price_down' || $event === 'price_up' ? ($alert['old_value'] ?? null) : null,
        ];
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $row['first_seen'])) {
            $row['first_seen'] = now()->toDateString();
        }
        if (in_array($event, ['new', 'price_down', 'price_up'], true)) {
            return PrivateSellers::store($feed->team_id, $row, origin: 'alerta', onlyKnown: $event === 'price_up');
        }

        return Lead::query()->where('team_id', $feed->team_id)->where(fn ($q) => $q->where('url', $url)->orWhere('psl_id', $row['id']))->update(['retirado_en' => now()->toDateString()]) > 0 ? false : null;
    }

    /** CASAFARI gives the secret that signs its notices only here: it is kept encrypted with the key. */
    private static function connect(User $user): void
    {
        $answer = Casafari::manage('PUT', '/alerts/webhooks', ['url' => rtrim((string) config('app.url'), '/').route('casafari.alertas', absolute: false)]);
        $find = fn (array $answer): ?string => collect(Arr::dot($answer))->first(fn (mixed $value): bool => is_string($value) && str_starts_with($value, 'whsec_'));
        // It is shown only the first time: if there was a webhook already, a new one is asked for.
        $secret = $find($answer) ?? $find(Casafari::manage('POST', '/alerts/webhooks/rotate-secret'));
        if ($secret === null) {
            throw new CasafariException(__('casafari_captacion.alertas.sin_secreto'), 'sin_secreto');
        }
        ProviderSettings::save('casafari', ['webhook_secret' => $secret], (string) $user->name);
        config(['services.casafari.webhook_secret' => $secret]);
    }

    /** Standard Webhooks v1: «v1,<base64>» of HMAC-SHA256 over «id.timestamp.body»; there may be one for each live secret. */
    private static function signed(string $body, string $id, string $timestamp, string $signature): bool
    {
        $secret = (string) config('services.casafari.webhook_secret');
        $key = base64_decode((string) preg_replace('/^whsec_/', '', $secret), true);
        if ($secret === '' || $key === false || $key === '' || $id === '' || ! ctype_digit($timestamp) || abs(now()->getTimestamp() - (int) $timestamp) > self::WINDOW) {
            return false;
        }
        $expected = 'v1,'.base64_encode(hash_hmac('sha256', $id.'.'.$timestamp.'.'.$body, $key, true));
        $ok = false;
        foreach (explode(' ', $signature) as $one) {
            $ok = hash_equals($expected, $one) || $ok;
        }

        return $ok;
    }
}
