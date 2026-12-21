<?php

declare(strict_types=1);

namespace App\WeeklyReport;

use App\Ai\AiClient;
use App\Ai\AiUnavailable;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Throwable;

/**
 * «Históricos» of the partners' weekly report (docs/clarto/informe-semanal.md): the past weeks, read only, and a search
 * over them in plain language. Nothing here writes: what the partners sent, the reports and the agreements are kept as
 * they are (no command, job or cascade deletes old weeks).
 */
final class WeeklyHistory
{
    /** Candidates the search keeps (and the AI reads) at most. */
    public const MAX_RESULTS = 25;

    private const SEARCH_AI = <<<'TXT'
        Eres el buscador de los históricos del informe semanal de socios de una inmobiliaria. Recibes una pregunta y una lista de registros numerados ([R1], [R2]…), cada uno con su semana, de quién es y un fragmento. Las personas aparecen como [[P1]], [[P2]]… y los datos de contacto como [[D1]]…: si hacen falta, cópialos tal cual. Devuelve SOLO un objeto JSON, sin texto alrededor:
        {"respuesta":"…","citas":["R2","R1"]}
        - «citas»: los registros que responden a la pregunta, del más al menos relevante. Solo identificadores de la lista. Si ninguno responde, una lista vacía.
        - «respuesta»: una o dos frases, en el idioma de la pregunta, que respondan diciendo de cuándo (la semana) y de quién es, y citando entre corchetes los registros en que te basas, por ejemplo [R2]. No añadas nada que no esté en los registros: ni personas, ni fechas, ni cifras, ni tareas.
        TXT;

    /** Words of a question that say nothing about what is looked for (es, en, tr; without accents). */
    private const STOP = ['que', 'quien', 'quienes', 'cual', 'cuales', 'como', 'cuando', 'donde', 'por', 'para', 'con', 'sin', 'sobre',
        'las', 'los', 'del', 'una', 'uno', 'unos', 'unas', 'era', 'fue', 'ser', 'esta', 'este', 'esto', 'ese', 'esa', 'eso', 'hay', 'mas',
        'les', 'sus', 'semana', 'semanas', 'socio', 'socios', 'who', 'what', 'when', 'where', 'which', 'the',
        'and', 'for', 'with', 'was', 'were', 'did', 'does', 'week', 'partner', 'kim', 'ne', 'nerede', 'hangi', 'ile', 'icin', 'bir', 'hafta'];

    /**
     * The weeks with something kept (a report, an update sent or Thursday agreements), newest first; $userId: only the
     * weeks that partner sent their update. Dates are any day of the first and last week.
     *
     * @return array<string, array{week: string, estado: string, enviado: ?string, socios: string, informe: bool}> keyed by week (Y-m-d)
     */
    public static function weeks(int|string $teamId, ?string $from = null, ?string $to = null, ?int $userId = null): array
    {
        $sent = self::range(WeeklyUpdate::query(), $teamId, $from, $to)->with('user:id,name')->where('status', 'enviado')->orderBy('area')->get()
            ->groupBy(fn (WeeklyUpdate $u): string => self::key($u->week));
        $reports = self::range(WeeklyReport::query(), $teamId, $from, $to)->get()->keyBy(fn (WeeklyReport $r): string => self::key($r->week));
        $agreements = self::range(WeeklyAgreement::query(), $teamId, $from, $to)->pluck('week')->map(self::key(...));

        $weeks = collect([...$sent->keys(), ...$reports->keys(), ...$agreements])->unique()
            ->filter(fn (string $w): bool => $userId === null || (bool) $sent->get($w)?->contains('user_id', $userId))
            ->sortDesc();
        $out = [];
        foreach ($weeks as $w) {
            $report = $reports->get($w);
            $out[$w] = [
                'week' => $w,
                'estado' => $report === null ? 'sin_informe' : ($report->status === 'enviado' ? 'enviado' : 'borrador'),
                'enviado' => $report?->sent_at?->timezone(WeeklyReports::TZ)->format('d/m/Y H:i'),
                'socios' => $sent->get($w)?->map(fn (WeeklyUpdate $u): string => (string) $u->user?->name)->filter()->implode(', ') ?? '',
                'informe' => $report !== null,
            ];
        }

        return $out;
    }

    /** @return array<int, string> who has sent an update in this company (id => name): the partner filter, past partners included */
    public static function authors(int|string $teamId): array
    {
        return User::query()->whereIn('id', WeeklyUpdate::query()->where('team_id', $teamId)->where('status', '!=', 'pendiente')->select('user_id'))
            ->orderBy('name')->pluck('name', 'id')->all();
    }

    /**
     * «¿Quién se encargaba de la web de traslados?»: first the matching fragments of the updates, reports and agreements
     * (search(), no AI), then the writing model of «Ajustes de IA» orders them and answers, citing only them (one
     * attempt, never the paid model, as aiDraft()). Names, e-mails and phones go masked (WeeklyReports::mask()). With no
     * AI, or if it fails or cites something it was not given, the plain search results and why (motivo: sin_ia, fallo or
     * invalida; null with the AI's answer, or when nothing matches).
     *
     * @return array{respuesta: ?string, resultados: list<array{ref: string, week: string, socio: ?string, origen: string, apartado: string, texto: string}>, ia: bool, motivo: ?string}
     */
    public static function ask(int|string $teamId, string $question, ?string $from = null, ?string $to = null, ?int $userId = null): array
    {
        $found = self::search($teamId, $question, $from, $to, $userId);
        $plain = fn (?string $why): array => ['respuesta' => null, 'resultados' => array_values($found), 'ia' => false, 'motivo' => $why];
        if ($found === []) {
            return $plain(null);
        }
        if (! WeeklyReports::aiAvailable()) {
            return $plain('sin_ia');
        }

        $people = [];
        $names = collect(WeeklyReports::members($teamId))->merge(collect($found)->pluck('socio'))->filter()->unique()->values();
        foreach ($names as $i => $name) {
            $people['[[P'.($i + 1).']]'] = (string) $name;
        }
        $lines = [__('informe.historico.ia_pregunta', [], 'es').': '.trim($question), '', __('informe.historico.ia_registros', [], 'es').':'];
        foreach ($found as $ref => $r) {
            $lines[] = '['.$ref.'] '.__('informe.historico.semana_del', ['semana' => WeeklyReports::date($r['week'])], 'es').' · '
                .($r['socio'] ?? __('informe.historico.origen.informe', [], 'es')).' · '.$r['apartado'].': '.$r['texto'];
        }
        $kept = [];
        $source = WeeklyReports::mask(implode("\n", $lines), $people, $kept);
        try {
            $reply = AiClient::forReading()->complete('writing', self::SEARCH_AI, $source, paidFallback: false, timeout: WeeklyReports::AI_TIMEOUT)['content'];
        } catch (AiUnavailable) {
            return $plain('fallo');
        } catch (Throwable $e) {
            report($e);

            return $plain('fallo');
        }
        $data = self::validAnswer($reply, $source, array_keys($found), array_keys($people + $kept));
        if ($data === null) {
            return $plain('invalida');
        }

        return ['respuesta' => strtr($data['respuesta'], $people + $kept), 'resultados' => array_map(fn (string $ref): array => $found[$ref], $data['citas']), 'ia' => true, 'motivo' => null];
    }

    /**
     * The AI's answer, accepted only as {"respuesta", "citas"} with at least one citation, every citation (in «citas» and
     * in the text) one of $refs, no unknown [[P]]/[[D]] token and no figure or date that is not in $source.
     *
     * @param  list<string>  $refs
     * @param  list<string>  $tokens
     * @return array{respuesta: string, citas: list<string>}|null
     */
    public static function validAnswer(string $reply, string $source, array $refs, array $tokens): ?array
    {
        if (! preg_match('/\{.*\}/s', $reply, $m) || ! is_array($data = json_decode($m[0], true))) {
            return null;
        }
        $answer = is_string($data['respuesta'] ?? null) ? trim($data['respuesta']) : '';
        $cites = $data['citas'] ?? null;
        if ($answer === '' || mb_strlen($answer) > 1500 || ! is_array($cites) || ! array_is_list($cites) || $cites === []) {
            return null;
        }
        $cites = array_map(fn ($c): string => is_string($c) ? strtoupper(trim($c, " []\t")) : '', $cites);
        preg_match_all('/\[(R\d+)\]/i', $answer, $inText);
        preg_match_all('/\[\[[PD]\d+\]\]/', $answer, $marks);
        if (array_diff([...$cites, ...array_map('strtoupper', $inText[1])], $refs) !== [] || array_diff($marks[0], $tokens) !== []
            || array_diff(WeeklyReports::numbers($answer), WeeklyReports::numbers($source, joined: true)) !== []) {
            return null;   // a record it was not given, a person or a figure that is not there: invented
        }

        return ['respuesta' => $answer, 'citas' => array_values(array_unique($cites))];
    }

    /**
     * The fragments (one point of an update, one line of a report, one agreement) with words that start like the words of
     * $question, accents and case aside, most words in common first, then the newest. Keyed by reference: R1, R2…
     *
     * @return array<string, array{ref: string, week: string, socio: ?string, origen: string, apartado: string, texto: string}>
     */
    public static function search(int|string $teamId, string $question, ?string $from = null, ?string $to = null, ?int $userId = null): array
    {
        $words = self::keywords($question);
        if ($words === []) {
            return [];
        }
        $scored = [];
        foreach (self::fragments($teamId, $from, $to, $userId) as $i => $f) {
            $text = self::plain($f['texto'].' '.$f['socio'].' '.$f['apartado']);
            $score = count(array_filter($words, fn (string $w): bool => (bool) preg_match('/(?<![a-z0-9])'.preg_quote($w, '/').'/', $text)));   // word starts: «ana» is not in «semana»
            if ($score > 0) {
                $scored[] = [$score, $f['week'], -$i, $f];
            }
        }
        rsort($scored);   // most words, newest week, then the order they were read in
        $out = [];
        foreach (array_slice($scored, 0, self::MAX_RESULTS) as $n => [, , , $f]) {
            $ref = 'R'.($n + 1);
            $out[$ref] = ['ref' => $ref] + $f;
        }

        return $out;
    }

    /** @return list<string> the words of $question worth looking for, without accents, plurals cut («traslados» → «traslado») */
    public static function keywords(string $question): array
    {
        $words = preg_split('/[^\pL\pN]+/u', self::plain($question), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $words = array_filter($words, fn (string $w): bool => mb_strlen($w) >= 3 && ! in_array($w, self::STOP, true));

        return array_values(array_unique(array_map(fn (string $w): string => (string) preg_replace(mb_strlen($w) > 5 ? '/(es|s)$/' : '/(?<=.{4})s$/', '', $w), $words)));
    }

    /**
     * Every fragment kept for the company, newest week first: each point of the updates (sent or in draft) with their
     * answered clarifications, each line of the saved reports (not with a partner chosen: they are everybody's) and each
     * Thursday agreement.
     *
     * ponytail: the company's history is read whole and matched in PHP (accents and case aside, which LIKE on the JSON
     * content cannot do: it is stored with \u escapes); a few hundred rows a year. A full-text index if it grows to tens
     * of thousands.
     *
     * @return list<array{week: string, socio: ?string, origen: string, apartado: string, texto: string}>
     */
    private static function fragments(int|string $teamId, ?string $from, ?string $to, ?int $userId): array
    {
        $out = [];
        $add = function (string $week, ?string $who, string $origin, string $section, string $text) use (&$out): void {
            if (trim($text) !== '') {
                $out[] = ['week' => self::key($week), 'socio' => $who, 'origen' => $origin, 'apartado' => $section, 'texto' => trim($text)];
            }
        };
        $updates = self::range(WeeklyUpdate::query(), $teamId, $from, $to)->with('user:id,name')->where('status', '!=', 'pendiente')
            ->when($userId !== null, fn (Builder $q) => $q->where('user_id', $userId))->orderByDesc('week')->orderBy('id')->get();
        foreach ($updates as $u) {
            $who = $u->user?->name;
            foreach (WeeklyUpdate::SECTIONS as $section) {
                foreach (WeeklyUpdate::items((array) $u->content, $section) as $line) {
                    $add($u->week, $who, 'aportacion', __('informe.paso.'.$section.'.titulo'), $line);
                }
            }
            $add($u->week, $who, 'aportacion', __('informe.paso.datos.titulo'), (string) ($u->content['datos'] ?? ''));
            foreach ((array) $u->clarifications as $c) {
                if (filled($c['answer'] ?? null)) {
                    $add($u->week, $who, 'aportacion', __('informe.aclaracion.titulo').' · '.($c['point'] ?? ''), ($c['question'] ?? '').' → '.$c['answer']);
                }
            }
        }
        $agreements = self::range(WeeklyAgreement::query(), $teamId, $from, $to)->with('user:id,name')
            ->when($userId !== null, fn (Builder $q) => $q->where('user_id', $userId))->orderByDesc('week')->orderBy('id')->get();
        foreach ($agreements as $a) {
            $add($a->week, $a->user?->name, 'acuerdo', __('informe.vista.acuerdos'),
                $a->what.($a->due_on ? ' — '.__('informe.texto.para', ['fecha' => $a->due_on->format('d/m/Y')]) : '').' — '.__('informe.acuerdo.estado.'.$a->status));
        }
        if ($userId === null) {
            foreach (self::range(WeeklyReport::query(), $teamId, $from, $to)->orderByDesc('week')->get() as $r) {
                foreach (preg_split('/\R/u', trim($r->summary."\n".$r->body)) ?: [] as $line) {
                    $line = trim((string) preg_replace('/^(?:[-*]|\d+\.|##)\s*/u', '', $line));
                    if (mb_strlen($line) >= 8) {   // headings and «- Nada esta semana.» carry no answer
                        $add($r->week, null, 'informe', __('informe.historico.origen.informe'), $line);
                    }
                }
            }
        }
        usort($out, fn (array $a, array $b): int => strcmp($b['week'], $a['week']));   // stable: same week keeps its order

        return $out;
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private static function range(Builder $query, int|string $teamId, ?string $from, ?string $to): Builder
    {
        return $query->where('team_id', $teamId)
            ->when(filled($from), fn (Builder $q) => $q->where('week', '>=', WeeklyReports::week((string) $from)->toDateString()))
            ->when(filled($to), fn (Builder $q) => $q->where('week', '<=', WeeklyReports::week((string) $to)->toDateString()));
    }

    /** A week as Y-m-d, whatever the database driver returns. */
    private static function key(mixed $week): string
    {
        return substr((string) $week, 0, 10);
    }

    private static function plain(string $text): string
    {
        return Str::lower(Str::ascii($text));
    }
}
