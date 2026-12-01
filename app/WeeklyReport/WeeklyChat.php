<?php

declare(strict_types=1);

namespace App\WeeklyReport;

use App\Ai\AiClient;
use App\Communications\Communications;
use App\Filament\Pages\WeeklyUpdateForm;
use App\Models\Communication;
use App\Modules\ClartoModules;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * «Informe semanal» by WhatsApp (docs/clarto/informe-semanal-whatsapp-agente.md, phase 1). A partner answers the six
 * steps in a conversation with the company line; this state machine owns the flow (what is asked, what is saved, what
 * is sent). The panel's free AI, when switched on, only proposes: it polishes the partner's own text and splits it
 * into lists, once per round, with a short time limit. Nothing is sent without the partner's «sí»; without the AI
 * (off, failing, slow, no quota) the same flow goes on with simple rules.
 *
 * State (WeeklyUpdate::chat): state = paso | pregunta | resumen | hecho | parado; paso (0–5); raw (the six answers as
 * written); content (proposed, as WeeklyUpdate::content); original (the same by rules); asked (fields already asked
 * for); ai (true when content came from the AI); sin_ia; started_at; last_id (last message handled); voz (a voice
 * note's transcription waiting for the partner's «sí», VoiceNotes).
 */
final class WeeklyChat
{
    /** Numbered from 0 in the conversation («0/5 · Pendientes…»), so «cambiar N» is the step's index. */
    public const STEPS = ['pendientes', 'previstos', 'en_curso', 'bloqueos', 'decisiones', 'datos'];

    /** Words that say nothing about which task it is (for matching step 0 with last week's open items). */
    private const STOPWORDS = ['para', 'esta', 'este', 'esto', 'semana', 'sigue', 'seguimos', 'hecho', 'hecha', 'terminado', 'terminada', 'pendiente',
        'todavia', 'falta', 'cuando', 'pero', 'porque', 'sobre', 'desde', 'hasta', 'entre', 'tengo', 'tiene', 'tenemos', 'queda', 'quedo', 'pasada', 'anterior',
        'viernes', 'lunes', 'martes', 'miercoles', 'jueves', 'sabado', 'domingo', 'manana', 'fecha', 'nueva', 'nuevo', 'cae', 'cancelado', 'cancelada',
        'still', 'done', 'week', 'next', 'will', 'until', 'with', 'from', 'that', 'this', 'bitti', 'devam', 'hafta', 'sonra', 'gelecek', 'ediyor', 'yapildi', 'icin'];

    /**
     * What partners may write in English or Turkish (after normal(): lower case, no accents) → the Spanish word the
     * conversation understands. ponytail: a fixed list; add a word here when a partner uses one it misses.
     */
    private const ALIASES = [
        'si' => ['yes', 'y', 'yeah', 'yep', 'sure', 'okay', 'evet', 'tamam', 'olur', 'tamamdir',
            // said naturally (often by voice)
            'si es correcto', 'es correcto', 'correcto', 'si correcto', 'esta bien', 'si esta bien', 'todo bien', 'si todo bien', 'vale envialo',
            'si envialo', 'envialo ya', 'si perfecto', 'yes thats right', 'thats right', 'correct', 'yes correct', 'its fine', 'looks good', 'yes send it',
            'dogru', 'evet dogru', 'evet gonder', 'tamam gonder', 'evet tamam'],
        'enviar' => ['send', 'send it', 'gonder', 'gonderebilirsin'],
        'nada' => ['nothing', 'none', 'nothing new', 'no news', 'n a', 'yok', 'hic', 'hicbir sey', 'yok bir sey', 'bir sey yok', 'hicbiri'],
        'no' => ['nope', 'hayir'],
        'parar' => ['stop', 'dur', 'durdur'],
        'ayuda' => ['help', 'yardim'],
        'atras' => ['back', 'geri'],
        'cambiar' => ['change', 'edit', 'degistir', 'quiero modificar', 'modificar', 'quiero cambiar', 'quiero cambiarlo', 'corregir', 'quiero corregir',
            'modify', 'i want to change', 'i want to change it', 'degistirmek istiyorum', 'duzelt', 'duzeltmek istiyorum'],
        'empezar' => ['start', 'begin', 'basla', 'baslat', 'baslayalim'],
        'seguir' => ['continue', 'devam', 'devam et'],
        'borrador' => ['draft', 'taslak'],
        'original' => ['orijinal'],
        'sin ia' => ['no ai', 'without ai', 'yapay zeka yok', 'yapay zekasiz', 'ai yok'],
        'informe' => ['report', 'rapor'],
        'mis acuerdos' => ['my agreements', 'agreements', 'anlasmalarim', 'anlasmalar', 'kararlarim'],
        'cancelar' => ['cancel', 'iptal', 'vazgec'],
        'sin fecha' => ['no date', 'tarih yok', 'tarihsiz'],
        'no se' => ['dont know', 'i dont know', 'not sure', 'bilmiyorum', 'emin degilim'],
        'nadie' => ['nobody', 'no one', 'kimse'],
        'esta semana' => ['this week', 'bu hafta'],
        'en curso' => ['in progress', 'ongoing', 'devam ediyor', 'suruyor'],
    ];

    /** Spoken name of each language, for the AI's instructions. */
    private const LANGUAGE_NAMES = ['es' => 'castellano', 'en' => 'inglés', 'tr' => 'turco'];

    /** Seconds the AI may take: the queue worker stops a job at 60 (queue:work default). */
    public const AI_TIMEOUT = 30;

    /** More messages than this from one partner in an hour are not answered (a loop or a misuse). */
    public const PER_HOUR = 30;

    /** Month names in Spanish, English and Turkish (with and without Turkish letters, as written) → month. */
    public const MONTHS = ['enero' => 1, 'febrero' => 2, 'marzo' => 3, 'abril' => 4, 'mayo' => 5, 'junio' => 6, 'julio' => 7, 'agosto' => 8,
        'septiembre' => 9, 'setiembre' => 9, 'octubre' => 10, 'noviembre' => 11, 'diciembre' => 12,
        'january' => 1, 'february' => 2, 'march' => 3, 'april' => 4, 'may' => 5, 'june' => 6, 'july' => 7, 'august' => 8, 'september' => 9,
        'october' => 10, 'november' => 11, 'december' => 12,
        'ocak' => 1, 'şubat' => 2, 'subat' => 2, 'mart' => 3, 'nisan' => 4, 'mayıs' => 5, 'mayis' => 5, 'haziran' => 6, 'temmuz' => 7,
        'ağustos' => 8, 'agustos' => 8, 'eylül' => 9, 'eylul' => 9, 'ekim' => 10, 'kasım' => 11, 'kasim' => 11, 'aralık' => 12, 'aralik' => 12];

    /** Weekday names (Spanish, English, Turkish; without accents, as normal() leaves them) → ISO day. */
    public const DAYS = ['lunes' => 1, 'martes' => 2, 'miercoles' => 3, 'jueves' => 4, 'viernes' => 5, 'sabado' => 6, 'domingo' => 7,
        'monday' => 1, 'tuesday' => 2, 'wednesday' => 3, 'thursday' => 4, 'friday' => 5, 'saturday' => 6, 'sunday' => 7,
        'pazartesi' => 1, 'sali' => 2, 'carsamba' => 3, 'persembe' => 4, 'cuma' => 5, 'cumartesi' => 6, 'pazar' => 7];

    private const AI_SYSTEM = <<<'TXT'
        Eres el ayudante de redacción del informe semanal interno de una inmobiliaria. Recibes lo que un socio ha contestado a seis preguntas. Devuelve SOLO un objeto JSON, sin texto alrededor, con esta forma:
        {"pendientes":[{"texto":"…"}],"previstos":[{"texto":"…"}],"en_curso":[{"texto":"…","fecha":"AAAA-MM-DD o null"}],"bloqueos":[{"que":"…","de_quien":"… o null"}],"decisiones":[{"tema":"…","propuesta":"… o null"}],"datos":"… o null"}
        Reglas:
        - Separa cada cosa distinta en un punto propio de su apartado.
        - «pendientes» es lo que quedó de la semana anterior: cada punto dice qué era y cómo va (hecho, sigue y para cuándo, o se cae), tal como lo cuenta el socio.
        - «previstos» es lo que el socio tiene previsto hacer esta semana (no lo que ya hizo).
        - Mejora la redacción: ortografía, mayúsculas, tildes y frases claras y breves, en el idioma que se indica (el del socio; no lo traduzcas). Respeta el sentido y todas las cifras, nombres y fechas.
        - No añadas nada que no esté en el texto: ni tareas, ni fechas, ni personas, ni cifras.
        - «fecha»: solo si el socio dice cuándo; conviértela a AAAA-MM-DD con la fecha de hoy que se indica. Si no lo dice, null.
        - «de_quien» y «propuesta»: solo si el socio lo dice; si no, null.
        - Si un apartado está vacío o dice «nada», devuelve una lista vacía (o null en «datos»).
        TXT;

    private const AI_TRANSLATE = <<<'TXT'
        Traduce al castellano los textos de este JSON del informe semanal interno de una inmobiliaria. Devuelve SOLO el JSON, con la misma forma, los mismos apartados y el mismo número de puntos en cada uno. No cambies las fechas (AAAA-MM-DD) ni los nombres de personas, calles o barrios. No añadas ni quites nada.
        TXT;

    /** @var array<string, mixed> */
    private array $chat;

    private int $said = 0;

    /** What a voice note was heard as: repeated at the top of the first reply («🎤 «…»»), so mistakes show at once. */
    private ?string $echo = null;

    /** The partner's language (WeeklySettings::language): every message of the conversation goes in it. */
    private string $lang;

    /**
     * @param  array{user_id: int, area: ?string, whatsapp: ?string}  $partner
     * @param  array<string, mixed>  $chat
     */
    private function __construct(private readonly WeeklyUpdate $update, private readonly array $partner, private readonly WeeklySettings $settings,
        array $chat, private readonly Communication $message)
    {
        $this->chat = $chat;
        $this->lang = $settings->language((int) $update->user_id);
    }

    /** Communication::created: a partner's WhatsApp with the agent on → handled in the queue, once the webhook has committed. */
    public static function received(Communication $c): void
    {
        if (! self::handles($c)) {
            return;
        }
        $job = new WeeklyChatJob((int) $c->related_id, (int) $c->getKey());
        DB::afterCommit(fn () => dispatch($job));
    }

    public static function handles(Communication $c): bool
    {
        return $c->channel === 'whatsapp' && $c->direction === Communication::IN && $c->source === WeeklyReports::SOURCE
            && $c->related_type === (new WeeklyUpdate())->getMorphClass() && filled($c->related_id) && ClartoModules::enabled(ClartoModules::WHATSAPP)
            && WeeklySettings::forTeam($c->team_id)->usesAgent(WeeklyUpdate::query()->whereKey($c->related_id)->value('user_id'));
    }

    /**
     * Answers every message of this update not handled yet, in order (from $fromId on when the conversation is new:
     * what the partner wrote before the agent was switched on is not taken as answers). Idempotent: replies carry
     * one key per incoming message, so a retried job never sends twice.
     */
    public static function process(int $updateId, int $fromId): void
    {
        $more = Cache::lock('informe-chat:'.$updateId, 90)->block(20, function () use ($updateId, $fromId): bool {
            $update = WeeklyUpdate::query()->find($updateId);
            $settings = $update ? WeeklySettings::forTeam($update->team_id) : null;
            $partner = $settings?->partner((int) $update->user_id);
            if ($update === null || ! $settings->usesAgent((int) $update->user_id) || blank($partner['whatsapp'] ?? null) || ! ClartoModules::enabled(ClartoModules::WHATSAPP)) {
                return false;
            }
            while (true) {
                $chat = (array) $update->chat;
                $after = isset($chat['last_id']) ? (int) $chat['last_id'] : $fromId - 1;
                $message = $update->whatsappMessages()->first(fn (Communication $m): bool => (int) $m->getKey() > $after);
                if ($message === null) {
                    return false;
                }
                $recent = $update->whatsappMessages()->filter(fn (Communication $m): bool => $m->created_at?->gt(now()->subHour()) ?? false)->count();
                $voice = VoiceNotes::isVoice($message);
                if ($recent <= self::PER_HOUR) {
                    $chat = (new self($update, $partner, $settings, $chat, $message))->reply();
                }
                $update->forceFill(['chat' => ['last_id' => (int) $message->getKey()] + $chat])->save();
                $update->refresh();
                // A transcription may take most of the job's time: what came after it goes in a job of its own.
                if ($voice && $update->whatsappMessages()->contains(fn (Communication $m): bool => (int) $m->getKey() > (int) $message->getKey())) {
                    return true;
                }
            }
        });
        if ($more) {
            dispatch(new WeeklyChatJob($updateId, $fromId));   // after the lock: a sync queue runs it right here
        }
    }

    /** @return array<string, mixed> the new state */
    private function reply(): array
    {
        $text = mb_substr(trim((string) $this->message->body), 0, 2000);
        // A voice note counts as if written: the reply repeats what was heard and goes on (no confirmation per note;
        // the summary is confirmed once, and «no lo has entendido bien» goes back to the step).
        if (VoiceNotes::isVoice($this->message)) {
            $heard = $this->listen();
            if ($heard === null) {
                return $this->chat;
            }
            $text = mb_substr($heard, 0, 2000);
            $this->echo = $heard;
        }
        unset($this->chat['voz']);   // conversations left waiting on the former per-note confirmation
        $word = self::canon(self::normal($text));
        $state = $this->chat['state'] ?? null;

        // «No lo has entendido bien» after the last step or a follow-up question: that step again.
        if ($word === 'atras' && in_array($state, ['pregunta', 'resumen'], true)) {
            $last = count(self::STEPS) - 1;
            $this->chat = ['state' => 'paso', 'paso' => $last, 'cambiando' => true] + $this->chat;
            $this->say('agente.pregunta.'.self::STEPS[$last]);

            return $this->chat;
        }

        if ($word === 'parar') {
            unset($this->chat['acuerdo']);
            $this->chat['state'] = 'parado';
            $this->say('agente.parado', ['enlace' => $this->formUrl()]);

            return $this->chat;
        }
        if ($word === 'ayuda') {
            $this->say('agente.ayuda', ['enlace' => $this->formUrl()]);

            return $this->chat;
        }
        if ($word === 'sin ia') {
            $this->chat['sin_ia'] = true;
            $this->say('agente.sin_ia');

            return $this->chat;
        }

        // Phase 3: available at any moment, without losing the step the partner was on.
        if (! empty($this->chat['acuerdo'])) {
            return $this->agreementStep($text, $word);
        }
        if ($word === 'informe') {
            return $this->sendReport();
        }
        if (in_array($word, ['mis acuerdos', 'acuerdos'], true)) {
            return $this->myAgreements();
        }
        if (preg_match('/^\s*(?:acuerdo|agreement|anla[sş]ma)\s*:(.*)$/isu', $text, $m)) {
            return $this->newAgreement(trim($m[1]));
        }
        if (! in_array($state, ['paso', 'pregunta', 'resumen'], true) && ! in_array($word, ['cambiar', 'empezar', 'seguir'], true)
            && ($i = $this->pendingClarification()) !== null) {
            return $this->answerClarification($i, $text);
        }

        return match ($state) {
            'paso' => $this->answerStep($text, $word),
            'pregunta' => $this->answerQuestion($text, $word),
            'resumen' => $this->answerSummary($word),
            'parado' => in_array($word, ['empezar', 'seguir'], true) ? $this->start() : $this->chat,
            'hecho' => in_array($word, ['cambiar', 'empezar'], true) ? $this->start() : $this->alreadySent(),
            default => $this->update->status === 'enviado' ? $this->alreadySent() : $this->start(),
        };
    }

    /** A voice note in the partner's language, as text; null (and the reason said) when off, too long or failing. */
    private function listen(): ?string
    {
        if (! $this->settings->whatsapp_voice || ! VoiceNotes::available()) {
            $this->say('agente.voz.apagada');

            return null;
        }
        $heard = VoiceNotes::transcribe($this->message, $this->lang);
        if (! isset($heard['texto'])) {
            $this->say(($heard['error'] ?? '') === 'larga' ? 'agente.voz.larga' : 'agente.voz.no_entiendo', ['max' => (string) VoiceNotes::MAX_SECONDS]);

            return null;
        }

        return (string) $heard['texto'];
    }

    // ── States ───────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function start(): array
    {
        $deadline = WeeklyReports::deadline($this->settings, CarbonImmutable::parse($this->update->week));
        $this->chat = ['state' => 'paso', 'paso' => 0, 'raw' => [], 'asked' => [], 'started_at' => now()->toIso8601String(), 'sin_ia' => $this->chat['sin_ia'] ?? false];
        $this->say('agente.inicio', ['dia' => WeeklyReports::day($deadline, $this->lang), 'hora' => $deadline->format('H:i')]);
        if ($this->usesAi()) {
            $this->say('agente.aviso_ia');
        }
        $this->say('agente.pregunta.'.self::STEPS[0]);

        return $this->chat;
    }

    /** @return array<string, mixed> */
    private function answerStep(string $text, string $word): array
    {
        $step = (int) ($this->chat['paso'] ?? 0);
        if ($word === 'atras') {
            $this->chat['paso'] = max(0, $step - 1);
            $this->say('agente.pregunta.'.self::STEPS[$this->chat['paso']]);

            return $this->chat;
        }
        $this->chat['raw'][self::STEPS[$step]] = self::isNothing($word) ? '' : $text;
        if ($this->update->status !== 'enviado') {
            $this->store(self::rules((array) $this->chat['raw'], $this->week()), 'borrador');
        }
        if (empty($this->chat['cambiando']) && $step < count(self::STEPS) - 1) {
            $this->chat['paso'] = $step + 1;
            $this->say('agente.apuntado', after: 'agente.pregunta.'.self::STEPS[$step + 1]);

            return $this->chat;
        }
        unset($this->chat['cambiando']);

        return $this->organize();
    }

    /** All six answers are in: the AI's proposal (or the rules'), then the missing details, then the summary. @return array<string, mixed> */
    private function organize(): array
    {
        $raw = (array) $this->chat['raw'];
        $raw['previstos'] ??= $raw['hecho'] ?? null;   // a conversation started before step 1 became «previstos»
        $this->chat['raw'] = $raw;
        $this->chat['original'] = self::rules($raw, $this->week());
        $this->chat['asked'] = [];
        $this->chat['previos'] = WeeklyReports::previousPending($this->update->team_id, (int) $this->update->user_id, $this->update->week);
        $ai = null;
        if ($this->usesAi()) {
            $this->say('agente.ordenando');
            $ai = $this->askAi($raw);
        }
        $this->chat['ai'] = $ai !== null;
        $this->chat['ai_failed'] = $ai === null && $this->usesAi();
        $this->chat['content'] = $ai ?? $this->chat['original'];

        return $this->nextQuestionOrSummary();
    }

    /** @return array<string, mixed> */
    private function answerQuestion(string $text, string $word): array
    {
        [$section, $i, $field] = $this->missing()[0] ?? [null, null, null];
        if ($section === null) {
            return $this->nextQuestionOrSummary();
        }
        if ($field === 'nuevo') {
            return $this->answerNew($i, $word);
        }
        $this->chat['asked'][] = $this->askedKey($section, $i, $field);
        $skip = self::isNothing($word) || in_array($word, ['sin fecha', 'no se', 'no lo se', 'ni idea', 'nadie'], true);
        if (! $skip && $field === 'fecha') {
            $date = self::findDate($text, $this->today(), $this->week())[0];
            if ($date === null) {
                array_pop($this->chat['asked']);
                $this->say('agente.fecha_no_entiendo');

                return $this->chat;
            }
            $this->chat['content'][$section][$i][$field] = $date;
        } elseif (! $skip) {
            $this->chat['content'][$section][$i][$field] = mb_substr($text, 0, $field === 'propuesta' ? 1000 : 120);
        }

        return $this->nextQuestionOrSummary();
    }

    /**
     * Step 0 named something that matches nothing the partner had open: new this week → moved to «Trabajos previstos esta
     * semana» (previstos) or «En curso» (then its date is asked), or left as a pending item.
     *
     * @return array<string, mixed>
     */
    private function answerNew(int $i, string $word): array
    {
        $to = match (true) {
            in_array($word, ['esta semana', 'semana', 'previsto', 'prevista', 'previstos', 'trabajos', 'trabajo'], true) => 'previstos',
            in_array($word, ['en curso', 'curso', 'sigue', 'en marcha', 'abierto'], true) => 'en_curso',
            self::isNothing($word) || $word === 'pendiente' => 'pendientes',
            default => null,
        };
        if ($to === null) {
            $this->say('agente.nuevo_no_entiendo');

            return $this->chat;
        }
        $item = (array) $this->chat['content']['pendientes'][$i];
        $this->chat['asked'][] = $this->askedKey('pendientes', $i, 'nuevo');
        if ($to !== 'pendientes') {
            array_splice($this->chat['content']['pendientes'], $i, 1);
            $this->chat['content'][$to][] = $to === 'en_curso' ? ['texto' => $item['texto'], 'fecha' => null] : ['texto' => $item['texto']];
        }

        return $this->nextQuestionOrSummary();
    }

    /** @return array<string, mixed> */
    private function answerSummary(string $word): array
    {
        if (preg_match('/^cambiar\s*([0-5])$/', $word, $m)) {
            $this->chat = ['state' => 'paso', 'paso' => (int) $m[1], 'cambiando' => true] + $this->chat;
            $this->say('agente.pregunta.'.self::STEPS[(int) $m[1]]);

            return $this->chat;
        }
        if ($word === 'original') {
            $this->chat['content'] = $this->chat['original'];
            $this->chat['ai'] = false;
            $this->chat['ai_failed'] = false;
            $this->chat['asked'] = [];

            return $this->nextQuestionOrSummary();
        }
        if ($word === 'borrador') {
            $this->store((array) $this->chat['content'], 'borrador');
            $this->say('agente.borrador', ['enlace' => $this->formUrl()]);

            return $this->chat;
        }
        if (! in_array($word, ['si', 'vale', 'ok', 'enviar', 'envialo', 'adelante', 'si envialo', 'de acuerdo', 'perfecto'], true)) {
            $this->say('agente.opciones');

            return $this->chat;
        }
        if (WeeklyUpdate::isEmpty((array) $this->chat['content'])) {
            $this->say('agente.vacio');

            return $this->chat;
        }
        $this->update->refresh();
        if ($this->update->status === 'enviado' && $this->update->submitted_at?->gt(CarbonImmutable::parse((string) ($this->chat['started_at'] ?? 'now')))) {
            $this->chat['state'] = 'hecho';
            $this->say('agente.enviado_en_panel');

            return $this->chat;
        }
        // The common report is in Spanish: with the AI on, what an English or Turkish partner confirmed is saved translated
        // (their version stays in the chat). Without it, or if it fails, it is saved as written.
        $content = (array) $this->chat['content'];
        $this->chat['traducido'] = false;
        if ($this->lang !== 'es' && $this->usesAi() && ($spanish = $this->translate($content)) !== null) {
            [$this->chat['original_enviado'], $this->chat['traducido'], $content] = [$content, true, $spanish];
        }
        $this->store($content, 'enviado');
        $this->chat['state'] = 'hecho';
        $late = now()->gt(WeeklyReports::deadline($this->settings, CarbonImmutable::parse($this->update->week)));
        $this->say($late ? 'agente.enviado_fuera' : 'agente.enviado', ['hora' => now()->timezone(WeeklyReports::TZ)->format('H:i'), 'nombre' => $this->firstName()]);

        return $this->chat;
    }

    /** @return array<string, mixed> */
    private function alreadySent(): array
    {
        $this->chat['state'] = 'hecho';
        $this->say('agente.ya_enviado', ['enlace' => $this->formUrl()]);

        return $this->chat;
    }

    /** @return array<string, mixed> */
    private function nextQuestionOrSummary(): array
    {
        $next = $this->missing()[0] ?? null;
        if ($next !== null) {
            [$section, $i, $field] = $next;
            $item = (array) $this->chat['content'][$section][$i];
            $this->chat['state'] = 'pregunta';
            $this->say('agente.falta.'.$field, ['texto' => mb_strimwidth((string) ($item['texto'] ?? $item['que'] ?? $item['tema'] ?? ''), 0, 120, '…')]);

            return $this->chat;
        }
        $this->chat['state'] = 'resumen';
        $head = ! empty($this->chat['ai']) ? 'agente.resumen_ia' : (! empty($this->chat['ai_failed']) ? 'agente.resumen_sin_ia' : 'agente.resumen');
        $this->sayText($this->tr($head)."\n".WeeklyUpdate::text(WeeklyUpdateForm::clean((array) $this->chat['content']), withEmpty: false, locale: $this->lang)."\n\n".$this->tr('agente.opciones'));

        return $this->chat;
    }

    /**
     * What is still to be asked, in order: step-0 items that match nothing the partner had open (only when there was
     * something to compare with), then empty dates, «de quién» and proposals.
     *
     * @return list<array{0: string, 1: int, 2: string}>
     */
    private function missing(): array
    {
        $asked = (array) ($this->chat['asked'] ?? []);
        $previous = (array) ($this->chat['previos'] ?? []);
        $out = [];
        if ($previous !== []) {
            foreach ((array) ($this->chat['content']['pendientes'] ?? []) as $i => $item) {
                if (! self::matchesAny((string) ($item['texto'] ?? ''), $previous) && ! in_array($this->askedKey('pendientes', (int) $i, 'nuevo'), $asked, true)) {
                    $out[] = ['pendientes', (int) $i, 'nuevo'];
                }
            }
        }
        foreach (['en_curso' => 'fecha', 'bloqueos' => 'de_quien', 'decisiones' => 'propuesta'] as $section => $field) {
            foreach ((array) ($this->chat['content'][$section] ?? []) as $i => $item) {
                if (blank($item[$field] ?? null) && ! in_array($this->askedKey($section, (int) $i, $field), $asked, true)) {
                    $out[] = [$section, (int) $i, $field];
                }
            }
        }

        return $out;
    }

    /** Step-0 items move to other sections when they turn out to be new, so they are remembered by their text. */
    private function askedKey(string $section, int $i, string $field): string
    {
        return $field === 'nuevo' ? 'pendientes.'.md5((string) ($this->chat['content']['pendientes'][$i]['texto'] ?? '')).'.nuevo' : "{$section}.{$i}.{$field}";
    }

    /**
     * Whether a step-0 item talks about one of last week's open items: two shared meaningful words («Tasación de
     * Benimaclet» ↔ «la tasación de benimaclet ya está hecha»), or one when either side has only that one
     * («Benimaclet: hecha»). One shared word between longer texts is not enough («Contrato nuevo de alquiler» is not
     * «Contrato de arras de Ruzafa»).
     * ponytail: word overlap, no synonyms; a mismatch only costs one extra question to the partner.
     *
     * @param  list<string>  $previous
     */
    public static function matchesAny(string $item, array $previous): bool
    {
        $words = fn (string $t): array => array_values(array_unique(array_filter(preg_split('/[^a-z0-9]+/', Str::lower(Str::ascii($t))) ?: [],
            fn (string $w): bool => mb_strlen($w) >= 4 && ! in_array($w, self::STOPWORDS, true))));
        $mine = $words($item);
        foreach ($previous as $p) {
            $theirs = $words($p);
            $shared = count(array_intersect($mine, $theirs));
            if ($shared >= 2 || ($shared === 1 && min(count($mine), count($theirs)) === 1)) {
                return true;
            }
        }

        return false;
    }

    // ── Phase 3: deadline, clarifications, report, agreements ───────────────────────────────────────────────

    /**
     * From the scheduler: two hours before the deadline, one WhatsApp to each partner with the agent who has not sent yet
     * (not to those who wrote «parar»). Once per partner and week (idempotency key); only with the automatic reminder on.
     *
     * @return int messages sent now
     */
    public static function remindBeforeDeadline(?CarbonInterface $now = null): int
    {
        $now = CarbonImmutable::parse($now ?? now())->setTimezone(WeeklyReports::TZ);
        $week = WeeklyReports::week($now);
        if (! ClartoModules::enabled(ClartoModules::WHATSAPP)) {
            return 0;
        }
        $sent = 0;
        foreach (WeeklySettings::query()->where('enabled', true)->where('whatsapp_agent', true)->get() as $s) {
            $deadline = WeeklyReports::deadline($s, $week);
            if ($now->lt($deadline->subHours(2)) || $now->gte($deadline)) {
                continue;
            }
            foreach ($s->partnerList() as $p) {
                $u = WeeklyUpdate::query()->where(['team_id' => $s->team_id, 'week' => $week->toDateString(), 'user_id' => $p['user_id']])->first();
                $state = $u?->chat['state'] ?? null;
                if ($u === null || $u->status === 'enviado' || $state === 'parado' || ! $s->usesAgent($p['user_id']) || blank($p['whatsapp'])) {
                    continue;
                }
                $args = ['hora' => $deadline->format('H:i'), 'paso' => (string) (int) ($u->chat['paso'] ?? 0)];
                $key = match ($state) {
                    'paso' => 'agente.plazo_seguir', 'pregunta', 'resumen' => 'agente.plazo_resumen', default => 'agente.plazo'
                };
                $c = rescue(fn () => Communications::send($s->team_id, null, 'whatsapp', (string) $p['whatsapp'], self::t($key, $args, $s->language($p['user_id'])),
                    ['key' => "informe-plazo:{$s->team_id}:{$week->toDateString()}:{$p['user_id']}", 'source' => WeeklyReports::SOURCE, 'related' => $u]), report: true);
                $sent += $c?->wasRecentlyCreated ? 1 : 0;
            }
        }

        return $sent;
    }

    private function pendingClarification(): ?int
    {
        foreach (array_values((array) $this->update->clarifications) as $i => $c) {
            if (blank($c['answer'] ?? null)) {
                return $i;
            }
        }

        return null;
    }

    /** Tuesday: a partner answers the clarification asked from the shared panel by replying to its WhatsApp. @return array<string, mixed> */
    private function answerClarification(int $i, string $text): array
    {
        $all = array_values((array) $this->update->clarifications);
        $all[$i] = ['answer' => $text, 'answered_at' => now()->toIso8601String()] + $all[$i];
        $this->update->forceFill(['clarifications' => $all])->save();
        $this->say('agente.aclaracion_ok', ['punto' => (string) ($all[$i]['point'] ?? '')]);
        $next = $this->pendingClarification();
        if ($next !== null) {
            $this->say('agente.aclaracion_otra', ['punto' => (string) ($all[$next]['point'] ?? ''), 'pregunta' => (string) ($all[$next]['question'] ?? '')]);
        }

        return $this->chat;
    }

    /** «informe»: the summary of this week's report once sent (the same every partner gets by e-mail), else who is missing and the last one. @return array<string, mixed> */
    private function sendReport(): array
    {
        $team = $this->update->team_id;
        $week = (string) $this->update->week;
        $sent = fn () => WeeklyReport::query()->where('team_id', $team)->where('status', 'enviado');
        $report = $sent()->where('week', $week)->first();
        if ($report === null) {
            $updates = WeeklyUpdate::query()->with('user:id,name')->where('team_id', $team)->where('week', $week)->get();
            $missing = $updates->where('status', '!=', 'enviado')->map(fn ($u) => $u->user?->name)->filter()->implode(', ');
            $this->say('agente.informe_aun_no', ['n' => (string) $updates->where('status', 'enviado')->count(), 'total' => (string) $updates->count(),
                'faltan' => $missing !== '' ? ' '.$this->tr('agente.informe_faltan', ['nombres' => $missing]) : '']);
            $report = $sent()->where('week', '<', $week)->orderByDesc('week')->first();
            if ($report === null) {
                return $this->chat;
            }
        }
        $this->sayText($this->tr('agente.informe', ['semana' => WeeklyReports::date($report->week)])."\n\n".trim((string) $report->summary)."\n\n"
            .$this->tr('agente.informe_enlace', ['enlace' => WeeklyReports::reportUrl($team, $report->week)]));

        return $this->chat;
    }

    /** «mis acuerdos»: the Thursday agreements assigned to the partner that are not done. @return array<string, mixed> */
    private function myAgreements(): array
    {
        $open = WeeklyAgreement::query()->where('team_id', $this->update->team_id)->where('user_id', $this->update->user_id)
            ->where('status', '!=', 'hecho')->orderByRaw('due_on is null')->orderBy('due_on')->orderBy('id')->get();
        if ($open->isEmpty()) {
            $this->say('agente.acuerdos_ninguno');

            return $this->chat;
        }
        $this->sayText($this->tr('agente.acuerdos')."\n".$open->map(fn (WeeklyAgreement $a): string => '- '.$a->what
            .($a->due_on ? ' ('.$this->tr('agente.para', ['fecha' => WeeklyReports::date($a->due_on)]).')' : '')
            .' · '.__('informe.acuerdo.estado.'.$a->status, [], $this->lang))->implode("\n"));

        return $this->chat;
    }

    /**
     * Thursday: «acuerdo: qué, quién, para cuándo». What is missing is asked (who from a numbered list, the date or «sin
     * fecha»), then it is saved only with a «sí». Any partner may note one, as on the shared panel.
     *
     * @return array<string, mixed>
     */
    private function newAgreement(string $rest): array
    {
        $parts = array_values(array_filter(array_map('trim', preg_split('/\s*[,;·]\s*|\s+-\s+/u', $rest) ?: [])));
        if ($parts === []) {
            $this->say('agente.acuerdo_formato');

            return $this->chat;
        }
        $agreement = ['que' => mb_substr(array_shift($parts), 0, 500), 'quien' => null, 'fecha' => null];
        foreach ($parts as $part) {
            $date = self::findDate($part, $this->today(), $this->week())[0];
            $who = $this->member($part);
            if ($date !== null && $agreement['fecha'] === null) {
                $agreement['fecha'] = $date;
            } elseif ($who !== null && $agreement['quien'] === null) {
                $agreement['quien'] = $who;
            }
        }
        $this->chat['acuerdo'] = $agreement;

        return $this->nextAgreementQuestion();
    }

    /** @return array<string, mixed> */
    private function agreementStep(string $text, string $word): array
    {
        $a = (array) $this->chat['acuerdo'];
        if (in_array($word, ['cancelar', 'parar', 'no', 'dejalo'], true)) {
            unset($this->chat['acuerdo']);
            $this->say('agente.acuerdo_cancelado');

            return $this->chat;
        }
        if ($a['quien'] === null) {
            $members = array_keys(WeeklyReports::members($this->update->team_id));
            $who = ctype_digit($word) ? ($members[(int) $word - 1] ?? null) : $this->member($text);
            if ($who === null) {
                $this->say('agente.quien_no_entiendo');

                return $this->chat;
            }
            $this->chat['acuerdo']['quien'] = $who;
        } elseif ($a['fecha'] === null) {
            $date = in_array($word, ['sin fecha', 'no se', 'ninguna'], true) ? '' : self::findDate($text, $this->today(), $this->week())[0];
            if ($date === null) {
                $this->say('agente.fecha_no_entiendo');

                return $this->chat;
            }
            $this->chat['acuerdo']['fecha'] = $date;
        } elseif (in_array($word, ['si', 'vale', 'ok', 'apuntalo', 'adelante', 'de acuerdo'], true)) {
            WeeklyAgreement::query()->create(['team_id' => $this->update->team_id, 'week' => (string) $this->update->week, 'what' => $a['que'],
                'user_id' => $a['quien'], 'due_on' => $a['fecha'] ?: null, 'status' => 'pendiente']);
            unset($this->chat['acuerdo']);
            $this->say('agente.acuerdo_ok');

            return $this->chat;
        }

        return $this->nextAgreementQuestion();
    }

    /** @return array<string, mixed> */
    private function nextAgreementQuestion(): array
    {
        $a = (array) $this->chat['acuerdo'];
        $members = WeeklyReports::members($this->update->team_id);
        if ($a['quien'] === null) {
            $list = collect(array_values($members))->map(fn (string $name, int $n): string => ($n + 1).'. '.$name)->implode("\n");
            $this->say('agente.acuerdo_quien', ['que' => $a['que'], 'lista' => $list]);
        } elseif ($a['fecha'] === null) {
            $this->say('agente.acuerdo_fecha');
        } else {
            $this->say('agente.acuerdo_confirmar', ['que' => $a['que'], 'quien' => $members[(int) $a['quien']] ?? '—',
                'fecha' => $a['fecha'] !== '' ? $this->tr('agente.para', ['fecha' => WeeklyReports::date($a['fecha'])]) : $this->tr('agente.sin_fecha')]);
        }

        return $this->chat;
    }

    /** The company's person a text names: full name or first name, when only one matches. */
    private function member(string $text): ?int
    {
        $wanted = self::normal($text);
        $found = collect(WeeklyReports::members($this->update->team_id))
            ->filter(fn (string $name): bool => in_array($wanted, [self::normal($name), self::normal((string) Str::of($name)->before(' '))], true));

        return $found->count() === 1 ? (int) $found->keys()->first() : null;
    }

    // ── AI ───────────────────────────────────────────────────────────────────────────────────────────────────

    private function usesAi(): bool
    {
        return $this->settings->whatsapp_ai && empty($this->chat['sin_ia']);
    }

    /**
     * The free writing model of «Ajustes de IA», never a paid one, one attempt with a time limit. Only this partner's
     * answers go (no names). Anything off — error, quota, timeout, invalid or inventive JSON — is null: go on without.
     *
     * @param  array<string, string>  $raw
     * @return array<string, mixed>|null
     */
    private function askAi(array $raw): ?array
    {
        $today = $this->today();
        $user = 'Hoy es '.WeeklyReports::day($today, 'es').' ('.$today->toDateString().'). Idioma del socio: '.self::LANGUAGE_NAMES[$this->lang].".\n";
        foreach (self::STEPS as $n => $step) {
            $user .= "\n".$n.'. '.__('informe.paso.'.$step.'.titulo', [], 'es').":\n".(filled($raw[$step] ?? null) ? $raw[$step] : 'nada')."\n";
        }
        try {
            $reply = AiClient::forReading()->complete('writing', self::AI_SYSTEM, $user, paidFallback: false, timeout: self::AI_TIMEOUT);

            return self::validAi($reply['content'], $raw, $this->week());
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * What an English or Turkish partner confirmed, translated into Spanish for the common report by the same free model,
     * one attempt with the time limit. Null when anything is off (go on and save it as written).
     *
     * @param  array<string, mixed>  $content
     * @return array<string, mixed>|null
     */
    private function translate(array $content): ?array
    {
        $content = WeeklyUpdateForm::clean($content);
        try {
            $reply = AiClient::forReading()->complete('writing', self::AI_TRANSLATE, (string) json_encode($content, JSON_UNESCAPED_UNICODE), paidFallback: false, timeout: self::AI_TIMEOUT);

            return self::validTranslation($reply['content'], $content);
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * The translation takes only the texts: same sections, same number of points, the dates of the original. Anything
     * else (missing or extra points, empty texts, too long) and it is not used.
     *
     * @param  array<string, mixed>  $original  as WeeklyUpdate::content
     * @return array<string, mixed>|null
     */
    public static function validTranslation(string $reply, array $original): ?array
    {
        if (! preg_match('/\{.*\}/s', $reply, $m) || ! is_array($data = json_decode($m[0], true))) {
            return null;
        }
        $texts = ['pendientes' => ['texto'], 'previstos' => ['texto'], 'hecho' => ['texto'], 'en_curso' => ['texto'], 'bloqueos' => ['que', 'de_quien'], 'decisiones' => ['tema', 'propuesta']];
        $out = $original;
        foreach ($texts as $section => $keys) {
            $items = $data[$section] ?? [];
            if (! is_array($items) || count($items) !== count((array) ($original[$section] ?? []))) {
                return null;
            }
            foreach (array_values($items) as $i => $item) {
                foreach ($keys as $key) {
                    $was = $original[$section][$i][$key] ?? null;
                    $now = is_array($item) ? ($item[$key] ?? null) : null;
                    if (filled($was) && (! is_string($now) || trim($now) === '' || mb_strlen($now) > 1000)) {
                        return null;
                    }
                    if (filled($was)) {
                        $out[$section][$i][$key] = trim($now);
                    }
                }
            }
        }
        if (filled($original['datos'] ?? null)) {
            if (! is_string($data['datos'] ?? null) || trim($data['datos']) === '' || mb_strlen($data['datos']) > 3000) {
                return null;
            }
            $out['datos'] = trim($data['datos']);
        }

        return $out;
    }

    /**
     * The AI's JSON, accepted only when it has the expected shape, sensible lengths, real dates from this week on, no
     * more points than separate things the partner wrote (nothing added) and nothing left out (a section the partner
     * wrote in may not come back empty).
     *
     * @param  array<string, string>  $raw
     * @return array<string, mixed>|null
     */
    public static function validAi(string $reply, array $raw, CarbonInterface $week): ?array
    {
        if (! preg_match('/\{.*\}/s', $reply, $m) || ! is_array($data = json_decode($m[0], true))) {
            return null;
        }
        $fields = ['pendientes' => ['texto'], 'previstos' => ['texto'], 'en_curso' => ['texto', 'fecha'], 'bloqueos' => ['que', 'de_quien'], 'decisiones' => ['tema', 'propuesta']];
        foreach ($fields as $section => $keys) {
            $items = $data[$section] ?? [];
            $written = self::things($raw[$section] ?? '');
            if (! is_array($items) || ! array_is_list($items) || count($items) > $written || ($written > 0 && $items === [])) {
                return null;
            }
            foreach ($items as $item) {
                if (! is_array($item)) {
                    return null;
                }
                foreach ($keys as $key) {
                    $value = $item[$key] ?? null;
                    if ($value !== null && (! is_string($value) || mb_strlen($value) > 500)) {
                        return null;
                    }
                }
                if ($section === 'en_curso' && filled($item['fecha'] ?? null) && ! self::validDate((string) $item['fecha'], $week)) {
                    return null;
                }
            }
        }
        $datos = $data['datos'] ?? null;
        if (($datos !== null && ! is_string($datos)) || mb_strlen((string) $datos) > 3000 || filled($datos) !== (self::things($raw['datos'] ?? '') > 0)) {
            return null;
        }

        return WeeklyUpdateForm::clean(['hecho' => []] + array_intersect_key($data, $fields + ['datos' => true]));   // only the asked sections
    }

    // ── Without AI: simple rules ─────────────────────────────────────────────────────────────────────────────

    /**
     * The answers as lists by rules: one point per line, «;» or bullet; dates in Spanish; «propongo …» as the proposal.
     *
     * @param  array<string, string>  $raw
     * @return array<string, mixed>
     */
    public static function rules(array $raw, CarbonInterface $week, ?CarbonInterface $today = null): array
    {
        $today ??= CarbonImmutable::now(WeeklyReports::TZ);
        $cut = fn (string $s): string => mb_strimwidth(trim($s, " \t,.;:-"), 0, 500, '…');

        return WeeklyUpdateForm::clean([
            'pendientes' => array_map(fn ($p) => ['texto' => $cut($p)], self::pieces($raw['pendientes'] ?? '')),
            'previstos' => array_map(fn ($p) => ['texto' => $cut($p)], self::pieces($raw['previstos'] ?? '')),
            'en_curso' => array_map(function ($p) use ($cut, $today, $week) {
                [$date, $rest] = self::findDate($p, $today, $week);

                return ['texto' => $cut($rest !== '' ? $rest : $p), 'fecha' => $date];
            }, self::pieces($raw['en_curso'] ?? '')),
            'bloqueos' => array_map(fn ($p) => ['que' => $cut($p), 'de_quien' => null], self::pieces($raw['bloqueos'] ?? '')),
            'decisiones' => array_map(function ($p) use ($cut) {
                $parts = preg_split('/[\s,.;:]*(?<![\p{L}])(?:propongo|mi propuesta(?: es)?|propuesta|yo dir[ií]a|sugiero|i propose|my proposal(?: is)?|proposal|i suggest|i would say'
                    .'|[öo]nerim|[öo]neriyorum|[öo]neri|teklifim|teklif)(?![\p{L}])[\s:]*/iu', $p, 2) ?: [$p];

                return ['tema' => $cut($parts[0] !== '' ? $parts[0] : $p), 'propuesta' => isset($parts[1]) && trim($parts[1]) !== '' ? $cut($parts[1]) : null];
            }, self::pieces($raw['decisiones'] ?? '')),
            'datos' => self::pieces($raw['datos'] ?? '') === [] ? null : mb_substr(trim((string) $raw['datos']), 0, 3000),
        ]);
    }

    /** @return list<string> */
    public static function pieces(?string $text): array
    {
        $parts = array_map(fn (string $p): string => trim((string) preg_replace('/^\s*(?:[-*•·]|\d+[.)])\s*/u', '', $p)), preg_split('/\R|;|•/u', (string) $text) ?: []);

        return array_values(array_filter($parts, fn (string $p): bool => $p !== '' && ! self::isNothing(self::canon(self::normal($p)))));
    }

    /** How many separate things a text holds at most (lines, sentences, commas, «y» / «and» / «ve»): the AI may not return more. */
    public static function things(?string $text): int
    {
        if (self::pieces($text) === []) {
            return 0;
        }

        return count(array_filter(preg_split('/\R|[;.•,]|\s+(?:y|e|and|ve)\s+/u', (string) $text) ?: [], fn (string $p): bool => trim($p) !== ''));
    }

    /**
     * The first date in a text in Spanish, English or Turkish («12/12», «12 de diciembre», «December 12», «12 Aralık»,
     * «el viernes», «next Friday», «cumaya kadar», «el lunes que viene», «mañana» / «tomorrow» / «yarın», «fin de mes»
     * / «end of the month» / «ay sonu») and the text without it. Day before month in «12/01». Dates without a year that
     * would fall before this week are next year's.
     *
     * @return array{0: ?string, 1: string}
     */
    public static function findDate(string $text, CarbonInterface $today, CarbonInterface $week): array
    {
        $today = CarbonImmutable::parse($today)->startOfDay();
        $week = CarbonImmutable::parse($week)->startOfDay();
        $pre = '(?:[\s,]*(?:para|antes\s+del?|hasta(?:\s+el)?|como\s+muy\s+tarde|el|la|del?|by|on|for|until|before|due)\b)*\s*';
        $b = '(?<![\p{L}\d])';
        $e = '(?![\p{L}\d])';
        $tr = '\p{L}{0,6}';   // Turkish suffixes: «cumaya», «yarına», «Aralık'a»
        $months = implode('|', array_map(fn (string $m): string => preg_quote($m, '/'), array_keys(self::MONTHS)));
        $month = fn (string $name): int => self::MONTHS[mb_strtolower($name)] ?? self::MONTHS[Str::lower(Str::ascii($name))] ?? 0;
        $year = function (int $m, int $d, ?string $y) use ($today): ?CarbonImmutable {
            $yy = $y === null ? $today->year : (strlen($y) === 2 ? 2000 + (int) $y : (int) $y);

            return $m > 0 && checkdate($m, $d, $yy) ? CarbonImmutable::create($yy, $m, $d) : null;
        };
        $nextYear = fn (?CarbonImmutable $d, ?string $y): ?CarbonImmutable => $d !== null && $y === null && $d->lt($week) ? $d->addYear() : $d;
        // «salı» only with the Turkish ı: «sali» would also catch the Spanish «salida» («precio de salida»).
        $days = 'cumartesi|pazartesi|[çc]ar[şs]amba|per[şs]embe|salı|cuma|pazar|lunes|martes|mi[eé]rcoles|jueves|viernes|s[aá]bado|domingo'
            .'|monday|tuesday|wednesday|thursday|friday|saturday|sunday';
        $patterns = [
            "{$b}(\d{1,2})[\/\-.](\d{1,2})(?:[\/\-.](\d{2,4}))?{$e}" => fn (array $m) => $nextYear($year((int) $m[2], (int) $m[1], $m[3] ?? null), $m[3] ?? null),
            "{$b}(\d{1,2})(?:st|nd|rd|th|\.)?\s+(?:de\s+|of\s+)?({$months}){$tr}(?:,?\s+(?:de\s+)?(\d{4}))?{$e}" => fn (array $m) => $nextYear($year($month($m[2]), (int) $m[1], $m[3] ?? null), $m[3] ?? null),
            "{$b}({$months})\s+(\d{1,2})(?:st|nd|rd|th)?(?:,?\s+(\d{4}))?{$e}" => fn (array $m) => $nextYear($year($month($m[1]), (int) $m[2], $m[3] ?? null), $m[3] ?? null),
            "{$b}(?:pasado\s+ma[nñ]ana|day\s+after\s+tomorrow|yar[ıi]ndan\s+sonra|[öo]b[üu]r\s+g[üu]n{$tr}){$e}" => fn () => $today->addDays(2),
            "{$b}(?:ma[nñ]ana|tomorrow|yar[ıi]n{$tr}){$e}" => fn () => $today->addDay(),
            "{$b}(?:hoy|today|bug[üu]n{$tr}){$e}" => fn () => $today,
            "{$b}(?:fin(?:al)?\s+de(?:l)?\s+mes|end\s+of\s+(?:the\s+)?month|ay\s+sonu{$tr}){$e}" => fn () => $today->endOfMonth()->startOfDay(),
            "{$b}(pr[oó]ximo\s+|next\s+|gelecek\s+|haftaya\s+|[öo]n[üu]m[üu]zdeki\s+)?({$days}){$tr}(?:\s+kadar)?(\s+que\s+viene|\s+de\s+la\s+semana\s+que\s+viene|\s+next\s+week)?{$e}" => function (array $m) use ($today): CarbonImmutable {
                $target = self::DAYS[Str::lower(Str::ascii($m[2]))];
                $date = $today->addDays((($target - $today->dayOfWeekIso) + 7) % 7 ?: 7);
                if (filled($m[1] ?? null) || filled($m[3] ?? null)) {
                    $date = $today->startOfWeek(CarbonInterface::MONDAY)->addWeek()->addDays($target - 1);
                }

                return $date;
            },
        ];
        foreach ($patterns as $regex => $resolve) {
            if (preg_match('/'.$pre.'('.$regex.')/iu', $text, $m, PREG_OFFSET_CAPTURE)) {
                $groups = [];
                preg_match('/'.$regex.'/iu', $m[1][0], $groups);
                $date = $resolve(array_map(fn ($g) => $g === '' ? null : $g, $groups) + [3 => null]);
                if ($date !== null) {
                    $rest = trim(substr($text, 0, $m[0][1]).substr($text, $m[0][1] + strlen($m[0][0])), " \t,.;:-");

                    return [$date->toDateString(), (string) preg_replace('/\s{2,}/', ' ', $rest)];
                }
            }
        }

        return [null, $text];
    }

    private static function validDate(string $date, CarbonInterface $week): bool
    {
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return false;
        }
        $week = CarbonImmutable::parse($week)->toDateString();

        return $date >= $week && $date <= CarbonImmutable::parse($week)->addDays(400)->toDateString();
    }

    /** Lower case, no accents, no punctuation, single spaces: «Sí, es correcto.» → «si es correcto». */
    private static function normal(string $text): string
    {
        return trim((string) preg_replace(['/[.!?¡¿,;:"«»()]+/u', "/['’]/", '/\s+/'], [' ', '', ' '], Str::lower(Str::ascii($text))));
    }

    /**
     * English and Turkish words (ALIASES) → the Spanish word the conversation understands; «change 2» → «cambiar 2»;
     * a short «no lo has entendido bien» / «te has equivocado» / «that's wrong» / «yanlış anladın» → «atras».
     */
    private static function canon(string $normal): string
    {
        if (preg_match('/^(.+?)\s*([0-5])$/', $normal, $m) && in_array($m[1], ['cambiar', ...self::ALIASES['cambiar']], true)) {
            return 'cambiar '.$m[2];
        }
        foreach (self::ALIASES as $word => $aliases) {
            if (in_array($normal, $aliases, true)) {
                return $word;
            }
        }
        // Only when the message starts with it: «la caldera está mal» is an answer, not «go back».
        if (str_word_count($normal) <= 8 && preg_match('/^(?:(?:no|hayir)\s+)?(?:no (?:lo |me )?(?:has entendido|entiendes|entendiste)|te has equivocado|te equivocas|esta mal|no es eso|eso no es'
            .'|you got it wrong|thats wrong|thats not right|not what i said|you misunderstood|yanlis|anlamadin|beni anlamadin)\b/', $normal)) {
            return 'atras';
        }

        return $normal;
    }

    /**
     * «nada», or a short answer that starts with it: «Nada, está todo terminado», «Nothing this week», «Yok, hepsi bitti».
     * Not «no tengo…» / «no hay…»: «No tengo la nota simple» is a blocker.
     */
    private static function isNothing(string $normal): bool
    {
        return in_array($normal, ['', 'nada', 'no', 'ninguno', 'ninguna', 'nada nuevo', 'sin novedades', 'no hay', 'nada que destacar', 'ninguna decision', 'ningun bloqueo', 'no tengo', 'no hay nada', '-'], true)
            || (str_word_count($normal) <= 6 && preg_match('/^(?:nada|ninguno|ninguna|sin novedades|nothing|none|no news|yok|hicbir sey)\b/', $normal) === 1);
    }

    // ── Saving and sending ───────────────────────────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $content */
    private function store(array $content, string $status): void
    {
        $u = $this->update;
        $u->fill(['content' => WeeklyUpdateForm::clean($content), 'status' => $u->status === 'enviado' ? 'enviado' : $status, 'area' => $this->partner['area'] ?? $u->area]);
        if ($status === 'enviado') {
            $u->submitted_at = now();
        }
        $u->save();
    }

    /** @param array<string, string> $replace */
    private function say(string $key, array $replace = [], ?string $after = null): void
    {
        $this->sayText($this->tr($key, $replace).($after !== null ? ' '.$this->tr($after) : ''));
    }

    /** Through the shared log (Comunicaciones, origin informe-semanal), one key per incoming message and reply. Never throws. */
    private function sayText(string $body): void
    {
        if ($this->echo !== null) {
            $body = $this->tr('agente.voz.entendido', ['texto' => VoiceNotes::highlight($this->echo)])."\n\n".$body;
            $this->echo = null;
        }
        try {
            Communications::send($this->update->team_id, null, 'whatsapp', (string) $this->partner['whatsapp'], strtr($body, ['{' => '(', '}' => ')']),
                ['key' => 'informe-agente:'.$this->message->getKey().':'.(++$this->said), 'source' => WeeklyReports::SOURCE, 'related' => $this->update]);
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function formUrl(): string
    {
        return WeeklyReports::formUrl($this->update->team_id, $this->update->week);
    }

    private function firstName(): string
    {
        $name = (string) $this->update->user?->name;

        return trim((string) Str::of($name)->before(' ')) ?: $name;
    }

    private function week(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->update->week, WeeklyReports::TZ);
    }

    private function today(): CarbonImmutable
    {
        return CarbonImmutable::now(WeeklyReports::TZ)->startOfDay();
    }

    /** @param array<string, string> $replace */
    private static function t(string $key, array $replace = [], string $locale = 'es'): string
    {
        return (string) __('informe.'.$key, $replace, $locale);
    }

    /** @param array<string, string> $replace in the partner's language */
    private function tr(string $key, array $replace = []): string
    {
        return self::t($key, $replace, $this->lang);
    }
}
