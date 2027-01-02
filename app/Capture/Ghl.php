<?php

declare(strict_types=1);

namespace App\Capture;

use App\Acquisition\GhlClient;
use App\Acquisition\GhlError;
use App\Acquisition\GhlWhatsApp;
use App\Capture\Models\Appointment;
use App\Capture\Models\Closer;
use App\Capture\Models\Event;
use App\Capture\Models\Message;
use App\Capture\Models\Opportunity;
use App\Capture\Models\Service;
use App\Capture\Models\Settings;
use App\Modules\ClartoModules;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * GoHighLevel, only while it is turned on and not simulating: whoever gave their permission, their opportunity in its own
 * pipeline and their appointments. It is the same funnel seen from two places: every state has its stage, what moves here
 * is moved there at once, and what is moved there is moved here too or put back when it makes no sense. What each one is
 * there is kept by its id, so doing it again changes nothing.
 */
final class Ghl
{
    /** On the contacts made from here. */
    private const SOURCE = 'Liberu · Captación';

    /** Failures in a row after which it is tried only every six hours. */
    private const MAX_TRIES = 5;

    /** What goes there: nothing before the permission. */
    public const SHARED = ['autorizado', 'contactado', 'conversacion', 'cualificado', 'cita', 'cita_pendiente', 'cita_cancelada', 'negociacion', 'encargo', 'captado', 'perdido'];

    /** Only told once, when they get there: a home that is not for us and an owner who wants no more are not a lost one. */
    private const CLOSED = ['descartado', 'baja'];

    /** Each one has a stage of its own. */
    public const STAGES = [...self::SHARED, ...self::CLOSED];

    /** While its agent may be the one talking. */
    private const TALKING = ['contactado', 'conversacion', 'cualificado', 'cita', 'cita_cancelada'];

    /** While what the owner says or books there counts. */
    private const HEARD = ['autorizado', ...self::TALKING, 'cita_pendiente', 'negociacion', 'encargo'];

    /** What the agent writes down in the contact, and what it means here. */
    private const RESULTS = ['interesado' => 'cualificado', 'sin_interes' => 'sin_interes', 'persona' => 'humano', 'baja' => 'baja', 'no_elegible' => 'no_elegible'];

    /** How interested its agent sees the owner. The last two are also a result. */
    public const INTEREST = ['alto', 'medio', 'bajo', 'sin_interes', 'no_elegible'];

    /** Fields its agent writes. It only does so when they are empty: once read, they are emptied. */
    private const WRITTEN = ['captacion_resultado', 'captacion_interes', 'captacion_resumen', 'captacion_volver'];

    /** What whoever had the call fills in on the opportunity: its result, the day of a follow-up, what held the owner back, what moves them and the terms of a proposal. Read and emptied. */
    private const SAID = ['captacion_resultado_llamada', 'captacion_fecha_seguimiento', 'captacion_objecion', 'captacion_motivacion', 'captacion_propuesta_servicio', 'captacion_propuesta_comision', 'captacion_propuesta_meses', 'captacion_propuesta_precio'];

    /** What its agent is told word for word that we have written. Never the terms agreed on a call, nor what a person wrote. */
    private const WROTE = ['inicial', 'seguimiento', 'entrante', 'reagendar', 'retomar', 'cita', 'recordatorio'];

    public static function on(Settings $settings): bool
    {
        return $settings->get('ghl') && ! $settings->get('simulacion') && ! $settings->stopped() && ClartoModules::enabled(CaptureAccess::MODULE) && self::missing($settings) === null;
    }

    /** What it still needs, or null. */
    public static function missing(Settings $settings): ?string
    {
        return match (true) {
            $settings->team_id !== GhlWhatsApp::teamId() => 'ghl_de_otra_empresa',
            blank(config('ghl.token')) || blank(config('ghl.location_id')) => 'ghl_sin_clave',
            blank($settings->get('ghl_pipeline')) => 'ghl_sin_embudo',
            // The other one opens files by itself when something is won (GhlHandoff): never both on the same home.
            $settings->get('ghl_pipeline') === config('ghl.pipeline_id') => 'ghl_mismo_embudo',
            // Without a stage of its own for each state the two could say different things.
            count(array_unique(self::stages($settings))) !== count(self::STAGES) => 'ghl_sin_fases',
            default => null,
        };
    }

    /** @return array<string, string> state => stage there */
    private static function stages(Settings $settings): array
    {
        return array_filter(array_intersect_key((array) $settings->get('ghl_etapas'), array_flip(self::STAGES)), filled(...));
    }

    /** It has just moved here: there too, without waiting for the next round. Whoever wants no more messages, even with everything off. */
    public static function soon(Opportunity $on): void
    {
        $gone = $on->estado === 'baja' && $on->ghl_contact_id !== null;
        if ($on->prueba || ($on->ghl_contact_id === null && $on->permiso_en === null) || (! $gone && ! self::on(Settings::forTeam($on->team_id)))) {
            return;
        }
        $id = $on->getKey();
        dispatch(function () use ($id, $gone): void {
            $on = Opportunity::query()->find($id);
            $settings = $on === null ? null : Settings::forTeam($on->team_id);
            if ($on === null || (! $gone && ! self::on($settings))) {
                return;
            }
            ! $gone && self::belongs($on) ? self::attempt($on, fn () => self::push($on, $settings)) : self::settle($settings);
        })->afterCommit();
    }

    /** Whether it is one of those shown there as they are. */
    private static function belongs(Opportunity $on): bool
    {
        return in_array($on->estado, self::SHARED, true) && ! $on->prueba && $on->permiso_en !== null && in_array($on->refusal(), [null, 'descartado_equipo'], true);
    }

    /**
     * What somebody moved there: moved here as if they had done it here, or put back when it cannot be done.
     *
     * @return int how many were not in the same place
     */
    public static function pull(Settings $settings): int
    {
        if (! self::on($settings)) {
            return 0;
        }
        $ghl = new GhlClient();
        $where = ['location_id' => config('ghl.location_id'), 'pipeline_id' => $settings->get('ghl_pipeline'), 'status' => 'all', 'limit' => 100];
        $apart = 0;
        for ($page = 0; $page < 50; $page++) {   // ponytail: 5,000 at most, the most recent first; by updated date if it ever gets there
            $answer = $ghl->get('/opportunities/search?'.http_build_query($where));
            $theirs = collect((array) ($answer['opportunities'] ?? []))->keyBy('id');
            foreach (Opportunity::query()->where('team_id', $settings->team_id)->whereIn('ghl_opportunity_id', $theirs->keys())->get() as $on) {
                if (! self::agrees($on, (array) $theirs[$on->ghl_opportunity_id], $settings, $ghl)) {
                    $apart++;
                    self::attempt($on, fn () => self::reconcile($on, $ghl, $settings));
                }
            }
            if ($theirs->count() < 100 || blank($answer['meta']['startAfterId'] ?? null)) {
                break;
            }
            $where = [...$where, 'startAfter' => $answer['meta']['startAfter'], 'startAfterId' => $answer['meta']['startAfterId']];
        }

        return $apart;
    }

    /** @param array<string, mixed> $there */
    private static function agrees(Opportunity $on, array $there, Settings $settings, GhlClient $ghl): bool
    {
        return array_diff_assoc(self::place($on, $settings), array_intersect_key($there, ['pipelineStageId' => 1, 'status' => 1])) === []
            && $ghl->value($there, 'opportunity', self::SAID[0]) === null && ! isset($on->analisis['ghl_resultado']) && self::otherReason($on, $there, $ghl) === null;
    }

    /**
     * Why it was closed, when somebody has written another reason there.
     *
     * @param  array<string, mixed>  $there
     */
    private static function otherReason(Opportunity $on, array $there, GhlClient $ghl): ?string
    {
        $said = $ghl->value($there, 'opportunity', 'captacion_motivo');

        return $said === null || ! in_array($on->estado, ['perdido', 'descartado', 'cita_cancelada'], true) || $on->ghl_fase !== $on->estado || Str::squish($said) === Str::squish(Event::why($on->motivo)) ? null : mb_substr(Str::squish($said), 0, 280);
    }

    /**
     * Where it is shown there. Whatever is over or has no stage of its own (a refusal, a permission withdrawn) is closed.
     *
     * @return array{pipelineStageId: string, status: string}
     */
    private static function place(Opportunity $on, Settings $settings): array
    {
        $state = in_array($on->estado, self::STAGES, true) ? $on->estado : 'perdido';

        return ['pipelineStageId' => self::stages($settings)[$state] ?? '', 'status' => ['captado' => 'won', 'perdido' => 'lost', 'baja' => 'lost', 'descartado' => 'abandoned'][$state] ?? 'open'];
    }

    /** Closed there too, and its agent quiet. */
    private static function shut(Opportunity $on, Settings $settings): void
    {
        $ghl = new GhlClient();
        $gone = $on->estado === 'baja';
        // Of whoever wants no more from us only its number stays.
        $fields = ['captacion_motivo' => Event::why($on->motivo), 'captacion_fase' => __('captacion.estados.'.$on->estado, locale: 'es'), 'captacion_encargo' => '', 'captacion_preparar_encargo' => '', 'captacion_cita' => '', ...array_fill_keys(self::SAID, ''),
            ...($gone ? array_fill_keys(['captacion_resumen', 'captacion_interes', 'captacion_volver', 'captacion_propuesta', 'captacion_perfil', 'captacion_servicio', 'captacion_permiso', 'captacion_campana', 'captacion_inmueble', 'municipio'], '') : [])];
        try {
            $ghl->call('PUT', '/opportunities/'.rawurlencode((string) $on->ghl_opportunity_id), array_filter(['pipelineId' => $settings->get('ghl_pipeline'), ...self::place($on, $settings),
                'name' => $gone ? 'Captación · '.$on->reference() : null, 'customFields' => $ghl->fieldsPayload('opportunity', $fields)], filled(...)));
        } catch (GhlError $e) {
            if ($e->response->status() !== 404) {
                throw $e;
            }
            $on->forceFill(['ghl_opportunity_id' => null]);   // deleted there
        }
        self::hush($ghl, $on, $settings);
        $on->forceFill(['ghl_agente' => false, 'ghl_huella' => null, 'ghl_fase' => $on->estado])->save();
        Event::log($on->team_id, 'ghl', 'ghl_sincronizada', $on, null, $on->estado);
    }

    /** Its agent goes quiet, unless it is this home that is over (or never began) and it is talking to that same contact about another one. */
    private static function hush(GhlClient $ghl, Opportunity $on, Settings $settings): void
    {
        $talking = ! in_array($on->estado, [...Funnel::BUSY, 'baja'], true)
            && Opportunity::query()->where('team_id', $on->team_id)->where('ghl_contact_id', $on->ghl_contact_id)->whereKeyNot($on->getKey())->where('ghl_agente', true)->exists();
        if (! $talking) {
            $ghl->removeTags((string) $on->ghl_contact_id, [$settings->get('ghl_etiqueta').'-agente']);
        }
    }

    private static function reconcile(Opportunity $on, GhlClient $ghl, Settings $settings): void
    {
        $there = $ghl->opportunity((string) $on->ghl_opportunity_id);   // its searches take a while to notice a change: this does not
        if ($ghl->value($there, 'opportunity', self::SAID[0]) === null && isset($on->analisis['ghl_resultado'])) {
            $on->remember(['ghl_resultado' => null]);   // already emptied there: the next one is another, even if it says the same
        }
        if (self::agrees($on, $there, $settings, $ghl) || ($there['pipelineId'] ?? null) !== $settings->get('ghl_pipeline')) {
            return;
        }
        if ($ghl->value($there, 'opportunity', self::SAID[0]) !== null && $on->estado !== 'baja') {
            self::result($on, $there, $ghl);
            self::settled($on, $settings);

            return;
        }
        $why = $ghl->value($there, 'opportunity', 'captacion_motivo');
        $stage = array_search($there['pipelineStageId'] ?? '', self::stages($settings), true) ?: null;
        $again = $on->estado === $on->ghl_fase && $on->estado === 'descartado' && $on->permiso_en !== null;
        if ($again && $stage === 'perdido') {
            Funnel::move($on, 'perdido', 'movida_en_ghl');   // closed for another reason, not taken up again
        } elseif ($again && ! in_array($stage, [null, 'captado', ...self::CLOSED], true)) {
            $on->forceFill(['analisis' => [...($on->analisis ?? []), 'veredicto' => 'particular']])->save();
            Funnel::move($on, 'conversacion', 'movida_en_ghl');   // taken up again there: a person says it is for us after all
        } elseif (! in_array($on->estado, self::SHARED, true) && ($stage !== 'baja' || $on->estado === 'baja')) {
            Event::log($on->team_id, 'ghl', 'ghl_devuelta', $on);
            self::shut($on, $settings);

            return;
        }
        // Moved here since the last time: what is here counts, unless they want no more from us. Otherwise somebody moved it there.
        if ($on->estado === $on->ghl_fase || $stage === 'baja') {
            $closed = ['won' => 'captado', 'lost' => 'perdido', 'abandoned' => 'descartado'][$there['status'] ?? ''] ?? null;
            $to = match (true) {
                in_array($stage, self::CLOSED, true) => $stage,
                $closed !== null && $closed !== $on->estado => $closed,
                default => $stage ?? $on->estado,
            };
            try {
                if ($to === $on->estado && ($reason = self::otherReason($on, $there, $ghl)) !== null) {
                    $on->forceFill(['motivo' => $reason])->save();
                    Event::log($on->team_id, 'ghl', $reason, $on);
                }
                Funnel::move($on, $to, $to === 'baja' ? 'baja_en_ghl' : (filled($why) && Str::squish($why) !== Str::squish(Event::why($on->motivo)) ? Str::squish($why) : 'movida_en_ghl'), byHand: true);
            } catch (CaptureException) {
                Event::log($on->team_id, 'ghl', 'ghl_devuelta', $on, $to, $on->estado);
                Notices::closer($on, 'devuelta:'.$on->getKey().':'.$to.':'.now()->toDateString(), __($to === 'captado' ? 'captacion.avisos.ganada_sin_firma' : 'captacion.avisos.movimiento_devuelto', ['estado' => __('captacion.estados.'.$to)]), outside: $to === 'captado');
            }
        }
        $on->refresh()->forceFill(['ghl_huella' => null])->save();
        self::settled($on, $settings);
    }

    /** What has moved here while it was being looked at (nobody else can tell it meanwhile): there too, in the same go. */
    private static function settled(Opportunity $on, Settings $settings): void
    {
        if (self::belongs($on->refresh())) {
            self::push($on, $settings);
        } elseif (in_array($on->estado, self::CLOSED, true)) {
            if ($on->ghl_baja_pendiente) {
                self::forget($on, $settings);
            }
            if ($on->ghl_opportunity_id !== null) {
                self::shut($on, $settings);
            }
        }
    }

    /**
     * What came of the call, written on its card there: it does the same as here, and the field is left empty for the next.
     * All that follows from it is kept together with its mark, or nothing is: if we fail halfway, it is still there and the
     * next round takes it up. It is emptied last: if GoHighLevel fails then, its mark says it is done and it is only emptied.
     *
     * @param  array<string, mixed>  $there
     */
    private static function result(Opportunity $on, array $there, GhlClient $ghl): void
    {
        $card = collect([...self::SAID, 'captacion_cita'])->mapWithKeys(fn (string $key): array => [$key => $ghl->value($there, 'opportunity', $key)])->all();
        $said = Str::slug((string) $card['captacion_resultado_llamada'], '_');
        $result = array_find(Appointment::RESULTS, fn (string $one): bool => in_array($said, [$one, Str::slug(__('captacion.resultados.'.$one, locale: 'es'), '_')], true));
        $day = self::day($card['captacion_fecha_seguimiento']);
        if (in_array($on->estado, Funnel::BUSY, true) && $result === 'seguimiento' && ($day === null || $day->lte(now()))) {
            Notices::closer($on, 'falta_fecha:'.$on->getKey().':'.now()->toDateString(), __('captacion.avisos.falta_fecha'));

            return;   // both fields stay as they are until the day is there
        }
        // Its objection and what moves them may be put right while it waits to be emptied: that is not another result.
        $mark = hash('xxh128', implode('|', Arr::except($card, ['captacion_objecion', 'captacion_motivacion'])));
        if (($on->analisis['ghl_resultado'] ?? null) !== $mark) {
            try {
                DB::transaction(function () use ($on, $card, $said, $result, $day, $mark): void {
                    self::apply($on, $card, $said, $result, $day);
                    Event::log($on->team_id, 'ghl', 'resultado_en_ghl', $on, null, $result ?? $said);
                    $on->refresh()->remember(['ghl_resultado' => $mark]);
                });
            } catch (CaptureException $e) {
                $whose = $e->reason === 'cita_sin_identificar';
                Notices::closer($on->refresh(), 'resultado_ghl:'.$on->getKey().':'.$mark.':'.now()->toDateString(), __('captacion.avisos.'.($whose ? 'cita_sin_identificar' : 'resultado_no_valido')), $whose ? implode("\n", array_filter($card)) : $e->getMessage(), action: $whose ? 'resultado' : null);
                $on->remember(['ghl_resultado' => $mark]);
            }
        }
        $ghl->call('PUT', '/opportunities/'.rawurlencode((string) $on->ghl_opportunity_id), ['customFields' => $ghl->fieldsPayload('opportunity', [...array_fill_keys(self::SAID, ''), 'captacion_cita' => Agenda::label($on) ?? ''])]);
        $on->forceFill(['ghl_huella' => null])->remember(['ghl_resultado' => null]);
    }

    /**
     * Its card says which appointment the result is of, by its number here. If that is not the one waiting for it, or it
     * does not say, none is touched. Without any waiting it is a call that was not in the diary.
     *
     * @param  array<string, ?string>  $card
     *
     * @throws CaptureException
     */
    private static function apply(Opportunity $on, array $card, string $said, ?string $result, ?Carbon $day): void
    {
        if ($said === 'propuesta_enviada') {
            Agenda::note($on, $card['captacion_objecion'], $card['captacion_motivacion']);
            Agenda::proposalSent($on);

            return;
        }
        if ($result === null || ! in_array($on->estado, Funnel::BUSY, true)) {
            throw new CaptureException($result === null ? 'resultado_desconocido' : 'cambio_imposible');
        }
        $id = preg_match('/#(\d+)\s*$/', (string) $card['captacion_cita'], $found) === 1 ? (int) $found[1] : null;
        $named = $id === null ? null : $on->appointments()->find($id);
        $waiting = Agenda::awaiting($on);
        $waiting = $waiting?->unanswered() ? $waiting : null;
        if ($named?->resultado === $result && blank($card['captacion_propuesta_servicio'])) {
            return;   // already said here
        }
        if ($id !== $waiting?->getKey() && ($waiting !== null || $named === null || $named->resultado !== null)) {
            throw new CaptureException('cita_sin_identificar');
        }
        if ($waiting === null && $result === 'no_asiste') {
            throw new CaptureException('cita_sin_celebrar');
        }
        Agenda::note($on, $card['captacion_objecion'], $card['captacion_motivacion']);
        if ($result === 'propuesta' && filled($card['captacion_propuesta_servicio'])) {
            try {
                [$service, $terms] = Service::agreed($on->team_id, self::terms($on, $card));
                $on->forceFill(['servicio_id' => $service->getKey(), 'propuesta' => $terms])->save();   // the draft opens with them
            } catch (CaptureException $e) {   // what came of the call counts all the same
                Notices::closer($on, 'propuesta_ghl:'.$on->getKey().':'.now()->getTimestamp(), __('captacion.avisos.propuesta_fallida'), $e->getMessage(), action: Drafts::action($on));
            }
        }
        $waiting !== null ? Agenda::result($waiting, $result, $day) : Agenda::after($on, $result, $day);
    }

    /**
     * The terms agreed as its card says them. What the service does not leave to be agreed needs no writing there.
     *
     * @param  array<string, ?string>  $card
     * @return array<string, mixed>
     */
    private static function terms(Opportunity $on, array $card): array
    {
        $service = Service::agreeable($on->team_id)->get()->first(fn (Service $one): bool => Str::slug($one->nombre) === Str::slug((string) $card['captacion_propuesta_servicio']));
        $fixed = fn (mixed $from, mixed $to): mixed => $to === null || $to === $from ? $from : null;
        $number = fn (string $key): ?string => $card[$key] === null ? null : str_replace(',', '.', $card[$key]);

        return ['servicio_id' => $service?->getKey(),
            'comision' => $number('captacion_propuesta_comision') ?? $fixed($service?->comision, $service?->comision_max),
            'meses' => $number('captacion_propuesta_meses') ?? $fixed($service?->meses_min, $service?->meses_max),
            'precio' => $number('captacion_propuesta_precio') ?? $on->lead?->precio];
    }

    /** A date as GoHighLevel gives it (its milliseconds or «2027-01-20»), at nine in the morning here. */
    private static function day(?string $value): ?Carbon
    {
        if (blank($value)) {
            return null;
        }
        $day = rescue(fn (): Carbon => ctype_digit($value) && strlen($value) > 9 ? Carbon::createFromTimestampMs((int) $value) : Carbon::parse($value, Clock::TZ), report: false);

        return $day instanceof Carbon ? Carbon::parse($day->toDateString().' 09:00', Clock::TZ) : null;
    }

    /** What its agent has found out and booked, and who has asked there for no more messages. */
    public static function listen(Settings $settings): int
    {
        if (! self::on($settings)) {
            return 0;
        }
        $done = 0;
        foreach (Opportunity::query()->where('team_id', $settings->team_id)->whereNotNull('ghl_contact_id')->whereIn('estado', self::HEARD)->orderByRaw('ghl_leido_en is not null')->orderBy('ghl_leido_en')->limit(40)->get() as $on) {
            $done += self::attempt($on, fn () => self::read($on, $settings)) ? 1 : 0;
        }

        return $done;
    }

    private static function read(Opportunity $on, Settings $settings): void
    {
        $on->forceFill(['ghl_leido_en' => now()])->save();
        $ghl = new GhlClient();
        $contact = $ghl->contact((string) $on->ghl_contact_id);
        if (self::silenced($contact)) {
            self::noMore($on);
            self::settled($on, $settings);

            return;
        }
        $written = collect(self::WRITTEN)->mapWithKeys(fn (string $key): array => [$key => $ghl->value($contact, 'contact', $key)])->filter()->all();
        // The contact is one and may have several homes: only wanting no more messages is about all of them. Its agent asks
        // which one it is and writes its reference; else none is touched.
        $live = self::live($on);
        $named = $written !== [] && $live->count() > 1 ? Opportunity::spokenOf($live, implode("\n", $written)) : null;
        if ($named !== null) {
            $on = $named;
            Inbound::belongs($on);
        }
        $unclear = $named === null && $written !== [] && $live->count() > 1 && ($written['captacion_resultado'] ?? null) !== 'baja';
        if ($unclear) {
            self::unclear($on, $live, implode("\n", $written));
        }
        $said = $unclear ? [] : $written;
        if (isset($said['captacion_resumen'])) {
            $on->ghl_resumen = self::merged($on->ghl_resumen, $said['captacion_resumen']);
        }
        if (in_array($said['captacion_interes'] ?? null, self::INTEREST, true)) {
            $on->analisis = [...($on->analisis ?? []), 'interes' => $said['captacion_interes']];
        }
        if ($on->email() === null && filter_var($contact['email'] ?? null, FILTER_VALIDATE_EMAIL)) {
            $on->email = mb_strtolower((string) $contact['email']);   // its agent asks for it when closing an appointment
        }
        $on->save();
        self::appointments($on, $settings);
        if (isset($said['captacion_volver']) && in_array($on->refresh()->estado, self::TALKING, true)) {
            $day = self::day($said['captacion_volver']);
            $day !== null && $day->isFuture() ? Sequences::later($on, $day) : Notices::closer($on, 'volver:'.$on->getKey().':'.now()->toDateString(), __('captacion.avisos.volver'), $said['captacion_volver']);
            Event::log($on->team_id, 'ghl', 'pide_otra_fecha', $on);
        }
        if ($written !== []) {
            self::heard($on->refresh(), self::RESULTS[$said['captacion_resultado'] ?? ''] ?? self::RESULTS[$said['captacion_interes'] ?? ''] ?? '');
            $ghl->call('PUT', '/contacts/'.rawurlencode((string) $on->ghl_contact_id), ['customFields' => $ghl->fieldsPayload('contact', array_fill_keys(array_keys($written), ''))]);
        }
        self::settled($on, $settings);
    }

    /** @param array<string, mixed> $contact */
    private static function silenced(array $contact): bool
    {
        return ($contact['dnd'] ?? false) === true || ($contact['dndSettings']['WhatsApp']['status'] ?? null) === 'active';
    }

    /** @return Collection<int, Opportunity> the homes that same contact is being dealt with about */
    private static function live(Opportunity $on): Collection
    {
        return Opportunity::query()->where('team_id', $on->team_id)->where('ghl_contact_id', $on->ghl_contact_id)->whereIn('estado', self::HEARD)->get();
    }

    /**
     * Said of somebody with several homes and without saying of which: none is touched, and a person gets what was said.
     *
     * @param  Collection<int, Opportunity>  $live
     */
    private static function unclear(Opportunity $on, Collection $live, string $what): void
    {
        $live->each(fn (Opportunity $one): Event => Event::log($one->team_id, 'ghl', 'varios_inmuebles', $one));
        Notices::closer($on, 'varios:'.$on->ghl_contact_id.':'.hash('xxh32', $what).':'.now()->toDateString(), __('captacion.avisos.varios_inmuebles'), $live->map->reference()->implode(', ')."\n".$what);
    }

    /** One thing a line («Motivación: …»): what it says again replaces what it said, and the rest stays. */
    private static function merged(?string $before, string $now): string
    {
        return mb_substr(Str::of($before."\n".$now)->explode("\n")->map(trim(...))->filter()->keyBy(fn (string $line): string => mb_strtolower(Str::before($line, ':')))->implode("\n"), 0, 3000);
    }

    public static function sync(Settings $settings): int
    {
        if (! self::on($settings)) {
            return 0;
        }
        $done = 0;
        // What was already sent and has not moved costs nothing: its mark says so.
        $some = Opportunity::query()->where('team_id', $settings->team_id)->where('prueba', false)->whereIn('estado', self::SHARED)->whereNotNull('permiso_en')
            ->where(fn ($q) => $q->where('ghl_intentos', '<', self::MAX_TRIES)->orWhere('updated_at', '<', now()->subHours(6)))
            ->with(['lead.zone', 'servicio', 'campaign'])->orderByDesc('updated_at')->limit(200)->get();
        foreach ($some as $on) {
            if ($done >= 20) {
                break;
            }
            if (! self::belongs($on) || self::mark($on, $settings) === $on->ghl_huella) {
                continue;
            }
            $done += self::attempt($on, fn () => self::push($on, $settings)) ? 1 : 0;
        }

        return $done;
    }

    /**
     * What GoHighLevel has to know even if everything here is off, stopped or simulating: who wants no more messages, and
     * whom its agent may not talk to any longer. It asks for nothing when there is nobody like that.
     */
    public static function settle(Settings $settings): int
    {
        if (blank(config('ghl.token')) || blank(config('ghl.location_id')) || $settings->team_id !== GhlWhatsApp::teamId()) {
            return 0;
        }
        $done = 0;
        $mine = fn () => Opportunity::query()->where('team_id', $settings->team_id)->whereNotNull('ghl_contact_id')->orderBy('ghl_intentos')->orderBy('id');
        foreach ($mine()->where('ghl_baja_pendiente', true)->limit(20)->get() as $on) {
            $done += self::attempt($on, fn () => self::forget($on, $settings)) ? 1 : 0;
        }
        foreach ($mine()->whereNotNull('ghl_opportunity_id')->whereNotIn('estado', self::SHARED)->where(fn ($q) => $q->whereNull('ghl_fase')->orWhereColumn('ghl_fase', '!=', 'estado'))->limit(20)->get() as $on) {
            $done += self::attempt($on, fn () => self::shut($on, $settings)) ? 1 : 0;
        }
        $running = self::on($settings);
        // Without listening, whoever asks there for no more messages is still heard: a few each round, once an hour each.
        $quiet = $running ? collect() : Opportunity::query()->where('team_id', $settings->team_id)->whereNotNull('ghl_contact_id')->whereNotIn('estado', ['captado', 'baja'])
            ->where(fn ($q) => $q->whereNull('ghl_leido_en')->orWhere('ghl_leido_en', '<', now()->subHour()))->orderByRaw('ghl_leido_en is not null')->orderBy('ghl_leido_en')->limit(10)->get();
        foreach ($quiet as $on) {
            $done += self::attempt($on, function () use ($on, $settings): void {
                $on->forceFill(['ghl_leido_en' => now()])->save();
                if (self::silenced((new GhlClient())->contact((string) $on->ghl_contact_id))) {
                    self::noMore($on);
                    self::settled($on, $settings);
                }
            }) ? 1 : 0;
        }
        foreach ($mine()->where('ghl_agente', true)->with('lead')->limit(200)->get() as $on) {
            if ($running && $on->refusal() === null && self::agentMayTalk($on, $settings)) {
                continue;
            }
            $done += self::attempt($on, function () use ($on, $settings): void {
                (new GhlClient())->removeTags((string) $on->ghl_contact_id, [$settings->get('ghl_etiqueta').'-agente']);
                $on->forceFill(['ghl_agente' => false, 'ghl_huella' => null])->save();   // if it may talk again, it is told again
            }) ? 1 : 0;
        }

        return $done;
    }

    private static function push(Opportunity $on, Settings $settings): void
    {
        if (self::mark($on, $settings) === $on->ghl_huella) {
            return;
        }
        $ghl = new GhlClient();
        if ($on->ghl_contact_id === null) {
            // Whoever is already there keeps their name and where they came from; an e-mail of somebody else's stays theirs.
            $known = fn (string $by, ?string $value): ?string => $value === null ? null : ($ghl->get('/contacts/search/duplicate?'.http_build_query(['locationId' => config('ghl.location_id'), $by => $value]))['contact']['id'] ?? null);
            $same = $known('number', $on->phone());
            $answer = $same !== null ? ['contact' => ['id' => $same]] : $ghl->call('POST', '/contacts/upsert', array_filter(['locationId' => config('ghl.location_id'), 'name' => $on->person(), 'phone' => $on->phone(), 'email' => $known('email', $on->email()) === null ? $on->email() : null, 'source' => self::SOURCE], filled(...)));
            $on->forceFill(['ghl_contact_id' => (string) ($answer['contact']['id'] ?? throw new CaptureException('ghl_sin_respuesta'))])->save();
        }
        // Before its agent may talk: it asks nothing of what is already known and does not repeat what we have written.
        $brief = self::brief($on);
        $sheet = $ghl->fieldsPayload('contact', ['captacion_ficha' => $brief]);
        if ($sheet !== []) {
            $ghl->call('PUT', '/contacts/'.rawurlencode($on->ghl_contact_id), ['customFields' => $sheet]);
        }
        $tag = (string) $settings->get('ghl_etiqueta');
        $agent = $tag.'-agente';
        $talks = $on->refusal() === null && self::agentMayTalk($on, $settings);
        // Only once GoHighLevel says it back: with it missing or cut the agent stays quiet and it is tried again.
        $blind = $talks && ! $on->ghl_agente && Str::squish((string) $ghl->value($ghl->contact($on->ghl_contact_id), 'contact', 'captacion_ficha')) !== Str::squish($brief);
        $talks = $talks && ! $blind;
        if ($talks) {
            $on->forceFill(['ghl_agente' => true])->save();
        }
        $ghl->addTags($on->ghl_contact_id, [$tag, ...($talks ? [$agent] : [])]);
        if (! $talks) {
            self::hush($ghl, $on, $settings);
            $on->forceFill(['ghl_agente' => false])->save();
        }

        $body = array_filter([
            'pipelineId' => $settings->get('ghl_pipeline'), ...self::place($on, $settings), 'name' => 'Captación · '.$on->town().' · '.$on->reference(),
            'monetaryValue' => $on->fee(),   // ours, never the price of the home
            'assignedTo' => Closer::query()->where('team_id', $on->team_id)->where('user_id', $on->responsable_id)->value('ghl_user_id'),
            'customFields' => $ghl->fieldsPayload('opportunity', ['captacion_referencia' => $on->reference(), 'captacion_perfil' => $on->perfil, 'captacion_servicio' => $on->servicio?->nombre, 'captacion_fase' => __('captacion.estados.'.$on->estado, locale: 'es'), 'captacion_motivo' => in_array($on->estado, Funnel::ASIDE, true) ? Event::why($on->motivo) : '',
                'captacion_encargo' => $on->encargo_estado === null ? '' : __('captacion.encargo.estados.'.$on->encargo_estado, locale: 'es'), 'captacion_preparar_encargo' => in_array($on->estado, Mandates::FROM, true) ? Notices::url($on, 'encargo') : '', 'captacion_propuesta' => Drafts::status($on, 'es') ?? Proposals::status($on, 'es') ?? '', 'captacion_cita' => self::unread($on, $ghl) ? null : Agenda::label($on) ?? '', 'captacion_permiso' => $on->permiso_origen, 'captacion_campana' => $on->campaign?->nombre, 'captacion_inmueble' => $on->lead_id === null ? null : 'INM-'.$on->lead_id, 'municipio' => $on->town(), ...self::found($on)]),
        ], filled(...));
        if ($on->ghl_opportunity_id !== null) {
            try {
                $ghl->call('PUT', '/opportunities/'.rawurlencode($on->ghl_opportunity_id), $body);
            } catch (GhlError $e) {
                if ($e->response->status() !== 404) {
                    throw $e;
                }
                $on->forceFill(['ghl_opportunity_id' => null])->save();   // deleted there: made again
            }
        }
        if ($on->ghl_opportunity_id === null) {
            $answer = $ghl->call('POST', '/opportunities/', $body + ['locationId' => config('ghl.location_id'), 'contactId' => $on->ghl_contact_id, 'source' => 'Liberu · Captación']);
            $on->forceFill(['ghl_opportunity_id' => (string) ($answer['opportunity']['id'] ?? throw new CaptureException('ghl_sin_respuesta'))])->save();
        }
        $on->forceFill(['ghl_huella' => $blind ? null : self::mark($on, $settings), 'ghl_fase' => $on->estado])->save();
        Event::log($on->team_id, 'ghl', 'ghl_sincronizada', $on, null, $on->estado);
        if ($blind) {
            throw new CaptureException('ghl_sin_ficha');
        }
    }

    /**
     * What its agent has found out, on the card of that home: on the contact it is emptied so that it can write again.
     *
     * @return array<string, string>
     */
    private static function found(Opportunity $on): array
    {
        $interest = $on->analisis['interes'] ?? null;

        return ['captacion_resumen' => (string) $on->ghl_resumen, 'captacion_interes' => $interest === null ? '' : __('captacion.intereses.'.$interest, locale: 'es'),
            'captacion_volver' => $on->seguir_en?->copy()->timezone(Clock::TZ)->toDateString() ?? ''];
    }

    /** A result nobody has read yet is on its card: the appointment it is of stays written there until then. */
    private static function unread(Opportunity $on, GhlClient $ghl): bool
    {
        if ($on->ghl_opportunity_id === null) {
            return false;
        }
        try {
            return $ghl->value($ghl->opportunity($on->ghl_opportunity_id), 'opportunity', self::SAID[0]) !== null;
        } catch (GhlError $e) {
            return $e->response->status() === 404 ? false : throw $e;
        }
    }

    /**
     * What its agent has to know of each home of that contact: what the advert says and, word for word, what the owner has
     * read from us. GoHighLevel may keep our messages as an internal comment, which its agent does not read.
     */
    private static function brief(Opportunity $on): string
    {
        $homes = $on->ghl_contact_id === null ? collect() : self::live($on)->sortBy('id')->values();
        $homes = $homes->isEmpty() ? collect([$on]) : $homes;

        return $homes->map(function (Opportunity $one) use ($homes): string {
            $all = $one->messages()->where('direccion', 'out')->where('canal', 'whatsapp')->whereIn('etapa', self::WROTE)->whereIn('estado', Message::SENT)->orderBy('enviado_en')->orderBy('id')->get()->filter(fn (Message $message): bool => filled($message->cuerpo))->values();
            $some = $all->take(1)->concat($all->slice(1)->take(-3));   // the first and the latest

            return implode("\n", array_filter([$homes->count() > 1 ? $one->reference() : null, $one->sheet(),
                $one->seguir_en === null ? null : __('captacion.ficha.quedamos', ['fecha' => $one->seguir_en->copy()->timezone(Clock::TZ)->format('d/m/Y')]),
                ...$some->map(fn (Message $message): string => __('captacion.ficha.enviado', ['fecha' => $message->enviado_en?->copy()->timezone(Clock::TZ)->format('d/m/Y H:i'), 'texto' => $message->cuerpo]))->all()]));
        })->implode("\n\n");
    }

    /** The agent talks from the first message until the appointment is held, and stops when a person takes over. */
    private static function agentMayTalk(Opportunity $on, Settings $settings): bool
    {
        // Whoever writes to us first reads our greeting, which says they talk to a virtual assistant, before anything of its own.
        if ($on->messages()->where('etapa', 'entrante')->whereIn('estado', ['pendiente', 'enviando'])->exists()) {
            return false;
        }

        // Without its calendars both could give the same hour away.
        return $settings->get('ia_ghl') && $settings->get('agenda_ghl') && filled($settings->get('ia_aislamiento')) && in_array($on->estado, self::TALKING, true) && ! ($on->analisis['humano'] ?? false) && ! self::spent($settings);
    }

    /** Each answer of its agent is paid for: at the month's limit it stops, and people answer. */
    private static function spent(Settings $settings): bool
    {
        $limit = (int) $settings->get('ia_max_mes');
        $month = now(Clock::TZ)->startOfMonth();
        $used = Cache::remember('captacion.ia.'.$settings->team_id.'.'.$month->format('Y-m'), 60, fn (): int => Message::query()->where('team_id', $settings->team_id)->where('etapa', 'agente')->where('created_at', '>=', $month->copy()->utc())->count());
        if ($used < $limit) {
            return false;
        }
        if (Cache::add('captacion.ia_agotada.'.$settings->team_id.'.'.$month->format('Y-m'), 1, now()->addDays(32))) {
            Notices::toOperators($settings->team_id, __('captacion.avisos.ia_agotada'), __('captacion.avisos.ia_agotada_n', ['n' => $limit]));
        }

        return true;
    }

    private static function mark(Opportunity $on, Settings $settings): string
    {
        return hash('sha256', implode('|', [$on->estado, $on->motivo, $on->encargo_estado, $on->responsable_id, $on->servicio_id, $on->campaign_id, $on->permiso_origen, self::brief($on), json_encode(self::found($on)), Agenda::label($on), Drafts::status($on, 'es') ?? Proposals::status($on, 'es'), $settings->get('ghl_pipeline'), json_encode($settings->get('ghl_etapas')), $settings->get('ghl_etiqueta'), self::agentMayTalk($on, $settings) ? 1 : 0, ...array_filter([$on->fee()], filled(...))]));
    }

    /** Whoever does not want to be contacted: nothing from there either. «WhatsApp» alone is not enough: our two numbers are other channels there. */
    private static function forget(Opportunity $on, Settings $settings): void
    {
        $ghl = new GhlClient();
        $ghl->call('PUT', '/contacts/'.rawurlencode((string) $on->ghl_contact_id), ['dnd' => true, 'dndSettings' => ['WhatsApp' => ['status' => 'active', 'message' => 'Baja en captación', 'code' => '']]]);
        $ghl->addTags((string) $on->ghl_contact_id, ['baja-whatsapp']);
        $ghl->removeTags((string) $on->ghl_contact_id, [$settings->get('ghl_etiqueta').'-agente']);
        foreach ($on->appointments()->where('motivo', 'baja')->whereNotNull('ghl_event_id')->where('empieza_en', '>', now())->get() as $appointment) {
            self::closeAppointment($appointment, 'cancelada');
        }
        $notes = $ghl->fieldsPayload('contact', array_fill_keys(['captacion_ficha', ...self::WRITTEN], ''));
        // One made from here and used for nothing else is left with its number alone, which is what keeps it from being written to.
        $contact = $ghl->contact((string) $on->ghl_contact_id);
        $ours = ($contact['source'] ?? null) === self::SOURCE && array_filter((array) ($contact['tags'] ?? []), fn (string $tag): bool => ! str_starts_with($tag, (string) $settings->get('ghl_etiqueta')) && $tag !== 'baja-whatsapp') === [];
        $body = [...($notes === [] ? [] : ['customFields' => $notes]), ...($ours ? ['firstName' => 'Baja', 'lastName' => $on->reference(), 'name' => 'Baja '.$on->reference(), 'email' => null] : [])];
        if ($body !== []) {
            $ghl->call('PUT', '/contacts/'.rawurlencode((string) $on->ghl_contact_id), $body);
        }
        $on->forceFill(['ghl_baja_pendiente' => false, 'ghl_agente' => false])->save();
        Event::log($on->team_id, 'ghl', 'ghl_baja', $on);
    }

    private static function attempt(Opportunity $on, callable $work): bool
    {
        try {
            // One at a time: the round and what has just moved could both be making the same opportunity there. The other waits for the next round.
            return (bool) Cache::lock('captacion.ghl.'.$on->getKey(), 120)->get(function () use ($on, $work): bool {
                $on->refresh();
                $work();
                $on->forceFill(['ghl_intentos' => 0])->save();

                return true;
            });
        } catch (Throwable $e) {
            report($e);
            $on->forceFill(['ghl_intentos' => $on->ghl_intentos + 1])->save();
            if ($on->ghl_intentos === self::MAX_TRIES) {
                Notices::closer($on, 'ghl_falla:'.$on->getKey().':'.now()->toDateString(), __('captacion.avisos.ghl_falla'), outside: false);
            }
            Event::log($on->team_id, 'error', 'GoHighLevel: '.($e instanceof CaptureException ? $e->getMessage() : class_basename($e)), $on);   // its answer may carry their phone

            return false;
        }
    }

    /**
     * @return list<Carbon> in Madrid's time
     *
     * @throws CaptureException
     */
    public static function freeSlots(string $calendar, Carbon $from, Carbon $to, ?string $userId = null): array
    {
        try {
            $answer = (new GhlClient())->get('/calendars/'.rawurlencode($calendar).'/free-slots?'.http_build_query(['startDate' => $from->getTimestampMs(), 'endDate' => $to->getTimestampMs(), 'timezone' => Clock::TZ, 'userId' => $userId]));
        } catch (Throwable $e) {
            report($e);
            throw new CaptureException('ghl_sin_respuesta');
        }
        $slots = [];
        foreach ($answer as $day) {
            foreach (is_array($day) ? (array) ($day['slots'] ?? []) : [] as $slot) {
                $at = rescue(fn (): Carbon => Carbon::parse((string) $slot)->setTimezone(Clock::TZ), report: false);
                if ($at instanceof Carbon && $at->isFuture()) {
                    $slots[] = $at;
                }
            }
        }
        usort($slots, fn (Carbon $a, Carbon $b): int => $a <=> $b);

        return $slots;
    }

    /** @throws CaptureException */
    public static function book(Opportunity $on, Closer $closer, string $calendar, Carbon $at, int $minutes, ?string $link = null): string
    {
        if ($on->ghl_contact_id === null) {
            throw new CaptureException('ghl_sin_contacto');
        }
        try {
            $answer = (new GhlClient())->call('POST', '/calendars/events/appointments', array_filter(['calendarId' => $calendar, 'locationId' => config('ghl.location_id'), 'contactId' => $on->ghl_contact_id, 'startTime' => $at->toIso8601String(), 'endTime' => $at->copy()->addMinutes($minutes)->toIso8601String(),
                'title' => 'CLARTO · '.$on->reference(), 'appointmentStatus' => 'confirmed', 'assignedUserId' => $closer->ghl_user_id, 'address' => $link, 'meetingLocationType' => $link === null ? null : 'custom', 'toNotify' => false], filled(...)));
        } catch (Throwable $e) {
            report($e);
            throw new CaptureException('ghl_cita_rechazada');
        }

        return (string) ($answer['id'] ?? $answer['appointment']['id'] ?? throw new CaptureException('ghl_cita_rechazada'));
    }

    /** @throws CaptureException */
    public static function closeAppointment(Appointment $appointment, string $state): void
    {
        if (! self::on(Settings::forTeam($appointment->team_id))) {
            return;
        }
        try {
            (new GhlClient())->call('PUT', '/calendars/events/appointments/'.rawurlencode((string) $appointment->ghl_event_id), ['appointmentStatus' => ['realizada' => 'showed', 'no_presentado' => 'noshow'][$state] ?? 'cancelled']);
        } catch (Throwable $e) {
            report($e);
            throw new CaptureException('ghl_sin_respuesta');
        }
    }

    /**
     * What its workflows tell: an appointment, that the owner wants a person, is interested, is not, wants no more
     * messages, or that somebody has changed the opportunity. The contact has to be one of ours, and everything is read
     * again from GoHighLevel, not from the notice. Which home it is about is known by its id: with several and without it,
     * none is touched. Wanting no more messages is about all of them.
     *
     * @param  array{evento: string, contact_id: string, cita_id: ?string, oportunidad_id: ?string}  $data
     */
    public static function told(array $data): string
    {
        if ($data['evento'] === 'oportunidad') {
            $on = Opportunity::query()->where('team_id', GhlWhatsApp::teamId())->where('ghl_contact_id', $data['contact_id'])->where('ghl_opportunity_id', $data['oportunidad_id'])->first();
            $settings = $on === null ? null : Settings::forTeam($on->team_id);

            return $on !== null && self::on($settings) && self::attempt($on, fn () => self::reconcile($on, new GhlClient(), $settings)) ? 'procesado' : 'ignorado';
        }
        $exact = $data['evento'] !== 'baja' && filled($data['oportunidad_id'] ?? null);
        $on = Opportunity::query()->where('team_id', GhlWhatsApp::teamId())->where('ghl_contact_id', $data['contact_id'])->whereNotIn('estado', $data['evento'] === 'baja' ? ['baja'] : ['captado', 'baja'])
            ->when($exact, fn ($q) => $q->where('ghl_opportunity_id', $data['oportunidad_id']))->orderByRaw("estado = 'captado'")->latest('ultima_interaccion')->latest('id')->first();
        if ($on === null || (! self::on($settings = Settings::forTeam($on->team_id)) && $data['evento'] !== 'baja')) {   // an opt-out counts always
            return 'ignorado';
        }
        if ($data['evento'] === 'lectura') {   // something has changed there: read at once, without waiting for the round
            return in_array($on->estado, self::HEARD, true) && self::attempt($on, fn () => self::read($on, $settings)) ? 'procesado' : 'ignorado';
        }
        if ($data['evento'] === 'cita') {
            self::appointments($on, $settings);   // each one by its own id

            return 'procesado';
        }
        if (! $exact && $data['evento'] !== 'baja') {
            $live = self::live($on);
            if ($live->count() > 1) {
                self::unclear($on, $live, Event::why(['humano' => 'pide_persona', 'cualificado' => 'cualificado_en_ghl', 'respuesta' => 'ha_respondido'][$data['evento']] ?? $data['evento']));

                return 'ambiguo';
            }
            $on = $live->first() ?? $on;
        }
        self::heard($on, $data['evento']);

        return 'procesado';
    }

    /** What the owner wants, whoever found it out: its agent, a workflow or our own reading of the answer. */
    public static function heard(Opportunity $on, string $what, string $why = 'cualificado_en_ghl'): void
    {
        match ($what) {
            'baja' => self::noMore($on),
            'humano' => self::handOver($on),
            'cualificado' => in_array($on->estado, ['contactado', 'conversacion'], true) && Funnel::move($on, 'cualificado', $why),
            'sin_interes' => in_array($on->estado, ['contactado', 'conversacion', 'cualificado', 'cita_cancelada'], true) && Funnel::move($on, 'perdido', 'sin_interes'),
            'no_elegible' => in_array($on->estado, ['contactado', 'conversacion', 'cualificado', 'cita_cancelada'], true) && Funnel::move($on, 'descartado', 'no_elegible'),
            'respuesta' => in_array($on->estado, ['autorizado', 'contactado'], true) && Funnel::move($on, 'conversacion', 'ha_respondido'),
            default => null,
        };
    }

    private static function noMore(Opportunity $on): void
    {
        if ($on->estado !== 'captado') {
            Funnel::move($on, 'baja', 'baja_en_ghl');
        } elseif ($on->phone() !== null) {
            Funnel::block($on->team_id, $on->phone());   // of a client only the messages stop: their file stays
        }
    }

    private static function handOver(Opportunity $on): void
    {
        if ($on->analisis['humano'] ?? false) {
            return;
        }
        $on->remember(['humano' => true]);
        Event::log($on->team_id, 'ghl', 'pide_persona', $on);
        Notices::closer($on, 'persona:'.$on->getKey().':'.now()->toDateString(), __('captacion.avisos.pide_persona'), $on->ghl_resumen);
    }

    /** Those the owner has there, oldest first, so that the last one booked is the one that stays. */
    private static function appointments(Opportunity $on, Settings $settings): void
    {
        $events = (array) ((new GhlClient())->get('/contacts/'.rawurlencode((string) $on->ghl_contact_id).'/appointments')['events'] ?? []);
        usort($events, fn (array $a, array $b): int => strcmp((string) ($a['dateAdded'] ?? $a['startTime'] ?? ''), (string) ($b['dateAdded'] ?? $b['startTime'] ?? '')));
        foreach ($events as $event) {
            if (filled($event['id'] ?? null) && filled($event['startTime'] ?? null)) {
                self::appointment($on->refresh(), $event, $settings);
            }
        }
    }

    /** @param array<string, mixed> $event */
    private static function appointment(Opportunity $on, array $event, Settings $settings): void
    {
        $id = (string) $event['id'];
        $closer = Closer::query()->where('team_id', $on->team_id)->where(fn ($q) => $q->where('calendario_llamada', $event['calendarId'] ?? '-')->orWhere('calendario_video', $event['calendarId'] ?? '-'))
            ->orderByRaw('ghl_user_id = ? desc', [(string) ($event['assignedUserId'] ?? '')])->first();
        if ($closer === null) {
            return;   // of another calendar of the company
        }
        // Its answers spell it both ways, and leave the time zone out when it is the account's.
        $state = ['cancelled' => 'cancelada', 'invalid' => 'cancelada', 'noshow' => 'no_presentado', 'showed' => 'realizada'][$event['appointmentStatus'] ?? $event['appoinmentStatus'] ?? ''] ?? 'confirmada';
        $moment = fn (string $at): Carbon => Carbon::parse($at, Clock::TZ)->setTimezone((string) config('app.timezone'));
        $start = $moment((string) $event['startTime']);
        $known = Appointment::query()->where('ghl_event_id', $id)->first();
        $on = $known?->opportunity ?? $on;   // it stays with the home it was made for
        if ($known !== null && $state !== 'confirmada') {
            Agenda::close($known, $state, 'desde_ghl', tellGhl: false);

            return;
        }
        if ($known !== null && $known->estado !== 'confirmada') {
            if ($start->isPast() || $known->empieza_en->equalTo($start)) {
                if ($known->resultado !== null) {
                    rescue(fn () => self::closeAppointment($known, $known->estado));   // it did not hear what came of it
                }

                return;
            }
            // Given another time once it was over: it is another one, and what was said of the first stays with the first.
            $known->forceFill(['ghl_event_id' => null])->save();
            $known = null;
        }
        if ($known === null && ($state !== 'confirmada' || $start->isPast())) {
            return;
        }
        $kind = $closer->calendario_video === $event['calendarId'] ? 'videollamada' : 'llamada';
        $address = (string) filter_var($event['address'] ?? null, FILTER_VALIDATE_URL);
        $link = str_starts_with($address, 'https://') ? $address : ($kind === 'videollamada' ? $closer->enlace_video : null);
        $times = ['empieza_en' => $start, 'termina_en' => isset($event['endTime']) ? $moment((string) $event['endTime']) : $start->copy()->addMinutes(Agenda::minutes($settings, $kind))];
        if ($known !== null) {
            if ($closer->user_id !== $known->user_id && filled($closer->ghl_user_id) && $closer->ghl_user_id === ($event['assignedUserId'] ?? null)) {
                DB::transaction(fn () => Agenda::hand($known, $closer->user_id));
            }
            if (! $known->empieza_en->equalTo($start)) {
                DB::transaction(function () use ($known, $times, $on, $settings): void {
                    $known->forceFill($times)->save();
                    Event::log($on->team_id, 'cita', 'reprogramada', $on, null, 'confirmada');
                    Agenda::moved($known, $settings);
                });
            }
            if ($kind === 'videollamada' && filled($link) && $link !== $known->enlace) {
                DB::transaction(fn () => Agenda::linked($known, $link));
            }

            return;
        }
        // The same owner may have several homes with us: which one it is about is not guessed. Its reference in the title says it.
        $live = self::live($on);
        $named = $live->count() > 1 ? Opportunity::spokenOf($live, (string) ($event['title'] ?? '')) : null;
        $live = $named === null ? $live : collect([$named]);
        if ($live->count() > 1) {
            Notices::closer($on, 'cita_ambigua:'.$id, __('captacion.avisos.cita_ambigua'), $start->copy()->timezone(Clock::TZ)->format('d/m/Y H:i').' · '.$live->map->reference()->implode(', '), $closer->user);

            return;
        }
        $on = $live->first() ?? $on;
        // First the one it replaces: if we fail in between, the new one is still there to be read again.
        foreach ($on->appointments()->where('estado', 'confirmada')->where(fn ($q) => $q->whereNull('ghl_event_id')->orWhere('ghl_event_id', '!=', $id))->get() as $old) {
            rescue(fn () => Agenda::close($old, 'reprogramada', 'reprogramada'));
        }
        DB::transaction(function () use ($id, $times, $on, $closer, $kind, $link, $settings): void {
            $made = Appointment::query()->firstOrCreate(['ghl_event_id' => $id], [...$times, 'team_id' => $on->team_id, 'opportunity_id' => $on->getKey(), 'user_id' => $closer->user_id, 'modalidad' => $kind, 'enlace' => $link]);
            if ($made->wasRecentlyCreated) {
                Agenda::booked($made, $settings, inTurns: true);
            }
        });
    }
}
