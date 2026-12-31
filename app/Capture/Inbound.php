<?php

declare(strict_types=1);

namespace App\Capture;

use App\Acquisition\GhlWhatsApp;
use App\Capture\Models\Event;
use App\Capture\Models\Line;
use App\Capture\Models\Message;
use App\Capture\Models\Opportunity;
use App\Capture\Models\Settings;
use App\Casafari\PrivateSellers;
use App\WhatsApp\Phone;
use App\WhatsApp\Waha;
use App\WhatsApp\WhatsApp;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What WhatsApp tells about the module's own number: its connection, deliveries and what owners answer. It works also with
 * the module off, because an opt-out is always honoured.
 */
final class Inbound
{
    /** Besides «BAJA», «STOP» and the company's others (GhlWhatsApp::isOptOut). */
    private const NO_MORE = ['no me contacteis', 'no me contacten', 'no me contactes', 'no me escribais', 'no me escribas', 'no me escriba mas', 'dejad de escribirme', 'deje de escribirme', 'no vuelvan a escribirme', 'no volvais a escribirme'];

    /** On a message of somebody with several homes, until it is known which one it is about. */
    private const UNCLEAR = 'varios_inmuebles';

    /** Their data deleted (GDPR, article 17): no more messages either, and somebody has to answer them. */
    private const ERASE = '/\b(borr|elimin|suprim|quit)\w*( \w+){0,2} mis datos\b|\bderecho (de supresion|al olvido)\b/';

    /** The mandate they signed, or were about to, ended. It has its own terms: nothing here ends it, a person does. */
    private const END = '/\b(rescind\w*|rescision|desist\w*)\b|\b(cancel|anul|resolv|romp|baja)\w*( \w+){0,4} (contrato|encargo|exclusiva)\b/';

    /** @param array<string, mixed> $event already verified (WhatsAppWebhookController) */
    public static function handle(array $event, string $eventId, ?Waha $waha = null): string
    {
        $line = Line::query()->where('session', (string) ($event['session'] ?? ''))->first();
        if ($line === null) {
            return 'ignorado';
        }

        return DB::transaction(function () use ($event, $eventId, $line, $waha): string {
            // WAHA gives «message» and «message.any» of one message the same id: by the id alone, the second to arrive was lost.
            $new = DB::table('clarto_whatsapp_events')->insertOrIgnore(['event_id' => mb_substr(($event['event'] ?? '').':'.$eventId, 0, 191), 'event' => mb_substr((string) ($event['event'] ?? ''), 0, 40), 'session' => $line->session, 'created_at' => now()]);
            if ($new === 0) {
                return 'duplicado';
            }
            $payload = (array) ($event['payload'] ?? []);

            return match ($event['event'] ?? null) {
                'session.status' => $line->applyStatus((string) ($payload['status'] ?? $line->status), $event['me'] ?? null) ? 'procesado' : 'ignorado',
                'message.ack' => self::acknowledge($line, $payload) ? 'procesado' : 'ignorado',
                'message' => self::receive($line, $payload, $waha) ? 'procesado' : 'ignorado',
                'message.any' => self::overhear($line, $payload, $waha) ? 'procesado' : 'ignorado',
                default => 'ignorado',
            };
        });
    }

    /**
     * What our number has sent without passing through here: it is kept with the rest of the conversation. WhatsApp says
     * whether it was written on the phone itself: then a person has taken over, and the agent does not talk at the same time.
     *
     * @param  array<string, mixed>  $payload
     */
    private static function overhear(Line $line, array $payload, ?Waha $waha): bool
    {
        $id = WhatsApp::messageId($payload);
        // The chat is the middle of «true_<chat>_<key>»: what is written on the phone itself comes without a usable «to».
        $to = preg_match('/^true_([^_]+)_/', (string) $id, $m) === 1 ? $m[1] : (string) ($payload['to'] ?? '');
        if ($id === null || ! ($payload['fromMe'] ?? false) || ! preg_match('/@(c\.us|s\.whatsapp\.net|lid)$/', $to) || Message::query()->where('team_id', $line->team_id)->where('provider_id', $id)->exists()) {
            return false;
        }
        $phone = Phone::fromChatId($to) ?? (str_ends_with($to, '@lid') ? ($waha ?? new Waha())->phoneForLid($line->session, $to) : null);
        $on = $phone === null ? null : self::whose($line->team_id, $phone);
        // One of ours may still be waiting for WhatsApp's answer, without its number yet.
        if ($on === null || $on->estado === 'baja' || $on->messages()->where('direccion', 'out')->where('canal', 'whatsapp')->where('updated_at', '>', now()->subMinutes(10))->where(fn ($q) => $q->where('estado', 'enviando')->orWhere(fn ($q) => $q->where('estado', 'enviado')->whereNull('provider_id')))->exists()) {
            return false;
        }
        $person = ($payload['source'] ?? null) === 'app';
        Message::query()->create(['team_id' => $line->team_id, 'opportunity_id' => $on->getKey(), 'direccion' => 'out', 'etapa' => $person ? 'manual' : 'agente', 'cuerpo' => trim((string) ($payload['body'] ?? '')) ?: '['.__('Attachment').']',
            'estado' => 'enviado', 'clave' => 'out:'.$line->team_id.':'.$id, 'provider_id' => $id, 'enviado_en' => now()]);
        $on->forceFill(['ultima_interaccion' => now()])->save();
        if ($person) {
            Sender::takenOver($on);
        }

        return true;
    }

    /** @param array<string, mixed> $payload */
    private static function receive(Line $line, array $payload, ?Waha $waha): bool
    {
        $id = WhatsApp::messageId($payload);
        $from = (string) ($payload['from'] ?? '');
        if ($id === null || ($payload['fromMe'] ?? false) || ! preg_match('/@(c\.us|s\.whatsapp\.net|lid)$/', $from) || Message::query()->where('team_id', $line->team_id)->where('provider_id', $id)->exists()) {
            return false;
        }
        $phone = Phone::fromChatId($from) ?? Phone::fromChatId((string) data_get($payload, '_data.key.remoteJidAlt', data_get($payload, '_data.Info.SenderAlt', '')))
            ?? (str_ends_with($from, '@lid') ? ($waha ?? new Waha())->phoneForLid($line->session, $from) : null);
        $body = trim((string) ($payload['body'] ?? ''));
        $erase = preg_match(self::ERASE, self::plain($body)) === 1;
        $out = self::isOptOut($body);
        if ($phone === null) {
            // WhatsApp hides the number: a person looks at the phone. If they want no more, nothing else goes out until then.
            $out ? $line->suspend('baja_sin_identificar') : Notices::toOperators($line->team_id, __('captacion.avisos.respuesta'), Event::why('escribe_sin_identificar'));

            return true;
        }
        $hash = PrivateSellers::phoneHash($phone);
        // Before anything else, even if they had asked for no more messages: ending a mandate is neither of the other two.
        if (preg_match(self::END, self::plain($body)) === 1 && ($signed = Funnel::signedBy($line->team_id, $hash)) !== null) {
            self::keep($line, $signed, $id, $body);
            Sequences::stopAll($signed, 'pide_resolver');
            Event::log($line->team_id, 'encargo', 'pide_resolver', $signed);
            Notices::closer($signed, 'resolver:'.$signed->getKey().':'.now(Clock::TZ)->toDateString(), __('captacion.avisos.pide_resolver'));
            if ($erase) {
                Funnel::erasureAsked($line->team_id, $hash, $signed);
            }
            if ($out && ! GhlWhatsApp::optedOut($line->team_id, $phone)) {
                Funnel::block($line->team_id, $phone);   // if they want no more messages either, they stop as well
                self::confirmOptOut($line, $phone, $signed);
            }

            return true;
        }
        [$on, $known] = self::concerning($line->team_id, $phone, $payload, $body, clients: ! $out);   // of a client only the messages stop: their file stays
        if ($erase) {
            Funnel::erasureAsked($line->team_id, $hash, $on);
        }
        if (GhlWhatsApp::optedOut($line->team_id, $phone)) {
            Event::log($line->team_id, 'bloqueo', 'escribe_tras_baja', $on);

            return true;
        }
        if ($on === null && $out) {
            Funnel::block($line->team_id, $phone);
            self::confirmOptOut($line, $phone, null);

            return true;
        }
        $new = $on === null;
        $on ??= Funnel::add($line->team_id, ['nombre' => $payload['_data']['notifyName'] ?? $payload['_data']['Info']['PushName'] ?? null, 'telefono' => $phone], null, 'entrante');
        self::keep($line, $on, $id, $body, $known || $out ? null : self::UNCLEAR);
        if ($out) {
            Funnel::move($on, 'baja', $erase ? 'supresion_pedida' : 'baja_por_whatsapp');
            self::confirmOptOut($line, $phone, $on);

            return true;
        }
        if ($on->permiso_en === null && $on->perfil !== Profiles::OPPOSED) {
            // Whoever writes to us first is asking for it. What they said is in the conversation; of the others a person decides.
            rescue(fn () => Funnel::grant($on, 'solicitud', 'Nos escribió por WhatsApp al número de captación el '.now(Clock::TZ)->format('d/m/Y H:i')), report: false);
            $on->refresh();
        }
        if ($on->responsable_id === null) {
            Closers::assign($on);
        }
        if (! $known) {
            // They have answered: nothing goes out by itself about any of them, and none is moved until it is known which one it is.
            $live = self::busy($line->team_id, $hash)->each(self::quiet(...));
            Notices::closer($on, 'varios_mensaje:'.$on->getKey().':'.now(Clock::TZ)->toDateString(), __('captacion.avisos.varios_inmuebles'), $live->map->reference()->implode(', ')."\n".$body, action: 'aclarar');

            return true;
        }
        self::answered($on, $body);
        if ($new) {
            Sequences::one($on->refresh(), 'entrante', 'entrante:'.$on->getKey(), now());   // GoHighLevel's agent does not know of them yet
            $id = $on->getKey();
            dispatch(fn () => Sender::now($id))->afterCommit();
        }
        // Nobody else is going to answer: whoever carries it is told wherever they are, once a day at most.
        $alone = in_array($on->estado, ['cita_pendiente', 'negociacion', 'encargo', 'captado'], true) || ($on->analisis['humano'] ?? false);
        $alone ? Notices::closer($on, 'respuesta:'.$on->getKey().':'.now(Clock::TZ)->toDateString(), __('captacion.avisos.respuesta')) : Notices::about($on, __('captacion.avisos.respuesta'));

        return true;
    }

    /** One answer, whatever the hour and even with the module off: it is done. It is the last thing they get; when it cannot go, a person is told. */
    private static function confirmOptOut(Line $line, string $phone, ?Opportunity $on): void
    {
        [$team, $id] = [$line->team_id, $on?->getKey()];
        dispatch(function () use ($team, $id, $phone): void {
            $line = Line::forTeam($team);
            $sent = $line->ready() && rescue(fn (): bool => (new Waha())->sendText($line->session, $phone, GhlWhatsApp::OPT_OUT_REPLY) !== null, false);
            $on = $id === null ? null : Opportunity::query()->find($id);
            Event::log($team, $sent ? 'envio' : 'error', $sent ? 'baja_confirmada' : 'baja_sin_confirmar', $on);
            if (! $sent) {
                Notices::toOperators($team, Event::why('baja_sin_confirmar'), implode(' · ', array_filter([$on?->reference(), '…'.substr($phone, -3)])));
            }
        })->afterCommit();
    }

    /** Somebody answers: whatever was going to be sent by itself is not sent any more. */
    private static function quiet(Opportunity $on): void
    {
        $on->messages()->where('estado', 'pendiente')->whereIn('etapa', ['inicial', 'seguimiento', 'reagendar', ...array_keys(Settings::DEFAULTS['secuencias']['llamada']), ...array_keys(Settings::DEFAULTS['secuencias']['propuesta'])])->update(['estado' => 'cancelado', 'motivo' => 'ha_respondido']);
    }

    private static function answered(Opportunity $on, string $body): void
    {
        self::quiet($on);
        // They send their details here for us to fill in the form: written, or a picture of the document. They are not asked for them again.
        if ($on->encargo_estado === 'pendiente_datos' && ($body === '' || preg_match('/\b(\d{8}|[XYZ]\d{7})[\s.-]?[A-Z]\b/i', $body) === 1)) {
            Sequences::stop($on, 'datos', 'ha_respondido');
        }
        if (in_array($on->estado, [...Funnel::EARLY, 'autorizado', 'contactado', 'perdido', 'descartado'], true)) {
            Funnel::move($on, 'conversacion', 'ha_respondido');
        }
        // «Escríbeme el 20 de enero»: it is kept here at once, whether or not GoHighLevel's agent writes it down.
        $day = in_array($on->estado, ['conversacion', 'cualificado', 'cita_cancelada'], true) ? Clock::asked($body, now()) : null;
        if ($day !== null) {
            Sequences::later($on, $day);
            Event::log($on->team_id, 'conversacion', 'pide_otra_fecha', $on);
            Ghl::soon($on);
        }
    }

    /**
     * It is known at last which home they were writing about (GoHighLevel's agent has asked them, or a person says so): what
     * was waiting goes to it, and what they write the next hours too.
     */
    public static function belongs(Opportunity $on): void
    {
        $homes = Opportunity::query()->where('team_id', $on->team_id)->where('telefono_hash', $on->telefono_hash)->get();
        $homes->except([$on->getKey()])->filter(fn (Opportunity $one): bool => isset($one->analisis['habla_de']))->each->remember(['habla_de' => null]);
        $on->remember(['habla_de' => now()->toIso8601String()]);
        $waiting = Message::query()->whereIn('opportunity_id', $homes->modelKeys())->where('motivo', self::UNCLEAR)->orderBy('id')->get();
        if ($waiting->isEmpty()) {
            return;
        }
        $waiting->toQuery()->update(['opportunity_id' => $on->getKey(), 'motivo' => null]);
        Event::log($on->team_id, 'conversacion', 'inmueble_aclarado', $on);
        self::answered($on, (string) $waiting->last()->cuerpo);
    }

    /** What somebody with several homes has written without saying of which. @return Collection<int, Message> */
    public static function unclear(Opportunity $on): Collection
    {
        return $on->telefono_hash === null ? collect() : Message::query()->where('team_id', $on->team_id)->where('motivo', self::UNCLEAR)
            ->whereHas('opportunity', fn ($q) => $q->where('telefono_hash', $on->telefono_hash))->orderBy('id')->get();
    }

    /** @return Collection<int, Opportunity> the homes that person is being dealt with about, the latest first */
    private static function busy(int $teamId, string $hash): Collection
    {
        return Opportunity::query()->where('team_id', $teamId)->where('telefono_hash', $hash)->whereIn('estado', Funnel::BUSY)->orderByRaw('ultima_interaccion is null')->orderByDesc('ultima_interaccion')->orderByDesc('id')->get();
    }

    /**
     * Which home they are writing about, and whether it is known. The message of ours they answer to says it, or its
     * reference; else it is the only one we are dealing with, or the one just made clear. It is never guessed.
     *
     * @param  array<string, mixed>  $payload
     * @return array{?Opportunity, bool}
     */
    private static function concerning(int $teamId, string $phone, array $payload, string $body, bool $clients): array
    {
        $live = self::busy($teamId, PrivateSellers::phoneHash($phone));
        if ($live->count() < 2) {
            return [self::whose($teamId, $phone, $clients), true];
        }
        $quoted = Str::afterLast((string) data_get($payload, 'replyTo.id'), '_');   // WhatsApp gives the end of its number
        $to = preg_match('/^\w{6,}$/', $quoted) === 1 ? Message::query()->whereIn('opportunity_id', $live->modelKeys())->whereNotNull('provider_id')->get(['opportunity_id', 'provider_id'])->first(fn (Message $m): bool => Str::afterLast((string) $m->provider_id, '_') === $quoted) : null;
        $said = Opportunity::spokenOf($live, $body);
        $on = $live->firstWhere('id', $to?->opportunity_id) ?? $said;
        if ($on !== null) {
            self::belongs($on);

            return [$on->refresh(), true];
        }

        return [$live->first(), false];
    }

    private static function keep(Line $line, Opportunity $on, string $id, string $body, ?string $why = null): void
    {
        Message::query()->create(['team_id' => $line->team_id, 'opportunity_id' => $on->getKey(), 'direccion' => 'in', 'etapa' => 'respuesta', 'cuerpo' => $body !== '' ? $body : '['.__('Attachment').']',
            'estado' => 'recibido', 'motivo' => $why, 'clave' => 'in:'.$line->team_id.':'.$id, 'provider_id' => $id, 'enviado_en' => now()]);
        $on->forceFill(['ultima_interaccion' => now()])->save();
    }

    /** The home that person is being dealt with about: the one with the latest message, else the latest. Then the one they have signed for, and last what is over. */
    private static function whose(int $teamId, string $phone, bool $clients = true): ?Opportunity
    {
        return Opportunity::query()->where('team_id', $teamId)->where('telefono_hash', PrivateSellers::phoneHash($phone))->when(! $clients, fn ($q) => $q->where('estado', '!=', 'captado'))
            ->orderByRaw("case when estado in ('perdido', 'descartado', 'baja') then 2 when estado = 'captado' then 1 else 0 end")->orderByRaw('ultima_interaccion is null')->orderByDesc('ultima_interaccion')->orderByDesc('id')->first();
    }

    /** Without accents, signs or capitals. */
    private static function plain(string $text): string
    {
        return trim((string) preg_replace('/[^a-z]+/', ' ', Str::lower(Str::ascii($text))));
    }

    public static function isOptOut(string $text): bool
    {
        $plain = self::plain($text);

        // «Baja, por favor» or «quiero darme de baja», but not «es una planta baja» or «¿baja el precio?».
        $asks = preg_match('/^((hola|buenas|buenos dias|buenas tardes|si|no|por favor) )*(baja|stop)( (por favor|porfa|gracias|muchas|ya|hola|inmediata|un saludo))*$/', $plain) === 1
            || preg_match('/\b(darme|darnos|dar|dame|dadme|dais|deme|denme|doy|ponme|pido|solicito|causar|quiero)( (me|la|una|mi|ya|por favor))* (de )?baja\b/', $plain) === 1;

        return $asks || preg_match(self::ERASE, $plain) === 1 || GhlWhatsApp::isOptOut($text) || array_any(self::NO_MORE, fn (string $phrase): bool => str_contains(' '.$plain.' ', ' '.$phrase.' '));
    }

    /** @param array<string, mixed> $payload */
    private static function acknowledge(Line $line, array $payload): bool
    {
        $state = [2 => 'entregado', 3 => 'leido', 4 => 'leido'][(int) ($payload['ack'] ?? 0)] ?? null;
        $id = WhatsApp::messageId($payload);

        return $state !== null && $id !== null && Message::query()->where('team_id', $line->team_id)->where('provider_id', $id)
            ->whereIn('estado', $state === 'leido' ? ['enviado', 'entregado'] : ['enviado'])->update(['estado' => $state]) > 0;
    }
}
