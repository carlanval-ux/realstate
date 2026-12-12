<?php

declare(strict_types=1);

namespace App\Statistics;

use App\InboundMail\InboundMail;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Liberu\RealEstate\Properties\Models\City;

/**
 * «Estadísticas»: every KPI the panel can calculate from data it records reliably.
 * Nothing is estimated: a KPI whose data does not exist yet is null («sin datos»), never a made-up zero.
 *
 * Each counting KPI is a list of events (what happened, when, to which property). Every event carries the property's
 * responsible person and contributing collaborator, so the same events feed the cards, the month-by-month chart and
 * the charts per person and per collaborator, and the filters mean the same thing everywhere:
 *
 * - responsible person of a property = the agent set in its card (agent_id); if none, the internal person in charge of
 *   the collaborator who contributed it (clarto_collaborators.owner_id); if none, whoever created it (created_by);
 * - collaborator of a property = the one it was contributed by (assignment «aportado», else its import).
 *
 * Dates are compared in PHP (the panel runs on SQLite and MySQL alike); a company's volume is small.
 */
final class Kpis
{
    /** The counting KPIs, in the order of the charts. */
    public const COUNTERS = ['altas', 'aportados', 'exclusiva', 'encargos', 'vendidos', 'alquilados'];

    /** @var array<string, array{unit: string, icon: string, color: string}> the cards, in order */
    public const CARDS = [
        'altas' => ['unit' => 'n', 'icon' => 'heroicon-o-home-modern', 'color' => 'primary'],
        'aportados' => ['unit' => 'n', 'icon' => 'heroicon-o-user-group', 'color' => 'primary'],
        'exclusiva' => ['unit' => 'n', 'icon' => 'heroicon-o-star', 'color' => 'primary'],
        'encargos' => ['unit' => 'n', 'icon' => 'heroicon-o-document-check', 'color' => 'primary'],
        'vendidos' => ['unit' => 'n', 'icon' => 'heroicon-o-key', 'color' => 'success'],
        'alquilados' => ['unit' => 'n', 'icon' => 'heroicon-o-building-office', 'color' => 'success'],
        'tiempo_venta' => ['unit' => 'dias', 'icon' => 'heroicon-o-clock', 'color' => 'warning'],
        'tiempo_alquiler' => ['unit' => 'dias', 'icon' => 'heroicon-o-clock', 'color' => 'warning'],
        'respuesta_correo' => ['unit' => 'horas', 'icon' => 'heroicon-o-envelope-open', 'color' => 'info'],
        'correos_respondidos' => ['unit' => 'pct', 'icon' => 'heroicon-o-envelope', 'color' => 'info'],
    ];

    /** @var array<string, string> chart colour per counting KPI (CLARTO orange first) */
    public const CHART_COLORS = [
        'altas' => '#f97316', 'aportados' => '#0ea5e9', 'exclusiva' => '#a855f7',
        'encargos' => '#64748b', 'vendidos' => '#16a34a', 'alquilados' => '#eab308',
    ];

    /** KPIs the panel cannot calculate yet (what is missing and how to record it: lang estadisticas.pendientes). */
    public const PENDING = ['arras', 'exclusiva_fecha', 'respuesta_whatsapp', 'respuesta_leads', 'cierre_precio'];

    /** Owner contracts = the mandate («encargo»), sale or rental (OwnerIntakes::TEMPLATE_KEY and its company variant). */
    public const MANDATE_KEYS = ['contrato-propietario%', '%encargo%'];

    /** Property statuses that mean «sold» / «let» (the panel's «Vendido» / «Alquilado» actions, plus legacy values). */
    public const SOLD = ['sold'];

    public const LET = ['let', 'Rented', 'let_agreed'];

    /** Rental contracts that went ahead (Alquileres: a contract, not a holiday stay, a booking or a block). */
    private const RENT_OK = ['confirmada', 'en_curso', 'finalizada'];

    // ── The KPIs ────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, float|int|null> KPI => value within the filters (null = no reliable data) */
    public static function summary(KpiFilters $f): array
    {
        $properties = self::properties($f->teamId);
        $mandates = self::mandates($f->teamId);
        $events = self::events($f, $properties, $mandates);
        $values = [];
        foreach (self::COUNTERS as $kpi) {
            $values[$kpi] = $events->where('kpi', $kpi)->count();
        }
        $values['tiempo_venta'] = self::average(self::durations($events, 'vendidos', $properties, $mandates));
        $values['tiempo_alquiler'] = self::average(self::durations($events, 'alquilados', $properties, $mandates));
        $mail = self::mailResponses($f);
        $values['respuesta_correo'] = $mail === null ? null : self::average($mail->pluck('hours')->filter(fn ($h) => $h !== null)->all());
        $values['correos_respondidos'] = $mail === null || $mail->isEmpty() ? null
            : round(100 * $mail->filter(fn (array $m) => $m['hours'] !== null)->count() / $mail->count(), 1);

        return $values;
    }

    /** @return array{labels: list<string>, series: array<string, list<int>>} counting KPIs per month of the range */
    public static function monthly(KpiFilters $f): array
    {
        $months = [];
        for ($m = $f->from->startOfMonth(); $m->lessThanOrEqualTo($f->to); $m = $m->addMonth()) {
            $months[$m->format('Y-m')] = $m->format('m/Y');
        }
        $events = self::events($f);
        $series = [];
        foreach (self::COUNTERS as $kpi) {
            $byMonth = $events->where('kpi', $kpi)->countBy(fn (array $e) => $e['date']->format('Y-m'));
            $series[$kpi] = array_map(fn (string $key) => (int) ($byMonth[$key] ?? 0), array_keys($months));
        }

        return ['labels' => array_values($months), 'series' => $series];
    }

    /** @return array<string, array<string, int>> person's name => counting KPI => value (people with something) */
    public static function byResponsible(KpiFilters $f): array
    {
        $names = self::responsibleOptions($f->teamId);

        return self::grouped(self::events($f), 'responsible', fn (int $id) => $names[$id] ?? self::userName($id));
    }

    /** @return array<string, array<string, int>> collaborator's name => counting KPI => value (contributed properties only) */
    public static function byCollaborator(KpiFilters $f): array
    {
        $names = self::collaboratorOptions($f->teamId);

        return self::grouped(self::events($f), 'collaborator', fn (int $id) => $names[$id] ?? '#'.$id);
    }

    /** Why a card shows no value: an e-mail KPI with a property filter set, or nothing to measure in the range. */
    public static function whyEmpty(string $kpi, KpiFilters $f): string
    {
        $isMail = in_array($kpi, ['respuesta_correo', 'correos_respondidos'], true);
        if ($isMail && ($f->collaboratorId !== null || $f->operation !== null || $f->cityId !== null || $f->type !== null)) {
            return __('estadisticas.no_aplica_correo');
        }

        return __('estadisticas.sin_datos.'.(in_array($kpi, ['tiempo_venta', 'tiempo_alquiler'], true) ? 'tiempo' : ($isMail ? 'correo' : 'general')));
    }

    /** @return list<string> keys of the KPIs pending for lack of data */
    public static function pending(): array
    {
        return self::PENDING;
    }

    /**
     * Chart.js data for byResponsible()/byCollaborator(): one dataset per counting KPI.
     *
     * @param  array<string, array<string, int>>  $rows
     * @return array<string, mixed>
     */
    public static function chartData(array $rows): array
    {
        return [
            'labels' => array_keys($rows),
            'datasets' => array_map(fn (string $kpi) => [
                'label' => __('estadisticas.kpi.'.$kpi.'.titulo'),
                'data' => array_values(array_map(fn (array $row) => $row[$kpi] ?? 0, $rows)),
                'backgroundColor' => self::CHART_COLORS[$kpi],
                'borderColor' => self::CHART_COLORS[$kpi],
            ], self::COUNTERS),
        ];
    }

    public static function format(float|int $value, string $unit): string
    {
        $number = fn (float|int $v, int $decimals) => number_format((float) $v, $decimals, ',', '.');

        return match ($unit) {
            'dias' => __('estadisticas.unidad.dias', ['n' => $number($value, 1)]),
            'horas' => __('estadisticas.unidad.horas', ['n' => $number($value, 1)]),
            'pct' => $number($value, 1).' %',
            default => $number($value, 0),
        };
    }

    // ── Filter options ──────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<int, string> the company's people (not collaborators, not disabled), id => name */
    public static function responsibleOptions(int|string|null $teamId): array
    {
        if ($teamId === null) {
            return [];
        }
        $collaboratorUsers = DB::table('clarto_collaborators')->where('team_id', $teamId)->whereNotNull('user_id')->pluck('user_id')->map(fn ($id) => (int) $id)->all();

        return DB::table('users')->whereNull('disabled_at')
            ->where(fn ($q) => $q->whereIn('id', DB::table('team_user')->where('team_id', $teamId)->select('user_id'))
                ->orWhereIn('id', DB::table('teams')->where('id', $teamId)->select('user_id')))
            ->whereNotIn('id', $collaboratorUsers)
            ->orderBy('name')->pluck('name', 'id')->mapWithKeys(fn ($name, $id) => [(int) $id => (string) $name])->all();
    }

    /** @return array<int, string> the company's collaborators (any status: past contributions still count), id => name */
    public static function collaboratorOptions(int|string|null $teamId): array
    {
        return $teamId === null ? [] : DB::table('clarto_collaborators')->where('team_id', $teamId)->orderBy('name')->pluck('name', 'id')
            ->mapWithKeys(fn ($name, $id) => [(int) $id => (string) $name])->all();
    }

    /** @return array<int, string> municipalities of the company's properties, id => name */
    public static function municipalityOptions(int|string|null $teamId): array
    {
        if ($teamId === null) {
            return [];
        }
        $ids = DB::table('real_estate_properties')->where('team_id', $teamId)->whereNull('deleted_at')->whereNotNull('city_id')->distinct()->pluck('city_id');

        return City::query()->whereIn('id', $ids)->orderBy('name')->pluck('name', 'id')->mapWithKeys(fn ($name, $id) => [(int) $id => (string) $name])->all();
    }

    /** @return array<string, string> property types in use, value => label */
    public static function typeOptions(int|string|null $teamId): array
    {
        if ($teamId === null) {
            return [];
        }

        return DB::table('real_estate_properties')->where('team_id', $teamId)->whereNull('deleted_at')->whereNotNull('property_type')
            ->distinct()->orderBy('property_type')->pluck('property_type')
            ->mapWithKeys(fn ($type) => [(string) $type => self::typeLabel((string) $type)])->all();
    }

    public static function typeLabel(string $type): string
    {
        $key = 'estadisticas.tipos.'.$type;

        return __($key) === $key ? ucfirst(str_replace(['_', '-'], ' ', $type)) : __($key);
    }

    // ── Events ──────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Every counting event of the company within the filters.
     *
     * @return Collection<int, array{kpi: string, date: CarbonImmutable, property_id: ?int, responsible: ?int, collaborator: ?int}>
     */
    public static function events(KpiFilters $f, ?array $properties = null, ?Collection $mandates = null): Collection
    {
        $properties ??= self::properties($f->teamId);
        $mandates ??= self::mandates($f->teamId);
        $events = collect();
        $add = function (string $kpi, mixed $date, ?int $propertyId, ?int $responsible = null) use (&$events, $properties): void {
            if ($date === null) {
                return;
            }
            $property = $propertyId === null ? null : ($properties[$propertyId] ?? null);
            if ($propertyId !== null && $property === null) {
                return;   // a property of another company, or deleted
            }
            $events->push(['kpi' => $kpi, 'date' => CarbonImmutable::parse($date), 'property_id' => $propertyId,
                'responsible' => $property['responsible'] ?? $responsible, 'collaborator' => $property['collaborator'] ?? null]);
        };

        foreach ($properties as $id => $p) {
            $add('altas', $p['created_at'], $id);
            if ($p['exclusive']) {
                // Captured in exclusivity: when its mandate was signed through the panel, else when it was registered.
                $add('exclusiva', $mandates->where('property_id', $id)->min('date') ?? $p['created_at'], $id);
            }
        }
        DB::table('clarto_collaborator_properties')->where('team_id', $f->teamId)->where('relation', 'aportado')->whereNotNull('assigned_at')
            ->orderBy('id')->get(['property_id', 'collaborator_id', 'assigned_at'])
            ->unique('property_id')   // contributed once: its first assignment «aportado»
            ->each(fn ($a) => $add('aportados', $a->assigned_at, (int) $a->property_id));
        foreach ($mandates as $m) {
            $add('encargos', $m['date'], $m['property_id'], $m['created_by']);
        }
        foreach (self::firstTransitions($f->teamId, self::SOLD) as $propertyId => $date) {
            $add('vendidos', $date, $propertyId);
        }
        foreach (self::letDates($f->teamId) as $propertyId => $date) {
            $add('alquilados', $date, $propertyId);
        }

        return $events->filter(fn (array $e) => self::matches($e, $f, $properties))->values();
    }

    /**
     * Days from the start (signed mandate, else registration) to sold/let, for the properties sold/let within the filters.
     *
     * @param  Collection<int, array<string, mixed>>  $events
     * @param  array<int, array<string, mixed>>  $properties
     * @param  Collection<int, array<string, mixed>>  $mandates
     * @return list<float>
     */
    private static function durations(Collection $events, string $kpi, array $properties, Collection $mandates): array
    {
        return $events->where('kpi', $kpi)->map(function (array $e) use ($properties, $mandates): ?float {
            $start = $mandates->where('property_id', $e['property_id'])->filter(fn (array $m) => $m['date']->lessThanOrEqualTo($e['date']))->min('date')
                ?? CarbonImmutable::parse($properties[$e['property_id']]['created_at']);

            // Calendar days: a rental contract has a date, not a time.
            return $start->lessThanOrEqualTo($e['date']) ? (float) $start->startOfDay()->diffInDays($e['date']->startOfDay()) : null;
        })->filter(fn ($days) => $days !== null)->values()->all();
    }

    /**
     * Inbound e-mails received within the dates, with the hours to the first reply sent from the panel (null = none).
     * The person filter means «answered by», or «assigned to» while unanswered. E-mails are not tied to a property:
     * with a property filter set (collaborator, operation, municipality, type) this KPI does not apply → null.
     *
     * @return Collection<int, array{id: int, hours: ?float, user: ?int}>|null
     */
    public static function mailResponses(KpiFilters $f): ?Collection
    {
        if ($f->collaboratorId !== null || $f->operation !== null || $f->cityId !== null || $f->type !== null) {
            return null;
        }
        $mails = DB::table('clarto_inbound_mails')->where('team_id', $f->teamId)->where('is_auto', false)->whereNull('trashed_at')
            ->whereBetween('created_at', [$f->from->toDateTimeString(), $f->to->toDateTimeString()])
            ->get(['id', 'created_at', 'assigned_to']);
        if ($mails->isEmpty()) {
            return collect();
        }
        $replies = DB::table('clarto_communications')->where('team_id', $f->teamId)->where('direction', 'out')
            ->where('related_type', (new InboundMail)->getMorphClass())->whereIn('related_id', $mails->pluck('id')->map(fn ($id) => (string) $id))
            ->whereNotNull('sent_at')->where('status', '!=', 'error')->orderBy('sent_at')->get(['related_id', 'sent_at', 'user_id'])
            ->groupBy(fn ($r) => (int) $r->related_id)->map(fn (Collection $rows) => $rows->first());

        return $mails->map(function ($mail) use ($replies): array {
            $reply = $replies[(int) $mail->id] ?? null;
            $hours = $reply === null ? null : max(0, round(CarbonImmutable::parse($mail->created_at)->diffInSeconds(CarbonImmutable::parse($reply->sent_at)) / 3600, 2));

            return ['id' => (int) $mail->id, 'hours' => $hours, 'user' => $reply?->user_id !== null ? (int) $reply->user_id : ($mail->assigned_to !== null ? (int) $mail->assigned_to : null)];
        })->filter(fn (array $m) => $f->responsibleId === null || $m['user'] === $f->responsibleId)->values();
    }

    // ── Sources ─────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The company's properties (soft-deleted ones left out) with what the filters and the attribution need.
     *
     * @return array<int, array{created_at: string, deal_type: ?string, city_id: ?int, type: ?string, exclusive: bool, responsible: ?int, collaborator: ?int}>
     */
    private static function properties(int $teamId): array
    {
        $contributed = DB::table('clarto_collaborator_properties')->where('team_id', $teamId)->where('relation', 'aportado')
            ->orderByRaw('revoked_at is not null')->orderByDesc('id')->get(['property_id', 'collaborator_id'])
            ->unique('property_id')->mapWithKeys(fn ($r) => [(int) $r->property_id => (int) $r->collaborator_id]);
        $imported = DB::table('clarto_imported_properties')->where('team_id', $teamId)->orderByDesc('id')->get(['property_id', 'collaborator_id'])
            ->unique('property_id')->mapWithKeys(fn ($r) => [(int) $r->property_id => (int) $r->collaborator_id]);
        $owners = DB::table('clarto_collaborators')->where('team_id', $teamId)->pluck('owner_id', 'id');
        $exclusive = DB::table('clarto_property_terms')->where('team_id', $teamId)->where('sale_mandate', 'exclusiva')->pluck('property_id')->map(fn ($id) => (int) $id)->flip();

        return DB::table('real_estate_properties')->where('team_id', $teamId)->whereNull('deleted_at')
            ->get(['id', 'created_at', 'deal_type', 'city_id', 'property_type', 'agent_id', 'created_by'])
            ->mapWithKeys(function ($p) use ($contributed, $imported, $owners, $exclusive): array {
                $collaborator = $contributed[(int) $p->id] ?? $imported[(int) $p->id] ?? null;
                $responsible = $p->agent_id ?? ($collaborator !== null ? ($owners[$collaborator] ?? null) : null) ?? $p->created_by;

                return [(int) $p->id => [
                    'created_at' => (string) $p->created_at, 'deal_type' => $p->deal_type, 'city_id' => $p->city_id === null ? null : (int) $p->city_id,
                    'type' => $p->property_type, 'exclusive' => isset($exclusive[(int) $p->id]),
                    'responsible' => $responsible === null ? null : (int) $responsible, 'collaborator' => $collaborator,
                ]];
            })->all();
    }

    /**
     * Mandates signed (owner contracts, completed), with their property (direct, else through the instruction).
     * Fictitious templates («PRUEBA») never count.
     *
     * @return Collection<int, array{date: CarbonImmutable, property_id: ?int, created_by: ?int}>
     */
    private static function mandates(int $teamId): Collection
    {
        return DB::table('clarto_signature_requests as s')
            ->leftJoin('clarto_form_templates as t', 't.id', '=', 's.form_template_id')
            ->leftJoin('real_estate_instructions as i', 'i.id', '=', 's.instruction_id')
            ->where('s.team_id', $teamId)->where('s.status', 'completada')->whereNotNull('s.completed_at')
            ->where(fn ($q) => $q->whereNull('t.fictitious')->orWhere('t.fictitious', false))
            ->where(function ($q): void {
                foreach (self::MANDATE_KEYS as $pattern) {
                    $q->orWhere('s.template_key', 'like', $pattern);
                }
            })
            ->where(fn ($q) => $q->whereNull('s.template_key')->orWhere('s.template_key', 'not like', 'prueba-%'))
            ->get(['s.completed_at', 's.property_id', 'i.property_id as instruction_property_id', 's.created_by'])
            ->map(fn ($s) => [
                'date' => CarbonImmutable::parse($s->completed_at),
                'property_id' => ($s->property_id ?? $s->instruction_property_id) === null ? null : (int) ($s->property_id ?? $s->instruction_property_id),
                'created_by' => $s->created_by === null ? null : (int) $s->created_by,
            ]);
    }

    /**
     * When each property changed to one of $statuses (the panel's status actions write this history) and stayed there:
     * a change that was undone later (back to «Disponible», say) does not count.
     *
     * @param  list<string>  $statuses
     * @return array<int, string> property id => date
     */
    private static function firstTransitions(int $teamId, array $statuses): array
    {
        $dates = [];
        DB::table('real_estate_property_history')->where('team_id', $teamId)->where('event', 'status_changed')
            ->orderBy('created_at')->orderBy('id')->get(['property_id', 'changes', 'created_at'])
            ->each(function ($h) use (&$dates, $statuses): void {
                $change = json_decode((string) $h->changes, true) ?: [];
                $id = (int) $h->property_id;
                if (in_array($change['to'] ?? null, $statuses, true)) {
                    $dates[$id] ??= (string) $h->created_at;
                } elseif (in_array($change['from'] ?? null, $statuses, true)) {
                    unset($dates[$id]);
                }
            });

        return $dates;
    }

    /** @return array<int, string> property id => first date it was let (status «Alquilado», or a rental contract in Alquileres) */
    private static function letDates(int $teamId): array
    {
        $dates = self::firstTransitions($teamId, self::LET);
        DB::table('clarto_rent_occupancies as o')->join('clarto_rent_events as e', 'e.occupancy_id', '=', 'o.id')
            ->where('o.team_id', $teamId)->where('o.kind', 'contrato')->where('o.module', '!=', 'vacacional')->whereIn('o.status', self::RENT_OK)
            ->whereIn('e.type', ['alta', 'confirmacion'])->orderBy('e.occurred_on')->get(['o.property_id', 'e.occurred_on'])
            ->each(function ($r) use (&$dates): void {
                $id = (int) $r->property_id;
                if (! isset($dates[$id]) || CarbonImmutable::parse($r->occurred_on)->lessThan(CarbonImmutable::parse($dates[$id]))) {
                    $dates[$id] = (string) $r->occurred_on;
                }
            });

        return $dates;
    }

    // ── Helpers ─────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param  array{kpi: string, date: CarbonImmutable, property_id: ?int, responsible: ?int, collaborator: ?int}  $e
     * @param  array<int, array<string, mixed>>  $properties
     */
    private static function matches(array $e, KpiFilters $f, array $properties): bool
    {
        if ($e['date']->lessThan($f->from) || $e['date']->greaterThan($f->to)) {
            return false;
        }
        if ($f->responsibleId !== null && $e['responsible'] !== $f->responsibleId) {
            return false;
        }
        if ($f->collaboratorId !== null && $e['collaborator'] !== $f->collaboratorId) {
            return false;
        }
        $property = $e['property_id'] === null ? null : $properties[$e['property_id']];
        if ($property === null) {
            // Only a mandate can lack a property: it counts while no property filter is set.
            return $f->operation === null && $f->cityId === null && $f->type === null && $f->collaboratorId === null;
        }

        return ($f->dealTypes() === null || in_array($property['deal_type'], $f->dealTypes(), true))
            && ($f->cityId === null || $property['city_id'] === $f->cityId)
            && ($f->type === null || $property['type'] === $f->type);
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $events
     * @return array<string, array<string, int>>
     */
    private static function grouped(Collection $events, string $by, \Closure $name): array
    {
        return $events->filter(fn (array $e) => $e[$by] !== null)->groupBy($by)
            ->mapWithKeys(fn (Collection $group, $id) => [$name((int) $id) => collect(self::COUNTERS)->mapWithKeys(fn (string $kpi) => [$kpi => $group->where('kpi', $kpi)->count()])->all()])
            ->sortKeys()->all();
    }

    private static function userName(int $id): string
    {
        return (string) (DB::table('users')->where('id', $id)->value('name') ?? '#'.$id);
    }

    /** @param  list<float>  $values */
    private static function average(array $values): ?float
    {
        return $values === [] ? null : round(array_sum($values) / count($values), 1);
    }
}
