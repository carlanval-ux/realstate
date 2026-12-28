<?php

declare(strict_types=1);

namespace App\Capture;

use App\Capture\Models\Appointment;
use App\Capture\Models\Campaign;
use App\Capture\Models\Event;
use App\Capture\Models\Message;
use App\Capture\Models\Opportunity;
use App\Capture\Models\Settings;
use App\Capture\Models\Text;
use App\Casafari\Models\Area;
use App\Casafari\Models\Call;
use App\Casafari\Models\Lead;
use App\Casafari\Models\Zone;
use App\Casafari\Period;
use App\Casafari\Spending;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * The figures, counted from what happened (the activity log) and never estimated. Tests of ours are left out. What
 * CASAFARI's searches cost is their own: this module adds nothing to it.
 */
final class Metrics
{
    /** Left out as an agency, or held back until a person says it is not one. */
    private const AGENCIES = ['agencia', 'posible_agencia', 'varios_anuncios'];

    /** @var Collection<int, object>|null bare rows, only when something has to be told apart by them */
    private ?Collection $all = null;

    /** @var array<string, array<int, string>> state => the ones that got to it in that time, and when they first did */
    private array $reached = [];

    public function __construct(private readonly int $teamId, private readonly CarbonInterface $from, private readonly CarbonInterface $to)
    {
        $mine = fn ($query) => $query->where('team_id', $teamId)->whereIn('opportunity_id', Opportunity::query()->where('team_id', $teamId)->where('prueba', false)->select('id'));
        foreach ($mine(Event::query())->where('tipo', 'estado')->whereBetween('created_at', [$from, $to])->groupBy('opportunity_id', 'a')->toBase()->selectRaw('opportunity_id, a, min(created_at) as primera')->get() as $event) {
            $this->reached[$event->a][$event->opportunity_id] = $event->primera;
        }
        $ids = fn ($query, string $at = 'created_at'): array => $mine($query)->whereBetween($at, [$from, $to])->groupBy('opportunity_id')->toBase()->selectRaw("opportunity_id, min({$at}) as primera")->pluck('primera', 'opportunity_id')->all();
        $this->reached['entregado'] = $ids(Message::query()->where('direccion', 'out')->whereIn('estado', ['entregado', 'leido']), 'enviado_en');
        $this->reached['primer_mensaje'] = $ids(Message::query()->where('direccion', 'out')->where('etapa', 'inicial')->whereIn('estado', Message::SENT), 'enviado_en');
        $this->reached['respuesta'] = $ids(Message::query()->where('direccion', 'in'));
        $this->reached['cita_concertada'] = $ids(Appointment::query()->where('estado', '!=', 'reprogramada'));
        $this->reached['cita_fallida'] = $ids(Appointment::query()->where('estado', 'no_presentado'), 'empieza_en');
        $this->reached['cualificado'] = ($this->reached['cualificado'] ?? []) + $this->reached['cita_concertada'];   // whoever takes an appointment was interested
        $this->reached['cita_realizada'] = $ids(Appointment::query()->where('estado', 'realizada'), 'empieza_en');
        $this->reached['cita_sin_confirmar'] = $ids(Appointment::query()->where('estado', 'confirmada')->where('termina_en', '<', now()), 'empieza_en');
        $this->reached['acepta'] = $ids(Appointment::query()->where('resultado', 'acepta'), 'empieza_en');
        $this->reached['encargo_enviado'] = $ids(Event::query()->where('tipo', 'encargo')->where('a', 'pendiente_firma'));
    }

    /** @return Collection<int, object> */
    private function all(): Collection
    {
        return $this->all ??= Opportunity::query()->where('team_id', $this->teamId)->where('prueba', false)->select(['id', 'ine', 'perfil', 'campaign_id', 'responsable_id', 'estado', 'motivo', 'honorarios'])
            ->addSelect(['zone_id' => Lead::query()->select('zone_id')->whereColumn('clarto_casafari_leads.id', (new Opportunity())->getTable().'.lead_id')])->toBase()->get()->keyBy('id');
    }

    public function count(string $state): int
    {
        return count($this->reached[$state] ?? []);
    }

    /** @return list<int|float> how many got to it in each step of the period */
    public function series(string $state, Period $period): array
    {
        return $period->fill(array_map(fn (string $at): array => [$at, 1], $this->reached[$state] ?? []));
    }

    /** @return list<int|float> what cost() adds up to, step by step */
    public function costs(Period $period): array
    {
        $rows = Call::query()->where('team_id', $this->teamId)->whereNotNull('zone_id')->whereBetween('created_at', [$this->from, $this->to])->toBase()->get(['created_at', 'tokens'])
            ->map(fn (object $call): array => [$call->created_at, $call->tokens * Spending::EUROS_PER_TOKEN])->all();
        $daily = (float) Settings::forTeam($this->teamId)->get('coste_otros') / 30.4;
        for ($day = $period->from; $daily > 0 && $day->lte($period->to); $day = $day->addDay()) {
            $rows[] = [$day->addHours(12)->utc(), $daily];
        }

        return array_map(fn (int|float $amount): float => round((float) $amount, 2), $period->fill($rows));
    }

    /**
     * How many of the ones that got to a step got to another too, in %; null when nobody got to the first.
     *
     * @param  string|list<string>  $of
     */
    public function rate(string $step, string|array $of): ?float
    {
        $all = array_replace([], ...array_map(fn (string $state): array => $this->reached[$state] ?? [], (array) $of));

        return $all === [] ? null : round(100 * count(array_intersect_key($this->reached[$step] ?? [], $all)) / count($all), 1);
    }

    public static function percent(?float $rate): string
    {
        return $rate === null ? '—' : number_format($rate, 1, ',', '.').' %';
    }

    /** Detected in that time and not ruled out as an agency, somebody else's or not for sale. */
    public function valid(): int
    {
        return collect(array_keys($this->reached['detectado'] ?? []))->reject(fn (int $id): bool => in_array($this->all()[$id]->motivo, [...self::AGENCIES, 'no_es_venta', 'duplicado'], true))->count();
    }

    /** What the existing searches took, and whatever else the company says it spends a month. @return array{casafari: float, otros: float, total: float} */
    public function cost(): array
    {
        $casafari = (int) Call::query()->where('team_id', $this->teamId)->whereNotNull('zone_id')->whereBetween('created_at', [$this->from, $this->to])->sum('tokens') * Spending::EUROS_PER_TOKEN;
        $others = (float) Settings::forTeam($this->teamId)->get('coste_otros') * max(1, $this->from->diffInDays($this->to)) / 30.4;

        return ['casafari' => round($casafari, 2), 'otros' => round($others, 2), 'total' => round($casafari + $others, 2)];
    }

    /**
     * What each of CASAFARI's searches came to in that time: what it brought, what was left out and how far the rest got.
     * Only those waiting for permission are as of now. Whoever came without a search (they wrote to us) goes apart, and
     * the sum of all goes last.
     *
     * @return list<array{nombre: string, obtenidos: int, particulares: int, duplicados: int, agencias: int, sin_telefono: int, pendientes: int, mensajes: int, respuestas: int, citas: int, captados: int, coste: float}>
     */
    public function control(): array
    {
        $calls = Call::query()->where('team_id', $this->teamId)->whereNotNull('zone_id')->whereBetween('created_at', [$this->from, $this->to])->groupBy('zone_id')->toBase()
            ->selectRaw('zone_id, sum(coalesce(nuevos, 0)) as nuevos, sum(coalesce(repetidos, 0)) as repetidos, sum(tokens) as tokens')->get()->keyBy('zone_id');
        $silent = Lead::query()->where('team_id', $this->teamId)->where('operacion', 'sale')->whereNull('duplicado_de')->whereNull('telefono')->whereBetween('created_at', [$this->from, $this->to])
            ->groupBy('zone_id')->toBase()->selectRaw('zone_id, count(*) as n')->pluck('n', 'zone_id');
        $row = function (string $name, int $zone) use ($calls, $silent): array {
            $here = $this->all()->filter(fn (object $on): bool => (int) $on->zone_id === $zone);
            $got = fn (string $state): Collection => $here->only(array_keys($this->reached[$state] ?? []));
            [$agencies, $private] = $got('detectado')->reject(fn (object $on): bool => in_array($on->motivo, ['no_es_venta', 'duplicado'], true))->partition(fn (object $on): bool => in_array($on->motivo, self::AGENCIES, true));

            return ['nombre' => $name, 'obtenidos' => (int) ($calls[$zone]->nuevos ?? 0) + (int) ($calls[$zone]->repetidos ?? 0), 'particulares' => $private->count(), 'duplicados' => (int) ($calls[$zone]->repetidos ?? 0),
                'agencias' => $agencies->count(), 'sin_telefono' => (int) ($silent[$zone] ?? 0), 'pendientes' => $here->whereIn('estado', ['elegible', 'pendiente_permiso'])->count(), 'mensajes' => $got('primer_mensaje')->count(),
                'respuestas' => $got('respuesta')->count(), 'citas' => $got('cita_concertada')->count(), 'captados' => $got('captado')->count(), 'coste' => round((int) ($calls[$zone]->tokens ?? 0) * Spending::EUROS_PER_TOKEN, 2)];
        };
        $rows = Zone::query()->where('team_id', $this->teamId)->orderBy('nombre')->get()->toBase()->map(fn (Zone $zone): array => $row($zone->nombre, (int) $zone->getKey()))->all();
        $others = $row(__('captacion.control.sin_busqueda'), 0);
        if (array_sum(array_slice($others, 1)) > 0) {
            $rows[] = $others;
        }
        $total = ['nombre' => __('captacion.control.total')];
        foreach (array_keys(array_slice($others, 1)) as $column) {
            $total[$column] = array_sum(array_column($rows, $column));
        }

        return [...$rows, $total];
    }

    /** What each one of that step has cost; null when there is none. */
    public function costPer(string $state): ?float
    {
        return $this->count($state) === 0 ? null : round($this->cost()['total'] / $this->count($state), 2);
    }

    public static function euros(float $amount): string
    {
        return number_format($amount, 2, ',', '.').' €';
    }

    /** Fees of what was won in that time, as whoever won it wrote them. */
    public function fees(): float
    {
        return (float) $this->all()->only(array_keys($this->reached['captado'] ?? []))->sum('honorarios');
    }

    /**
     * The way down for each value of something, the busiest first.
     *
     * @param  string  $by  perfil, zona, campana, argumentario (the first message they got) or comercial
     * @return list<array{nombre: string, elegibles: int, contactados: int, conversaciones: int, citas: int, captados: int, tasa_citas: ?float, conversion: ?float}>
     */
    public function by(string $by): array
    {
        $areas = $by === 'zona' ? Area::query()->where('team_id', $this->teamId)->orderBy('id')->get() : collect();
        $names = match ($by) {
            'campana' => Campaign::query()->where('team_id', $this->teamId)->pluck('nombre', 'id'),
            'comercial' => User::query()->whereKey($this->all()->pluck('responsable_id')->filter()->unique())->pluck('name', 'id'),
            'argumentario' => Message::query()->where('team_id', $this->teamId)->where('etapa', 'inicial')->whereIn('estado', Message::SENT)->whereNotNull('text_id')->with('text')->get(['opportunity_id', 'text_id'])
                ->mapWithKeys(fn (Message $message): array => [$message->opportunity_id => $message->text instanceof Text ? $message->text->label().' v'.$message->text->version : null]),
            default => collect(),
        };
        $name = fn (object $on): ?string => match ($by) {
            'perfil' => $on->perfil === null ? null : __('captacion.perfiles.'.$on->perfil),
            'zona' => $areas->first(fn (Area $area): bool => in_array($on->ine, $area->municipios, true))?->nombre,
            'campana' => $names[$on->campaign_id] ?? null,
            'argumentario' => $names[$on->id] ?? null,
            'comercial' => $names[$on->responsable_id] ?? null,
        };
        $rows = $both = [];
        foreach (['elegibles' => 'elegible', 'contactados' => 'contactado', 'conversaciones' => 'conversacion', 'citas' => 'cita_concertada', 'captados' => 'captado'] as $column => $state) {
            foreach (array_keys($this->reached[$state] ?? []) as $id) {
                $key = $name($this->all()[$id]) ?? __('captacion.estadisticas.sin_asignar');
                $rows[$key] ??= ['nombre' => $key, 'elegibles' => 0, 'contactados' => 0, 'conversaciones' => 0, 'citas' => 0, 'captados' => 0];
                $rows[$key][$column]++;
                $both[$key][$column] = ($both[$key][$column] ?? 0) + (int) isset($this->reached[$column === 'citas' ? 'contactado' : 'elegible'][$id]);   // same rule as rate()
            }
        }
        usort($rows, fn (array $a, array $b): int => [$b['captados'], $b['elegibles']] <=> [$a['captados'], $a['elegibles']]);

        return array_map(fn (array $row): array => [...$row, 'tasa_citas' => $row['contactados'] > 0 ? round(100 * ($both[$row['nombre']]['citas'] ?? 0) / $row['contactados'], 1) : null, 'conversion' => $row['elegibles'] > 0 ? round(100 * ($both[$row['nombre']]['captados'] ?? 0) / $row['elegibles'], 1) : null], $rows);
    }
}
