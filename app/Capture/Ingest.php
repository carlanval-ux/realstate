<?php

declare(strict_types=1);

namespace App\Capture;

use App\Capture\Models\Event;
use App\Capture\Models\Message;
use App\Capture\Models\Opportunity;
use App\Capture\Models\Settings;
use App\Casafari\Models\Area;
use App\Casafari\Models\Lead;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * From the private sellers CASAFARI already brought to opportunities. It reads our own tables and nothing else: it never
 * asks CASAFARI for anything, so it costs nothing, and running it again changes nothing.
 */
final class Ingest
{
    /** Adverts looked at each time: the rest waits five minutes. */
    private const BATCH = 300;

    /** Titles given to the AI each time. */
    private const AI_BATCH = 10;

    /** @return array{nuevos: int, clasificados: int} */
    public static function run(Settings $settings): array
    {
        self::forgetGone($settings->team_id);
        $towns = Area::covered($settings->team_id, (array) $settings->get('zonas'));
        self::withdraw($settings, $towns);

        return ['nuevos' => self::take($settings), 'clasificados' => self::classify($settings, $towns)];
    }

    /**
     * An area that is no longer worked: whoever a campaign writes to there and has not answered is written to no more.
     * Whoever has answered, has an appointment or a mandate is somebody's by now, and goes on.
     *
     * @param  list<string>  $towns
     */
    private static function withdraw(Settings $settings, array $towns): void
    {
        $gone = $towns === [] ? [] : Opportunity::query()->where('team_id', $settings->team_id)->whereNotNull('lead_id')->whereIn('estado', ['autorizado', 'contactado'])
            ->whereNotIn('ine', $towns)->limit(self::BATCH)->get();
        foreach ($gone as $on) {
            Funnel::move($on, 'descartado', 'fuera_de_zona');
        }
    }

    private static function take(Settings $settings): int
    {
        $leads = Lead::query()->where('team_id', $settings->team_id)->where('operacion', 'sale')->whereNull('duplicado_de')
            ->where('created_at', '>=', $settings->desde ?? now())
            ->whereNotIn('id', Opportunity::query()->where('team_id', $settings->team_id)->whereNotNull('lead_id')->select('lead_id'))
            ->orderBy('id')->limit(self::BATCH)->get();
        $new = 0;
        foreach ($leads as $lead) {
            $on = Opportunity::query()->firstOrCreate(['team_id' => $settings->team_id, 'lead_id' => $lead->getKey()],
                ['telefono_hash' => $lead->telefono_hash, 'ciudad' => $lead->ciudad, 'ine' => $lead->ine ?: null, 'estado_en' => now()]);
            if ($on->wasRecentlyCreated) {
                Event::log($settings->team_id, 'estado', 'llega_de_casafari', $on, null, 'detectado');
                $new++;
            }
        }

        return $new;
    }

    /**
     * New ones, those whose advert changed, those whose municipality we have begun or stopped working, all of them when the
     * rules change, and once a day because adverts grow old. Whoever was lost for want of a phone comes back when there is
     * one; whoever was already written to does not start again.
     *
     * @param  list<string>  $towns
     */
    private static function classify(Settings $settings, array $towns): int
    {
        $table = (new Opportunity())->getTable();
        $pending = Opportunity::query()->where('team_id', $settings->team_id)->whereNotNull('lead_id')
            ->where(fn (Builder $q) => $q->whereIn('estado', Funnel::EARLY)->orWhere(fn (Builder $q) => $q->where('estado', 'descartado')->whereDoesntHave('messages', fn (Builder $q) => $q->whereIn('estado', Message::SENT))->where(fn (Builder $q) => $q->where('motivo', 'fuera_de_zona')->orWhere(fn (Builder $q) => $q->where('motivo', 'plazo_vencido')->whereNull('perfil'))))
                ->orWhere(fn (Builder $q) => $q->where('estado', 'perdido')->where('motivo', 'sin_telefono')->whereHas('lead', fn (Builder $q) => $q->whereNotNull('telefono'))))
            ->where(fn (Builder $q) => $q->whereNull('clasificado_en')->orWhere('config_version', '!=', $settings->version)
                ->orWhere(fn (Builder $q) => $q->where('estado', '!=', 'descartado')->whereNotIn('ine', $towns))->orWhere(fn (Builder $q) => $q->where('motivo', 'fuera_de_zona')->whereIn('ine', $towns))->orWhere('clasificado_en', '<', now(Clock::TZ)->startOfDay()->utc())
                ->orWhereExists(fn ($q) => $q->from('clarto_casafari_leads')->whereColumn('clarto_casafari_leads.id', $table.'.lead_id')->whereColumn('clarto_casafari_leads.updated_at', '>', $table.'.clasificado_en')))
            ->with('lead.zone')->orderBy('clasificado_en')->orderBy('id')->limit(self::BATCH)->get();
        if ($pending->isEmpty()) {
            return 0;
        }
        $classifier = new Classifier($settings);
        $asked = 0;
        foreach ($pending as $on) {
            try {
                $verdict = $on->analisis['veredicto'] ?? null;
                $result = $classifier->classify($on->lead, $verdict);
                if ($result['motivo'] === 'posible_agencia' && $verdict === null && ! isset($on->analisis['ia']) && $settings->get('ia_clasificar') && $asked++ < self::AI_BATCH) {
                    $verdict = Classifier::askAi((string) $on->lead->titulo);
                    $on->analisis = [...($on->analisis ?? []), 'ia' => $verdict ?? 'duda', 'veredicto' => $verdict];
                    $result = $verdict !== null ? $classifier->classify($on->lead, $verdict) : $result;
                }
                self::apply($on, $result, $settings);
            } catch (Throwable $e) {
                // One damaged advert does not hold back the others: it waits for tomorrow's turn.
                report($e);
                Opportunity::query()->whereKey($on->getKey())->update(['clasificado_en' => now(), 'config_version' => $settings->version]);
                Event::log($settings->team_id, 'error', class_basename($e), $on);
            }
        }

        return $pending->count();
    }

    /** What a person says of a doubtful one, which is what counts from then on. */
    public static function review(Opportunity $on, bool $private): void
    {
        if ($on->lead === null || ! in_array($on->estado, Funnel::EARLY, true)) {
            throw new CaptureException('cambio_imposible');
        }
        $settings = Settings::forTeam($on->team_id);
        $verdict = $private ? 'particular' : 'profesional';
        $on->analisis = [...($on->analisis ?? []), 'veredicto' => $verdict];
        $result = (new Classifier($settings))->classify($on->lead, $verdict);
        if ($result['motivo'] === 'revision_perfil') {
            $result = [...$result, 'estado' => 'elegible', 'motivo' => 'aceptada', 'revision' => false];
        }
        self::apply($on, $result, $settings);
    }

    /** @param array{estado: string, motivo: string, perfil: ?string, perfiles: list<string>, revision: bool, datos: array<string, mixed>} $result */
    private static function apply(Opportunity $on, array $result, Settings $settings): void
    {
        // It ran out of time without fitting any profile: it only comes back when it fits one (its price drops, it grows old).
        if ($on->estado === 'descartado' && $on->motivo === 'plazo_vencido' && $result['estado'] !== 'elegible') {
            $on->forceFill(['clasificado_en' => now(), 'config_version' => $settings->version])->save();

            return;
        }
        // Already past the rules (a person accepted it, or somebody is after the permission): only what rules it out counts.
        $kept = $result['estado'] === 'clasificado' && in_array($on->estado, ['elegible', 'pendiente_permiso'], true) && ! in_array($result['motivo'], ['oposicion_agencias', 'zona_desconocida'], true);
        $on->forceFill([
            'perfil' => $kept || in_array($result['estado'], ['perdido', 'descartado'], true) ? ($on->perfil ?? $result['perfil']) : $result['perfil'], 'perfiles' => $result['perfiles'],
            'analisis' => [...array_intersect_key($on->analisis ?? [], ['ia' => 1, 'veredicto' => 1]), ...$result['datos']], 'telefono_hash' => $on->lead->telefono_hash,
            'ciudad' => $on->lead->ciudad, 'ine' => $on->lead->ine ?: null, 'revision' => ! $kept && $result['revision'], 'clasificado_en' => now(), 'config_version' => $settings->version,
        ]);
        $on->servicio_id ??= $on->perfil !== null ? Profiles::rules($settings, $on->perfil)['servicio_id'] : null;
        $on->save();
        if ($kept || ($result['estado'] === 'elegible' && $on->estado === 'pendiente_permiso')) {
            return;
        }
        if ($on->estado === 'detectado') {
            Funnel::move($on, 'clasificado', $result['motivo']);
        }
        if ($on->estado === $result['estado']) {
            $on->forceFill(['motivo' => $result['motivo']])->save();
        } else {
            Funnel::move($on, $result['estado'], $result['motivo']);
        }
    }

    /**
     * Adverts that are no longer here, because their owner objected or their 12 months are over, and whoever came by another
     * way and has had theirs: nothing about the person stays.
     */
    private static function forgetGone(int $teamId): void
    {
        $gone = Opportunity::query()->where('team_id', $teamId)->where(fn (Builder $q) => $q
            ->where(fn (Builder $q) => $q->where('origen', 'casafari')->whereNull('lead_id')->whereNotIn('estado', ['baja', 'captado', 'perdido', 'descartado']))
            ->orWhere(fn (Builder $q) => $q->whereNotNull('telefono')->whereDate('borrar_en', '<=', now()->toDateString()))
            ->orWhere(fn (Builder $q) => $q->where('origen', 'casafari')->whereNull('lead_id')->whereHas('messages', fn (Builder $q) => $q->whereNotNull('cuerpo'))))->limit(self::BATCH)->get();
        foreach ($gone as $on) {
            $objected = $on->telefono_hash !== null && DB::table('clarto_casafari_objections')->where('team_id', $teamId)->where('hash', $on->telefono_hash)->exists();
            if (! in_array($on->estado, ['baja', 'captado', 'perdido', 'descartado'], true)) {
                Funnel::move($on, $objected ? 'baja' : 'descartado', $objected ? 'baja_del_propietario' : 'datos_retirados');
            }
            Funnel::forget($on);
        }
    }
}
