<?php

declare(strict_types=1);

namespace App\Valuations;

use App\InboundMail\InboundMail;
use App\InboundMail\MimeMessage;

/**
 * Bounces (DSN, «Mail Delivery Subsystem», «Undelivered Mail Returned to Sender») of the valuation e-mail, read by
 * «Correo entrante» from the sender's mailbox: Hostinger's SMTP reports neither deliveries nor opens, so a bounce is the
 * only failure signal. Matched to its request by our Message-ID («clarto-val-VAL-…», also in X-Clarto-Communication),
 * else by the failed address plus the date of the send. The request's e-mail becomes «rebotado» with the reason and the
 * message is archived as automatic («rebote»), never in the inbox trays.
 */
final class DeliveryBounce
{
    /** A bounce of a delivery e-mail sent this long before it is still matched by address. */
    private const MATCH_DAYS = 7;

    /** True when it was a bounce of a valuation e-mail (handled: request marked, message archived). */
    public static function handle(InboundMail $mail, MimeMessage $msg, string $raw): bool
    {
        if (! $mail->is_auto || ! self::looksLikeBounce($mail, $msg)) {
            return false;
        }
        $text = $msg->text."\n".implode("\n", array_column($msg->attachments, 'content'))."\n".$raw;
        if (preg_match('/^Action:\s*delayed/mi', $text) && ! preg_match('/^Action:\s*failed/mi', $text)) {
            return false;   // «still trying»: not a failure yet
        }
        $request = self::match($mail, $text);
        if ($request === null) {
            return false;
        }
        ValuationDelivery::bounced($request, self::reason($text), $mail->sent_at);
        rescue(fn () => (new GhlValuationSync)->reportDelivery($request->refresh()), report: true);
        $mail->forceFill(['category' => 'automatico', 'method' => 'cabeceras', 'confidence' => 1, 'status' => 'archivado', 'route' => 'rebote', 'reason' => null,
            'related_type' => $request->getMorphClass(), 'related_id' => (string) $request->getKey()])->save();

        return true;
    }

    public static function looksLikeBounce(InboundMail $mail, MimeMessage $msg): bool
    {
        return str_contains(strtolower((string) $msg->header('Content-Type')), 'delivery-status')
            || (bool) preg_match('/^(mailer-daemon|postmaster)@/i', (string) $mail->from_email)
            || (bool) preg_match('/undeliver|not delivered|no entregado|delivery status notification|mail delivery (failed|subsystem)|returned mail|failure notice|delivery failure/i', (string) $mail->subject);
    }

    /** «la dirección no existe», «buzón lleno»… with the SMTP status code when there is one. */
    public static function reason(string $text): string
    {
        $status = preg_match('/^Status:\s*([45]\.\d{1,3}\.\d{1,3})/mi', $text, $m) ? $m[1] : null;
        $diag = strtolower(preg_match('/^Diagnostic-Code:\s*(.+)$/mi', $text, $d) ? $d[1] : $text);
        $reason = match (true) {
            in_array($status, ['5.1.1', '5.1.0', '5.1.10'], true) || (bool) preg_match('/user unknown|unknown user|no such user|does not exist|doesn.t exist|recipient (address )?rejected|address rejected|invalid recipient|mailbox (unavailable|not found)|no existe/', $diag) => 'la dirección no existe',
            $status === '5.2.2' || (bool) preg_match('/mailbox (is )?full|over ?quota|quota exceeded|insufficient storage|buz[oó]n lleno/', $diag) => 'buzón lleno',
            in_array($status, ['5.1.2', '5.4.4'], true) || (bool) preg_match('/host not found|domain not found|no mx|name or service not known|unrouteable|dominio no existe/', $diag) => 'el dominio no existe',
            str_starts_with((string) $status, '5.7.') || (bool) preg_match('/spam|blocked|blacklist|blocklist|policy/', $diag) => 'rechazado por el servidor de destino',
            default => 'no se ha podido entregar',
        };

        return $reason.($status !== null ? " ({$status})" : '');
    }

    private static function match(InboundMail $mail, string $text): ?ValuationRequest
    {
        if (preg_match('/clarto-val-(VAL-\d+)\.|X-Clarto-Communication:\s*valoracion-(VAL-\d+)/i', $text, $m)) {
            return ValuationRequest::query()->where('team_id', $mail->team_id)->where('reference', strtoupper($m[1] ?: $m[2]))->first();
        }
        if (preg_match('/<clarto-[^>]+>/i', $text)) {
            return null;   // the bounce of another e-mail of ours (reply, notice…): not a valuation delivery
        }
        if (! preg_match('/^(?:Final|Original)-Recipient:\s*rfc822;\s*<?([^\s<>]+@[^\s<>]+)>?/mi', $text, $r)) {
            return null;
        }
        $at = $mail->sent_at ?? now();

        return ValuationRequest::query()->where('team_id', $mail->team_id)->where('contact->email', strtolower($r[1]))->latest('id')->limit(5)->get()
            ->first(function (ValuationRequest $v) use ($at): bool {
                $email = ValuationDelivery::state($v)['email'];
                $sent = filled($email['fecha'] ?? null) ? \Illuminate\Support\Carbon::parse((string) $email['fecha']) : null;

                return $email['estado'] === ValuationDelivery::SENT && $sent !== null && $sent->lte($at->copy()->addMinutes(5)) && $sent->gte($at->copy()->subDays(self::MATCH_DAYS));
            });
    }
}
