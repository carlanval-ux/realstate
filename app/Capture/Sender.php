<?php

declare(strict_types=1);

namespace App\Capture;

use App\Acquisition\GhlWhatsApp;
use App\Capture\Models\Event;
use App\Capture\Models\Line;
use App\Capture\Models\Message;
use App\Capture\Models\Opportunity;
use App\Capture\Models\Settings;
use App\Communications\Communications;
use App\Modules\ClartoModules;
use App\Signing\Signing;
use App\WhatsApp\Waha;
use App\WhatsApp\WhatsApp;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * The only door messages go out through, always by the module's own number. Everything is asked again right before each
 * one. A message is taken once: if it is not known whether it arrived, it is left as an error for a person to look at,
 * never sent again.
 */
final class Sender
{
    /** Messages each time (every five minutes), one after another with a pause; of those a campaign starts by itself, only one. */
    private const BATCH = 4;

    /** Seconds between two messages of the same round, from and to. */
    private const PAUSE = [20, 40];

    /** Rounds of five minutes a campaign waits after one of its messages, from and to (owner, 28/12/2026: one by one, 5 to 10 minutes apart). */
    private const REST = [1, 2];

    /** Reasons to wait instead of giving up. */
    private const WAIT = ['modulo_apagado', 'parada', 'comunicacion_apagada', 'fuera_de_horario', 'limite_diario', 'linea_no_disponible', 'pie_incompleto', 'sin_copia_firmada'];

    /** The ones a campaign starts by itself: only they need it on, and only they count towards the day's limit. */
    private const COLD = ['inicial', 'seguimiento'];

    /** Written because of an appointment the owner has: not promotion, but only with their permission too. */
    private const APPOINTMENT = ['cita', 'recordatorio'];

    /** They have just written or booked: they are answered at once. */
    private const AT_ONCE = ['cita', 'entrante'];

    /** What a person sends there and then, with the words it has. */
    private const BY_HAND = ['manual', Drafts::STAGE, Mandates::FORM];

    /** @var array<string, list<string>> where each one still makes sense; those of a sequence go by it. The proposal as a PDF, nowhere: it is no longer sent */
    private const STATES = [
        'inicial' => ['autorizado'], 'seguimiento' => ['contactado'], 'entrante' => ['contactado', 'conversacion'], 'reagendar' => ['cita_cancelada'],
        'retomar' => ['contactado', 'conversacion', 'cualificado', 'cita_cancelada', 'negociacion'], 'firmado' => ['captado'],
        'llamada' => ['negociacion'], 'propuesta' => ['negociacion'], 'propuesta_envio' => [], 'datos' => ['encargo'], 'firma' => ['encargo'],
    ];

    /** What is asked of the owner after agreeing the mandate, and in which of its states. */
    private const MANDATE = ['datos' => 'pendiente_datos', 'firma' => 'pendiente_firma'];

    public static function run(Settings $settings, ?Waha $waha = null): int
    {
        self::closeUnconfirmed($settings->team_id);
        $sent = 0;
        $resting = self::resting($settings->team_id);
        $pause = false;
        $due = Message::query()->where('team_id', $settings->team_id)->where('estado', 'pendiente')->where('enviar_en', '<=', now())->orderByRaw("case when etapa in ('inicial', 'seguimiento') then 1 else 0 end")->orderBy('enviar_en')->orderBy('id')->limit(60)->get(['id', 'etapa', 'canal']);
        foreach ($due as $next) {
            $isCold = in_array($next->etapa, self::COLD, true);
            if ($sent >= self::BATCH || ($isCold && $resting)) {
                break;
            }
            if ($pause) {
                Sleep::for(random_int(...self::PAUSE))->seconds();
            }
            $message = Message::query()->findOrFail($next->id);
            $gone = self::one($message, $waha) ? 1 : 0;
            $sent += $gone;
            // One that failed may have arrived all the same: no other follows it either.
            $resting = $resting || ($isCold && ! in_array($message->estado, ['pendiente', 'cancelado'], true));
            $pause = $gone === 1 && $next->canal !== 'email' && ! $settings->get('simulacion');
        }

        return $sent;
    }

    /** Whether the last message a campaign sent is too recent for another, not always the same. A minute less, because it went out some seconds after its round began. */
    private static function resting(int $teamId): bool
    {
        $last = Message::query()->where('team_id', $teamId)->where('direccion', 'out')->whereIn('etapa', self::COLD)->whereIn('estado', Message::SENT)->latest('enviado_en')->first(['id', 'enviado_en']);
        [$least, $most] = self::REST;

        return $last !== null && $last->enviado_en->copy()->addMinutes(5 * ($least + $last->getKey() % ($most - $least + 1)) - 1)->isFuture();
    }

    /** Whoever has just written for the first time, or booked, does not wait for the next round. If it cannot go now, that round tries again. */
    public static function now(int $opportunityId): void
    {
        foreach (Message::query()->where('opportunity_id', $opportunityId)->whereIn('etapa', self::AT_ONCE)->where('estado', 'pendiente')->get() as $message) {
            self::one($message, null);
        }
    }

    /** Why it is not sent now, or null. */
    public static function refusal(Message $message): ?string
    {
        $settings = Settings::forTeam($message->team_id);
        $on = $message->opportunity;
        $campaign = $message->campaign;
        $cold = in_array($message->etapa, self::COLD, true);
        $manual = in_array($message->etapa, self::BY_HAND, true);
        $first = $message->etapa === 'inicial';
        $which = Sequences::of($message->etapa);
        $states = self::STATES[$which ?? $message->etapa] ?? null;

        return match (true) {
            ! ClartoModules::enabled(CaptureAccess::MODULE) => 'modulo_apagado',
            $settings->stopped() => 'parada',
            ! $settings->get('comunicacion') => 'comunicacion_apagada',
            $manual && $message->canal === 'email' && $on->email() === null => 'sin_correo',
            // Whoever wrote to us gets an answer; anything we start needs their permission.
            $manual && $on->phone() !== null && self::wroteLately($on) => GhlWhatsApp::optedOut($on->team_id, $on->phone()) ? 'baja' : null,
            // Written while simulating and turned to real since, or the other way round: it is made again, not sent.
            ! $manual && str_starts_with($message->clave, 'sim') !== (bool) $settings->get('simulacion') => 'cambio_de_modo',
            ($refusal = $on->refusal()) !== null => $refusal,
            in_array($message->etapa, self::APPOINTMENT, true) && self::appointmentValues($message) === [] => 'cita_pasada',
            $manual => null,
            $message->canal === 'email' && $on->email() === null => 'sin_correo',
            $cold && $campaign?->estado !== 'activa' => 'campana_parada',
            $states !== null && ! in_array($on->estado, $states, true) => 'fin_de_secuencia',
            isset(self::MANDATE[$which]) && $on->encargo_estado !== self::MANDATE[$which] => 'fin_de_secuencia',
            $which === 'firma' && Mandates::waiting($on) === null => 'fin_de_secuencia',
            // They asked for another day: until then only what they have agreed to.
            in_array($which, ['llamada', 'propuesta'], true) && $on->seguir_en !== null => 'fecha_acordada',
            $cold && (Campaigns::busy($on) || ($first && Campaigns::written($settings, $on, $message))) => 'ya_en_secuencia',
            $first && Campaigns::missingNotice($settings) !== [] => 'pie_incompleto',
            $message->etapa === 'firmado' && $message->canal === 'email' && ! $settings->get('simulacion') && self::signedCopy($on) === [] => 'sin_copia_firmada',
            ! in_array($message->etapa, self::AT_ONCE, true) && ! Clock::open(now(), ...self::hours($message)) => 'fuera_de_horario',
            $cold && self::sentToday($settings) >= (int) $settings->get('limite_diario') => 'limite_diario',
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
        if ($why === null && ! $simulated && $message->canal !== 'email' && ! self::lineReady($message->team_id, $waha)) {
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
        if (Sequences::of($message->etapa) === 'firma' && Mandates::signLink($on) === null) {
            self::remindOther($message, $on, $simulated);

            return false;
        }
        if (! in_array($message->etapa, self::BY_HAND, true)) {
            $made = Campaigns::compose($message->campaign, $on, $message->etapa, [...self::appointmentValues($message), ...(Sequences::of($message->etapa) === 'datos' ? ['enlace_datos' => Mandates::dataLink($on), 'telefono_llamada' => $settings->get('telefono_llamada')] : [])]);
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

        return $message->canal === 'email' ? self::mail($message, $on) : self::deliver($message, $on, $settings, $waha ?? new Waha());
    }

    /** Whoever we talk to has signed and another owner has not: that one gets the invitation again, not this one a reminder. */
    private static function remindOther(Message $message, Opportunity $on, bool $simulated): void
    {
        $other = Mandates::waiting($on);
        self::hold($message, 'firma_de_otro_titular', $other?->name);
        if ($other !== null && ! $simulated && $message->canal !== 'email') {
            rescue(fn () => Signing::make()->correctSigner($other));
            Notices::closer($on, 'titular:'.$message->getKey(), __('captacion.avisos.falta_un_titular'), $other->name);
        }
    }

    private static function mail(Message $message, Opportunity $on): bool
    {
        $message->save();
        $stage = $message->etapa;
        $sent = rescue(fn () => Communications::send($message->team_id, null, 'email', (string) $on->email(), (string) $message->cuerpo, [
            'key' => 'captacion:mensaje:'.$message->getKey(), 'source' => 'captacion', 'related' => $on,
            'subject' => __('captacion.asuntos.'.(Sequences::of($stage) ?? $stage)), 'attachments' => match ($stage) {
                'firmado' => self::signedCopy($on),
                'datos' => filled($pdf = SalesDocument::stored($on->team_id)) ? [[SalesDocument::NAME, $pdf, 'application/pdf']] : [],
                Drafts::STAGE => [[$on->reference().'.pdf', (string) Drafts::stored($on), 'application/pdf']], default => [],
            },
        ]), report: true);
        $ok = $sent?->status === 'enviado';
        $message->forceFill($ok ? ['estado' => 'enviado', 'enviado_en' => now()] : ['estado' => 'error', 'motivo' => 'envio_fallido'])->save();
        Event::log($message->team_id, $ok ? 'envio' : 'error', $ok ? 'enviado' : 'envio_fallido', $on, null, $stage);

        return $ok;
    }

    /** @return list<array{0: string, 1: string, 2: string}> the signed mandate, as an attachment */
    private static function signedCopy(Opportunity $on): array
    {
        $path = $on->firma?->documents()->whereIn('kind', ['firmado', 'papel'])->latest('id')->value('path');
        $bytes = $path === null ? null : Storage::disk(config('firma.disk'))->get($path);

        return blank($bytes) ? [] : [[$on->reference().'.pdf', $bytes, 'application/pdf']];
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
            if ($noWhatsApp && $on->estado === 'autorizado') {
                Funnel::move($on, 'perdido', 'sin_whatsapp');   // never written to and no way to
            } elseif ($noWhatsApp) {
                // Nobody will answer there: a person looks for another way.
                $on->forceFill(['revision' => true, 'motivo' => 'sin_whatsapp'])->save();
                Notices::closer($on, 'sin_whatsapp:'.$on->getKey(), __('captacion.avisos.sin_whatsapp'), outside: false);
            } else {
                report($e);
                $line->failed();
            }

            return false;
        }
        $line->forceFill(['fallos' => 0])->save();
        $message->forceFill(['estado' => 'enviado', 'enviado_en' => now(), 'provider_id' => WhatsApp::messageId($answer)])->save();
        $on->forceFill(['ultima_interaccion' => $message->enviado_en])->save();   // the same moment: Autopilot tells by it whether the last word was ours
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
        Ghl::soon($on);   // its agent has to know what the owner has just read

        return true;
    }

    /**
     * A person writes, or sends the draft of the mandate ($stage). In simulation nothing leaves.
     *
     * @throws CaptureException
     */
    public static function manual(Opportunity $on, string $body, string $key, ?Waha $waha = null, string $stage = 'manual', string $channel = 'whatsapp'): Message
    {
        $message = Message::query()->firstOrCreate(['clave' => 'man:'.$on->getKey().':'.$key], ['team_id' => $on->team_id, 'opportunity_id' => $on->getKey(), 'user_id' => auth()->id(), 'canal' => $channel, 'etapa' => $stage, 'cuerpo' => $body, 'enviar_en' => now()]);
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
        if ($stage === 'manual') {
            self::takenOver($on->refresh());
        }

        return $message;
    }

    /** A person has taken over: GoHighLevel's agent does not talk at the same time. */
    public static function takenOver(Opportunity $on): void
    {
        if (! ($on->analisis['humano'] ?? false)) {
            $on->forceFill(['analisis' => [...($on->analisis ?? []), 'humano' => true]])->save();
            Ghl::soon($on);
        }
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
        if (in_array($message->etapa, ['recordatorio', 'firmado'], true) || isset(self::MANDATE[Sequences::of($message->etapa)])) {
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
        $appointment = in_array($message->etapa, self::APPOINTMENT, true) ? $message->opportunity->appointments()->where('estado', 'confirmada')->where('empieza_en', '>', now())->orderBy('empieza_en')->first() : null;

        $at = $appointment?->empieza_en->copy()->setTimezone(Clock::TZ);

        return $appointment === null ? [] : [
            'fecha_cita' => $at->locale($message->campaign->idioma ?? 'es')->isoFormat('dddd, LL'), 'hora_cita' => $at->format('H:i'),
            'modalidad' => mb_strtolower(__('captacion.modalidades.'.$appointment->modalidad)), 'enlace_videollamada' => $appointment->enlace, 'telefono_llamada' => $appointment->modalidad === 'llamada' ? Settings::forTeam($message->team_id)->get('telefono_llamada') : null, 'comercial' => $appointment->user?->name,
        ];
    }
}
