<?php

declare(strict_types=1);

namespace App\Valuations;

use App\Communications\Communications;
use App\Models\Communication;
use App\Models\WhatsAppLine;
use App\WhatsApp\Waha;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Liberu\RealEstate\Parties\Models\Party;
use Throwable;

/**
 * Sends the result to the person who asked: e-mail (the panel's mailbox) with the short report link (ReportLinks, «Ver
 * mi valoración»; no PDF attached since 10/12/2026), and then a WhatsApp (company line, App\Communications) telling them the e-mail has been sent, with the
 * same link, and inviting a reply; it waits until that e-mail has gone out. A «revision» or «error» result sends a short
 * notice instead (the team will review it and get in touch). Each channel is sent once per calculation: a retry only
 * sends what is still «pendiente», «error» or «linea_no_vinculada». Both sends go to the communications log (on the
 * client's timeline when the e-mail or phone belongs to one contact) and to the request (`delivery`).
 */
final class ValuationDelivery
{
    public const PENDING = 'pendiente';

    public const SENT = 'enviado';

    public const ERROR = 'error';

    public const NO_LINE = 'linea_no_vinculada';

    /** WAHA: «recipient is not on WhatsApp». Final: never retried (only «Enviar al cliente» tries again). */
    public const NO_WHATSAPP = 'sin_whatsapp';

    /** The e-mail came back (DSN in the sender's mailbox, DeliveryBounce). Final, like NO_WHATSAPP. */
    public const BOUNCED = 'rebotado';

    /** Not a stored state: an e-mail «enviado» whose report link the client has opened (emailStatus()). */
    public const OPENED = 'abierto';

    /** States the scheduled retry leaves alone. */
    public const FINAL = [self::SENT, self::NO_WHATSAPP, self::BOUNCED];

    public const CHANNELS = ['email', 'whatsapp'];

    /**
     * «revision» because there are no official price data for the area (InHouseEstimator / ValuationEngine `codigo`).
     * Add here any new code of that kind. Since methodology v2 the engine sends `sin_datos_zona` for every municipality
     * without an authorized series (the old two codes stay for earlier runs). Not `catastro_foral`: there the price data
     * may exist (Bilbao, Pamplona) but the dwelling cannot be checked in Catastro → the general review notice.
     */
    public const NO_DATA_CODES = ['sin_datos_zona', 'sin_datos', 'sin_datos_autorizados', 'zona_no_representativa'];

    /** Owner (21/11/2026): no official data → say so; the team can prepare a valuation and will get in touch (no timing). */
    public const NO_DATA_NOTICE = 'Ahora mismo no hay datos oficiales de precios para tu zona, así que no podemos darte una estimación automática. Pero el equipo de CLARTO puede preparar una valoración para ti y te contactaremos.';

    public static function noOfficialData(ValuationRun $run): bool
    {
        return $run->status === 'revision' && in_array(((array) $run->result)['codigo'] ?? null, self::NO_DATA_CODES, true);
    }

    public function __construct(private readonly ?Waha $waha = null) {}

    /**
     * @param  bool  $resend  send the current calculation again even if an earlier one was already delivered
     */
    public function deliver(ValuationRequest $request, bool $resend = false): void
    {
        Cache::lock('clarto:valoracion-envio:'.$request->request_id, 120)->block(30, function () use ($request, $resend): void {
            $request->refresh();
            $run = $request->currentRun;
            if ($run === null) {
                return;
            }
            if ($request->delivery === null && ! $resend) {
                return;   // requests from before the delivery feature are sent only on request (panel)
            }
            $delivery = self::state($request);
            if ($delivery['run'] !== null && $delivery['run'] !== $run->number) {
                if (! $resend) {
                    return;   // a recalculation is sent to the client only on request («Enviar al cliente»)
                }
                $delivery = ['run' => $run->number, 'email' => self::fresh(), 'whatsapp' => self::fresh(), 'historial' => $delivery['historial']];
            }
            $delivery['run'] = $run->number;

            foreach (self::CHANNELS as $channel) {
                if (! config("valoraciones.envio.{$channel}", true) || in_array($delivery[$channel]['estado'], self::FINAL, true)) {
                    continue;
                }
                if ($channel === 'whatsapp' && $run->status === 'estimada' && $delivery['email']['estado'] !== self::SENT) {
                    continue;   // it announces the e-mail: never before it has gone out (stays «pendiente»; the retry sends both)
                }
                [$status, $error, $communicationId] = $channel === 'email' ? $this->email($request, $run) : $this->whatsApp($request, $run);
                $delivery[$channel] = [
                    'estado' => $status, 'fecha' => now()->toIso8601String(), 'error' => $error,
                    'intentos' => ($delivery[$channel]['intentos'] ?? 0) + 1, 'comunicacion_id' => $communicationId,
                ];
                $delivery['historial'][] = ['canal' => $channel, 'estado' => $status, 'fecha' => now()->toIso8601String(), 'calculo' => $run->number, 'error' => $error];
                $request->forceFill(['delivery' => $delivery])->save();
                if ($status === self::NO_WHATSAPP && $delivery['email']['estado'] === self::SENT) {
                    rescue(fn () => ValuationTeamNotice::callClient($request, self::NO_WHATSAPP), report: true);   // the report did arrive by e-mail
                }
            }
        });
    }

    /**
     * @return array{run: ?int, email: array<string, mixed>, whatsapp: array<string, mixed>, historial: list<array<string, mixed>>, reenvio: int}
     */
    public static function state(ValuationRequest $request): array
    {
        $d = (array) $request->delivery;

        return [
            'run' => isset($d['run']) ? (int) $d['run'] : null,
            'email' => (array) ($d['email'] ?? self::fresh()),
            'whatsapp' => (array) ($d['whatsapp'] ?? self::fresh()),
            'historial' => array_values((array) ($d['historial'] ?? [])),
            'reenvio' => (int) ($d['reenvio'] ?? 0),
        ];
    }

    /** @return array{email: string, whatsapp: string} for the API */
    public static function summary(ValuationRequest $request): array
    {
        $state = self::state($request);

        return ['email' => self::emailStatus($request), 'whatsapp' => (string) $state['whatsapp']['estado']];
    }

    /**
     * The e-mail as the team and GHL see it: «abierto» once the client has opened the report link (any of the
     * request's links; previews and scanners do not count). No tracking pixel: it would need consent (LSSI 22.2).
     */
    public static function emailStatus(ValuationRequest $request): string
    {
        $status = (string) self::state($request)['email']['estado'];

        return $status === self::SENT && (int) $request->report_opens > 0 ? self::OPENED : $status;
    }

    /** «Informe abierto el dd/mm hh:mm (n veces)», or null when never opened. */
    public static function openedLine(ValuationRequest $request): ?string
    {
        $last = ReportLink::query()->where('valuation_request_id', $request->getKey())->max('last_opened_at');
        if ((int) $request->report_opens < 1 || $last === null) {
            return null;
        }
        $n = (int) $request->report_opens;

        return 'Informe abierto el '.Carbon::parse($last)->timezone('Europe/Madrid')->format('d/m H:i').' ('.$n.($n === 1 ? ' vez)' : ' veces)');
    }

    /**
     * A bounce (DSN) of the delivery e-mail: the channel becomes «rebotado» with the reason, never retried. The team is
     * told to call when the WhatsApp did arrive (GHL: reportDelivery()).
     */
    public static function bounced(ValuationRequest $request, string $reason, ?CarbonInterface $at = null): void
    {
        Cache::lock('clarto:valoracion-envio:'.$request->request_id, 120)->block(30, function () use ($request, $reason, $at): void {
            $request->refresh();
            $state = self::state($request);
            if (! in_array($state['email']['estado'], [self::SENT, self::ERROR], true)) {
                return;   // nothing went out, or already marked
            }
            $date = ($at ?? now())->toIso8601String();
            $state['email'] = ['estado' => self::BOUNCED, 'fecha' => $date, 'error' => $reason] + $state['email'];
            $state['historial'][] = ['canal' => 'email', 'estado' => self::BOUNCED, 'fecha' => $date, 'calculo' => $state['run'], 'error' => $reason];
            $request->forceFill(['delivery' => $state])->save();
            if ($state['whatsapp']['estado'] === self::SENT) {
                rescue(fn () => ValuationTeamNotice::callClient($request, self::BOUNCED), report: true);
            }
        });
    }

    /** Something to retry (scheduled command, panel, a later API call)? */
    public static function pending(ValuationRequest $request): bool
    {
        $state = self::state($request);

        return $request->current_run_id !== null && $request->delivery !== null
            && ($state['run'] === null || collect(self::CHANNELS)->contains(fn (string $c): bool => ! in_array($state[$c]['estado'], self::FINAL, true)));
    }

    /** Delivery state of a new request (set when the API creates it: only those are sent automatically). */
    public static function initial(): array
    {
        return ['run' => null, 'email' => self::fresh(), 'whatsapp' => self::fresh(), 'historial' => []];
    }

    /** @return array{estado: string, fecha: null, error: null, intentos: int, comunicacion_id: null} */
    private static function fresh(): array
    {
        return ['estado' => self::PENDING, 'fecha' => null, 'error' => null, 'intentos' => 0, 'comunicacion_id' => null];
    }

    /** @return array{0: string, 1: ?string, 2: ?int} */
    private function email(ValuationRequest $request, ValuationRun $run): array
    {
        $to = (string) ($request->contact['email'] ?? '');
        $hasReport = $run->status === 'estimada' && $run->pdf_path !== null;
        $link = $hasReport ? ReportLinks::issue($request, ReportLinks::EMAIL) : null;
        if ($hasReport && $link === null) {   // no PDF attached any more: without the link the e-mail would carry no report
            return [self::ERROR, 'Enlaces del informe revocados: crea uno nuevo en el panel («Nuevo enlace del informe»).', null];
        }
        $mail = new ValuationReportMail($request, $run, $hasReport, $link['url'] ?? null, $link['expires_at'] ?? null);
        try {
            Mail::to($to)->send($mail);
            [$status, $error] = [self::SENT, null];
        } catch (Throwable $e) {
            report($e);
            ReportLinks::discard($link);
            [$status, $error] = [self::ERROR, mb_strimwidth($e->getMessage(), 0, 250, '…')];
        }
        $logged = Communications::record($request->team_id, 'email', Communication::OUT, [
            'email' => $to, 'phone' => $request->contact['telefono'] ?? null, 'subject' => $mail->subjectLine(), 'body' => ReportLinks::redact($mail->plainText()),
            'status' => $status === self::SENT ? 'enviado' : 'error', 'error' => $error, 'source' => 'valoraciones', 'related' => $request,
        ]);

        return [$status, $error, $logged?->getKey()];
    }

    /** @return array{0: string, 1: ?string, 2: ?int} */
    private function whatsApp(ValuationRequest $request, ValuationRun $run): array
    {
        $phone = (string) ($request->contact['telefono'] ?? '');
        $partyId = Communications::partyFor($request->team_id, \App\WhatsApp\Phone::e164($phone), $request->contact['email'] ?? null);
        $link = null;
        if ($run->status === 'estimada') {
            $link = ReportLinks::issue($request, ReportLinks::WHATSAPP);
            if ($link === null) {
                return [self::ERROR, 'Enlaces del informe revocados: crea uno nuevo en el panel («Nuevo enlace del informe»).', null];
            }
        }
        $resent = self::state($request)['reenvio'];   // «Nuevo enlace del informe» + send: a new message, not the same one
        try {
            $c = Communications::send($request->team_id, $partyId ? Party::query()->find($partyId) : null, 'whatsapp', $phone, self::whatsAppText($request, $run, $link), [
                'key' => 'valoracion:'.$request->request_id.':'.$run->number.':whatsapp'.($resent > 0 ? ':'.$resent : ''), 'source' => 'valoraciones', 'related' => $request,
            ], $this->waha);
        } catch (Throwable $e) {
            report($e);
            ReportLinks::discard($link);

            return [self::ERROR, mb_strimwidth($e->getMessage(), 0, 250, '…'), null];
        }
        $c->forceFill(['body' => ReportLinks::redact((string) $c->body)])->saveQuietly();   // the register keeps «…/r/AbCd…», never the whole code
        if ($c->status === 'enviado') {
            return [self::SENT, null, $c->getKey()];
        }
        ReportLinks::discard($link);   // not sent: no link left behind (each retry used to leave one)
        if (Waha::notOnWhatsApp($c->error)) {
            return [self::NO_WHATSAPP, null, $c->getKey()];   // the panel reads «Sin WhatsApp: el número no tiene WhatsApp»
        }
        $line = WhatsAppLine::forTeam($request->team_id);

        return [$line->connected() ? self::ERROR : self::NO_LINE, $c->error, $c->getKey()];
    }

    /**
     * WhatsApp 1, owner's text (03/12/2026, «tú», signed «Equipo CLARTO»). With an estimate: the free valuation has just
     * been e-mailed, the short link until {fecha_caducidad} dd/mm/aaaa, reply for more information or to sell. {zona}
     * is the municipality (never the full address: the message shows on a locked screen). Without an estimate
     * («revision»): the review notice, whose closing question becomes a statement when the client chose a time slot in
     * the form; no office is named (none is confirmed by a person yet, the postcode only suggests one).
     *
     * @param  array{url: string, expires_at: \Carbon\CarbonInterface}|null  $link  from ReportLinks (issued here when null)
     */
    public static function whatsAppText(ValuationRequest $request, ValuationRun $run, ?array $link = null): string
    {
        $name = strtok(trim((string) ($request->contact['nombre'] ?? '')), ' ') ?: '';
        $hello = $name !== '' ? "Hola, {$name}." : 'Hola.';
        $zone = $request->municipality();
        if ($run->status !== 'estimada') {
            $slot = Str::lower(Str::ascii((string) ($request->contact['franja'] ?? '')));
            $question = match (true) {
                str_starts_with($slot, 'man') => 'Te llamaremos por la mañana. Si te viene mejor otro momento, respóndenos a este mensaje.',
                str_starts_with($slot, 'tar') => 'Te llamaremos por la tarde. Si te viene mejor otro momento, respóndenos a este mensaje.',
                default => '¿Te viene mejor que te llamemos por la mañana o por la tarde?',
            };

            return "{$hello} Hemos recibido tu solicitud de valoración de tu inmueble en {$zone} (ref. {$request->reference}).\n\n"
                .(self::noOfficialData($run) ? self::NO_DATA_NOTICE : 'Para darte una cifra fiable, el equipo la revisará personalmente y te contactará en breve.')."\n\n"
                ."{$question}\n\nEquipo CLARTO";
        }
        $link ??= ReportLinks::issue($request, ReportLinks::WHATSAPP);
        $until = $link !== null ? $link['expires_at']->copy()->timezone('Europe/Madrid')->format('d/m/Y') : '';

        return "{$hello} Te acabamos de enviar por correo electrónico tu valoración gratuita".($zone !== '' ? " de tu inmueble en {$zone}" : '').".\n\n"
            ."También puedes verla y descargarla aquí hasta el {$until}:\n".($link['url'] ?? '')."\n\n"
            .(! empty($run->result['fiabilidad_limitada']) ? ValuationReportMail::LIMITED."\n\n" : "Es una estimación informativa.\n\n")
            ."Si quieres más información o quieres vender tu inmueble con nosotros, solo tienes que contestar a este mensaje y una persona del equipo te contactará.\n\n"
            .'Equipo CLARTO';
    }

    /**
     * Panel «Nuevo enlace del informe» with «send it»: e-mail and WhatsApp of the current calculation go out again
     * (with a new WhatsApp idempotency key), history kept.
     */
    public static function markForResend(ValuationRequest $request): void
    {
        $state = self::state($request);
        $request->forceFill(['delivery' => [
            'run' => $request->currentRun?->number, 'email' => self::fresh(), 'whatsapp' => self::fresh(),
            'historial' => $state['historial'], 'reenvio' => (int) ($state['reenvio'] ?? 0) + 1,
        ]])->save();
    }
}
