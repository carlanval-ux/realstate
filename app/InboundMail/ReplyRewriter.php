<?php

declare(strict_types=1);

namespace App\InboundMail;

use App\Ai\AiClient;
use App\Ai\AiQuotaExceeded;
use App\Processes\Assistant\Text;
use RuntimeException;
use Throwable;

/**
 * «Volver a redactar con IA» in «Responder»: another version of what the person wrote, in the tone they pick. The AI
 * gets the draft with e-mails, DNI/NIE/CIF, IBAN and phones replaced by [dato N] markers (put back in its answer) and a
 * redacted excerpt of the message answered; never attachments. It only proposes: the person reads, edits and sends.
 * Free models and OpenCode only (never the paid fallback).
 */
final class ReplyRewriter
{
    public const TONES = ['comercial', 'profesional', 'cercano', 'corto', 'largo'];

    private const TONE_RULES = [
        'comercial' => 'Tono comercial: amable y orientado a dar el siguiente paso (una llamada, una visita, una propuesta), sin exagerar ni presionar.',
        'profesional' => 'Tono profesional: formal, claro y preciso.',
        'cercano' => 'Tono cercano: cálido, natural y amable.',
        'corto' => 'Versión corta: lo esencial en pocas frases.',
        'largo' => 'Versión más completa y detallada, bien ordenada, sin añadir datos nuevos.',
    ];

    private const SYSTEM = 'Reescribes el borrador de un correo (una respuesta o un correo nuevo) que ha escrito una persona de CLARTO (abogados, consultores y gestores con '
        .'área inmobiliaria). :tono Mantén el idioma del borrador, el trato (tú o usted) y todo lo que dice; no inventes datos (precios, fechas, plazos, '
        .'nombres, compromisos) que no estén en el borrador. Copia exactamente los marcadores como [dato 1]. No añadas firma ni pie (se añaden aparte). '
        .'Responde SOLO con el texto del correo, en párrafos separados por una línea en blanco, sin comillas, sin markdown y sin explicaciones.';

    private const AI_TIMEOUT = 45;

    /**
     * @param  string  $draft  plain text the person wrote (without their «pie de correo»)
     * @param  string|null  $previous  the last proposal, so a «Regenerar» gives a different one
     */
    public static function rewrite(?InboundMail $mail, string $draft, string $tone, ?string $previous = null): string
    {
        throw_unless(in_array($tone, self::TONES, true), new RuntimeException(__('correo.ia.error_tono')));
        throw_if(trim($draft) === '', new RuntimeException(__('correo.ia.vacio')));
        $ai = AiClient::forReading();
        throw_if(($missing = $ai->missingConfiguration()) !== null, new RuntimeException(__('correo.ia.sin_ia', ['e' => $missing])));

        $values = [];
        $masked = self::mask(mb_substr(trim($draft), 0, 6000), $values);
        $prompt = ($mail !== null ? 'Correo al que se responde (extracto, sin datos personales): '.InboundMails::excerpt((string) $mail->text_body, 800) : 'Es un correo nuevo, no responde a ninguno.')
            ."\n\nBorrador a reescribir:\n".$masked
            .(filled($previous) ? "\n\nVersión anterior que NO sirve (propón otra distinta):\n".self::mask(mb_substr(trim((string) $previous), 0, 6000), $values) : '');

        try {
            $reply = $ai->complete('writing', str_replace(':tono', self::TONE_RULES[$tone], self::SYSTEM), $prompt, paidFallback: false, timeout: self::AI_TIMEOUT);
        } catch (AiQuotaExceeded) {
            throw new RuntimeException(__('correo.ia.sin_cupo'));
        } catch (Throwable $e) {
            report($e);
            throw new RuntimeException(__('correo.ia.error'));
        }
        $text = trim(str_replace(['**', '__'], '', (string) $reply['content']), " \n\r\t\"«»");
        throw_if($text === '', new RuntimeException(__('correo.ia.error')));

        return strtr($text, $values);
    }

    /** Plain text → editor HTML: one paragraph per block, line breaks kept. */
    public static function toHtml(string $text): string
    {
        $blocks = preg_split('/\n\s*\n/u', trim(str_replace("\r\n", "\n", $text))) ?: [];

        return implode('', array_map(fn (string $b) => '<p>'.nl2br(e(trim($b)), false).'</p>', array_filter($blocks, fn (string $b) => trim($b) !== '')));
    }

    /**
     * The person's text without their «pie de correo» (the last lines, when they are the signature's).
     *
     * @return array{0: string, 1: bool} text, whether the signature was found (and removed)
     */
    public static function withoutSignature(string $text, string $signatureText): array
    {
        $lines = fn (string $s) => array_values(array_filter(array_map('trim', explode("\n", str_replace("\r\n", "\n", $s))), fn (string $l) => $l !== ''));
        $all = $lines($text);
        $sig = $lines($signatureText);
        if ($sig !== [] && count($all) >= count($sig) && array_slice($all, -count($sig)) === $sig) {
            return [self::cut($text, $sig), true];
        }

        return [trim($text), false];
    }

    /** $text up to the line where the signature's first line starts (searched from the end). @param list<string> $sig */
    private static function cut(string $text, array $sig): string
    {
        $raw = explode("\n", str_replace("\r\n", "\n", $text));
        for ($i = count($raw) - 1; $i >= 0; $i--) {
            if (trim($raw[$i]) === $sig[0] && array_values(array_filter(array_map('trim', array_slice($raw, $i)), fn (string $l) => $l !== '')) === $sig) {
                return trim(implode("\n", array_slice($raw, 0, $i)));
            }
        }

        return trim($text);
    }

    /** Personal identifiers → [dato N] (same patterns as the assistant's Text::mask); $values maps them back. @param array<string, string> $values */
    private static function mask(string $text, array &$values): string
    {
        foreach (array_keys(Text::MASKS) as $pattern) {
            $text = (string) preg_replace_callback($pattern, function (array $m) use (&$values): string {
                $key = array_search($m[0], $values, true);
                if ($key === false) {
                    $key = '[dato '.(count($values) + 1).']';
                    $values[$key] = $m[0];
                }

                return $key;
            }, $text);
        }

        return $text;
    }
}
