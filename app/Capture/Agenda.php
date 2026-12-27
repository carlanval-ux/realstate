<?php

declare(strict_types=1);

namespace App\Capture;

use App\Capture\Models\Appointment;
use App\Capture\Models\Closer;
use App\Capture\Models\Event;
use App\Capture\Models\Opportunity;
use App\Capture\Models\Settings;
use App\Capture\Models\Text;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Calls and video calls. With GoHighLevel's calendars on, its free hours are the ones offered and it is asked again just
 * before booking; without them, whoever closes has their hours here. Nobody is ever booked twice at the same time.
 */
final class Agenda
{
    public static function minutes(Settings $settings, string $kind): int
    {
        return max(5, (int) $settings->get($kind === 'videollamada' ? 'video_min' : 'llamada_min'));
    }

    /**
     * Free starts, soonest first.
     *
     * @return list<Carbon> in Madrid's time
     */
    public static function slots(Closer $closer, string $kind, int $days = 7): array
    {
        $settings = Settings::forTeam($closer->team_id);
        $minutes = self::minutes($settings, $kind);
        $from = now(Clock::TZ)->addHour()->ceilMinutes(15);
        $calendar = self::calendar($settings, $closer, $kind);
        if ($calendar !== null) {
            return array_values(array_filter(Ghl::freeSlots($calendar, $from, $from->copy()->addDays($days), $closer->ghl_user_id), fn (Carbon $at): bool => ! $closer->awayOn($at) && ! Clock::holiday($at) && ! self::taken($closer->team_id, $closer->user_id, $at, $minutes)));
        }
        $slots = [];
        for ($i = 0; $i <= $days; $i++) {
            $day = $from->copy()->startOfDay()->addDays($i);
            foreach (self::hours($settings, $closer, $day) as $window) {
                $end = Carbon::parse($day->toDateString().' '.$window['hasta'], Clock::TZ);
                for ($at = Carbon::parse($day->toDateString().' '.$window['desde'], Clock::TZ); $at->copy()->addMinutes($minutes)->lte($end); $at = $at->copy()->addMinutes($minutes)) {
                    if ($at->gte($from) && Clock::open($at, [$day->dayOfWeekIso], [$window]) && ! self::taken($closer->team_id, $closer->user_id, $at, $minutes)) {
                        $slots[] = $at;
                    }
                }
            }
        }

        return $slots;
    }

    /**
     * Books it. A previous one still to come is moved: there is one at a time.
     *
     * @throws CaptureException
     */
    public static function book(Opportunity $on, int $userId, string $kind, Carbon $at, ?string $link = null): Appointment
    {
        $closer = Closer::query()->where('team_id', $on->team_id)->where('user_id', $userId)->where('activo', true)->first() ?? throw new CaptureException('sin_comercial');
        $settings = Settings::forTeam($on->team_id);
        $minutes = self::minutes($settings, $kind);
        $link ??= $kind === 'videollamada' ? $closer->enlace_video : null;
        if (! in_array($kind, Appointment::KINDS, true) || $at->isPast() || in_array($on->estado, ['captado', 'perdido', 'descartado', 'baja'], true)) {
            throw new CaptureException('cita_imposible');
        }

        return Cache::lock('captacion.agenda.'.$on->team_id.'.'.$userId, 60)->block(10, function () use ($on, $closer, $settings, $kind, $minutes, $at, $link): Appointment {
            $previous = $on->appointments()->where('estado', 'confirmada')->get();
            if (self::taken($on->team_id, $closer->user_id, $at, $minutes, $previous->modelKeys())) {
                throw new CaptureException('hueco_ocupado');
            }
            $calendar = self::calendar($settings, $closer, $kind);
            $eventId = null;
            if ($calendar !== null) {
                if (! array_any(Ghl::freeSlots($calendar, $at->copy()->subHour(), $at->copy()->addDay(), $closer->ghl_user_id), fn (Carbon $free): bool => $free->equalTo($at))) {
                    throw new CaptureException('hueco_ocupado');
                }
                $eventId = Ghl::book($on, $closer, $calendar, $at, $minutes, $link);
            }
            try {
                foreach ($previous as $old) {
                    self::close($old, 'reprogramada', 'reprogramada');
                }
            } catch (CaptureException $e) {
                // The new one does not stay in GoHighLevel by itself, without anybody knowing of it here.
                if ($eventId !== null) {
                    rescue(fn () => Ghl::closeAppointment(new Appointment(['team_id' => $on->team_id, 'ghl_event_id' => $eventId]), 'cancelada'));
                }
                throw $e;
            }
            $utc = $at->copy()->setTimezone((string) config('app.timezone'));
            $data = ['team_id' => $on->team_id, 'opportunity_id' => $on->getKey(), 'user_id' => $closer->user_id, 'modalidad' => $kind, 'empieza_en' => $utc, 'termina_en' => $utc->copy()->addMinutes($minutes), 'enlace' => $link];

            return DB::transaction(function () use ($eventId, $data, $settings): Appointment {
                // GoHighLevel's own notice of it may have got here first.
                $appointment = $eventId === null ? Appointment::query()->create($data) : Appointment::query()->firstOrCreate(['ghl_event_id' => $eventId], $data);
                if ($appointment->wasRecentlyCreated) {
                    self::booked($appointment, $settings);
                }

                return $appointment;
            });
        });
    }

    /**
     * What follows from an appointment, booked here or in GoHighLevel.
     *
     * @param  bool  $inTurns  GoHighLevel shared it out in turns: whoever got the call carries the home
     */
    public static function booked(Appointment $appointment, Settings $settings, bool $inTurns = false): void
    {
        $on = $appointment->opportunity;
        Event::log($on->team_id, 'cita', $appointment->modalidad, $on, null, 'confirmada');
        foreach (array_keys(Settings::DEFAULTS['secuencias']) as $which) {
            if (! in_array($which, ['datos', 'firma'], true)) {
                Sequences::stop($on, $which, 'cita_concertada');
            }
        }
        if ($on->estado !== 'encargo') {   // a call about a mandate already under way does not take it back
            Funnel::move($on, 'cita', 'cita_concertada');
        }
        $on->forceFill(['responsable_id' => $on->responsable_id ?? $appointment->user_id, 'ultima_interaccion' => now(), 'seguir_en' => null])->save();
        $on->unsetRelation('responsable');
        if ($inTurns) {
            self::carry($on, $appointment->user_id);
        }
        self::confirm($appointment, 'cita:'.$appointment->getKey());
        Notices::closer($on, 'cita:'.$appointment->getKey().':'.$appointment->empieza_en->getTimestamp(), __('captacion.avisos.cita'), self::when($appointment).self::room($appointment)."\n".$on->sheet().(filled($on->ghl_resumen) ? "\n".$on->ghl_resumen : ''), to: $appointment->user);
        self::remind($appointment, $settings);
    }

    /**
     * The owner gets it in writing by WhatsApp, whoever booked it, and by e-mail too when we have it. One still to go out
     * already says what is true when it does. A video call without its link waits for the next round, in case it gets there.
     */
    private static function confirm(Appointment $appointment, string $key): void
    {
        $on = $appointment->opportunity;
        if ($on->messages()->where('etapa', 'cita')->where('estado', 'pendiente')->exists()) {
            return;
        }
        Sequences::one($on, 'cita', $key, now());
        if ($appointment->modalidad !== 'videollamada' || filled($appointment->enlace)) {
            $id = $on->getKey();
            dispatch(fn () => Sender::now($id))->afterCommit();
        }
    }

    /** Its link got here after it did, or is another one: whoever has to use it is sent it. */
    public static function linked(Appointment $appointment, string $link): void
    {
        $appointment->forceFill(['enlace' => $link])->save();
        self::confirm($appointment, 'cita:'.$appointment->getKey().':'.md5($link));
    }

    /** The link of a video call, or that it has none yet: without it nobody can join. */
    private static function room(Appointment $appointment): string
    {
        return $appointment->modalidad === 'videollamada' ? "\n".($appointment->enlace ?? __('captacion.avisos.sin_enlace')) : '';
    }

    /** It has another time: whoever has it is told and the reminders are made again. */
    public static function moved(Appointment $appointment, Settings $settings): void
    {
        $on = $appointment->opportunity;
        if ($on->estado === 'cita_pendiente') {
            Funnel::move($on, 'cita', 'cita_reprogramada');
        }
        Notices::closer($on, 'cita:'.$appointment->getKey().':'.$appointment->empieza_en->getTimestamp(), __('captacion.avisos.cita_cambiada'), self::when($appointment).self::room($appointment), to: $appointment->user);
        self::confirm($appointment, 'cita:'.$appointment->getKey().':'.$appointment->empieza_en->getTimestamp());
        self::remind($appointment, $settings);
    }

    /** Given to somebody else in GoHighLevel at the same time: they are told, and the owner's reminders stay as they were. */
    public static function hand(Appointment $appointment, int $userId): void
    {
        $appointment->forceFill(['user_id' => $userId])->save();
        $appointment->unsetRelation('user');
        $on = $appointment->opportunity;
        self::carry($on, $userId);
        Notices::closer($on, 'cita:'.$appointment->getKey().':'.$appointment->empieza_en->getTimestamp().':'.$userId, __('captacion.avisos.cita'), self::when($appointment).self::room($appointment)."\n".$on->sheet().(filled($on->ghl_resumen) ? "\n".$on->ghl_resumen : ''), to: $appointment->user);
    }

    /** A mandate already under way stays with whoever is preparing it. */
    private static function carry(Opportunity $on, int $userId): void
    {
        if ($on->responsable_id === $userId || $on->estado === 'encargo') {
            return;
        }
        $on->forceFill(['responsable_id' => $userId])->save();
        $on->unsetRelation('responsable');
        Event::log($on->team_id, 'asignado', $on->responsable?->name, $on);
    }

    /** «12/01/2027 11:00 · Llamada» */
    public static function when(Appointment $appointment): string
    {
        return $appointment->empieza_en->copy()->timezone(Clock::TZ)->format('d/m/Y H:i').' · '.__('captacion.modalidades.'.$appointment->modalidad);
    }

    /** The one whose result is wanted: the last one begun without it, else the next to come. */
    public static function awaiting(Opportunity $on): ?Appointment
    {
        $open = $on->appointments()->whereNull('resultado')->whereIn('estado', ['confirmada', 'realizada'])->orderBy('empieza_en')->orderBy('id')->get();

        return $open->last(fn (Appointment $one): bool => $one->unanswered()) ?? $open->first();
    }

    /** «12/01/2027 11:00 · #45»: how GoHighLevel's card says which appointment its result is of. */
    public static function label(Opportunity $on): ?string
    {
        $one = self::awaiting($on);

        return $one === null ? null : $one->empieza_en->copy()->timezone(Clock::TZ)->format('d/m/Y H:i').' · #'.$one->getKey();
    }

    /** Its reminders, by our own number wherever it was booked: GoHighLevel's calendars tell the owner nothing. Those of a time it no longer has are dropped. */
    public static function remind(Appointment $appointment, Settings $settings): void
    {
        $on = $appointment->opportunity;
        $on->messages()->where('estado', 'pendiente')->where('etapa', 'recordatorio')->update(['estado' => 'cancelado', 'motivo' => 'cita_reprogramada']);
        $times = [];
        foreach ((array) $settings->get('recordatorios') as $hours) {
            // Never on a Sunday or at night: the last moment before that is allowed, and not twice at the same one.
            $when = Clock::last($appointment->empieza_en->copy()->subHours((int) $hours), ...Clock::REMINDERS);
            if ($when !== null && $when->isFuture() && ! in_array($when->getTimestamp(), $times, true)) {
                $times[] = $when->getTimestamp();
                Sequences::one($on, 'recordatorio', 'rec:'.$appointment->getKey().':'.$appointment->empieza_en->getTimestamp().':'.(int) $hours, $when);
            }
        }
    }

    /**
     * What came of it, said by whoever had it, here or in GoHighLevel. Having been held is not having accepted anything:
     * each result has its own way on, and until one is given the appointment waits for it. The result and all that follows
     * from it are kept together, or nothing is, so that trying again neither loses nor repeats anything.
     *
     * @param  ?Carbon  $day  the one they asked for, in «seguimiento»
     *
     * @throws CaptureException
     */
    public static function result(Appointment $appointment, string $result, ?Carbon $day = null, bool $tellGhl = true): void
    {
        if (! in_array($result, Appointment::RESULTS, true) || $appointment->empieza_en->isFuture()) {
            throw new CaptureException('cita_sin_celebrar');
        }
        if ($result === 'seguimiento' && ($day === null || $day->lte(now()))) {
            throw new CaptureException('falta_fecha');
        }
        DB::transaction(function () use ($appointment, $result, $day, $tellGhl): void {
            $appointment->setRawAttributes(Appointment::query()->lockForUpdate()->findOrFail($appointment->getKey())->getAttributes(), true);
            if (! $appointment->unanswered()) {
                return;
            }
            $appointment->forceFill(['resultado' => $result, 'resultado_en' => now()])->save();
            self::close($appointment, $result === 'no_asiste' ? 'no_presentado' : 'realizada', 'resultado_'.$result, $tellGhl);
            $on = $appointment->opportunity->refresh();
            // They have already agreed to talk again: that appointment goes on, unless there is nothing left to talk about.
            if (! in_array($result, ['propuesta', 'pensarlo', 'seguimiento'], true) || ! $on->hasAppointmentAhead()) {
                self::after($on, $result, $day);
            }
        });
    }

    /** Where each result leads, also of a call that was not in the diary. */
    public static function after(Opportunity $on, string $result, ?Carbon $day = null): void
    {
        if ($on->estado === 'encargo' || ! in_array($on->estado, Funnel::BUSY, true)) {
            return;
        }
        DB::transaction(function () use ($on, $result, $day): void {
            $on->forceFill(['ultima_interaccion' => now()])->remember(['propuesta_pendiente' => null]);
            match ($result) {
                'acepta' => Funnel::move($on, 'encargo', 'resultado_acepta'),
                'propuesta', 'pensarlo', 'seguimiento' => Funnel::move($on, 'negociacion', 'resultado_'.$result),
                'no_interesado' => Funnel::move($on, 'perdido', 'sin_interes'),
                'no_elegible' => Funnel::move($on, 'descartado', 'no_elegible'),
                default => null,
            };
            match ($result) {
                'acepta' => self::askToPrepare($on),
                'propuesta' => self::askForProposal($on),
                'pensarlo' => Sequences::start($on, 'llamada'),
                'seguimiento' => Sequences::later($on, $day),
                default => null,
            };
        });
    }

    /** With its terms already agreed it goes out by itself. Otherwise whoever carries it is asked for them: nothing is written about a proposal that has not gone out. */
    private static function askForProposal(Opportunity $on): void
    {
        Sequences::stopAll($on, 'otra_secuencia');
        if (Proposals::queue($on)) {
            return;
        }
        $on->remember(['propuesta_pendiente' => true]);
        Notices::closer($on, 'propuesta:'.$on->getKey().':'.$on->estado_en?->getTimestamp(), __('captacion.avisos.preparar_propuesta'), action: Proposals::action($on));
    }

    /**
     * The proposal is in the owner's hands: only from now on is it followed up.
     *
     * @throws CaptureException
     */
    public static function proposalSent(Opportunity $on): void
    {
        if ($on->estado !== 'negociacion') {
            throw new CaptureException('cambio_imposible');
        }
        $on->forceFill(['ultima_interaccion' => now()])->remember(['propuesta_pendiente' => null]);
        Event::log($on->team_id, 'encargo', 'propuesta_enviada', $on);
        Sequences::start($on, 'propuesta');
    }

    /** What held the owner back on the call and what moves them, for what is written to them afterwards. Said again, it replaces what it said. */
    public static function note(Opportunity $on, ?string $objection, ?string $motive): void
    {
        $slug = Str::slug((string) $objection, '_');
        $known = array_find(Text::OBJECTIONS, fn (string $one): bool => in_array($slug, [$one, Str::slug(__('captacion.objeciones.'.$one, locale: 'es'), '_')], true));
        // It goes into a message as it is: no links, phones or anything the texts use for themselves.
        $motive = Str::squish((string) preg_replace('/[{}\[\]|]/', '', (string) $motive));
        $motive = $motive === '' || mb_strlen($motive) > 80 || preg_match('/https?:|www\.|(?:\d[\s.\-]?){9,}/i', $motive) === 1 ? null : $motive;
        if ($known === null && $motive === null) {
            return;
        }
        $on->forceFill(['motivacion' => $motive ?? $on->motivacion])->remember(['objecion' => $known ?? ($on->analisis['objecion'] ?? null)]);
    }

    /** Terms have been agreed with them: the call that was waiting for its result has it. With several, a person says of each. */
    public static function accepted(Opportunity $on): void
    {
        $waiting = $on->appointments()->get()->filter(fn (Appointment $one): bool => $one->unanswered());
        foreach ($waiting->count() === 1 ? $waiting : [] as $appointment) {
            $appointment->forceFill(['resultado' => 'acepta', 'resultado_en' => now()])->save();
            rescue(fn () => self::close($appointment, 'realizada', 'resultado_acepta'));
        }
    }

    private static function askToPrepare(Opportunity $on): void
    {
        Notices::closer($on, 'preparar:'.$on->getKey().':'.$on->estado_en?->getTimestamp(), __('captacion.avisos.preparar_encargo'), action: 'encargo');
    }

    /**
     * Somebody moved the card instead of writing the result down: it says the same, if only one was waiting for it. What
     * was still to come is called off when there is nothing left to talk about.
     */
    public static function follow(Opportunity $on, string $to, bool $byHand): void
    {
        $said = ['cita_cancelada' => 'no_asiste', 'negociacion' => 'pensarlo', 'encargo' => 'acepta', 'perdido' => 'no_interesado', 'descartado' => 'no_elegible'][$to] ?? null;
        $open = $on->appointments()->whereIn('estado', ['confirmada', 'realizada'])->get();
        $only = $open->filter(fn (Appointment $one): bool => $one->unanswered())->count() === 1;
        foreach ($open as $appointment) {
            if ($byHand && $said !== null && $only && $appointment->unanswered()) {
                $appointment->forceFill(['resultado' => $said, 'resultado_en' => now()])->save();
                rescue(fn () => self::close($appointment, $said === 'no_asiste' ? 'no_presentado' : 'realizada', 'resultado_'.$said));
            } elseif ($appointment->estado === 'confirmada' && $appointment->empieza_en->isFuture() && (in_array($to, ['captado', 'perdido', 'descartado'], true) || ($byHand && $to === 'cita_cancelada'))) {
                DB::afterCommit(fn () => rescue(fn () => self::close($appointment, 'cancelada', 'estado_'.$to)));   // GoHighLevel answers first
            }
        }
        if ($byHand && $to === 'negociacion') {
            Sequences::start($on, 'llamada');
        }
        if ($byHand && $to === 'encargo') {
            self::askToPrepare($on);
        }
    }

    /** Held, not turned up, or cancelled. Held without a result yet is still waiting for it. */
    public static function close(Appointment $appointment, string $state, string $why, bool $tellGhl = true): void
    {
        if (! in_array($appointment->estado, $state === 'realizada' ? ['confirmada'] : ['confirmada', 'realizada'], true) || ! in_array($state, ['realizada', 'no_presentado', 'cancelada', 'reprogramada'], true)
            || ($appointment->estado === 'realizada' && ($state !== 'no_presentado' || ! in_array($appointment->resultado, [null, 'no_asiste'], true)))) {
            return;
        }
        $tell = $tellGhl && $appointment->ghl_event_id !== null;
        $over = $appointment->empieza_en->isPast();
        if ($tell && ! $over) {
            Ghl::closeAppointment($appointment, $state);   // one called off has to be taken out of its calendar
        }
        DB::transaction(fn () => self::closed($appointment, $state, $why));
        if ($tell && $over) {
            // One that is over is over, whatever GoHighLevel answers. If it does not hear, it is told when its diary is read (Ghl::appointment).
            DB::afterCommit(fn () => rescue(fn () => Ghl::closeAppointment($appointment, $state)));
        }
    }

    private static function closed(Appointment $appointment, string $state, string $why): void
    {
        $on = $appointment->opportunity;
        $before = $appointment->estado;
        $appointment->forceFill(['estado' => $state, 'motivo' => mb_strimwidth($why, 0, 290, '…'), ...($state === 'no_presentado' ? ['resultado' => 'no_asiste', 'resultado_en' => $appointment->resultado_en ?? now()] : [])])->save();
        // Its own messages, not those of another appointment.
        $id = $appointment->getKey();
        $on->messages()->where('estado', 'pendiente')->where(fn ($q) => $q->where('clave', 'like', '%cita:'.$id)->orWhere('clave', 'like', '%cita:'.$id.':email')->orWhere('clave', 'like', '%rec:'.$id.':%'))->update(['estado' => 'cancelado', 'motivo' => 'cita_'.$state]);
        Event::log($on->team_id, 'cita', $why, $on, $before, $state);
        if ($on->hasAppointmentAhead($id)) {
            return;   // where it is now is told by the one to come
        }
        if (in_array($state, ['cancelada', 'no_presentado'], true) && in_array($on->estado, ['cita', 'cita_pendiente', 'cita_cancelada'], true)) {
            Funnel::move($on, 'cita_cancelada', $state === 'cancelada' ? $why : 'no_presentado');
            $settings = Settings::forTeam($on->team_id);
            $next = Clock::next(now(), $settings->get('dias'), $settings->get('ventanas'));
            if ($next !== null) {   // offered again, once per home
                Sequences::one($on, 'reagendar', 'reag:'.$on->getKey(), $next);
            }
            if ($state === 'cancelada') {
                Notices::closer($on, 'cancelada:'.$appointment->getKey(), __('captacion.avisos.cita_cancelada'), self::when($appointment), to: $appointment->user);
            }
        }
        if ($state === 'realizada' && $appointment->resultado === null && $on->estado === 'cita') {
            Funnel::move($on, 'cita_pendiente', 'cita_realizada');
        }
    }

    /** @param list<int> $except */
    private static function taken(int $teamId, int $userId, Carbon $at, int $minutes, array $except = []): bool
    {
        $start = $at->copy()->setTimezone((string) config('app.timezone'));

        return Appointment::query()->where('team_id', $teamId)->where('user_id', $userId)->where('estado', 'confirmada')->whereKeyNot($except)
            ->where('empieza_en', '<', $start->copy()->addMinutes($minutes))->where('termina_en', '>', $start)->exists();
    }

    /** @return list<array{desde: string, hasta: string}> */
    private static function hours(Settings $settings, Closer $closer, Carbon $day): array
    {
        if ($closer->awayOn($day)) {
            return [];
        }
        if (blank($closer->turnos)) {
            return in_array($day->dayOfWeekIso, array_map(intval(...), (array) $settings->get('dias')), true) ? (array) $settings->get('ventanas') : [];
        }

        return array_values(array_filter($closer->turnos, fn (array $turn): bool => (int) $turn['dia'] === $day->dayOfWeekIso));
    }

    private static function calendar(Settings $settings, Closer $closer, string $kind): ?string
    {
        $calendar = $kind === 'videollamada' ? $closer->calendario_video : $closer->calendario_llamada;

        return $settings->get('agenda_ghl') && Ghl::on($settings) && filled($calendar) ? $calendar : null;
    }
}
