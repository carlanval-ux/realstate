<?php

declare(strict_types=1);

namespace App\Capture;

use App\Acquisition\GhlWhatsApp;
use App\Capture\Models\Event;
use App\Capture\Models\Line;
use App\Capture\Models\Message;
use App\Capture\Models\Opportunity;
use App\Capture\Models\Settings;
use App\Modules\ClartoModules;
use App\WhatsApp\Waha;
use App\WhatsApp\WhatsApp;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * The only door messages go out through, always by the module's own number. Everything is asked again right before each
 * one. A message is taken once: if it is not known whether it arrived, it is left as an error for a person to look at,
 * never sent again.
 */
final class Sender
{
    /** Messages each time (every five minutes): people read them one by one, and so are they sent. */
    private const BATCH = 3;

    /** Reasons to wait instead of giving up. */
    private const WAIT = ['modulo_apagado', 'parada', 'comunicacion_apagada', 'fuera_de_horario', 'limite_diario', 'linea_no_disponible', 'pie_incompleto'];

    /** Written because of an appointment the owner has: not promotion, but only with their permission too. */
    private const SERVICE = ['cita', 'recordatorio'];

    public static function run(Settings $settings, ?Waha $waha = null): int
    {
        self::closeUnconfirmed($settings->team_id);
        $sent = 0;
        $due = Message::query()->where('team_id', $settings->team_id)->where('estado', 'pendiente')->where('enviar_en', '<=', now())->orderByRaw("case when etapa in ('cita', 'recordatorio') then 0 else 1 end")->orderBy('enviar_en')->orderBy('id')->limit(50)->pluck('id');
        foreach ($due as $id) {
            if ($sent >= self::BATCH) {
                break;
            }
            $sent += self::one(Message::query()->findOrFail($id), $waha) ? 1 : 0;
        }

        return $sent;
    }

    /** Why it is not sent now, or null. */
    public static function refusal(Message $message): ?string
    {
        $settings = Settings::forTeam($message->team_id);
        $on = $message->opportunity;
        $campaign = $message->campaign;
        $service = in_array($message->etapa, self::SERVICE, true);
        $manual = $message->etapa === 'manual';
        $first = $message->etapa === 'inicial';
        $again = $message->etapa === 'reagendar';

        return match (true) {
            ! ClartoModules::enabled(CaptureAccess::MODULE) => 'modulo_apagado',
            $settings->stopped() => 'parada',
            ! $settings->get('comunicacion') => 'comunicacion_apagada',
            // Whoever wrote to us gets an answer; anything we start needs their permission.
            $manual && $on->phone() !== null && self::wroteLately($on) => GhlWhatsApp::optedOut($on->team_id, $on->phone()) ? 'baja' : null,
            // Written while simulating and turned to real since, or the other way round: it is made again, not sent.
            ! $manual && str_starts_with($message->clave, 'sim') !== (bool) $settings->get('simulacion') => 'cambio_de_modo',
            ($refusal = $on->refusal()) !== null => $refusal,
            $service && self::appointmentValues($message) === [] => 'cita_pasada',
            $manual => null,
            ! $service && ! $again && $campaign?->estado !== 'activa' => 'campana_parada',
            ! $service && $on->estado !== ($first ? 'autorizado' : ($again ? 'cita_cancelada' : 'contactado')) => 'fin_de_secuencia',
            ! $service && (Campaigns::busy($on) || ($first && Campaigns::written($settings, $on, $message))) => 'ya_en_secuencia',
            $first && Campaigns::missingNotice($settings) !== [] => 'pie_incompleto',
            // Only the confirmation of what has just been agreed goes at once.
            $message->etapa !== 'cita' && ! Clock::open(now(), ...self::hours($message)) => 'fuera_de_horario',
            ! $service && self::sentToday($settings) >= (int) $settings->get('limite_diario') => 'limite_diario',
            default => null,
        };
    }

    /** Is there still a buyer looking for something like it? If not, it is written to as whatever else it is, or not at all. */
    private static function stillWanted(Opportunity $on, Settings $settings): bool
    {
        $fits = (new Classifier($settings))->classify($on->lead, 'particular')['perfiles'];
        if (! in_array('demanda', $fits, true)) {
            $on->forceFill(['perfil' => $fits[0] ?? $on->perfil, 'perfiles' => $fits])->save();
        }

        return $fits !== [];
    }

    /** @return bool true when it went out (or was simulated) */
    private static function one(Message $message, ?Waha $waha): bool
    {
        $why = self::refusal($message);
        $settings = Settings::forTeam($message->team_id);
        $simulated = (bool) $settings->get('simulacion');
        if ($why === null && ! $simulated && ! self::lineReady($message->team_id, $waha)) {
            $why = 'linea_no_disponible';
        }
        if ($why !== null) {
            self::hold($message, $why);

            return false;
        }
        $on = $message->opportunity;
        if ($message->etapa === 'inicial' && $on->perfil === 'demanda' && $on->lead !== null && ! self::stillWanted($on, $settings)) {
            self::hold($message, 'sin_comprador');

            return false;
        }
        if ($message->etapa !== 'manual') {
            $made = Campaigns::compose($message->campaign, $on, $message->etapa, self::appointmentValues($message));
            if ($made['falta'] !== []) {
                self::hold($message, 'faltan_datos', implode(', ', $made['falta']));

                return false;
            }
            $message->forceFill(['cuerpo' => $made['cuerpo'], 'text_id' => $made['texto']->getKey()]);
        }
        // From here on it belongs to this process alone.
        if (Message::query()->whereKey($message->getKey())->where('estado', 'pendiente')->update(['estado' => 'enviando', 'updated_at' => now()]) !== 1) {
            return false;
        }
        $message->estado = 'enviando';
        if ($simulated) {
            $message->forceFill(['estado' => 'simulado', 'enviado_en' => now()])->save();
            Event::log($message->team_id, 'envio', 'simulado', $on, null, $message->etapa);

            return true;
        }

        return self::deliver($message, $on, $settings, $waha ?? new Waha());
    }

    private static function deliver(Message $message, Opportunity $on, Settings $settings, Waha $waha): bool
    {
        $line = Line::forTeam($message->team_id);
        $message->save();
        try {
            $answer = $waha->sendText($line->session, (string) $on->phone(), (string) $message->cuerpo);
        } catch (Throwable $e) {
            $noWhatsApp = Waha::notOnWhatsApp($e->getMessage());
            $message->forceFill(['estado' => 'error', 'motivo' => $noWhatsApp ? 'sin_whatsapp' : 'envio_fallido'])->save();
            Event::log($message->team_id, 'error', $noWhatsApp ? 'sin_whatsapp' : 'envio_fallido', $on, null, $message->etapa);
            if (! $noWhatsApp) {
                report($e);
                $line->failed();
            }

            return false;
        }
        $line->forceFill(['fallos' => 0])->save();
        $message->forceFill(['estado' => 'enviado', 'enviado_en' => now(), 'provider_id' => WhatsApp::messageId($answer)])->save();
        $on->forceFill(['ultima_interaccion' => now()])->save();
        Event::log($message->team_id, 'envio', 'enviado', $on, null, $message->etapa);
        if ($message->etapa === 'inicial') {
            if ($on->estado === 'autorizado') {
                Funnel::move($on, 'contactado', 'primer_mensaje');
            }
            $campaign = $message->campaign;
            if ($campaign->seguimiento_dias !== null && Profiles::rules($settings, (string) $on->perfil)['seguimiento']) {
                Campaigns::queue($settings, $campaign, $on, 'seguimiento', Clock::workingDaysAfter(now(), $campaign->seguimiento_dias, $campaign->dias));
            }
        }

        return true;
    }

    /**
     * A person writes. In simulation nothing leaves.
     *
     * @throws CaptureException
     */
    public static function manual(Opportunity $on, string $body, string $key, ?Waha $waha = null): Message
    {
        $message = Message::query()->firstOrCreate(['clave' => 'man:'.$on->getKey().':'.$key], ['team_id' => $on->team_id, 'opportunity_id' => $on->getKey(), 'user_id' => auth()->id(), 'etapa' => 'manual', 'cuerpo' => $body, 'enviar_en' => now()]);
        if (! $message->wasRecentlyCreated) {
            return $message;
        }
        self::one($message, $waha);
        $message->refresh();
        if ($message->estado === 'pendiente') {   // held back: whoever wrote it is told now, it does not go out later by itself
            $message->forceFill(['estado' => 'cancelado'])->save();
        }
        if (in_array($message->estado, ['cancelado', 'error'], true)) {
            throw new CaptureException((string) $message->motivo);
        }

        return $message;
    }

    private static function hold(Message $message, string $why, ?string $detail = null): void
    {
        $waits = in_array($why, self::WAIT, true);
        $next = $why === 'fuera_de_horario' || $why === 'limite_diario' ? Clock::next($why === 'limite_diario' ? now(Clock::TZ)->endOfDay() : now(), ...self::hours($message)) : null;
        $before = $message->motivo;
        $message->forceFill(['motivo' => $why, ...($waits ? [] : ['estado' => 'cancelado']), ...($next !== null ? ['enviar_en' => $next] : [])])->save();
        if ($before !== $why) {
            Event::log($message->team_id, 'bloqueo', $detail === null ? $why : Event::why($why).' '.$detail, $message->opportunity, null, $message->etapa);
        }
    }

    /** No answer to the follow-up (or to the only message): it is closed without insisting. */
    public static function closeSilent(Settings $settings): int
    {
        $closed = 0;
        $silent = Opportunity::query()->where('team_id', $settings->team_id)->where('estado', 'contactado')->whereDoesntHave('messages', fn ($q) => $q->whereIn('estado', ['pendiente', 'enviando']))->with('campaign')->limit(200)->get();
        foreach ($silent as $on) {
            $last = $on->messages()->whereIn('estado', Message::SENT)->max('enviado_en');
            $days = $on->campaign?->seguimiento_dias ?? (int) $settings->get('seguimiento_dias');
            if ($last !== null && Clock::workingDaysAfter(Carbon::parse($last), max(1, $days), (array) $settings->get('dias'))->isPast()) {
                $closed += Funnel::move($on, 'perdido', 'sin_respuesta') ? 1 : 0;
            }
        }

        return $closed;
    }

    /** Taken and never finished (the server stopped halfway): it may have arrived, so it is not repeated. */
    private static function closeUnconfirmed(int $teamId): void
    {
        Message::query()->where('team_id', $teamId)->where('estado', 'enviando')->where('updated_at', '<', now()->subMinutes(10))->update(['estado' => 'error', 'motivo' => 'sin_confirmar']);
    }

    private static function sentToday(Settings $settings): int
    {
        return Message::query()->where('team_id', $settings->team_id)->where('direccion', 'out')->whereIn('etapa', ['inicial', 'seguimiento'])
            ->whereIn('estado', $settings->get('simulacion') ? ['simulado'] : Message::SENT)->where('enviado_en', '>=', now(Clock::TZ)->startOfDay()->utc())->count();
    }

    /** @return array{0: list<int>, 1: list<array{desde: string, hasta: string}>} days and windows */
    private static function hours(Message $message): array
    {
        if ($message->etapa === 'recordatorio') {
            return Clock::REMINDERS;
        }
        $from = $message->campaign ?? Settings::forTeam($message->team_id);

        return $from instanceof Settings ? [$from->get('dias'), $from->get('ventanas')] : [$from->dias, $from->ventanas];
    }

    private static function wroteLately(Opportunity $on): bool
    {
        return $on->messages()->where('direccion', 'in')->where('created_at', '>=', now()->subDays(7))->exists();
    }

    private static function lineReady(int $teamId, ?Waha $waha): bool
    {
        $line = Line::forTeam($teamId);
        if (! $line->ready()) {
            return false;
        }
        if ($line->status_at === null || $line->status_at->lt(now()->subMinutes(10))) {
            try {
                $line->refreshFromWaha($waha);
            } catch (Throwable $e) {
                report($e);
                $line->failed();

                return false;
            }
        }

        return $line->ready();
    }

    /** @return array<string, ?string> */
    private static function appointmentValues(Message $message): array
    {
        $appointment = in_array($message->etapa, self::SERVICE, true) ? $message->opportunity->appointments()->where('estado', 'confirmada')->where('empieza_en', '>', now())->orderBy('empieza_en')->first() : null;

        return $appointment === null ? [] : [
            'fecha_cita' => $appointment->empieza_en->copy()->setTimezone(Clock::TZ)->locale($message->campaign->idioma ?? 'es')->isoFormat('LLLL'),
            'modalidad' => mb_strtolower(__('captacion.modalidades.'.$appointment->modalidad)), 'enlace_cita' => $appointment->enlace, 'comercial' => $appointment->user?->name,
        ];
    }
}
