<?php

declare(strict_types=1);

namespace App\Capture;

use App\Capture\Models\Appointment;
use App\Capture\Models\Closer;
use App\Capture\Models\Event;
use App\Capture\Models\Message;
use App\Capture\Models\Opportunity;
use App\Capture\Models\Settings;
use App\Capture\Models\Text;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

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
            return array_values(array_filter(Ghl::freeSlots($calendar, $from, $from->copy()->addDays($days)), fn (Carbon $at): bool => ! self::taken($closer->team_id, $closer->user_id, $at, $minutes)));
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
                if (! array_any(Ghl::freeSlots($calendar, $at->copy()->subHour(), $at->copy()->addDay()), fn (Carbon $free): bool => $free->equalTo($at))) {
                    throw new CaptureException('hueco_ocupado');
                }
                $eventId = Ghl::book($on, $closer, $calendar, $at, $minutes);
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
            // GoHighLevel's own notice of it may have got here first.
            $appointment = $eventId === null ? Appointment::query()->create($data) : Appointment::query()->firstOrCreate(['ghl_event_id' => $eventId], $data);
            if ($appointment->wasRecentlyCreated) {
                self::booked($appointment, $settings);
            }

            return $appointment;
        });
    }

    /**
     * What follows from an appointment, booked here or in GoHighLevel.
     *
     * @param  bool  $told  whoever booked it has just told the owner in the same conversation (GoHighLevel's agent)
     */
    public static function booked(Appointment $appointment, Settings $settings, bool $told = false): void
    {
        $on = $appointment->opportunity;
        Event::log($on->team_id, 'cita', $appointment->modalidad, $on, null, 'confirmada');
        Funnel::move($on, 'cita', 'cita_concertada');
        $on->forceFill(['responsable_id' => $on->responsable_id ?? $appointment->user_id, 'ultima_interaccion' => now()])->save();
        if ($told) {
            $on->unsetRelation('responsable');
            Notices::about($on, __('captacion.avisos.cita'), $appointment->empieza_en->copy()->timezone(Clock::TZ)->format('d/m/Y H:i').' · '.__('captacion.modalidades.'.$appointment->modalidad));
        } else {
            self::queue($on, $settings, 'cita', 'cita:'.$appointment->getKey(), now());
        }
        self::remind($appointment, $settings);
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
                self::queue($on, $settings, 'recordatorio', 'rec:'.$appointment->getKey().':'.$appointment->empieza_en->getTimestamp().':'.(int) $hours, $when);
            }
        }
    }

    private static function queue(Opportunity $on, Settings $settings, string $stage, string $key, Carbon $when): void
    {
        if ($on->refusal() === null && Text::approved($on->team_id, $stage, $on->campaign->idioma ?? 'es', $on->perfil, $on->campaign_id) !== null) {
            Message::query()->firstOrCreate(['clave' => Campaigns::key($settings, $key)], ['team_id' => $on->team_id, 'opportunity_id' => $on->getKey(), 'campaign_id' => $on->campaign_id, 'etapa' => $stage, 'enviar_en' => $when]);
        }
    }

    /** Held, not turned up, or cancelled. What was taken for held because nobody said anything can still be put right. */
    public static function close(Appointment $appointment, string $state, string $why, bool $tellGhl = true): void
    {
        $guessed = $appointment->guessed();
        if (($appointment->estado !== 'confirmada' && ! $guessed) || ! in_array($state, ['realizada', 'no_presentado', 'cancelada', 'reprogramada'], true)) {
            return;
        }
        if ($tellGhl && $appointment->ghl_event_id !== null) {
            Ghl::closeAppointment($appointment, $state);
        }
        $on = $appointment->opportunity;
        $before = $appointment->estado;
        $appointment->forceFill(['estado' => $state, 'motivo' => mb_strimwidth($why, 0, 290, '…')])->save();
        $on->messages()->where('estado', 'pendiente')->whereIn('etapa', ['cita', 'recordatorio'])->update(['estado' => 'cancelado', 'motivo' => 'cita_'.$state]);
        Event::log($on->team_id, 'cita', $why, $on, $before, $state);
        if (in_array($state, ['cancelada', 'no_presentado'], true) && ($on->estado === 'cita' || ($guessed && $on->estado === 'negociacion'))) {
            Funnel::move($on, 'cita_cancelada', $state === 'cancelada' ? $why : 'no_presentado');
            $settings = Settings::forTeam($on->team_id);
            $next = Clock::next(now(), $settings->get('dias'), $settings->get('ventanas'));
            if ($next !== null) {   // offered again, once per home
                self::queue($on, $settings, 'reagendar', 'reag:'.$on->getKey(), $next);
            }
        }
        if ($state === 'realizada' && $on->estado === 'cita') {
            Funnel::move($on, 'negociacion', 'cita_realizada');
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
        if ($closer->ausente_hasta !== null && $day->toDateString() <= $closer->ausente_hasta->toDateString()) {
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
