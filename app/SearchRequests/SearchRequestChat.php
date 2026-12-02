<?php

declare(strict_types=1);

namespace App\SearchRequests;

use App\Ai\AiClient;
use App\Communications\Communications;
use App\Models\Communication;
use App\Models\User;
use App\Processes\Assistant\Text;
use App\WeeklyReport\WeeklySettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Liberu\Foundation\Organizations\Models\Team;
use RuntimeException;
use Throwable;

/**
 * The WhatsApp assistant that walks an external collaborator through a request (owner's flow, «tú», the collaborator's
 * language): the first WhatsApp is one short question («¿te interesa?», the details went by e-mail); YES → the request
 * and «¿tienes algo ahora?»; YES → links / photos (proposal «encaja»); NO → «¿podrías conseguir algo parecido en
 * máx. 3 semanas?»; YES → how long (proposal «puede buscar»); NO → thanks, closed for that collaborator. Every answer is
 * saved as a response of the request (SearchRequests::respond, so it shows in the request and the collaborator's
 * record) and the person in charge gets it by WhatsApp and e-mail. During the committed time (max. 3 weeks) a weekly
 * «¿novedades?»; whatever comes is added to the proposal. Free text is understood by the AI when configured (free
 * models then OpenCode, never paid), which also answers questions only from the request's data; anything it cannot
 * answer goes to the person in charge.
 *
 * State in recipients.chat: estado (interes|disponible|enlaces|conseguir|plazo|seguimiento|cerrada), preguntado,
 * hasta, semanal, nota, ultimo (last message handled).
 */
final class SearchRequestChat
{
    public const MAX_DAYS = 21;

    public const WEEK_DAYS = 7;

    public const AI_TIMEOUT = 20;

    /** States waiting for the collaborator: an incoming WhatsApp goes to the conversation. */
    public const WAITING = ['interes', 'disponible', 'enlaces', 'conseguir', 'plazo', 'seguimiento'];

    private const SI = ['si', 's', 'sip', 'vale', 'claro', 'ok', 'okay', 'oki', 'yes', 'y', 'yeah', 'yep', 'sure', 'evet', 'tamam', 'olur',
        'dale', 'venga', 'perfecto', 'por supuesto', 'de acuerdo', 'me interesa', 'interesa', 'adelante'];

    private const NO = ['no', 'n', 'nop', 'nope', 'nada', 'ninguno', 'ninguna', 'hayir', 'yok', 'no me interesa', 'no puedo', 'no tengo'];

    private const AI_SYSTEM = <<<'TXT'
        Eres el asistente de WhatsApp de CLARTO (inmobiliaria). Acompañas a un colaborador externo con una solicitud de inmueble que busca un cliente.
        Te paso la pregunta que le hicimos, lo que ha contestado y los datos de la solicitud. Devuelve SOLO JSON:
        {"intencion": "si|no|tiene|pregunta|otro", "dias": número o null, "respuesta": "…"}
        - "si" / "no": responde afirmativa o negativamente a la pregunta.
        - "tiene": ofrece un inmueble concreto o datos de uno.
        - "pregunta": pregunta algo sobre la solicitud. En "respuesta" contéstale en :idioma, tuteando, en 1-3 frases, SOLO con los datos de la solicitud. Si no están, "respuesta" vacía. Nunca inventes.
        - "dias": si da un plazo para conseguirlo, en días (2 semanas = 14); si no, null.
        TXT;

    private const LANGUAGES = ['es' => 'español', 'en' => 'inglés', 'tr' => 'turco'];

    /** @var array<string, mixed> */
    private array $chat;

    private readonly SearchRequest $request;

    private int $said = 0;

    private function __construct(private readonly SearchRequestRecipient $recipient, private readonly string $key, private readonly ?Communication $message = null)
    {
        $this->chat = (array) $recipient->chat;
        $this->request = $recipient->request;
    }

    /** Sent the first question (or a reminder of it): the next WhatsApp of this collaborator answers it. */
    public static function asked(SearchRequestRecipient $recipient): void
    {
        if (filled($recipient->collaborator?->whatsapp) && in_array($recipient->chat['estado'] ?? null, [null, 'interes'], true)) {
            $recipient->forceFill(['chat' => ['estado' => 'interes', 'preguntado' => now()->toIso8601String()] + (array) $recipient->chat])->save();
        }
    }

    /** The conversation a WhatsApp without a quote or reference answers: the one we asked last. */
    public static function waitingFor(Collection $recipients): ?SearchRequestRecipient
    {
        return $recipients->filter(fn (SearchRequestRecipient $r): bool => self::isWaiting($r))
            ->sortByDesc(fn (SearchRequestRecipient $r): string => (string) ($r->chat['preguntado'] ?? ''))->first();
    }

    public static function isWaiting(SearchRequestRecipient $recipient): bool
    {
        return in_array($recipient->chat['estado'] ?? null, self::WAITING, true);
    }

    /** Queued (webhook committed first); a retried job never answers twice (ultimo + one key per reply). */
    public static function handle(int $recipientId, int $communicationId): void
    {
        // ponytail: one message per job in arrival order; a job for an older message arriving later is skipped (it stays in Conversaciones).
        Cache::lock('solicitud-chat:'.$recipientId, 90)->block(30, function () use ($recipientId, $communicationId): void {
            $recipient = SearchRequestRecipient::query()->with('request', 'collaborator')->find($recipientId);
            $message = Communication::query()->find($communicationId);
            if ($recipient === null || $message === null || (int) ($recipient->chat['ultimo'] ?? 0) >= $communicationId || ! self::isWaiting($recipient)) {
                return;
            }
            $chat = (new self($recipient, 'solicitud-chat:'.$communicationId, $message))->reply();
            $recipient->forceFill(['chat' => ['ultimo' => $communicationId] + $chat])->save();
        });
    }

    /**
     * Scheduled with the deadlines: the weekly «¿novedades?» while the collaborator's committed time lasts; when it
     * ends, their part is closed and the person in charge told. It pauses (owner's rule) while:
     * - the team paused it by hand («Pausar seguimiento»);
     * - a property they delivered is being studied (proposal «encaja» new / under study / selected): resumes if discarded;
     * - they keep sending information or documents (any answer, by any channel, in the last week): the question and
     *   the closing wait a week from the last one.
     * The deal closed (request covered, closed or expired) ends every conversation.
     */
    public static function followUps(): int
    {
        $sent = 0;
        $recipients = SearchRequestRecipient::query()->with('request', 'collaborator')->whereNotNull('chat')->where('chat', 'like', '%seguimiento%')->get();
        foreach ($recipients->filter(fn (SearchRequestRecipient $r): bool => ($r->chat['estado'] ?? null) === 'seguimiento') as $recipient) {
            $chat = (array) $recipient->chat;
            if (! $recipient->request->acceptsAnswers() || ! $recipient->collaborator?->isEnabled() || $recipient->status === 'retirada') {
                $recipient->forceFill(['chat' => ['estado' => 'cerrada'] + $chat])->save();

                continue;
            }
            if (self::pause($recipient) !== null) {
                continue;
            }
            $lastNews = $recipient->responses()->max('created_at');
            if ($lastNews !== null && Carbon::parse($lastNews)->gt(now()->subDays(self::WEEK_DAYS))) {
                continue;   // information is coming in: no question, no closing this week
            }
            $self = new self($recipient, 'solicitud-chat:'.$recipient->getKey().':'.now()->toDateString());
            if (filled($chat['hasta'] ?? null) && now()->gt(Carbon::parse($chat['hasta']))) {
                $self->say('vencido');
                $self->tellOwner('vencido', ['plazo' => (string) ($chat['plazo'] ?? '')]);
                $recipient->forceFill(['chat' => ['estado' => 'cerrada'] + $chat])->save();
                $sent++;
            } elseif (now()->gte(Carbon::parse($chat['semanal'] ?? $chat['preguntado'] ?? now())->addDays(self::WEEK_DAYS))) {
                $self->say('semanal', ['titulo' => $recipient->request->title]);
                $recipient->forceFill(['chat' => ['semanal' => now()->toIso8601String(), 'preguntado' => now()->toIso8601String()] + $chat])->save();
                $sent++;
            }
        }

        return $sent;
    }

    /**
     * Why the weekly follow-up is on hold: «manual» (the team paused it), «entregado» (a property they delivered is
     * being studied), or null.
     */
    public static function pause(SearchRequestRecipient $recipient): ?string
    {
        return match (true) {
            ! empty($recipient->chat['pausado']) => 'manual',
            $recipient->responses()->where('kind', 'encaja')->whereIn('status', ['nueva', 'en_estudio', 'seleccionada'])->exists() => 'entregado',
            default => null,
        };
    }

    /** The team pauses or resumes the weekly follow-up of one collaborator (the conversation still answers them). */
    public static function setPaused(SearchRequestRecipient $recipient, bool $paused, ?\Illuminate\Contracts\Auth\Authenticatable $user): void
    {
        $chat = (array) $recipient->chat;
        $recipient->forceFill(['chat' => ['pausado' => $paused] + ($paused ? [] : ['semanal' => now()->toIso8601String()]) + $chat])->save();
        $recipient->request->log('asistente', ['colaborador' => $recipient->collaborator?->name,
            'aviso' => __('solicitudes.chat.'.($paused ? 'pausado_por' : 'reanudado_por'))], $user?->getAuthIdentifier());
    }

    /**
     * Answered from the panel, the private link or by e-mail while the assistant was asking: the conversation follows
     * (no more «¿te interesa?» to someone who already proposed something or said no).
     */
    public static function answeredElsewhere(SearchRequestRecipient $recipient, SearchRequestResponse $response): void
    {
        $chat = (array) $recipient->chat;
        if (! self::isWaiting($recipient) || $response->channel === 'whatsapp' || ! in_array($response->kind, SearchRequestResponse::KINDS, true) || $response->kind === 'aclaraciones') {
            return;
        }
        $recipient->forceFill(['chat' => match ($response->kind) {
            'no_puede' => ['estado' => 'cerrada'],
            default => ['estado' => 'seguimiento', 'semanal' => now()->toIso8601String(), 'preguntado' => now()->toIso8601String()]
                + (($chat['estado'] ?? null) === 'seguimiento' ? [] : ['hasta' => now()->addDays(self::MAX_DAYS)->toIso8601String()]),
        } + $chat])->save();
    }

    /** What the staff see in «Seguimiento por colaborador». */
    public static function label(SearchRequestRecipient $recipient): string
    {
        $state = $recipient->chat['estado'] ?? null;
        if ($state === null) {
            return '—';
        }
        $pause = self::isWaiting($recipient) ? self::pause($recipient) : null;

        return $pause !== null ? __('solicitudes.chat.estado.pausa_'.$pause)
            : __('solicitudes.chat.estado.'.$state).($state === 'seguimiento' && filled($recipient->chat['hasta'] ?? null)
                ? ' · '.__('solicitudes.chat.hasta', ['fecha' => Carbon::parse($recipient->chat['hasta'])->timezone('Europe/Madrid')->format('d/m/Y')]) : '');
    }

    /** @return array<string, mixed> the new state */
    private function reply(): array
    {
        $text = trim(mb_substr((string) $this->message?->body, 0, 2000));
        $state = (string) $this->chat['estado'];
        if (! $this->request->acceptsAnswers()) {
            $this->say('cerrada');

            return ['estado' => 'cerrada'] + $this->chat;
        }
        $links = self::links($text);
        $intent = $links !== [] ? 'tiene' : self::yesNo($text);
        $days = self::days($text);
        $ai = null;
        if ($intent === null && $days !== null && in_array($state, ['conseguir', 'plazo'], true)) {
            $intent = 'si';
        }
        if ($intent === null) {
            $ai = $this->askAi($text, $state);
            $intent = $ai['intencion'] ?? null;
            $days ??= $ai['dias'] ?? null;
        }
        if ($intent === null && str_contains($text, '?')) {
            $intent = 'pregunta';
        }
        if ($intent === 'pregunta') {
            return $this->question($text, (string) ($ai['respuesta'] ?? ''));
        }

        return match ($state) {
            'interes' => match ($intent) {
                'si' => $this->ask('disponible', [$this->t('detalles')."\n\n".SearchRequestMessages::summary($this->request, $this->locale()), $this->t('disponible')]),
                'no' => $this->close(SearchRequest::label('respuesta', 'no_puede'), 'gracias_no'),
                'tiene' => $this->proposal('encaja', $text, $links),
                default => $this->unclear($text, 'interes_otra_vez'),
            },
            'disponible' => match ($intent) {
                'si' => $this->ask('enlaces', [$this->t('pide_enlaces')], ['nota' => $text]),
                'no' => $this->ask('conseguir', [$this->t('conseguir')]),
                'tiene' => $this->proposal('encaja', $text, $links),
                default => $this->unclear($text, 'disponible'),
            },
            'enlaces' => $intent === 'no' && $links === [] ? $this->ask('conseguir', [$this->t('conseguir')]) : $this->proposal('encaja', $text, $links),
            'conseguir' => match (true) {
                $intent === 'no' => $this->close(SearchRequest::label('respuesta', 'no_puede'), 'gracias_no'),
                $days !== null => $this->promise($days, $text),
                $intent === 'si' => $this->ask('plazo', [$this->t('plazo')]),
                $intent === 'tiene' => $this->proposal('encaja', $text, $links),
                default => $this->unclear($text, 'conseguir'),
            },
            'plazo' => match (true) {
                $days !== null => $this->promise($days, $text),
                $intent === 'no' => $this->close(SearchRequest::label('respuesta', 'no_puede'), 'gracias_no'),
                default => $this->ask('plazo', [$this->t('no_entiendo').' '.$this->t('plazo')]),
            },
            default => $intent === 'no' && $links === [] && mb_strlen($text) < 40
                ? $this->ask('seguimiento', [$this->t('sin_novedades')], keepAsked: true)
                : $this->news($text, $links),
        };
    }

    /**
     * @param  list<string>  $messages
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function ask(string $state, array $messages, array $extra = [], bool $keepAsked = false): array
    {
        foreach ($messages as $m) {
            $this->sayText($m);
        }

        return ['estado' => $state] + ($keepAsked ? [] : ['preguntado' => now()->toIso8601String()]) + $extra + $this->chat;
    }

    /**
     * A property that fits (links, photos, what they tell): proposal «encaja» with what was said before.
     *
     * @param  list<string>  $links
     * @return array<string, mixed>
     */
    private function proposal(string $kind, string $text, array $links): array
    {
        $description = trim(((string) ($this->chat['nota'] ?? ''))."\n".$text);
        if (! $this->save(['kind' => $kind, 'description' => $description, 'links' => $links])) {
            return $this->closedNow();
        }
        $this->tellOwner('encaja', [], $this->quote($description, $links));
        $this->say('guardado');

        return $this->following(self::MAX_DAYS, null);
    }

    /** «I can get something similar in N days»: proposal «puede buscar», capped at 3 weeks, followed weekly until then. */
    private function promise(int $days, string $text): array
    {
        $capped = $days > self::MAX_DAYS;
        $days = max(1, min($days, self::MAX_DAYS));
        $until = now()->addDays($days);
        $span = $this->span($days);
        if (! $this->save(['kind' => 'puede_buscar', 'description' => $text, 'estimated_time' => $span.' ('.$until->format('d/m/Y').')'])) {
            return $this->closedNow();
        }
        $this->tellOwner('puede', ['plazo' => $span, 'fecha' => $until->format('d/m/Y')], $this->quote($text, []));
        $this->sayText(($capped ? $this->t('tope').' ' : '').$this->t('apuntado', ['plazo' => $span, 'fecha' => $until->format('d/m/Y')]));

        return $this->following($days, $span);
    }

    /** Something new during the follow-up: added to their proposal (a new version), the person in charge told. */
    private function news(string $text, array $links): array
    {
        $parent = $this->recipient->responses()->whereIn('kind', SearchRequestResponse::PROPOSALS)->latest('id')->value('id');
        if (! $this->save(['parent_id' => $parent, 'kind' => $links !== [] ? 'encaja' : null, 'description' => $text, 'links' => $links])) {
            return $this->closedNow();
        }
        $this->tellOwner('novedad', [], $this->quote($text, $links));
        $this->say('guardado_novedad');

        return ['estado' => 'seguimiento'] + $this->chat;
    }

    /** @return array<string, mixed> */
    private function close(string $description, string $say): array
    {
        if ($this->save(['kind' => 'no_puede', 'description' => $description])) {
            $this->tellOwner('no');
        }
        $this->say($say);

        return ['estado' => 'cerrada'] + $this->chat;
    }

    /** @return array<string, mixed> */
    private function following(int $days, ?string $span): array
    {
        unset($this->chat['nota']);

        return ['estado' => 'seguimiento', 'preguntado' => now()->toIso8601String(), 'semanal' => now()->toIso8601String(),
            'hasta' => now()->addDays($days)->toIso8601String(), 'plazo' => $span ?? $this->span($days)] + $this->chat;
    }

    /** A question: answered by the AI from the request's data, else passed to the person in charge. Same step after. */
    private function question(string $text, string $answer): array
    {
        if ($answer !== '') {
            $this->sayText(Str::limit($answer, 700));
        } else {
            $this->tellOwner('pregunta', ['texto' => Str::limit($text, 500)]);
            $this->say('pregunta_pasada');
        }

        return $this->chat;
    }

    /**
     * Not understood: what they wrote is kept as an answer to classify (never lost) and the person in charge told;
     * the question is asked again.
     */
    private function unclear(string $text, string $again): array
    {
        if (mb_strlen($text) >= 15 && $this->save(['description' => $text])) {
            $this->tellOwner('otro', [], $this->quote($text, []));
            $this->sayText($this->t('guardado_otro').' '.$this->t($again));
        } else {
            $this->sayText($this->t('no_entiendo').' '.$this->t($again));
        }

        return $this->chat;
    }

    private function closedNow(): array
    {
        $this->say('cerrada');

        return ['estado' => 'cerrada'] + $this->chat;
    }

    /** @param array<string, mixed> $data */
    private function save(array $data): bool
    {
        try {
            SearchRequests::respond($this->recipient, $data, null, 'whatsapp', $this->message);

            return true;
        } catch (RuntimeException) {
            return false;
        }
    }

    // ── AI ───────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array{intencion?: string, dias?: ?int, respuesta?: string}|null */
    private function askAi(string $text, string $state): ?array
    {
        $ai = AiClient::forReading();
        if ($text === '' || $ai->missingConfiguration() !== null) {
            return null;
        }
        $asked = $this->t(match ($state) {
            'interes' => 'interes_otra_vez', 'enlaces' => 'pide_enlaces', 'seguimiento' => 'semanal_corta', default => $state,
        });
        $prompt = "Pregunta que le hicimos: {$asked}\n\nSu respuesta: ".Text::mask($text)."\n\nSolicitud:\n".SearchRequestMessages::summary($this->request, 'es');
        try {
            $reply = $ai->complete('writing', str_replace(':idioma', self::LANGUAGES[$this->locale()], self::AI_SYSTEM), $prompt, paidFallback: false, timeout: self::AI_TIMEOUT);
        } catch (Throwable $e) {
            report($e);

            return null;
        }
        $json = json_decode(preg_match('/\{.*\}/s', (string) $reply['content'], $m) === 1 ? $m[0] : '', true);
        if (! is_array($json) || ! in_array($json['intencion'] ?? null, ['si', 'no', 'tiene', 'pregunta', 'otro'], true)) {
            return null;
        }

        return ['intencion' => $json['intencion'], 'dias' => is_numeric($json['dias'] ?? null) && $json['dias'] > 0 ? (int) $json['dias'] : null,
            'respuesta' => trim(str_replace(['**', '__'], '', (string) ($json['respuesta'] ?? '')))];
    }

    // ── Understanding without AI ─────────────────────────────────────────────────────────────────────────────

    /** «sí», «vale, tengo uno», «no, de momento nada» → si / no; anything else null. */
    public static function yesNo(string $text): ?string
    {
        $t = trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', Str::lower(Str::ascii($text))));
        foreach ([[self::NO, 'no'], [self::SI, 'si']] as [$words, $intent]) {
            foreach ($words as $w) {
                if ($t === $w || str_starts_with($t, $w.' ')) {
                    // «no se» / «no sé»: not an answer
                    return $intent === 'no' && preg_match('/^no (se|lo se|estoy seguro)\b/', $t) ? null : $intent;
                }
            }
        }

        return null;
    }

    /** «10 días», «dos semanas», «un mes», «2 weeks», «3 hafta» → days. */
    public static function days(string $text): ?int
    {
        $t = Str::lower(Str::ascii($text));
        $numbers = ['un' => 1, 'una' => 1, 'uno' => 1, 'one' => 1, 'a' => 1, 'bir' => 1, 'dos' => 2, 'two' => 2, 'iki' => 2, 'tres' => 3, 'three' => 3, 'uc' => 3,
            'cuatro' => 4, 'four' => 4, 'dort' => 4, 'cinco' => 5, 'five' => 5, 'bes' => 5, 'diez' => 10, 'ten' => 10, 'quince' => 15, 'fifteen' => 15];
        if (! preg_match('/\b(\d{1,3}|'.implode('|', array_keys($numbers)).')\s*(dias?|days?|gun|semanas?|weeks?|hafta|mes(?:es)?|months?|ay)\b/', $t, $m)) {
            return null;
        }
        $n = ctype_digit($m[1]) ? (int) $m[1] : $numbers[$m[1]];

        return $n * match (true) {
            (bool) preg_match('/^(semana|week|hafta)/', $m[2]) => 7,
            (bool) preg_match('/^(mes|month|ay)/', $m[2]) => 30,
            default => 1,
        };
    }

    /** @return list<string> */
    public static function links(string $text): array
    {
        preg_match_all('#https?://[^\s<>"]+#i', $text, $m);

        return array_values(array_unique(array_map(fn (string $l): string => rtrim($l, '.,;)'), $m[0])));
    }

    // ── Messages ─────────────────────────────────────────────────────────────────────────────────────────────

    /** The person in charge (owner of the request, else the company's): WhatsApp when they have one in the weekly report's partners, and e-mail. */
    /** @param array<string, string> $replace */
    private function tellOwner(string $what, array $replace = [], string $detail = ''): void
    {
        $owner = $this->owner();
        $email = $owner?->email ?: config('solicitudes.responsable');
        $locale = in_array($owner?->locale, ['es', 'en', 'tr'], true) ? $owner->locale : 'es';
        $what = __('solicitudes.chat.que.'.$what, $replace, $locale).($detail !== '' ? "\n".$detail : '');
        $body = __('solicitudes.chat.aviso', ['colaborador' => (string) $this->recipient->collaborator?->name, 'referencia' => $this->request->reference,
            'titulo' => $this->request->title, 'que' => $what, 'url' => SearchRequests::staffUrl($this->request)], $locale);
        $whatsapp = $owner === null ? null : (WeeklySettings::forTeam($this->request->team_id)->partner((int) $owner->getKey())['whatsapp'] ?? null);
        if (filled($whatsapp)) {
            rescue(fn () => Communications::send($this->request->team_id, null, 'whatsapp', (string) $whatsapp, strtr($body, ['{' => '(', '}' => ')']),
                ['key' => $this->key.':responsable:'.(++$this->said), 'source' => 'solicitudes', 'related' => $this->request]), report: true);
        }
        if (filled($email)) {
            rescue(fn () => Mail::raw($body, fn ($m) => $m->to($email)->subject('['.$this->request->reference.'] '
                .__('solicitudes.chat.aviso_asunto', ['colaborador' => (string) $this->recipient->collaborator?->name], $locale))), report: true);
        }
        $this->request->log('asistente', ['colaborador' => $this->recipient->collaborator?->name, 'aviso' => Str::limit(strtok($what, "\n") ?: $what, 200)], null);
    }

    /** @param array<string, string> $replace */
    private function say(string $key, array $replace = []): void
    {
        $this->sayText($this->t($key, $replace));
    }

    /** To the collaborator, through the shared log (Comunicaciones), one key per reply. Never throws. */
    private function sayText(string $body): void
    {
        $to = (string) $this->recipient->collaborator?->whatsapp;
        if ($to === '') {
            return;
        }
        rescue(fn () => Communications::send($this->request->team_id, null, 'whatsapp', $to, strtr($body, ['{' => '(', '}' => ')']),
            ['key' => $this->key.':'.(++$this->said), 'source' => 'solicitudes', 'related' => $this->recipient]), report: true);
    }

    /** @param array<string, string> $replace */
    private function t(string $key, array $replace = []): string
    {
        $owner = $this->owner()?->name;

        return (string) __('solicitudes.chat.'.$key, $replace + [
            'nombre' => (string) $this->recipient->collaborator?->firstName(), 'referencia' => $this->request->reference,
            'responsable' => trim((string) Str::of((string) $owner)->before(' ')) ?: (string) config('solicitudes.signature', 'Equipo CLARTO'),
        ], $this->locale());
    }

    private function owner(): ?User
    {
        return User::query()->find($this->request->owner_id ?? Team::query()->whereKey($this->request->team_id)->value('user_id'));
    }

    private function locale(): string
    {
        return $this->recipient->collaborator ? SearchRequests::locale($this->recipient->collaborator) : 'es';
    }

    private function span(int $days): string
    {
        return $days % 7 === 0 ? trans_choice('solicitudes.chat.semanas', intdiv($days, 7), [], $this->locale()) : trans_choice('solicitudes.chat.dias', $days, [], $this->locale());
    }

    /** @param list<string> $links */
    private function quote(string $text, array $links): string
    {
        return '«'.Str::limit(trim($text), 600).'»'.($links !== [] ? "\n".implode("\n", $links) : '');
    }
}
