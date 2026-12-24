<?php

declare(strict_types=1);

namespace App\Casafari;

use App\Acquisition\NurturePlan;
use App\Casafari\Models\Lead;
use App\Casafari\Models\Zone;
use App\Models\User;
use App\Owners\SpanishIds;
use Illuminate\Support\Facades\DB;

/**
 * The daily inventory of homes their owners advertise (CASAFARI «Private Seller Leads»), to call them one by one about
 * that home. CASAFARI's terms (20.5) and the law ask for three things kept here: the owner is told where the data comes
 * from at the first contact, whoever objects is deleted and never comes back, and nothing is kept over 12 months.
 */
final class PrivateSellers
{
    /** Pages per zone and run. It sets the most a search can cost, which is what the person confirms. */
    public const MAX_PAGES = 4;

    /**
     * The daily zones, each once a day, on working days only (owner, 24/12/2026: nothing is spent on weekends and
     * holidays). The next working day picks up everything since the last search. Then the head of sales is told.
     */
    public static function runDaily(): void
    {
        if (! NurturePlan::isWorkingDay(NurturePlan::today())) {
            return;
        }
        $due = Zone::query()->where('diaria', true)->orderBy('id')->get()
            ->filter(fn (Zone $zone): bool => $zone->buscado_en === null || $zone->buscado_en->lt(Spending::start('diario')));
        foreach ($due->groupBy('team_id') as $teamId => $zones) {
            DailyReport::make($teamId, $zones->map(fn (Zone $zone): array => [$zone->nombre, self::run($zone, null)])->values()->all());
        }
    }

    /** Runs one zone and leaves what happened written on it. */
    public static function run(Zone $zone, ?User $user): string
    {
        $zone->forceFill(['buscado_en' => now()])->save();   // first: a failure is not repeated on the same day
        try {
            $r = self::search($zone, $user);
            $result = __($r['completo'] ? 'casafari.zonas.resultado' : 'casafari.zonas.resultado_parcial', $r);
        } catch (CasafariException $e) {
            $result = $e->getMessage();
        }
        $zone->forceFill(['ultimo_resultado' => mb_strimwidth($result, 0, 500, '…')])->save();

        return $result;
    }

    /**
     * Everything first seen since the last search, newest first, up to MAX_PAGES. What does not fit is left out, and
     * the result says so: going on would cost more than what was accepted.
     *
     * @return array{nuevos: int, repetidos: int, completo: bool}
     *
     * @throws CasafariException
     */
    private static function search(Zone $zone, ?User $user): array
    {
        $today = now('UTC')->startOfDay();
        $since = ($zone->buscado_hasta ?? $today->copy()->subDays(max(1, (int) $zone->dias_atras)))->max($today->copy()->subDays(89));
        $size = (Spending::balance()['gratis'] ?? true) ? 25 : 50;   // the most each plan gives per page: every page costs the same
        $new = $known = 0;
        $cursor = null;

        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $answer = Casafari::paid('particulares', array_filter([
                'location_id' => (int) $zone->location_id, 'since' => $since->toDateString(), 'operation' => $zone->operacion, 'page_size' => $size, 'cursor' => $cursor,
            ], fn ($v): bool => $v !== null), $zone->team_id, $user);
            foreach ($answer['listings'] ?? [] as $row) {
                $saved = self::store($zone, $row);
                $new += $saved === true ? 1 : 0;
                $known += $saved === false ? 1 : 0;
            }
            if (blank($cursor = $answer['next'] ?? null)) {
                break;
            }
        }
        $zone->forceFill(['buscado_hasta' => $today->toDateString()])->save();

        return ['nuevos' => $new, 'repetidos' => $known, 'completo' => blank($cursor)];
    }

    /**
     * The owner objects: their data goes away, in every advert of theirs, and only a keyed hash stays so that the next
     * search does not bring them back.
     */
    public static function object(Lead $lead): int
    {
        return DB::transaction(function () use ($lead): int {
            $leads = Lead::query()->where('team_id', $lead->team_id)
                ->where(fn ($q) => $q->whereKey($lead->getKey())->when($lead->telefono_hash, fn ($q, $hash) => $q->orWhere('telefono_hash', $hash)))->get();
            foreach ($leads as $row) {
                foreach (self::hashes($row->telefono, $row->email, $row->psl_id) as $hash) {
                    DB::table('clarto_casafari_objections')->insertOrIgnore(['team_id' => $row->team_id, 'hash' => $hash, 'created_at' => now()]);
                }
                $row->delete();
            }

            return $leads->count();
        });
    }

    public static function purgeExpired(): int
    {
        return Lead::query()->whereDate('borrar_en', '<=', now()->toDateString())->delete();
    }

    /**
     * @param  array<string, mixed>  $row
     * @return bool|null true = new, false = already here, null = left out (objected, or without id or link)
     */
    private static function store(Zone $zone, array $row): ?bool
    {
        $id = (string) ($row['id'] ?? '');
        $url = (string) ($row['url'] ?? '');
        if ($id === '' || ! preg_match('#^https?://#i', $url)) {
            return null;
        }
        $phone = self::text(data_get($row, 'contact.phone'), 60);
        $email = self::text(data_get($row, 'contact.email'), 190);
        if (DB::table('clarto_casafari_objections')->where('team_id', $zone->team_id)->whereIn('hash', self::hashes($phone, $email, $id))->exists()) {
            return null;
        }
        $number = fn (string $key): int|float|null => is_numeric($v = data_get($row, $key)) ? $v + 0 : null;

        // An advert already here only gets its price refreshed: its state and notes are the team's.
        $lead = Lead::query()->firstOrNew(['team_id' => $zone->team_id, 'psl_id' => $id]);
        $isNew = ! $lead->exists;
        $lead->precio = $number('price') ?? $lead->precio;
        if ($isNew) {
            $lead->fill([
                'zone_id' => $zone->getKey(), 'url' => $url, 'portal' => self::text($row['portal'] ?? null, 120),
                'visto_en' => (string) ($row['first_seen'] ?? now()->toDateString()), 'operacion' => ($row['operation'] ?? 'sale') === 'rent' ? 'rent' : 'sale',
                'tipo' => self::text($row['property_type'] ?? null, 40), 'superficie' => $number('area'), 'dormitorios' => $number('bedrooms'), 'banos' => $number('bathrooms'),
                'lat' => $number('coordinates.lat'), 'lng' => $number('coordinates.lon'), 'titulo' => self::text($row['title'] ?? null, 500),
                'nombre' => self::text(data_get($row, 'contact.name'), 190), 'telefono' => $phone, 'email' => $email,
                'telefono_hash' => self::hashes($phone, null, null)[0] ?? null, 'estado' => 'nuevo', 'borrar_en' => now()->addYear()->toDateString(),
            ]);
        }
        $lead->save();

        return $isNew;
    }

    /** @return list<string> */
    private static function hashes(?string $phone, ?string $email, ?string $listing): array
    {
        $values = array_filter(['tel' => SpanishIds::phoneKey($phone), 'mail' => mb_strtolower(trim((string) $email)), 'anuncio' => (string) $listing]);

        return array_values(array_map(fn (string $kind, string $value): string => hash_hmac('sha256', 'casafari|'.$kind.'|'.$value, (string) config('app.key')), array_keys($values), $values));
    }

    private static function text(mixed $value, int $max): ?string
    {
        return is_scalar($value) && trim((string) $value) !== '' ? mb_substr(trim((string) $value), 0, $max) : null;
    }
}
