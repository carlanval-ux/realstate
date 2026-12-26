<?php

declare(strict_types=1);

namespace App\Capture;

use App\Acquisition\GhlClient;
use App\Acquisition\GhlWhatsApp;
use App\Capture\Models\Appointment;
use App\Capture\Models\Closer;
use App\Capture\Models\Event;
use App\Capture\Models\Opportunity;
use App\Capture\Models\Settings;
use App\Modules\ClartoModules;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * GoHighLevel, only while it is turned on and not simulating: whoever gave their permission, their opportunity in its own
 * pipeline and their appointments. Liberu decides; there it is only shown and talked. What each one is there is kept by
 * its id, so doing it again changes nothing.
 */
final class Ghl
{
    /** Failures in a row after which it is tried only every six hours. */
    private const MAX_TRIES = 5;

    /** What goes there: nothing before the permission. */
    private const SHARED = ['autorizado', 'contactado', 'conversacion', 'cualificado', 'cita', 'cita_cancelada', 'negociacion', 'captado', 'perdido'];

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
            default => null,
        };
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
            ->with(['lead', 'servicio', 'campaign'])->orderByDesc('updated_at')->limit(200)->get();
        foreach ($some as $on) {
            if ($done >= 20) {
                break;
            }
            if (! in_array($on->refusal(), [null, 'descartado_equipo'], true) || self::mark($on, $settings) === $on->ghl_huella) {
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
        $running = self::on($settings);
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
        $ghl = new GhlClient();
        if ($on->ghl_contact_id === null) {
            $answer = $ghl->call('POST', '/contacts/upsert', array_filter(['locationId' => config('ghl.location_id'), 'name' => $on->person(), 'phone' => $on->phone(), 'source' => 'Liberu · Captación'], filled(...)));
            $on->forceFill(['ghl_contact_id' => (string) ($answer['contact']['id'] ?? throw new CaptureException('ghl_sin_respuesta'))])->save();
        }
        $tag = (string) $settings->get('ghl_etiqueta');
        $agent = $tag.'-agente';
        $talks = $on->refusal() === null && self::agentMayTalk($on, $settings);
        if ($talks) {
            $on->forceFill(['ghl_agente' => true])->save();
        }
        $ghl->addTags($on->ghl_contact_id, [$tag, ...($talks ? [$agent] : [])]);
        if (! $talks) {
            $ghl->removeTags($on->ghl_contact_id, [$agent]);
        }

        $body = array_filter([
            'pipelineId' => $settings->get('ghl_pipeline'), 'pipelineStageId' => ((array) $settings->get('ghl_etapas'))[$on->estado] ?? null, 'name' => 'Captación · '.$on->town().' · '.$on->reference(),
            'status' => match ($on->estado) {
                'captado' => 'won', 'perdido' => 'lost', default => 'open'
            },
            'assignedTo' => Closer::query()->where('team_id', $on->team_id)->where('user_id', $on->responsable_id)->value('ghl_user_id'),
            'customFields' => $ghl->fieldsPayload('opportunity', ['captacion_referencia' => $on->reference(), 'captacion_perfil' => $on->perfil, 'captacion_servicio' => $on->servicio?->nombre, 'captacion_fase' => $on->estado, 'captacion_permiso' => $on->permiso_origen, 'municipio' => $on->town()]),
        ], filled(...));
        if ($on->ghl_opportunity_id !== null) {
            $ghl->call('PUT', '/opportunities/'.rawurlencode($on->ghl_opportunity_id), $body);
        } else {
            $answer = $ghl->call('POST', '/opportunities/', $body + ['locationId' => config('ghl.location_id'), 'contactId' => $on->ghl_contact_id, 'source' => 'Liberu · Captación']);
            $on->forceFill(['ghl_opportunity_id' => (string) ($answer['opportunity']['id'] ?? throw new CaptureException('ghl_sin_respuesta'))])->save();
        }
        $on->forceFill(['ghl_huella' => self::mark($on, $settings)])->save();
        Event::log($on->team_id, 'ghl', 'ghl_sincronizada', $on, null, $on->estado);
    }

    /** The agent talks only to whoever wrote or was written to, and stops when a person takes over. */
    private static function agentMayTalk(Opportunity $on, Settings $settings): bool
    {
        return $settings->get('ia_ghl') && filled($settings->get('ia_aislamiento')) && in_array($on->estado, ['contactado', 'conversacion'], true) && ! ($on->analisis['humano'] ?? false);
    }

    private static function mark(Opportunity $on, Settings $settings): string
    {
        return hash('sha256', implode('|', [$on->estado, $on->responsable_id, $on->servicio_id, $on->permiso_origen, $settings->get('ghl_pipeline'), json_encode($settings->get('ghl_etapas')), $settings->get('ghl_etiqueta'), self::agentMayTalk($on, $settings) ? 1 : 0]));
    }

    /** Whoever does not want to be contacted: no WhatsApp from there either. */
    private static function forget(Opportunity $on, Settings $settings): void
    {
        $ghl = new GhlClient();
        $ghl->call('PUT', '/contacts/'.rawurlencode((string) $on->ghl_contact_id), ['dndSettings' => ['WhatsApp' => ['status' => 'active', 'message' => 'Baja en captación', 'code' => '']]]);
        $ghl->addTags((string) $on->ghl_contact_id, ['baja-whatsapp']);
        $ghl->removeTags((string) $on->ghl_contact_id, [$settings->get('ghl_etiqueta').'-agente']);
        foreach ($on->appointments()->where('motivo', 'baja')->whereNotNull('ghl_event_id')->where('empieza_en', '>', now())->get() as $appointment) {
            self::closeAppointment($appointment, 'cancelada');
        }
        $on->forceFill(['ghl_baja_pendiente' => false, 'ghl_agente' => false])->save();
        Event::log($on->team_id, 'ghl', 'ghl_baja', $on);
    }

    private static function attempt(Opportunity $on, callable $work): bool
    {
        try {
            $work();
            $on->forceFill(['ghl_intentos' => 0])->save();

            return true;
        } catch (Throwable $e) {
            report($e);
            $on->forceFill(['ghl_intentos' => $on->ghl_intentos + 1])->save();
            Event::log($on->team_id, 'error', 'GoHighLevel: '.($e instanceof CaptureException ? $e->getMessage() : class_basename($e)), $on);   // its answer may carry their phone

            return false;
        }
    }

    /**
     * @return list<Carbon> in Madrid's time
     *
     * @throws CaptureException
     */
    public static function freeSlots(string $calendar, Carbon $from, Carbon $to): array
    {
        try {
            $answer = (new GhlClient())->get('/calendars/'.rawurlencode($calendar).'/free-slots?'.http_build_query(['startDate' => $from->getTimestampMs(), 'endDate' => $to->getTimestampMs(), 'timezone' => Clock::TZ]));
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
    public static function book(Opportunity $on, Closer $closer, string $calendar, Carbon $at, int $minutes): string
    {
        if ($on->ghl_contact_id === null) {
            throw new CaptureException('ghl_sin_contacto');
        }
        try {
            $answer = (new GhlClient())->call('POST', '/calendars/events/appointments', array_filter(['calendarId' => $calendar, 'locationId' => config('ghl.location_id'), 'contactId' => $on->ghl_contact_id, 'startTime' => $at->toIso8601String(), 'endTime' => $at->copy()->addMinutes($minutes)->toIso8601String(),
                'title' => 'CLARTO · '.$on->reference(), 'appointmentStatus' => 'confirmed', 'assignedUserId' => $closer->ghl_user_id], filled(...)));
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
     * What its workflows tell: an appointment, that the owner wants a person, is interested, is not, or wants no more
     * messages. The contact has to be one of ours, and an appointment is read again from GoHighLevel, not from the notice.
     *
     * @param  array{evento: string, contact_id: string, cita_id: ?string}  $data
     */
    public static function told(array $data): string
    {
        $on = Opportunity::query()->where('team_id', GhlWhatsApp::teamId())->where('ghl_contact_id', $data['contact_id'])->whereNotIn('estado', $data['evento'] === 'baja' ? ['baja'] : ['captado', 'baja'])
            ->orderByRaw("estado = 'captado'")->latest('ultima_interaccion')->latest('id')->first();
        if ($on === null || (! self::on($settings = Settings::forTeam($on->team_id)) && $data['evento'] !== 'baja')) {   // an opt-out counts always
            return 'ignorado';
        }
        match ($data['evento']) {
            'cita' => self::appointment($on, (string) $data['cita_id'], $settings),
            'baja' => self::noMore($on),
            'humano' => self::handOver($on),
            'cualificado' => in_array($on->estado, ['contactado', 'conversacion'], true) && Funnel::move($on, 'cualificado', 'cualificado_en_ghl'),
            'sin_interes' => in_array($on->estado, ['contactado', 'conversacion', 'cualificado'], true) && Funnel::move($on, 'perdido', 'sin_interes'),
            'respuesta' => in_array($on->estado, ['autorizado', 'contactado'], true) && Funnel::move($on, 'conversacion', 'ha_respondido'),
        };

        return 'procesado';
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
        $on->forceFill(['analisis' => [...($on->analisis ?? []), 'humano' => true]])->save();
        Event::log($on->team_id, 'ghl', 'pide_persona', $on);
        Notices::about($on, __('captacion.avisos.pide_persona'));
    }

    private static function appointment(Opportunity $on, string $id, Settings $settings): void
    {
        $answer = (new GhlClient())->get('/calendars/events/appointments/'.rawurlencode($id));
        $event = (array) ($answer['appointment'] ?? $answer['event'] ?? $answer);
        $closer = Closer::query()->where('team_id', $on->team_id)->where(fn ($q) => $q->where('calendario_llamada', $event['calendarId'] ?? '-')->orWhere('calendario_video', $event['calendarId'] ?? '-'))
            ->orderByRaw('ghl_user_id = ? desc', [(string) ($event['assignedUserId'] ?? '')])->first();
        if ($closer === null || ($event['contactId'] ?? null) !== $on->ghl_contact_id) {
            throw new CaptureException('ghl_cita_ajena');
        }
        $state = ['cancelled' => 'cancelada', 'invalid' => 'cancelada', 'noshow' => 'no_presentado', 'showed' => 'realizada'][$event['appointmentStatus'] ?? ''] ?? 'confirmada';
        $start = Carbon::parse((string) $event['startTime'])->setTimezone((string) config('app.timezone'));
        $known = Appointment::query()->where('ghl_event_id', $id)->first();
        if ($known !== null && $state !== 'confirmada') {
            Agenda::close($known, $state, 'desde_ghl', tellGhl: false);

            return;
        }
        if ($known === null && $state !== 'confirmada') {
            return;
        }
        $kind = $closer->calendario_video === $event['calendarId'] ? 'videollamada' : 'llamada';
        $times = ['empieza_en' => $start, 'termina_en' => isset($event['endTime']) ? Carbon::parse((string) $event['endTime'])->setTimezone((string) config('app.timezone')) : $start->copy()->addMinutes(Agenda::minutes($settings, $kind))];
        if ($known !== null) {
            if (! $known->empieza_en->equalTo($start)) {
                $known->forceFill($times)->save();
                Event::log($on->team_id, 'cita', 'reprogramada', $on, null, 'confirmada');
            }

            return;
        }
        $link = (string) filter_var($event['address'] ?? null, FILTER_VALIDATE_URL);
        $made = Appointment::query()->firstOrCreate(['ghl_event_id' => $id], [...$times, 'team_id' => $on->team_id, 'opportunity_id' => $on->getKey(), 'user_id' => $closer->user_id, 'modalidad' => $kind, 'enlace' => str_starts_with($link, 'https://') ? $link : null]);
        if ($made->wasRecentlyCreated) {
            Agenda::booked($made, $settings);
        }
    }
}
