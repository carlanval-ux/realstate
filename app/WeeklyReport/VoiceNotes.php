<?php

declare(strict_types=1);

namespace App\WeeklyReport;

use App\Models\Communication;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Liberu\RealEstate\Properties\Models\Property;
use Throwable;

/**
 * Voice notes of the weekly report (docs/clarto/informe-semanal-whatsapp-agente.md §3.3): a partner's WhatsApp audio is
 * turned into text by the internal «voz» service (faster-whisper small, CPU, deploy bundle) and the agent always shows
 * «He entendido: …» before using it. The audio is never stored: WAHA keeps it ~3 minutes, it is read into memory,
 * sent to the service and dropped; the log keeps only the text («nota de voz transcrita»).
 */
final class VoiceNotes
{
    /** Longest note transcribed (seconds): measured 60 s → 32.5 s at worst on the VPS, the job stops at 80 s. */
    public const MAX_SECONDS = 90;

    /** What the job waits for the service (under WeeklyChatJob::$timeout with the download and the replies). */
    public const TIMEOUT = 55;

    /** WeeklyChat::DAYS is written without accents; whisper writes them. */
    private const ACCENTED_DAYS = ['miércoles', 'sábado', 'salı', 'çarşamba', 'perşembe'];

    /** Names whisper gets wrong without help (measured: «Venimaclet», «Ruzaza», «Patrex»). */
    private const PLACES = ['Valencia', 'Benimaclet', 'Ruzafa', 'Russafa', 'Patraix', 'Campanar', 'Cabanyal', 'Mestalla', 'Benicalap', 'Malilla', 'Algirós',
        'Extramurs', 'Ciutat Vella', 'El Carmen', 'Torrefiel', 'Orriols', 'Burjassot', 'Alboraya', 'Sagunto', 'Bellreguard', 'Gandia', 'Idealista', 'Fotocasa', 'arras', 'nota simple'];

    /**
     * WhatsApp::receive, for a partner's message: an audio without text is marked as a voice note and WAHA's file link
     * kept for the queued job (it expires with the file, ~3 minutes). Returns the body to store, or null if it is not one.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function body(array $payload): ?string
    {
        $audio = str_starts_with((string) data_get($payload, 'media.mimetype', ''), 'audio/') || data_get($payload, '_data.Message.audioMessage') !== null;

        return trim((string) ($payload['body'] ?? '')) === '' && ($payload['hasMedia'] ?? false) && $audio ? '[🎤 '.__('Voice note').']' : null;
    }

    /** @param array<string, mixed> $payload */
    public static function remember(Communication $c, array $payload): void
    {
        if (filled($url = data_get($payload, 'media.url'))) {
            Cache::put(self::key($c), (string) $url, 170);
        }
    }

    /** A voice note not transcribed yet (the body is only the mark). */
    public static function isVoice(Communication $c): bool
    {
        return (bool) preg_match('/^\[🎤[^\]]*\]$/u', trim((string) $c->body));
    }

    public static function available(): bool
    {
        return filled(config('whatsapp.voice_url')) && filled(config('whatsapp.voice_key'));
    }

    /**
     * Audio → text in the partner's language, with the company's places as vocabulary. On success the log keeps the text
     * with the mark «nota de voz transcrita» instead of the audio.
     *
     * @return array{texto?: string, error?: 'larga'|'fallo', segundos?: float}
     */
    public static function transcribe(Communication $c, string $lang): array
    {
        $audio = null;
        try {
            $audio = self::download($c);
            if ($audio === null) {
                return ['error' => 'fallo'];
            }
            $response = Http::withHeaders(['X-Voz-Clave' => (string) config('whatsapp.voice_key')])->connectTimeout(5)->timeout(self::TIMEOUT)
                ->withBody($audio, 'application/octet-stream')
                ->post(rtrim((string) config('whatsapp.voice_url'), '/').'/transcribir?'.http_build_query(['idioma' => $lang, 'max' => self::MAX_SECONDS, 'vocabulario' => self::vocabulary($c->team_id, $lang)]));
            if ($response->status() === 413) {
                return ['error' => 'larga', 'segundos' => (float) $response->json('segundos')];
            }
            $text = trim((string) $response->throw()->json('texto'));
            if ($text === '') {
                return ['error' => 'fallo'];
            }
            $c->forceFill(['body' => '[🎤 '.__('Voice note transcribed').'] '.mb_substr($text, 0, 3000)])->save();

            return ['texto' => mb_substr($text, 0, 2000), 'segundos' => (float) $response->json('segundos')];
        } catch (Throwable $e) {
            report($e);

            return ['error' => 'fallo'];
        } finally {
            unset($audio);
            Cache::forget(self::key($c));
        }
    }

    /**
     * Figures, times and dates in bold (WhatsApp *…*), so the partner checks them: whisper gets them wrong most
     * («185.000» → «180 y 5000», «día 15» → «día 5» with noise).
     */
    public static function highlight(string $text): string
    {
        // Whole words only («Marta» is not «mart», «salida» is not «sali»); a Turkish suffix after an apostrophe is kept («Aralık'ta»).
        $names = array_diff([...array_keys(WeeklyChat::MONTHS), ...array_keys(WeeklyChat::DAYS), ...self::ACCENTED_DAYS], ['sali']);
        $words = implode('|', array_map(fn (string $w): string => preg_quote($w, '/'), $names));

        return (string) preg_replace('/(?<![\p{L}\d*])(\d(?:[\d.,:\/]*\d)?(?:\s?(?:%|€|euros?|avro))?|(?:'.$words.')(?:[\'’]\p{L}+)?)(?![\p{L}\d*])/iu', '*$1*', $text);
    }

    /** Short prompt for whisper: what the note is about plus place names (the service cuts it at 600 characters). */
    public static function vocabulary(int|string|null $teamId, string $lang): string
    {
        $streets = $teamId === null ? [] : rescue(fn () => Property::query()->forTeam($teamId)->whereNotNull('address')->latest('id')->limit(40)->pluck('address')
            ->map(fn ($a): string => trim((string) preg_replace('/\s*[\d,(].*$/u', '', (string) $a)))->filter(fn (string $s): bool => mb_strlen($s) >= 4)
            ->unique()->take(15)->all(), [], report: false);

        return Str::limit(__('informe.agente.voz.vocabulario', [], $lang).' '.implode(', ', [...self::PLACES, ...$streets]).'.', 590, '');
    }

    /** The file WAHA keeps ~3 minutes; once gone, WAHA fetches that one message from WhatsApp again (?downloadMedia=true). */
    private static function download(Communication $c): ?string
    {
        $waha = Http::baseUrl((string) config('whatsapp.url'))->withHeaders(['X-Api-Key' => (string) config('whatsapp.api_key')])->connectTimeout(5)->timeout(20);
        $file = fn (?string $url): ?string => filled($url) && str_starts_with((string) parse_url((string) $url, PHP_URL_PATH), '/api/files/')
            && ($r = $waha->get((string) parse_url((string) $url, PHP_URL_PATH)))->successful() && $r->body() !== '' && strlen($r->body()) <= 5 * 1024 * 1024 ? $r->body() : null;

        $audio = $file(Cache::get(self::key($c)));
        if ($audio === null && filled($c->provider_id)) {
            $session = rawurlencode((string) config('whatsapp.session'));
            $chat = rawurlencode(ltrim((string) $c->phone, '+').'@c.us');   // GOWS finds the message by its id; the chat is only the route
            $url = $waha->acceptJson()->get("/api/{$session}/chats/{$chat}/messages/".rawurlencode((string) $c->provider_id), ['downloadMedia' => 'true'])->json('media.url');
            $audio = $file(is_string($url) ? $url : null);
        }

        return $audio;
    }

    private static function key(Communication $c): string
    {
        return 'informe-voz:'.$c->getKey();
    }
}
