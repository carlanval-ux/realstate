<?php

declare(strict_types=1);

namespace App\WeeklyReport;

use App\Ai\AiClient;
use App\Ai\AiUnavailable;
use App\Communications\Communications;
use App\Filament\Pages\WeeklyReportPage;
use App\Filament\Pages\WeeklyUpdateForm;
use App\Models\AiSetting;
use App\Models\ImprovementRequest;
use App\Models\User;
use App\Modules\ClartoModules;
use App\Valuations\BrandPdf;
use App\Valuations\ReportChrome;
use App\WhatsApp\Phone;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Liberu\Foundation\Organizations\Models\Team;
use RuntimeException;
use Throwable;

/**
 * «Informe semanal de socios» (docs/clarto/informe-semanal.md):
 *
 * - Monday: remind() e-mails and WhatsApps every partner a direct link to their form of the week (runScheduled(),
 *   from the scheduler, at the day and time of the settings, once a week).
 * - The partner fills WeeklyUpdateForm (draft, preview, send).
 * - Tuesday: on the shared panel (any partner; no fixed coordinator needed) whoever prepares it sees who sent,
 *   reminds the rest, asks for clarifications, generates draft() and sends
 *   the report (sendReport(): e-mail with the report, WhatsApp notice).
 * - Thursday: the meeting's agreements (WeeklyAgreement) show up by themselves in next week's draft().
 *
 * Messages go through App\Communications\Communications (logged, one send per idempotency key); WhatsApp through
 * the company line (WAHA) and only while the «WhatsApp» module is on. Texts in Spanish (lang/es/informe.php).
 */
final class WeeklyReports
{
    public const TZ = 'Europe/Madrid';

    public const SOURCE = 'informe-semanal';

    private const TRANSLATE = <<<'TXT'
        You translate the internal weekly report of the partners of a Spanish real-estate company from Spanish into %s.
        You receive JSON {"summary": "...", "body": "..."}. Answer ONLY with that JSON, same two keys, each text translated.
        Keep every line break and every line's marker exactly as it is: lines starting with "## ", "- " or "1. ", and lines
        in capital letters stay in capital letters. Keep people's and companies' names, addresses, amounts, dates and
        references unchanged. Keep every token in double square brackets, such as [[P1]] (a person) or [[D2]] (a contact
        detail), exactly as it is. Do not add, remove or summarise anything.
        TXT;

    /** Seconds the report's AI may take (generation or translation): one attempt, the page is waiting. */
    public const AI_TIMEOUT = 60;

    /** A person's label in what the AI reads and writes: «Socio A» (a partner who sent), «Persona B» (anyone else). */
    private const LABEL = '/(?<!\pL)(?i:socio|persona)\s+[A-Z]{1,2}(?!\pL)/u';

    private const REPORT_AI = <<<'TXT'
        Eres el redactor del informe semanal interno de los socios de una inmobiliaria. Recibes las novedades que ha enviado cada socio esta semana. Cada socio aparece con una etiqueta («Socio A», «Socio B»…) y su área; las demás personas, como «Persona A», «Persona B»… Devuelve SOLO un objeto JSON, sin texto alrededor, con esta forma:
        {"pendientes":[{"socio":"Socio A","texto":"…"}],"dependencias":[{"socio":"Socio A","texto":"…","de_quien":"… o null"}],"plan":[{"socio":"Socio A","texto":"…"}],"desarrollo":[{"socio":"Socio A","puntos":["…"]}]}
        Reglas:
        - «pendientes»: lo que sigue abierto de cada socio: lo que quedó de la semana anterior sin terminar, lo que tiene en curso (con su fecha prevista si la hay) y sus acuerdos del jueves sin hacer.
        - «dependencias»: los bloqueos y necesidades: qué hace falta y, en «de_quien», de quién depende (tal como lo dice el socio o su etiqueta); null si no lo dice.
        - «plan»: lo que cada socio va a hacer esta semana (sus trabajos previstos).
        - «desarrollo»: un elemento por cada socio que ha enviado, en el mismo orden, con frases claras que expliquen cada punto de sus novedades: lo que dijo, sus aclaraciones respondidas y cómo van sus acuerdos del jueves.
        - En «socio» va la etiqueta del socio. Para nombrar a alguien en un texto usa su etiqueta tal cual, sin artículo («Socio B lo revisa»). Nunca escribas nombres de personas que no estén en el texto. Los datos de contacto aparecen como [[D1]], [[D2]]…: si hacen falta, cópialos tal cual.
        - Escribe en castellano, con frases breves. No añadas nada que no esté en las novedades: ni tareas, ni fechas, ni personas, ni cifras. Copia las cifras y las fechas tal como aparecen.
        - Si un apartado no tiene nada, devuelve una lista vacía.
        TXT;

    /** Monday (date) of the week that contains $at, Madrid time. */
    public static function week(CarbonInterface|string|null $at = null): CarbonImmutable
    {
        $at = $at === null ? CarbonImmutable::now(self::TZ) : CarbonImmutable::parse($at, self::TZ)->setTimezone(self::TZ);

        return $at->startOfWeek(CarbonInterface::MONDAY)->startOfDay();
    }

    /** The day (reminder day of that week) and hour updates are due, Madrid time. */
    public static function deadline(WeeklySettings $s, CarbonInterface $week): CarbonImmutable
    {
        [$h, $m] = array_map('intval', explode(':', $s->deadline_time ?: '14:00') + [1 => 0]);

        return self::week($week)->addDays(max(1, min(7, (int) $s->reminder_day)) - 1)->setTime($h, $m);
    }

    public static function date(CarbonInterface|string $d): string
    {
        return CarbonImmutable::parse($d)->format('d/m/Y');
    }

    /** «lunes 7 de diciembre» / «Monday 7 December» / «7 Aralık Pazartesi»; the current language by default. */
    public static function day(CarbonInterface $d, ?string $locale = null): string
    {
        $locale ??= app()->getLocale();

        return $d->locale($locale)->translatedFormat(['es' => 'l j \d\e F', 'tr' => 'j F l'][$locale] ?? 'l j F');
    }

    // ── Who ──────────────────────────────────────────────────────────────────────────────────────────────────

    /** Super administrators and the company's administrators: settings, and coordination. */
    public static function canConfigure(?User $user, int|string|null $teamId): bool
    {
        return $user !== null && $teamId !== null
            && ((method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin()) || ImprovementRequest::isTeamAdmin($user, $teamId));
    }

    /** The shared panel (who sent, reminders, clarifications, report, agreements): every partner, the coordinator if any, administrators. */
    public static function canCoordinate(?User $user, int|string|null $teamId): bool
    {
        return $user !== null && $teamId !== null
            && (self::isPartner($user, $teamId) || WeeklySettings::forTeam($teamId)->coordinator_id === (int) $user->getKey() || self::canConfigure($user, $teamId));
    }

    public static function isPartner(?User $user, int|string|null $teamId): bool
    {
        return $user !== null && WeeklySettings::forTeam($teamId)->partner((int) $user->getKey()) !== null;
    }

    /**
     * The company's partner whose WhatsApp is $phone (any format), or null.
     *
     * @return array{user_id: int, area: ?string, whatsapp: ?string}|null
     */
    public static function partnerByPhone(int|string|null $teamId, ?string $phone): ?array
    {
        $phone = Phone::e164($phone);
        if ($teamId === null || $phone === null) {
            return null;
        }

        return collect(WeeklySettings::forTeam($teamId)->partnerList())->first(fn (array $p): bool => Phone::e164($p['whatsapp']) === $phone);
    }

    /**
     * A WhatsApp from a partner is internal: it is not a client's message, so it never waits in the resolution queue
     * (and never reaches GoHighLevel). It is kept on the partner's update of the week, where the shared panel shows it.
     *
     * @param  array{user_id: int, area: ?string, whatsapp: ?string}  $partner
     * @return array<string, mixed> attributes of the received Communication
     */
    public static function inboundAttributes(int|string $teamId, array $partner): array
    {
        $update = WeeklyUpdate::query()->firstOrCreate(['team_id' => $teamId, 'week' => self::week()->toDateString(), 'user_id' => $partner['user_id']], ['area' => $partner['area']]);

        return ['source' => self::SOURCE, 'party_id' => null, 'status' => 'recibido', 'candidates' => null,
            'related_type' => $update->getMorphClass(), 'related_id' => (string) $update->getKey()];
    }

    /** @return array<int, string> the company's people (id => name), for the settings and the agreements */
    public static function members(int|string|null $teamId): array
    {
        $team = $teamId === null ? null : Team::query()->find($teamId);

        return $team === null ? [] : collect($team->allUsers())->sortBy('name')->mapWithKeys(fn ($u) => [(int) $u->getKey() => (string) $u->name])->all();
    }

    public static function formUrl(int|string $teamId, CarbonInterface|string $week): string
    {
        return rescue(fn () => WeeklyUpdateForm::getUrl(['semana' => self::week($week)->toDateString()], panel: 'admin', tenant: Team::query()->find($teamId)), url('/admin'), report: false);
    }

    public static function reportUrl(int|string $teamId, CarbonInterface|string $week, string $view = 'informe'): string
    {
        return rescue(fn () => WeeklyReportPage::getUrl(['semana' => self::week($week)->toDateString(), 'vista' => $view], panel: 'admin', tenant: Team::query()->find($teamId)), url('/admin'), report: false);
    }

    // ── Monday: reminders ────────────────────────────────────────────────────────────────────────────────────

    /** Every partner has a row for the week (pendiente until they start), so «who has not sent» is a query. */
    public static function ensureRows(int|string $teamId, CarbonInterface|string $week): void
    {
        $week = self::week($week);
        foreach (WeeklySettings::forTeam($teamId)->partnerList() as $p) {
            $u = WeeklyUpdate::query()->firstOrCreate(['team_id' => $teamId, 'week' => $week->toDateString(), 'user_id' => $p['user_id']], ['area' => $p['area']]);
            if ($u->status !== 'enviado' && $u->area !== $p['area']) {
                $u->update(['area' => $p['area']]);
            }
        }
    }

    /**
     * Reminds the partners who have not sent their update yet (all of them, or $userIds), by e-mail and WhatsApp.
     * The automatic one goes once per partner and week; a manual one ($by) is a new message each time.
     *
     * @param  list<int>|null  $userIds
     * @return array<int, array<string, string>> user id => channel => result
     */
    public static function remind(int|string $teamId, CarbonInterface|string $week, ?array $userIds = null, ?User $by = null): array
    {
        $s = WeeklySettings::forTeam($teamId);
        $week = self::week($week);
        self::ensureRows($teamId, $week);
        $deadline = self::deadline($s, $week);
        $results = [];
        foreach ($s->partnerList() as $p) {
            $update = WeeklyUpdate::query()->where(['team_id' => $teamId, 'week' => $week->toDateString(), 'user_id' => $p['user_id']])->first();
            $user = User::query()->find($p['user_id']);
            if ($user === null || $update === null || $update->status === 'enviado' || ($userIds !== null && ! in_array($p['user_id'], $userIds, true))) {
                continue;
            }
            $lang = $s->language($p['user_id']);
            $args = ['nombre' => self::firstName($user), 'area' => $p['area'] ?? '—', 'semana' => self::date($week),
                'dia' => self::day($deadline, $lang), 'hora' => $deadline->format('H:i'), 'enlace' => self::formUrl($teamId, $week)];
            $key = "informe:{$teamId}:{$week->toDateString()}:{$p['user_id']}:recordatorio".($by ? ':'.Str::uuid() : '');
            $results[$p['user_id']] = self::notify($teamId, $p, $user,
                self::t('mensaje.recordatorio.asunto', $args, $lang), self::t('mensaje.recordatorio.correo', $args, $lang),
                self::t($s->usesAgent($p['user_id']) ? 'mensaje.recordatorio.whatsapp_agente' : 'mensaje.recordatorio.whatsapp', $args, $lang), $key, $update, $by);
            $update->update(['reminded_at' => now()]);
        }

        return $results;
    }

    /**
     * From the scheduler (every five minutes): the companies whose reminder day and time have come and that were
     * not reminded this week yet. Off until the owner switches «Recordatorio automático» on.
     *
     * @return list<int> team ids reminded
     */
    public static function runScheduled(?CarbonInterface $now = null): array
    {
        $now = CarbonImmutable::parse($now ?? now())->setTimezone(self::TZ);
        $week = self::week($now);
        $done = [];
        foreach (WeeklySettings::query()->where('enabled', true)->get() as $s) {
            [$h, $m] = array_map('intval', explode(':', $s->reminder_time ?: '09:00') + [1 => 0]);
            $due = $week->addDays(max(1, min(7, $s->reminder_day)) - 1)->setTime($h, $m);
            if ($now->lt($due) || ! $now->isSameDay($due) || $s->last_reminder_week?->toDateString() === $week->toDateString() || $s->partnerList() === []) {
                continue;
            }
            $s->forceFill(['last_reminder_week' => $week->toDateString()])->save();   // first: a failing partner never makes it resend to the rest
            rescue(fn () => self::remind($s->team_id, $week), report: true);
            $done[] = (int) $s->team_id;
        }

        return $done;
    }

    // ── Tuesday: coordination ────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, string> channel => result */
    public static function askClarification(WeeklyUpdate $update, string $point, string $question, User $by): array
    {
        $question = trim($question);
        throw_if($question === '', new RuntimeException(self::t('aclaracion.vacia')));
        $label = $update->points()[$point] ?? self::t('aclaracion.general');
        $update->update(['clarifications' => array_merge((array) $update->clarifications, [[
            'point' => $label, 'question' => $question, 'asked_by' => (int) $by->getKey(), 'asked_at' => now()->toIso8601String(), 'answer' => null, 'answered_at' => null,
        ]])]);
        $p = WeeklySettings::forTeam($update->team_id)->partner((int) $update->user_id) ?? ['user_id' => (int) $update->user_id, 'area' => $update->area, 'whatsapp' => null];
        $user = User::query()->findOrFail($update->user_id);
        $args = ['nombre' => self::firstName($user), 'quien' => $by->name, 'punto' => $label, 'pregunta' => $question, 'enlace' => self::formUrl($update->team_id, $update->week)];
        $s = WeeklySettings::forTeam($update->team_id);
        $lang = $s->language((int) $update->user_id);

        return self::notify($update->team_id, $p, $user, self::t('mensaje.aclaracion.asunto', $args, $lang), self::t('mensaje.aclaracion.correo', $args, $lang),
            self::t($s->usesAgent((int) $update->user_id) ? 'mensaje.aclaracion.whatsapp_agente' : 'mensaje.aclaracion.whatsapp', $args, $lang),
            'informe:aclaracion:'.Str::uuid(), $update, $by);
    }

    /**
     * What the partner had open before this week: the «en curso» of their last update sent before it and the Thursday
     * agreements assigned to them that are not done. Step 0 («Pendientes de la semana anterior») is checked against it.
     *
     * @return list<string>
     */
    public static function previousPending(int|string $teamId, int $userId, CarbonInterface|string $week): array
    {
        $week = self::week($week)->toDateString();
        $last = WeeklyUpdate::query()->where(['team_id' => $teamId, 'user_id' => $userId, 'status' => 'enviado'])->where('week', '<', $week)->orderByDesc('week')->first();
        $tasks = array_map(fn ($i) => trim((string) ($i['texto'] ?? '')), (array) ($last?->content['en_curso'] ?? []));
        $agreements = WeeklyAgreement::query()->where(['team_id' => $teamId, 'user_id' => $userId])->where('week', '<', $week)
            ->where('status', '!=', 'hecho')->orderBy('week')->pluck('what')->map(fn ($w) => trim((string) $w))->all();

        return array_values(array_unique(array_filter([...$tasks, ...$agreements])));
    }

    /** @return Collection<int, WeeklyAgreement> last week's agreements and older ones not done yet */
    public static function agreementsToFollow(int|string $teamId, CarbonInterface|string $week): Collection
    {
        $previous = self::week($week)->subWeek()->toDateString();

        return WeeklyAgreement::query()->with('user:id,name')->where('team_id', $teamId)
            ->where(fn ($q) => $q->where('week', $previous)->orWhere(fn ($q) => $q->where('week', '<', $previous)->where('status', '!=', 'hecho')))
            ->orderBy('week')->orderBy('id')->get();
    }

    /**
     * The consolidated report built by rules from the partners' updates, in two parts the coordinator edits:
     * summary = (a) bullets: what is pending, dependencies and blocks (what, from whom) and what is going to be done,
     * by partner; body = (b) development: each partner's points and answered clarifications, who has not sent, the
     * decisions for Thursday and the follow-up of last week's agreements. aiDraft() writes the same two parts with AI.
     *
     * @return array{summary: string, body: string}
     */
    public static function draft(int|string $teamId, CarbonInterface|string $week): array
    {
        $r = self::reportData($teamId, $week);
        $items = fn (string ...$sections): array => $r['sent']->flatMap(fn (WeeklyUpdate $u) => collect($sections)
            ->flatMap(fn (string $s) => WeeklyUpdate::items((array) $u->content, $s, 'es'))->map(fn (string $line) => '- '.self::who($u).': '.$line))->values()->all();
        $open = $r['agreements']->where('status', '!=', 'hecho')->map(fn (WeeklyAgreement $a) => '- '.self::t('texto.acuerdo', ['acuerdo' => self::agreementLine($a)]))->values()->all();
        $summary = self::bullets($r, ['pendientes' => [...$items('pendientes', 'en_curso'), ...$open], 'dependencias' => $items('bloqueos'), 'plan' => $items('previstos')]);

        $body = [];
        foreach ($r['sent'] as $u) {
            $body[] = '';
            $body[] = '## '.self::who($u);
            $body[] = WeeklyUpdate::text((array) $u->content, withEmpty: false, locale: 'es') ?: '- '.self::t('texto.nada');
            foreach ((array) $u->clarifications as $c) {
                if (filled($c['answer'] ?? null)) {
                    $body[] = '- '.self::t('texto.aclaracion', ['punto' => $c['point'] ?? '', 'respuesta' => $c['answer']]);
                }
            }
        }

        return ['summary' => $summary, 'body' => trim(implode("\n", [...$body, ...self::tail($r)]))];
    }

    /**
     * The same two parts written by the AI of «Ajustes de IA» (the writing model, never the paid fallback, one attempt
     * of AI_TIMEOUT seconds), from the sent updates without names, e-mails or phone numbers. Its answer is used only
     * when validAiReport() accepts it (nothing invented); otherwise, or with no AI, draft() and why.
     *
     * @return array{summary: string, body: string, ia: bool, motivo: ?string} motivo: sin_ia | nadie | fallo | invalida
     */
    public static function aiDraft(int|string $teamId, CarbonInterface|string $week): array
    {
        $rules = fn (string $why): array => self::draft($teamId, $week) + ['ia' => false, 'motivo' => $why];
        if (! self::aiAvailable()) {
            return $rules('sin_ia');
        }
        $r = self::reportData($teamId, $week);
        if ($r['sent']->isEmpty()) {
            return $rules('nadie');
        }
        [$source, $labels, $sent, $kept] = self::aiSource($teamId, $r);
        try {
            $reply = AiClient::forReading()->complete('writing', self::REPORT_AI, $source, paidFallback: false, timeout: self::AI_TIMEOUT)['content'];
        } catch (AiUnavailable) {
            return $rules('fallo');   // quota, timeout, no answer: the rules
        } catch (Throwable $e) {
            report($e);

            return $rules('fallo');
        }
        $data = self::validAiReport($reply, $source, array_keys($labels), array_keys($sent));
        if ($data === null) {
            return $rules('invalida');
        }
        $name = fn (string $text): string => strtr((string) preg_replace_callback(self::LABEL, fn (array $m): string => $labels[self::label($m[0])] ?? $m[0], $text), $kept);
        $who = fn (array $item): string => '- '.self::who($sent[$item['socio']]).': ';
        $summary = self::bullets($r, [
            'pendientes' => array_map(fn (array $i) => $who($i).$name($i['texto']), $data['pendientes']),
            'dependencias' => array_map(fn (array $i) => $who($i).$name($i['texto']).(filled($i['de_quien']) ? ' → '.self::t('texto.de_quien', ['quien' => $name($i['de_quien'])]) : ''), $data['dependencias']),
            'plan' => array_map(fn (array $i) => $who($i).$name($i['texto']), $data['plan']),
        ]);
        $body = [];
        foreach ($data['desarrollo'] as $d) {
            $body[] = '';
            $body[] = '## '.self::who($sent[$d['socio']]);
            foreach ($d['puntos'] as $point) {
                $body[] = '- '.$name($point);
            }
        }

        return ['summary' => $summary, 'body' => trim(implode("\n", [...$body, ...self::tail($r)])), 'ia' => true, 'motivo' => null];
    }

    /** The report's AI and the PDF translation: the writing model of «Ajustes de IA» with its key (no switch of its own). */
    public static function aiAvailable(): bool
    {
        $s = AiSetting::query()->first() ?? AiSetting::defaults();

        return filled($s->apiKey()) && filled($s->writing_model);
    }

    /**
     * What the AI reads: each sent update, its answered clarifications and its Thursday agreements, with the partners
     * as «Socio A»… and everybody else in the company as «Persona A»…, e-mails and phone numbers as «[[D1]]»… (mask()).
     *
     * @param  array{updates: \Illuminate\Support\Collection<int, WeeklyUpdate>, sent: \Illuminate\Support\Collection<int, WeeklyUpdate>, missing: \Illuminate\Support\Collection<int, string>, agreements: Collection<int, WeeklyAgreement>}  $r
     * @return array{0: string, 1: array<string, string>, 2: array<string, WeeklyUpdate>, 3: array<string, string>} the text, label => name, sent label => update, token => e-mail or phone
     */
    private static function aiSource(int|string $teamId, array $r): array
    {
        $labels = [];
        $sent = [];
        $byUser = [];
        foreach ($r['sent']->values() as $i => $u) {
            $label = 'Socio '.self::letters($i);
            $sent[$label] = $u;
            $labels[$label] = (string) ($u->user?->name ?? '');
            $byUser[(int) $u->user_id] = $label;
        }
        foreach (array_values(array_diff_key(self::members($teamId), $byUser)) as $i => $name) {
            $labels['Persona '.self::letters($i)] = $name;
        }

        $out = [self::t('texto.titulo', ['semana' => self::date($r['week'])]), self::t('borrador.enviaron', ['n' => $r['sent']->count(), 'total' => $r['updates']->count()])];
        foreach ($sent as $label => $u) {
            $out[] = '';
            $out[] = '### '.$label.' · '.self::t('campo.area').': '.($u->area ?: self::t('texto.sin_area'));
            $out[] = WeeklyUpdate::text((array) $u->content, withEmpty: false, locale: 'es');
            $answers = collect((array) $u->clarifications)->filter(fn ($c) => filled($c['answer'] ?? null));
            if ($answers->isNotEmpty()) {
                $out[] = self::t('texto.aclaraciones').':';
                $answers->each(function ($c) use (&$out): void {
                    $out[] = '- '.self::t('texto.aclaracion', ['punto' => $c['point'] ?? '', 'respuesta' => $c['answer']]);
                });
            }
            $mine = $r['agreements']->where('user_id', $u->user_id);
            if ($mine->isNotEmpty()) {
                $out[] = self::t('texto.sus_acuerdos').':';
                $mine->each(function (WeeklyAgreement $a) use (&$out): void {
                    $out[] = '- '.self::agreementLine($a, withWho: false);
                });
            }
        }

        $kept = [];
        $source = self::mask(implode("\n", $out), $labels, $kept);

        return [$source, $labels, $sent, $kept];
    }

    /**
     * $text without personal data for the AI: each person's full name (any case) and first name (capitalised, when only
     * one person has it) becomes their label (label => name); e-mails and phone numbers become «[[Dn]]», kept in $kept
     * (token => original) to put them back in what the AI returns.
     *
     * @param  array<string, string>  $labels
     * @param  array<string, string>  $kept
     */
    private static function mask(string $text, array $labels, array &$kept = []): string
    {
        $text = (string) preg_replace_callback('/[\w.+-]+@[\w-]+(?:\.[\w-]+)+|(?<![\w.,])\+?\d(?:[ -]?\d){8,}(?![\w.,])/u', function (array $m) use (&$kept): string {
            $token = array_search($m[0], $kept, true) ?: '[[D'.(count($kept) + 1).']]';
            $kept[$token] = $m[0];

            return $token;
        }, $text);
        $full = collect($labels)->map(fn (string $n): string => trim($n))->filter(fn (string $n): bool => mb_strlen($n) >= 3);
        $first = $full->map(fn (string $n): string => (string) Str::before($n, ' '))->filter(fn (string $f): bool => mb_strlen($f) >= 3);
        $first = $first->reject(fn (string $f): bool => $first->filter(fn (string $g): bool => mb_strtolower($g) === mb_strtolower($f))->count() > 1 || $full->contains($f));
        $patterns = [...$full->map(fn (string $n, string $l): array => [$n, 'iu', $l])->values(), ...$first->map(fn (string $f, string $l): array => [$f, 'u', $l])->values()];
        usort($patterns, fn (array $a, array $b): int => mb_strlen($b[0]) <=> mb_strlen($a[0]));   // «Ana Ficticia» before «Ana»
        foreach ($patterns as [$name, $flags, $label]) {
            $text = (string) preg_replace('/(?<!\pL)'.preg_quote($name, '/').'(?!\pL)/'.$flags, $label, $text);
        }

        return $text;
    }

    /**
     * The AI's report, accepted only with the expected shape, every partner who sent developed once, sensible lengths,
     * no unknown person, and no figure or date that is not in what it was given (nothing invented). Labels come back
     * as written in $labels.
     *
     * @param  list<string>  $labels  every label the AI was given
     * @param  list<string>  $sent  the labels of the partners who sent
     * @return array{pendientes: list<array{socio: string, texto: string}>, dependencias: list<array{socio: string, texto: string, de_quien: ?string}>, plan: list<array{socio: string, texto: string}>, desarrollo: list<array{socio: string, puntos: list<string>}>}|null
     */
    public static function validAiReport(string $reply, string $source, array $labels, array $sent): ?array
    {
        if (! preg_match('/\{.*\}/s', $reply, $m) || ! is_array($data = json_decode($m[0], true))) {
            return null;
        }
        $text = fn ($v, int $max): bool => is_string($v) && trim($v) !== '' && mb_strlen($v) <= $max;
        $out = [];
        $written = [];
        foreach (['pendientes', 'dependencias', 'plan'] as $key) {
            $list = $data[$key] ?? [];
            if (! is_array($list) || ! array_is_list($list) || count($list) > 80) {
                return null;
            }
            $out[$key] = [];
            foreach ($list as $item) {
                $who = is_array($item) && is_string($item['socio'] ?? null) ? self::label($item['socio']) : '';
                $from = $item['de_quien'] ?? null;
                if (! in_array($who, $sent, true) || ! $text($item['texto'] ?? null, 600) || ($key === 'dependencias' && $from !== null && ! $text($from, 200))) {
                    return null;
                }
                $out[$key][] = ['socio' => $who, 'texto' => trim($item['texto'])] + ($key === 'dependencias' ? ['de_quien' => $from === null ? null : trim($from)] : []);
                $written[] = $item['texto'].' '.$from;
            }
        }
        $developed = [];
        foreach (is_array($data['desarrollo'] ?? null) && array_is_list($data['desarrollo']) ? $data['desarrollo'] : [] as $d) {
            $who = is_array($d) && is_string($d['socio'] ?? null) ? self::label($d['socio']) : '';
            $points = is_array($d['puntos'] ?? null) && array_is_list($d['puntos']) ? $d['puntos'] : [];
            if (! in_array($who, $sent, true) || isset($developed[$who]) || $points === [] || count($points) > 40
                || collect($points)->contains(fn ($p) => ! $text($p, 800))) {
                return null;
            }
            $developed[$who] = array_map('trim', $points);
            $written = [...$written, ...$points];
        }
        if (count($developed) !== count($sent)) {   // each one is a partner who sent, once: so all of them
            return null;
        }
        $out['desarrollo'] = array_map(fn (string $who): array => ['socio' => $who, 'puntos' => $developed[$who]], $sent);
        $all = implode("\n", $written);
        preg_match_all(self::LABEL, $all, $mentioned);
        if (array_diff(array_map(self::label(...), $mentioned[0]), $labels) !== [] || mb_strlen($all) > 3 * mb_strlen($source) + 1000
            || array_diff(self::numbers($all), self::numbers($source, joined: true)) !== []) {
            return null;
        }

        return $out;
    }

    /** @return list<string> the runs of digits in $text (no leading zeros); joined: «289.000» also as «289000» */
    private static function numbers(string $text, bool $joined = false): array
    {
        preg_match_all('/\d+/', $text, $m);
        $numbers = $m[0];
        if ($joined && preg_match_all('/\d{1,3}(?:[.,]\d{3})+/', $text, $j)) {
            $numbers = [...$numbers, ...array_map(fn (string $n): string => (string) preg_replace('/\D/', '', $n), $j[0])];
        }

        return array_values(array_unique(array_map(fn (string $n): string => ltrim($n, '0') ?: '0', $numbers)));
    }

    /** «socio a» → «Socio A». */
    private static function label(string $label): string
    {
        return preg_match('/^\s*(socio|persona)\s+([a-z]{1,2})\s*$/iu', $label, $m) ? ucfirst(mb_strtolower($m[1])).' '.strtoupper($m[2]) : trim($label);
    }

    /** 0 → A, 25 → Z, 26 → AA… */
    private static function letters(int $i): string
    {
        return ($i >= 26 ? chr(65 + intdiv($i, 26) - 1) : '').chr(65 + $i % 26);
    }

    /**
     * @return array{updates: \Illuminate\Support\Collection<int, WeeklyUpdate>, sent: \Illuminate\Support\Collection<int, WeeklyUpdate>, missing: \Illuminate\Support\Collection<int, string>, agreements: Collection<int, WeeklyAgreement>}
     */
    private static function reportData(int|string $teamId, CarbonInterface|string $week): array
    {
        $week = self::week($week);
        self::ensureRows($teamId, $week);
        $updates = WeeklyUpdate::query()->with('user:id,name')->where('team_id', $teamId)->where('week', $week->toDateString())->orderBy('area')->orderBy('id')->get();

        return ['week' => $week, 'updates' => $updates, 'sent' => $updates->where('status', 'enviado')->values(),
            'missing' => $updates->where('status', '!=', 'enviado')->map(fn ($u) => $u->user?->name)->filter()->values(),
            'agreements' => self::agreementsToFollow($teamId, $week)];
    }

    private static function who(WeeklyUpdate $u): string
    {
        return ($u->area ?: self::t('texto.sin_area')).' — '.($u->user?->name ?? '');
    }

    private static function agreementLine(WeeklyAgreement $a, bool $withWho = true): string
    {
        return $a->what.($withWho ? ' — '.($a->user?->name ?? '—') : '').($a->due_on ? ' — '.self::t('texto.para', ['fecha' => self::date($a->due_on)]) : '').' — '.self::t('acuerdo.estado.'.$a->status);
    }

    /**
     * (a): who sent and last week's agreements, then pending, dependencies and plan, «nada» where empty.
     *
     * @param  array{updates: \Illuminate\Support\Collection<int, WeeklyUpdate>, missing: \Illuminate\Support\Collection<int, string>, agreements: Collection<int, WeeklyAgreement>, sent: \Illuminate\Support\Collection<int, WeeklyUpdate>}  $r
     * @param  array<string, list<string>>  $sections  pendientes, dependencias, plan
     */
    private static function bullets(array $r, array $sections): string
    {
        $out = [self::t('borrador.enviaron', ['n' => $r['sent']->count(), 'total' => $r['updates']->count()]).($r['missing']->isNotEmpty() ? ' '.self::t('borrador.faltan', ['nombres' => $r['missing']->implode(', ')]) : ''),
            self::t('borrador.acuerdos', ['hechos' => $r['agreements']->where('status', 'hecho')->count(), 'total' => $r['agreements']->count()])];
        foreach ($sections as $key => $lines) {
            $out[] = '';
            $out[] = '## '.self::t('borrador.'.$key);
            $out = [...$out, ...($lines === [] ? ['- '.self::t('texto.nada')] : $lines)];
        }

        return implode("\n", $out);
    }

    /**
     * The end of (b), the same with or without AI: who has not sent, the decisions for Thursday, the agreements' follow-up.
     *
     * @param  array{sent: \Illuminate\Support\Collection<int, WeeklyUpdate>, missing: \Illuminate\Support\Collection<int, string>, agreements: Collection<int, WeeklyAgreement>}  $r
     * @return list<string>
     */
    private static function tail(array $r): array
    {
        [$sent, $missing, $agreements] = [$r['sent'], $r['missing'], $r['agreements']];
        $body = [];
        foreach ($missing as $name) {
            $body[] = '';
            $body[] = '## '.self::t('texto.sin_enviar', ['nombre' => $name]);
        }

        $body[] = '';
        $body[] = mb_strtoupper(self::t('texto.decisiones'));
        $n = 0;
        foreach ($sent as $u) {
            foreach ((array) ($u->content['decisiones'] ?? []) as $d) {
                if (filled($d['tema'] ?? null)) {
                    $body[] = ++$n.'. '.trim((string) $d['tema']).' ('.($u->area ?: $u->user?->name).')'.(filled($d['propuesta'] ?? null) ? ' — '.self::t('texto.propuesta', ['propuesta' => $d['propuesta']]) : '');
                }
            }
        }
        if ($n === 0) {
            $body[] = '- '.self::t('texto.nada');
        }

        $body[] = '';
        $body[] = mb_strtoupper(self::t('texto.seguimiento'));
        foreach ($agreements as $a) {
            $body[] = '- '.self::agreementLine($a);
        }
        if ($agreements->isEmpty()) {
            $body[] = '- '.self::t('texto.sin_acuerdos');
        }

        return $body;
    }

    /**
     * The report as a CLARTO PDF in $lang (es|en|tr): saved or sent, or an unsaved automatic draft (a new WeeklyReport).
     * The report is written in Spanish: in English or Turkish its text is the AI translation, said on the first page,
     * or the Spanish original, also said, when there is no AI or the translation fails. Headings, dates and notices are
     * in $lang. Two parts: (a) the summary in bullets and (b) the development (the body).
     */
    public static function pdf(WeeklyReport $report, string $lang = 'es'): string
    {
        $lang = isset(WeeklySettings::LANGUAGES[$lang]) ? $lang : 'es';
        $t = fn (string $key, array $replace = []): string => self::t('pdf.'.$key, $replace, $lang);
        $texts = ['summary' => trim((string) $report->summary), 'body' => trim((string) $report->body)];
        $note = null;
        if ($lang !== 'es' && ! self::canTranslate()) {
            $note = $t('sin_ia');
        } elseif ($lang !== 'es') {
            $translated = self::translateReport($texts, $lang, $report->team_id);
            $note = $t($translated === null ? 'sin_traducir' : 'traducido');
            $texts = $translated ?? $texts;
        }
        $status = $report->sent_at ? $t('enviado', ['fecha' => $report->sent_at->timezone(self::TZ)->format('d/m/Y H:i')]) : $t($report->exists ? 'guardado' : 'automatico');
        $week = self::date($report->week);
        // The brand fonts have no ğ, ş or İ: a report with them is set in Helvetica throughout, not a line here and there.
        $plain = (bool) preg_match('/[ğĞşŞİ]/u', implode(' ', [...$texts, $note, $status, $t('titulo'), $t('resumen'), $t('desarrollo'), $t('interno'), $t('pagina')]));
        $f = $plain ? ['title' => 'bold', 'heading' => 'bold', 'text' => 'regular'] : ['title' => 'display', 'heading' => 'heading', 'text' => 'text'];

        $pdf = new BrandPdf();
        [$left, $width, $bottom] = [48.0, 499.0, 770.0];
        $y = 0.0;
        $page = function () use ($pdf, $t, $f, $week, &$y): void {
            $n = $pdf->addPage();
            ReportChrome::header($pdf, $t('eyebrow'), $t('detalle', ['semana' => $week]));
            $pdf->rect(0, 806, BrandPdf::W, 36, ReportChrome::SAND);
            $pdf->rect(0, 806, BrandPdf::W, 2, ReportChrome::ORANGE);
            $pdf->text(48, 826, $t('interno'), $f['text'], 7.8, ReportChrome::SECONDARY);
            $pdf->textRight(547, 826, $t('pagina', ['n' => $n]), $f['text'], 7.8, ReportChrome::SECONDARY);
            $y = 84.0;
        };
        $write = function (string $text, string $font, float $size, string $hex, float $gap = 0) use ($pdf, $page, &$y, $left, $width, $bottom): void {
            $y += $gap;
            foreach ($pdf->wrap($text, $font, $size, $width) as $line) {
                if ($y + $size * 1.4 > $bottom) {
                    $page();
                }
                $y += $size * 1.4;
                $pdf->text($left, $y - $size * 0.28, $line, $font, $size, $hex);
            }
        };
        $heading = function (string $title) use ($pdf, $page, $write, $f, &$y, $left, $bottom): void {
            if ($y + 60 > $bottom) {
                $page();
            }
            $write($title, $f['title'], 13.5, ReportChrome::GREEN, 14);
            $pdf->roundRect($left, $y + 3, 30, 3, 1.5, ReportChrome::ORANGE);
            $y += 10;
        };

        $page();
        $write($t('titulo'), $f['title'], 20, ReportChrome::GREEN);
        $write($status, $f['text'], 10, ReportChrome::SECONDARY, 4);
        if ($note !== null) {
            $write($note, $f['heading'], 9.5, ReportChrome::ORANGE_TEXT, 6);
        }
        $lines = function (string $text) use ($write, $heading, $f, &$y): void {
            foreach (preg_split('/\R/u', $text !== '' ? $text : '—') ?: [] as $line) {
                $line = trim($line);
                if ($line === '') {
                    $y += 4;
                } elseif (str_starts_with($line, '## ')) {
                    $write(substr($line, 3), $f['heading'], 11, ReportChrome::DARK, 6);
                } elseif (preg_match('/\p{L}/u', $line) && $line === mb_strtoupper($line) && mb_strlen($line) < 90) {
                    $heading($line);
                } else {
                    $write($line, $f['text'], 9.8, ReportChrome::NAVY, 1);
                }
            }
        };
        $heading($t('resumen'));
        $lines($texts['summary']);
        $heading($t('desarrollo'));
        $lines($texts['body']);

        return $pdf->output($t('titulo').' · '.$week, $t('eyebrow'));
    }

    /** The PDF is translated by the report's AI (aiAvailable()): it does not depend on the WhatsApp agent's AI switch. */
    public static function canTranslate(): bool
    {
        return self::aiAvailable();
    }

    /**
     * The report's texts translated by the writing model (one attempt, never the paid one, as the report's AI):
     * null when the AI is not set up, fails or answers something unusable. The company's people go as «[[P1]]»… and
     * e-mails and phones as «[[D1]]»… (mask()), put back afterwards; a translation that loses one is not used. A good
     * translation is kept two weeks, so downloading again does not ask again while the texts stay the same.
     *
     * @param  array{summary: string, body: string}  $texts
     * @return array{summary: string, body: string}|null
     */
    public static function translateReport(array $texts, string $lang, int|string|null $teamId = null): ?array
    {
        $cacheKey = 'clarto.informe-pdf.'.$lang.'.'.sha1((string) json_encode($texts));
        if (is_array($cached = Cache::get($cacheKey))) {
            return $cached;
        }
        $people = [];
        foreach (array_values($teamId === null ? [] : self::members($teamId)) as $i => $name) {
            $people['[[P'.($i + 1).']]'] = $name;
        }
        $kept = [];
        $masked = [];
        foreach ($texts as $key => $text) {
            $masked[$key] = self::mask($text, $people, $kept);   // a loop, not array_map(fn): $kept is filled by reference
        }
        $tokens = $people + $kept;
        try {
            $reply = AiClient::forReading()->complete('writing', sprintf(self::TRANSLATE, ['en' => 'English', 'tr' => 'Turkish'][$lang]),
                (string) json_encode($masked, JSON_UNESCAPED_UNICODE), paidFallback: false, timeout: self::AI_TIMEOUT)['content'];
        } catch (AiUnavailable) {
            return null;   // no key or model: nothing to report
        } catch (Throwable $e) {
            report($e);

            return null;
        }
        if (! preg_match('/\{.*\}/s', $reply, $m) || ! is_array($data = json_decode($m[0], true))) {
            return null;
        }
        $out = [];
        foreach ($masked as $key => $was) {
            $now = is_string($data[$key] ?? null) ? trim($data[$key]) : '';
            preg_match_all('/\[\[[PD]\d+\]\]/', $was, $before);
            preg_match_all('/\[\[[PD]\d+\]\]/', $now, $after);
            if (($was !== '' && $now === '') || mb_strlen($now) > 3 * mb_strlen($was) + 200 || array_diff($before[0], $after[0]) !== [] || array_diff($after[0], array_keys($tokens)) !== []) {
                return null;
            }
            $out[$key] = strtr($now, $tokens);
        }
        Cache::put($cacheKey, $out, now()->addWeeks(2));

        return $out;
    }

    /**
     * E-mails the report to every partner (and the coordinator, if not a partner) with a WhatsApp notice.
     *
     * @return array<int, array<string, string>>
     */
    public static function sendReport(WeeklyReport $report, User $by): array
    {
        throw_if(blank($report->summary) || blank($report->body), new RuntimeException(self::t('informe.vacio')));
        $s = WeeklySettings::forTeam($report->team_id);
        $people = $s->partnerList();
        if ($s->coordinator_id && ! isset($people[$s->coordinator_id])) {
            $people[$s->coordinator_id] = ['user_id' => $s->coordinator_id, 'area' => null, 'whatsapp' => null];
        }
        $results = [];
        $round = Str::uuid();   // a new send (e.g. after a correction) is a new message; a double click is not
        foreach ($people as $p) {
            $user = User::query()->find($p['user_id']);
            if ($user === null) {
                continue;
            }
            $lang = $s->language($p['user_id']);   // the report itself stays in Spanish; the e-mail and notice around it are theirs
            $args = ['nombre' => self::firstName($user), 'semana' => self::date($report->week), 'informe' => $report->fullText(), 'enlace' => self::reportUrl($report->team_id, $report->week)];
            $results[$p['user_id']] = self::notify($report->team_id, $p, $user, self::t('mensaje.informe.asunto', $args, $lang), self::t('mensaje.informe.correo', $args, $lang),
                self::t('mensaje.informe.whatsapp', $args, $lang), "informe:{$report->getKey()}:{$round}:{$p['user_id']}", $report, $by);
        }
        $report->update(['status' => 'enviado', 'sent_at' => now()]);

        return $results;
    }

    // ── Sending ──────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * E-mail and WhatsApp at the same time. Never throws: each channel's result is returned (and logged in
     * Comunicaciones) so one channel failing does not stop the other.
     *
     * @param  array{user_id: int, area: ?string, whatsapp: ?string}  $partner
     * @return array<string, string> channel => «enviado» or why not
     */
    public static function notify(int|string $teamId, array $partner, User $user, string $subject, string $mail, string $whatsapp, string $key, ?Model $related, ?User $by): array
    {
        $o = ['source' => self::SOURCE, 'related' => $related, 'user_id' => $by?->getKey()];
        $send = function (string $channel, ?string $to, string $body, array $extra) use ($teamId, $o, $key): string {
            if (blank($to)) {
                return self::t('envio.sin_'.$channel);
            }
            try {
                $c = Communications::send($teamId, null, $channel, (string) $to, $body, $o + $extra + ['key' => $key.':'.$channel]);

                return $c->status === 'error' ? self::t('envio.error', ['e' => $c->error]) : 'enviado';
            } catch (Throwable $e) {
                return self::t('envio.error', ['e' => $e->getMessage()]);
            }
        };

        return [
            'email' => $send('email', $user->email, $mail, ['subject' => $subject]),
            'whatsapp' => ClartoModules::enabled(ClartoModules::WHATSAPP) ? $send('whatsapp', $partner['whatsapp'] ?? null, $whatsapp, []) : self::t('envio.whatsapp_apagado'),
        ];
    }

    /** «Correo enviado · WhatsApp: no está configurado» for a notification. @param array<int|string, array<string, string>> $results */
    public static function describe(array $results): string
    {
        $lines = [];
        foreach ($results as $userId => $r) {
            $name = is_int($userId) ? (User::query()->whereKey($userId)->value('name') ?? '#'.$userId).': ' : '';
            $lines[] = $name.collect($r)->map(fn (string $v, string $ch) => self::t('envio.canal.'.$ch).' '.($v === 'enviado' ? self::t('envio.ok') : $v))->implode(' · ');
        }

        return $lines === [] ? self::t('envio.nadie') : implode("\n", $lines);
    }

    private static function firstName(User $user): string
    {
        return trim((string) Str::of((string) $user->name)->before(' ')) ?: (string) $user->name;
    }

    /** @param array<string, mixed> $replace */
    private static function t(string $key, array $replace = [], string $locale = 'es'): string
    {
        return (string) __('informe.'.$key, $replace, $locale);
    }
}
