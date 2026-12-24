<?php

declare(strict_types=1);

namespace App\Casafari;

use App\Acquisition\NurturePlan;
use App\Casafari\Models\Lead;
use App\Casafari\Models\Zone;
use App\Models\User;
use App\Owners\SpanishIds;
use App\Valuations\InHouseEstimator;
use App\Valuations\Municipalities;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * The daily inventory of homes their owners advertise (CASAFARI «Private Seller Leads»), to call them one by one about
 * that home. CASAFARI's terms (20.5) and the law ask for three things kept here: the owner is told where the data comes
 * from at the first contact, whoever objects is deleted and never comes back, and nothing is kept over 12 months.
 */
final class PrivateSellers
{
    /** Pages per zone and run. It sets the most a search can cost, which is what the person confirms. */
    public const MAX_PAGES = 4;

    private const MAP = 'https://www.cartociudad.es/geocoder/api/geocoder/reverseGeocode';

    /**
     * CASAFARI's comarcas (24/12/2026; it has none in Castellón): one search, at the price of a town. Theirs is the only way
     * to get Sagunto and Puerto de Sagunto together, which for CASAFARI are two towns.
     *
     * @var array<string, array{0: int, 1: string}> our code => CASAFARI's place, name
     */
    public const COMARCAS = [
        '46C01' => [3681491, 'Camp de Morvedre'], '46C02' => [3681492, 'El Camp de Tùria'], '46C03' => [3681493, 'El Rincón de Ademuz'],
        '46C04' => [3681494, 'El Valle de Ayora'], '46C05' => [3681495, 'Hoya de Buñol'], '46C06' => [3681496, "L'Horta Nord"],
        '46C07' => [3681497, "L'Horta Oest"], '46C08' => [3681498, "L'Horta Sud"], '46C09' => [3681499, 'La Canal de Navarrés'],
        '46C10' => [3681500, 'La Costera'], '46C11' => [3681501, "La Plana d'Utiel"], '46C12' => [3681502, "La Vall d'Albaida"],
        '46C13' => [3681503, 'Los Serranos'], '46C14' => [3681504, 'Ribera Alta'], '46C15' => [3681505, 'Ribera Baixa'],
        '46C16' => [3681506, 'Safor'],
        '03C01' => [505546, 'Comtat'], '03C02' => [3681533, 'Alt Vinalopó'], '03C03' => [3681534, 'Baix Segura'],
        '03C04' => [3681535, 'Baix Vinalopó'], '03C05' => [3681537, "L'Alacantí"], '03C06' => [3681538, "L'Alcoià"],
        '03C07' => [3681539, 'Marina Alta'], '03C08' => [3681540, 'Marina Baixa'], '03C09' => [3681541, 'Vinalopó Mitjà'],
    ];

    /**
     * The zones turned on whose turn it is, on working days only (owner, 24/12/2026: nothing is spent on weekends and
     * holidays). Each search picks up everything since the last one. Then whoever was chosen is told.
     */
    public static function runDaily(): void
    {
        if (! NurturePlan::isWorkingDay(NurturePlan::today())) {
            return;
        }
        $due = Zone::query()->where('diaria', true)->orderBy('id')->get()
            ->filter(self::due(...));
        foreach ($due->groupBy('team_id') as $teamId => $zones) {
            DailyReport::make($teamId, $zones->map(fn (Zone $zone): array => [$zone->nombre, self::run($zone, null)])->values()->all());
        }
    }

    /** One of its weekdays has come since its last search. So what falls on a holiday is done the next working day. */
    private static function due(Zone $zone): bool
    {
        $day = NurturePlan::today()->subDays(6);
        $last = $zone->buscado_en?->copy()->timezone('Europe/Madrid')->toDateString() ?? '';
        for ($i = 0; $i < 7; $i++, $day = $day->addDay()) {
            if ($day->toDateString() > $last && in_array($day->dayOfWeekIso, $zone->dias, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * CASAFARI's place for a zone chosen by its town, comarca or province, asked for once.
     * ponytail: its docs name city and country, not comarca or province; if it refuses them (free of charge), offer only towns.
     */
    public static function locate(Zone $zone): int
    {
        if ($zone->location_id === null) {
            $province = SpanishIds::PROVINCES[$zone->ine] ?? null;
            $zone->forceFill(['location_id' => self::COMARCAS[$zone->ine][0] ?? ($province !== null ? Casafari::town($province, 'province') : Casafari::town((string) $zone->nombre))])->save();
        }

        return (int) $zone->location_id;
    }

    /** New adverts a day in a zone, over what has been searched (30 days at most); null before its first search. */
    public static function volume(Zone $zone): ?float
    {
        if ($zone->buscado_desde === null || $zone->buscado_hasta === null) {
            return null;
        }
        $from = $zone->buscado_desde->max($zone->buscado_hasta->copy()->subDays(30));

        return Lead::query()->where('zone_id', $zone->getKey())->whereDate('visto_en', '>=', $from->toDateString())->count() / max(1, $from->diffInDays($zone->buscado_hasta));
    }

    /**
     * Tokens a month of searching those weekdays with that many adverts a day (21 working days: 4.2 of each). Each search
     * reads the days since the one before and that day again: two on a Tuesday, four on a Monday, eight once a week.
     *
     * @param  list<int>  $weekdays
     */
    public static function monthlyTokens(?float $volume, array $weekdays = [1, 2, 3, 4, 5]): int
    {
        sort($weekdays);
        $pages = 0;
        foreach ($weekdays as $i => $day) {
            $days = 1 + ($i === 0 ? $day + 7 - end($weekdays) : $day - $weekdays[$i - 1]);
            $pages += min(self::MAX_PAGES, max(1, (int) ceil(($volume ?? 0) * $days / self::pageSize())));
        }

        return (int) round(Casafari::cost('particulares') * 4.2 * $pages);
    }

    /** The most each plan gives per page: every page costs the same. */
    private static function pageSize(): int
    {
        return (Spending::balance()['gratis'] ?? true) ? 25 : 50;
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
        self::fillTowns();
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
        $location = self::locate($zone);
        $size = self::pageSize();
        $oldest = $today->toDateString();
        $new = $known = 0;
        $cursor = null;

        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $answer = Casafari::paid('particulares', array_filter([
                'location_id' => $location, 'since' => $since->toDateString(), 'operation' => $zone->operacion, 'page_size' => $size, 'cursor' => $cursor,
            ], fn ($v): bool => $v !== null), $zone->team_id, $user);
            foreach ($answer['listings'] ?? [] as $row) {
                $saved = self::store($zone, $row);
                $oldest = min($oldest, (string) ($row['first_seen'] ?? $oldest));
                $new += $saved === true ? 1 : 0;
                $known += $saved === false ? 1 : 0;
            }
            if (blank($cursor = $answer['next'] ?? null)) {
                break;
            }
        }
        $zone->forceFill(['buscado_hasta' => $today->toDateString(), 'buscado_desde' => $zone->buscado_desde ?? (blank($cursor) ? $since->toDateString() : $oldest)])->save();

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

    /**
     * The town of each advert, and the neighbourhood when it is known. At once from its coordinates, with the State's
     * free map; then with CASAFARI's own place, which is surer next to a boundary because the coordinates come rounded.
     * CASAFARI's go a few each time (after a search and every hour): each one counts among the requests it allows
     * (Free: 10 places a day and 300 requests a week, searches included). Neither costs tokens.
     */
    public static function fillTowns(int $onFreePlan = 3): void
    {
        self::fillFromMap();
        $places = Lead::query()->whereNotNull('location_id')->groupBy('location_id')->orderByRaw('min(ciudad is not null), max(id) desc')->limit(1000)->pluck('location_id')
            ->filter(fn (int $id): bool => Casafari::knownTown($id) === null);
        foreach ($places->take(self::pageSize() === 25 ? $onFreePlan : 12) as $id) {
            try {
                $town = Casafari::townOf($id);
            } catch (CasafariException) {
                Casafari::postponeTown($id);

                return;
            }
            if ($town['ciudad'] !== '') {
                Lead::query()->where('location_id', $id)->update($town);
            }
        }
    }

    /** Town and neighbourhood of the adverts with coordinates, from CartoCiudad (Instituto Geográfico Nacional). */
    private static function fillFromMap(): void
    {
        $spots = Lead::query()->where(fn ($q) => $q->whereNull('ciudad')->orWhereNull('lugar'))->whereNotNull('lat')->whereNotNull('lng')->latest('id')->limit(200)->get()
            ->groupBy(fn (Lead $lead): string => $lead->lat.','.$lead->lng);
        foreach ($spots->chunk(10) as $some) {
            $answers = Http::pool(fn (Pool $pool): array => $some->map(function ($leads, string $spot) use ($pool) {
                [$lat, $lng] = explode(',', $spot);

                return $pool->as($spot)->connectTimeout(3)->timeout(8)->acceptJson()->get(self::MAP, ['lat' => $lat, 'lon' => $lng]);
            })->values()->all());
            foreach ($some as $spot => $leads) {
                $answer = ($answers[$spot] ?? null) instanceof Response && $answers[$spot]->successful() ? $answers[$spot]->json() : null;
                $town = Municipalities::name((string) ($answer['muniCode'] ?? '')) ?? self::text($answer['muni'] ?? null, 120);
                if ($town === null) {
                    continue;   // no answer: it is tried again in an hour
                }
                $place = self::text($answer['poblacion'] ?? null, 160) ?? '';
                foreach ($leads as $lead) {
                    $lead->ciudad ??= $town;
                    $lead->lugar ??= $place !== '' && InHouseEstimator::placeKey($place) !== InHouseEstimator::placeKey($town) ? $place : '';
                    $lead->save();
                }
            }
        }
    }

    public static function purgeExpired(): int
    {
        // Files given to a question that was never confirmed.
        $files = Storage::disk('local');
        $files->delete(array_filter($files->files(Tools::FILES), fn (string $file): bool => $files->lastModified($file) < now()->subDay()->getTimestamp()));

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
            $known = Casafari::knownTown($number('location_id'));
            $town = $known !== null && $known['ciudad'] !== '' ? $known : [];
            $lead->fill([
                'zone_id' => $zone->getKey(), 'location_id' => $number('location_id'), 'ciudad' => $town['ciudad'] ?? Municipalities::name($zone->ine), 'lugar' => $town['lugar'] ?? null, 'url' => $url, 'portal' => self::text($row['portal'] ?? null, 120),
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
