<?php

declare(strict_types=1);

namespace App\Casafari;

use App\Acquisition\NurturePlan;
use App\Casafari\Models\Area;
use App\Casafari\Models\Call;
use App\Casafari\Models\Lead;
use App\Casafari\Models\Zone;
use App\Models\User;
use App\Owners\SpanishIds;
use App\Valuations\InHouseEstimator;
use App\Valuations\Municipalities;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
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

    /** Failed searches in a row after which one programmed stops by itself. */
    private const MAX_FAILURES = 3;

    /** Refused for lack of tokens or room, not a failure: it is tried again on its next day. */
    private const NO_ROOM = ['limite', 'payment_required', 'usage_limit_reached', 'daily_limit_reached', 'request_limit_reached'];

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
     * holidays). Each search picks up the whole days since the last one. Then whoever was chosen is told.
     */
    public static function runDaily(): void
    {
        if (! NurturePlan::isWorkingDay(NurturePlan::today())) {
            return;
        }
        $due = Zone::query()->where('diaria', true)->orderBy('id')->get()
            ->filter(fn (Zone $zone): bool => self::due($zone, NurturePlan::today()));
        // What the alerts brought since yesterday goes in the same report.
        $alerts = Lead::query()->where('origen', 'alerta')->where('estado', 'nuevo')->whereNull('daily_id')->whereNull('duplicado_de')->selectRaw('team_id, count(*) as n')->groupBy('team_id')->pluck('n', 'team_id');
        $searches = $due->groupBy('team_id');
        foreach ($searches->keys()->merge($alerts->keys())->unique() as $teamId) {
            $lines = ($searches[$teamId] ?? collect())->map(fn (Zone $zone): array => [$zone->nombre, self::run($zone, null)])->values()->all();
            if (isset($alerts[$teamId])) {
                $lines[] = [__('casafari_captacion.alertas.titulo'), trans_choice('casafari.diario.nuevos', (int) $alerts[$teamId], ['n' => $alerts[$teamId]])];
            }
            DailyReport::make($teamId, $lines);
        }
    }

    /**
     * One of its weekdays has come since its last search. So what falls on a holiday is done the next working day, and
     * what failed is tried again then.
     */
    private static function due(Zone $zone, Carbon $on): bool
    {
        $day = $on->copy()->subDays(6);
        $last = $zone->buscado_en?->copy()->timezone('Europe/Madrid')->toDateString() ?? '';
        if ($zone->fallos > 0) {
            return $on->toDateString() > $last;
        }
        for ($i = 0; $i < 7; $i++, $day = $day->addDay()) {
            if ($day->toDateString() > $last && in_array($day->dayOfWeekIso, $zone->dias, true)) {
                return true;
            }
        }

        return false;
    }

    /** The morning of its next search by itself; null when it is not programmed. */
    public static function nextRun(Zone $zone): ?Carbon
    {
        $day = NurturePlan::today()->setTime(7, 30);
        for ($i = 0; $zone->diaria && $i < 21; $i++, $day = $day->addDay()) {
            if ($day->isFuture() && NurturePlan::isWorkingDay($day) && self::due($zone, $day)) {
                return $day;
            }
        }

        return null;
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

        return Lead::query()->where('zone_id', $zone->getKey())->when($zone->operacion, fn ($q, $operation) => $q->where('operacion', $operation))->whereDate('visto_en', '>=', $from->toDateString())->whereDate('visto_en', '<=', $zone->buscado_hasta->toDateString())->count()
            / max(1, $from->diffInDays($zone->buscado_hasta) + 1);
    }

    /**
     * Tokens a month of searching those weekdays with that many adverts a day (21 working days: 4.2 of each). Each search
     * reads the days since the one before: one on a Tuesday, three on a Monday, seven once a week.
     *
     * @param  list<int>  $weekdays
     */
    public static function monthlyTokens(?float $volume, array $weekdays = [1, 2, 3, 4, 5]): int
    {
        sort($weekdays);
        $pages = 0;
        foreach ($weekdays as $i => $day) {
            $days = $i === 0 ? $day + 7 - end($weekdays) : $day - $weekdays[$i - 1];
            $pages += min(self::MAX_PAGES, max(1, (int) ceil(($volume ?? 0) * $days / self::pageSize())));
        }

        return (int) round(Casafari::cost('particulares') * 4.2 * $pages);
    }

    /**
     * What a zone takes in a month: the same twice once it is measured; before, between what Camp de Morvedre brought per
     * inhabitant and Spain's average (Territory).
     *
     * @return array{0: int, 1: int}
     */
    public static function monthlyRange(Zone $zone): array
    {
        $volume = self::volume($zone);

        return array_map(fn (?float $v): int => self::monthlyTokens($v, $zone->dias), $volume !== null ? [$volume, $volume] : Territory::estimate((string) $zone->ine));
    }

    /**
     * The Sagunto–Gran Valencia corridor (owner, 24/12/2026): its five searches, made or not yet, with the days that cost
     * least for what they bring; only homes for sale (owner, 25/12/2026). Unsaved: only programCorridor() keeps them.
     *
     * @return list<Zone>
     */
    public static function corridor(int $teamId): array
    {
        $known = Zone::query()->where('team_id', $teamId)->whereIn('ine', array_keys(Territory::CORRIDOR))->get()->keyBy('ine');

        return array_map(fn (string $code, array $days): Zone => ($known[$code] ?? new Zone(['team_id' => $teamId, 'ine' => $code, 'dias_atras' => 3,
            'location_id' => self::COMARCAS[$code][0] ?? Territory::VALENCIA,
            'nombre' => isset(self::COMARCAS[$code]) ? __('casafari.zonas.comarca', ['nombre' => self::COMARCAS[$code][1]]) : Municipalities::name($code)]))->forceFill(['dias' => $days, 'operacion' => 'sale']),
            array_map(strval(...), array_keys(Territory::CORRIDOR)), array_values(Territory::CORRIDOR));
    }

    /** Turns the five on together. Nothing is spent until their next morning. */
    public static function programCorridor(int $teamId): void
    {
        $zones = self::corridor($teamId);
        foreach ($zones as $zone) {
            self::refuseTwice($zone, array_keys(Territory::CORRIDOR));
        }
        DB::transaction(fn () => array_map(fn (Zone $zone) => $zone->forceFill(['diaria' => true, 'fallos' => 0])->save(), $zones));
    }

    /**
     * What another programmed search or alert already brings is not paid for twice.
     *
     * @param  list<int|string>  $except  codes that are being changed together
     *
     * @throws CasafariException
     */
    public static function refuseTwice(Zone $zone, array $except = []): void
    {
        $other = Territory::clash($zone, array_map(strval(...), $except))?->nombre ?? Alerts::covering($zone)?->nombre;
        if ($other !== null) {
            throw new CasafariException(__('casafari_captacion.errores.solape', ['lugar' => $zone->nombre, 'otro' => $other]), 'solape');
        }
    }

    /**
     * Once a day in each place at most (owner, 31/12/2026), by itself or by hand. What failed, or was refused, does not count.
     *
     * @throws CasafariException
     */
    public static function refuseToday(Zone $zone): void
    {
        if (Call::query()->where('zone_id', $zone->getKey())->where('resultado', 'ok')->where('created_at', '>=', now('Europe/Madrid')->startOfDay()->utc())->exists()) {
            throw new CasafariException(__('casafari_captacion.errores.una_al_dia', ['lugar' => $zone->nombre]), 'una_al_dia');
        }
    }

    /** The most each plan gives per page: every page costs the same. */
    private static function pageSize(): int
    {
        return (Spending::balance()['gratis'] ?? true) ? 25 : 50;
    }

    /** Runs one zone, never twice at a time, and leaves what happened written on it. */
    public static function run(Zone $zone, ?User $user): string
    {
        $lock = Cache::lock('casafari.zona.'.$zone->getKey(), 600);
        if (! $lock->get()) {
            return __('casafari.errores.en_marcha');
        }
        try {
            $zone->refresh()->forceFill(['buscado_en' => now()])->save();   // first: a failure is not repeated on the same day
            try {
                $r = self::search($zone, $user);
                $result = __($r['completo'] ? 'casafari.zonas.resultado' : 'casafari.zonas.resultado_parcial', $r);
                $zone->fallos = 0;
            } catch (CasafariException $e) {
                $result = $e->getMessage();
                if ($user === null && ! in_array($e->reason, self::NO_ROOM, true) && ++$zone->fallos >= self::MAX_FAILURES) {
                    $zone->forceFill(['diaria' => false, 'fallos' => 0]);
                    Spending::tellAdmins(__('casafari.zonas.parada_titulo', ['lugar' => $zone->nombre]), __('casafari.zonas.parada', ['motivo' => $result]));
                }
            }
            self::fillTowns();
            Area::assignLeads();
            $zone->forceFill(['ultimo_resultado' => mb_strimwidth($result, 0, 500, '…')])->save();
        } finally {
            $lock->release();
        }

        return $result;
    }

    /**
     * Everything first seen since the last day read whole, newest first, up to MAX_PAGES in all. By itself it stops at
     * yesterday: today is not over, and it would be paid for again tomorrow. How far it got is written after each page: what
     * does not fit, or fails, is asked for in the next search, after the new days, and what was paid for is not asked again.
     *
     * @return array{nuevos: int, repetidos: int, completo: bool}
     *
     * @throws CasafariException
     */
    private static function search(Zone $zone, ?User $user): array
    {
        $today = now('UTC')->startOfDay();
        $yesterday = $today->copy()->subDay();
        $since = ($zone->buscado_hasta?->copy()->addDay() ?? $today->copy()->subDays(max(1, (int) $zone->dias_atras)))->max($today->copy()->subDays(89));
        $until = $user === null ? $yesterday : $today;
        $gap = $zone->hueco_desde !== null ? [$zone->hueco_desde->max($today->copy()->subDays(89))->toDateString(), $zone->hueco_hasta->toDateString()] : null;
        $ranges = array_filter([$since->lte($until) ? [$since->toDateString(), $until->toDateString()] : null, $gap]);
        if ($ranges === []) {
            return ['nuevos' => 0, 'repetidos' => 0, 'completo' => true];   // read already: nothing is asked for
        }
        $location = self::locate($zone);
        $size = self::pageSize();
        $new = $known = $pages = 0;
        [$from, $to] = array_shift($ranges);
        $gap = $ranges === [] && $gap === [$from, $to] ? null : $gap;
        [$oldest, $cursor] = [$to, null];

        while ($pages++ < self::MAX_PAGES) {
            $answer = Casafari::paid('particulares', array_filter([
                'location_id' => $location, 'since' => $from, 'until' => $to, 'operation' => $zone->operacion, 'page_size' => $size, 'cursor' => $cursor,
            ], fn ($v): bool => $v !== null), $zone->team_id, $user, ['zone_id' => $zone->getKey()]);
            $before = [$new, $known];
            foreach ($answer['listings'] ?? [] as $row) {
                $saved = self::store($zone->team_id, $row, $zone);
                $oldest = min($oldest, (string) ($row['first_seen'] ?? $oldest));
                $new += $saved === true ? 1 : 0;
                $known += $saved === false ? 1 : 0;
            }
            Call::query()->where('zone_id', $zone->getKey())->latest('id')->limit(1)->update(['nuevos' => $new - $before[0], 'repetidos' => $known - $before[1]]);
            $more = filled($cursor = $answer['next'] ?? null);
            $left = $more ? [min($from, $gap[0] ?? $from), $oldest] : $gap;
            $zone->forceFill(['buscado_hasta' => $yesterday->toDateString(), 'buscado_desde' => min($zone->buscado_desde?->toDateString() ?? $to, $more ? $oldest : $from),
                'hueco_desde' => $left[0] ?? null, 'hueco_hasta' => $left[1] ?? null])->save();
            if ($more) {
                continue;
            }
            if ($ranges === []) {
                break;
            }
            [$from, $to] = array_shift($ranges);
            [$oldest, $cursor, $gap] = [$to, null, null];
        }

        return ['nuevos' => $new, 'repetidos' => $known, 'completo' => $zone->hueco_desde === null];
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
                foreach (self::hashes($row->telefono, $row->email, $row->psl_id, $row->url) as $hash) {
                    DB::table('clarto_casafari_objections')->insertOrIgnore(['team_id' => $row->team_id, 'hash' => $hash, 'created_at' => now()]);
                }
                $row->delete();
            }

            return $leads->count();
        });
    }

    /** The same when only the phone is known, whether it has adverts here or not. */
    public static function objectPhone(int $teamId, string $phone): void
    {
        $hash = self::phoneHash($phone);
        if ($hash === null) {
            return;
        }
        DB::table('clarto_casafari_objections')->insertOrIgnore(['team_id' => $teamId, 'hash' => $hash, 'created_at' => now()]);
        $lead = Lead::query()->where('team_id', $teamId)->where('telefono_hash', $hash)->first();
        if ($lead !== null) {
            self::object($lead);
        }
    }

    public static function objected(int $teamId, ?string $phone): bool
    {
        $hash = self::phoneHash($phone);

        return $hash !== null && DB::table('clarto_casafari_objections')->where('team_id', $teamId)->where('hash', $hash)->exists();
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
                Lead::query()->where('location_id', $id)->update([...$town, ...array_filter(['ine' => Territory::ineOf($town['ciudad'])])]);
            }
        }
    }

    /** Town and neighbourhood of the adverts with coordinates, from CartoCiudad (Instituto Geográfico Nacional). */
    private static function fillFromMap(): void
    {
        $spots = Lead::query()->where(fn ($q) => $q->whereNull('ciudad')->orWhereNull('lugar')->orWhereNull('ine'))->whereNotNull('lat')->whereNotNull('lng')->latest('id')->limit(200)->get()
            ->groupBy(fn (Lead $lead): string => $lead->lat.','.$lead->lng);
        foreach ($spots->chunk(10) as $some) {
            $answers = Http::pool(fn (Pool $pool): array => $some->map(function ($leads, string $spot) use ($pool) {
                [$lat, $lng] = explode(',', $spot);

                return $pool->as($spot)->connectTimeout(3)->timeout(8)->acceptJson()->get(self::MAP, ['lat' => $lat, 'lon' => $lng]);
            })->values()->all());
            foreach ($some as $spot => $leads) {
                $answer = ($answers[$spot] ?? null) instanceof Response && $answers[$spot]->successful() ? $answers[$spot]->json() : null;
                $code = (string) ($answer['muniCode'] ?? '');
                $town = Municipalities::name($code) ?? self::text($answer['muni'] ?? null, 120);
                if ($town === null) {
                    continue;   // no answer: it is tried again in an hour
                }
                $place = self::text($answer['poblacion'] ?? null, 160) ?? '';
                foreach ($leads as $lead) {
                    $lead->ciudad ??= $town;
                    $lead->ine ??= Territory::ineOf($lead->ciudad) ?? (preg_match('/^\d{5}$/', $code) ? $code : '');
                    $lead->cp ??= self::postcode($answer['postalCode'] ?? null);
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

        $gone = Lead::query()->whereDate('borrar_en', '<=', now()->toDateString())->delete();
        // Whoever was a repeat of one that is gone stops being hidden.
        Lead::query()->whereNotNull('duplicado_de')->whereNotIn('duplicado_de', Lead::query()->select('id'))->update(['duplicado_de' => null]);

        return $gone;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  bool  $onlyKnown  only bring up to date an advert already here
     * @return bool|null true = new, false = already here or the same home again, null = left out (objected, or without id or link)
     */
    public static function store(int $teamId, array $row, ?Zone $zone = null, string $origin = 'busqueda', bool $onlyKnown = false): ?bool
    {
        $id = (string) ($row['id'] ?? '');
        $url = (string) ($row['url'] ?? '');
        if ($id === '' || ! preg_match('#^https?://#i', $url)) {
            return null;
        }
        $phone = self::text(data_get($row, 'contact.phone'), 60);
        $email = self::text(data_get($row, 'contact.email'), 190);
        if (DB::table('clarto_casafari_objections')->where('team_id', $teamId)->whereIn('hash', self::hashes($phone, $email, $id, $url))->exists()) {
            return null;
        }
        $number = fn (string $key): int|float|null => is_numeric($v = data_get($row, $key)) ? $v + 0 : null;

        // An advert already here only gets its price refreshed: its state and notes are the team's.
        $lead = Lead::query()->where('team_id', $teamId)->where(fn ($q) => $q->where('psl_id', $id)->orWhere('url', $url))->oldest('id')->first() ?? new Lead(['team_id' => $teamId, 'psl_id' => $id]);
        $isNew = ! $lead->exists;
        if ($isNew && $onlyKnown) {
            return null;
        }
        $price = $number('price');
        $before = $isNew ? $number('price_before') : $lead->precio;
        if ($price !== null && $before !== null && (float) $price !== (float) $before) {
            $lead->forceFill(['precio_antes' => $before, 'precio_en' => now()->toDateString()]);
        }
        $lead->forceFill(['precio' => $price ?? $lead->precio, 'retirado_en' => null]);
        if ($isNew) {
            $known = Casafari::knownTown($number('location_id'));
            $town = $known !== null && $known['ciudad'] !== '' ? $known : [];
            $lead->fill([
                'zone_id' => $zone?->getKey(), 'origen' => $origin, 'location_id' => $number('location_id'), 'ciudad' => $city = $town['ciudad'] ?? Municipalities::name((string) $zone?->ine), 'ine' => Territory::ineOf($city), 'cp' => self::postcode($row['zip'] ?? null), 'lugar' => $town['lugar'] ?? null, 'url' => $url, 'portal' => self::text($row['portal'] ?? null, 120),
                'visto_en' => (string) ($row['first_seen'] ?? now()->toDateString()), 'operacion' => ($row['operation'] ?? 'sale') === 'rent' ? 'rent' : 'sale',
                'tipo' => self::text($row['property_type'] ?? null, 40), 'superficie' => $number('area'), 'dormitorios' => $number('bedrooms'), 'banos' => $number('bathrooms'),
                'lat' => $number('coordinates.lat'), 'lng' => $number('coordinates.lon'), 'titulo' => $title = self::text($row['title'] ?? null, 500),
                'senales' => Lead::signals(self::text($row['property_type'] ?? null, 40), $title),
                'nombre' => self::text(data_get($row, 'contact.name'), 190), 'telefono' => $phone, 'email' => $email,
                'telefono_hash' => self::phoneHash($phone), 'estado' => 'nuevo', 'borrar_en' => now()->addYear()->toDateString(),
            ]);
            $lead->duplicado_de = self::sameHome($lead);
        }
        $lead->save();

        return $isNew && $lead->duplicado_de === null;
    }

    /**
     * The same home advertised again (another portal, or taken down and put up): same phone, operation and type, and
     * nothing that says otherwise in town, rooms, size or price (5 % apart at most). It is kept, out of sight.
     * ponytail: two equal flats of one owner count as one; whoever calls finds out, and nobody is called twice.
     */
    private static function sameHome(Lead $lead): ?int
    {
        if ($lead->telefono_hash === null) {
            return null;
        }
        $alike = fn (int|float|null $a, int|float|null $b): bool => $a === null || $b === null || abs($a - $b) <= 0.05 * max($a, $b);
        $first = Lead::query()->where('team_id', $lead->team_id)->where('telefono_hash', $lead->telefono_hash)->where('operacion', $lead->operacion)->oldest('id')->get()
            ->first(fn (Lead $other): bool => $other->tipo === $lead->tipo && $alike($other->superficie, $lead->superficie) && $alike($other->precio, $lead->precio)
                && ($other->dormitorios === null || $lead->dormitorios === null || (int) $other->dormitorios === (int) $lead->dormitorios)
                && ($other->ciudad === null || $lead->ciudad === null || $other->ciudad === $lead->ciudad));

        return $first === null ? null : (int) ($first->duplicado_de ?? $first->getKey());
    }

    private static function postcode(mixed $value): ?string
    {
        return is_scalar($value) && preg_match('/^\d{5}$/', (string) $value) ? (string) $value : null;
    }

    /** The mark an owner's phone leaves (telefono_hash), for whoever has to know them again without keeping the number. */
    public static function phoneHash(?string $phone): ?string
    {
        return self::hashes($phone, null, null)[0] ?? null;
    }

    /** @return list<string> */
    private static function hashes(?string $phone, ?string $email, ?string $listing, ?string $url = null): array
    {
        $values = array_filter(['tel' => SpanishIds::phoneKey($phone), 'mail' => mb_strtolower(trim((string) $email)), 'anuncio' => (string) $listing, 'enlace' => (string) $url]);

        return array_values(array_map(fn (string $kind, string $value): string => hash_hmac('sha256', 'casafari|'.$kind.'|'.$value, (string) config('app.key')), array_keys($values), $values));
    }

    private static function text(mixed $value, int $max): ?string
    {
        return is_scalar($value) && trim((string) $value) !== '' ? mb_substr(trim((string) $value), 0, $max) : null;
    }
}
