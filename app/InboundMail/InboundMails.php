<?php

declare(strict_types=1);

namespace App\InboundMail;

use App\Ai\AiQuotaExceeded;
use App\Collaborators\Collaborator;
use App\Collaborators\CollaboratorNotice;
use App\Communications\Communications;
use App\Filament\Pages\InboundMailInbox;
use App\Models\Communication;
use App\Models\User;
use App\Modules\ClartoModules;
use App\Owners\OwnerProfile;
use App\Owners\Responsible;
use App\SearchRequests\SearchRequest;
use App\SearchRequests\SearchRequestRecipient;
use App\SearchRequests\SearchRequests;
use App\Tarmio\TarmioTask;
use App\Valuations\DeliveryBounce;
use App\Valuations\ValuationRequest;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\RealEstate\Parties\Models\Party;
use RuntimeException;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;
use Throwable;

/**
 * «Correo entrante» (docs/clarto/correo-entrante.md): reads the company mailbox (read-only), keeps a copy of each
 * message, classifies it — deterministic signals first (reply threading, SOL-/VAL- references, staff rules, known
 * sender), AI only for the rest with a redacted excerpt — and routes it:
 *  - reply to a property request → «Solicitudes» (same service as the HTTP forwarder);
 *  - owner / client with a record → their communications timeline;
 *  - new enquiry, supplier, official notice → «Entrada» by area with a TARMIO task to the area owner;
 *  - advertising and automatic messages (receipts, bounces, out-of-office) → archived in the panel only;
 *  - low confidence or conflicting signals → «Pendiente de revisar» with the suggestion; corrections become rules.
 * Never replies or forwards by itself and never touches the mailbox. Staff can reply from the panel (sent through the
 * panel's outgoing mail, logged on the thread, with In-Reply-To/References) and assign a message to a team member.
 */
final class InboundMails
{
    public const MODULE = 'correo';

    /** Below this AI confidence, staff decide. */
    public const MIN_CONFIDENCE = 0.7;

    public const MAX_ATTACHMENT_BYTES = 20 * 1024 * 1024;

    /** Where files attached in the panel to a reply, forward or new e-mail wait (disk InboundMail::DISK) until it is sent. */
    public const OUTGOING_DIR = 'correo-salida';

    /** Most that the attachments of one outgoing e-mail may add up to (mail servers refuse around 25 MB). */
    public const MAX_OUTGOING_BYTES = 20 * 1024 * 1024;

    /** Signal strength order: the first level with a signal decides (two categories at that level = conflict). */
    private const LEVELS = ['hilo' => 1.0, 'referencia' => 0.95, 'regla' => 1.0, 'remitente' => 0.9, 'servicio' => 0.9, 'cabeceras' => 0.8];

    private const VALUATION_PATTERN = '/\bVAL-\d{6,}\b/i';

    /** Set after a rate limit of the (free) AI: no calls until it expires. */
    public const AI_PAUSE = 'clarto:correo-ia-pausa';

    /** Messages that waited for the AI are retried for this long, a few per poll. */
    private const AI_RETRY_DAYS = 3;

    // ── Polling ─────────────────────────────────────────────────────────────────────────────────────────────────

    public static function refusal(): ?string
    {
        return ClartoModules::refusal(self::MODULE);
    }

    public static function mailboxConfigured(): bool
    {
        return filled(config('correo-entrante.username')) && filled(config('correo-entrante.password'));
    }

    public static function connect(): ImapMailbox
    {
        $mailbox = ImapMailbox::connect((string) config('correo-entrante.host'), (int) config('correo-entrante.port'));
        $mailbox->login((string) config('correo-entrante.username'), (string) config('correo-entrante.password'));

        return $mailbox;
    }

    /**
     * One poll of the mailbox for the company that has polling on (when its interval has passed, or $force).
     * First run: starts from the newest message (history is not imported). UIDVALIDITY change: re-reads since the
     * last poll (idempotent by Message-ID).
     *
     * @return array{estado: string, nuevos?: int, error?: string}
     */
    public static function poll(?ImapMailbox $mailbox = null, bool $force = false): array
    {
        if (self::refusal() !== null) {
            return ['estado' => 'modulo_desactivado'];
        }
        $teams = InboundMailSettings::query()->where('polling', true)->get();
        if ($teams->count() !== 1) {
            return ['estado' => $teams->isEmpty() ? 'sin_sondeo' : 'varias_empresas'];
        }
        $s = $teams->first();
        self::purge($s);
        if (! $force && $s->last_poll_at !== null && $s->last_poll_at->gt(now()->subMinutes(max(1, (int) $s->interval_minutes))->addSeconds(20))) {
            return ['estado' => 'esperando'];
        }
        if ($mailbox === null && ! self::mailboxConfigured()) {
            $s->forceFill(['last_poll_at' => now(), 'last_error' => __('correo.modulo.falta_buzon')])->save();

            return ['estado' => 'sin_buzon'];
        }

        return Cache::lock('clarto:correo-sondeo', 900)->get(function () use ($mailbox, $s): array {
            $count = 0;
            try {
                $mailbox ??= self::connect();
                $info = $mailbox->examine((string) config('correo-entrante.folder', 'INBOX'));
                if ($s->uidvalidity === null) {
                    $s->forceFill(['uidvalidity' => $info['uidvalidity'], 'last_uid' => $info['uidnext'] > 0 ? $info['uidnext'] - 1 : (int) max([0, ...$mailbox->uidsFrom(1)])])->save();
                    $uids = [];
                } elseif ((int) $s->uidvalidity !== $info['uidvalidity']) {
                    $uids = $mailbox->uidsSince(($s->last_poll_at ?? now())->copy()->subDay());
                    $s->forceFill(['uidvalidity' => $info['uidvalidity'], 'last_uid' => 0])->save();
                } else {
                    $uids = $mailbox->uidsFrom((int) $s->last_uid + 1);
                }
                foreach (array_slice($uids, 0, max(1, (int) config('correo-entrante.batch', 50))) as $uid) {
                    $raw = $mailbox->fetch($uid);
                    if ($raw !== null) {
                        $count += self::ingest($s->team_id, $raw, (int) $info['uidvalidity'], $uid)->wasRecentlyCreated ? 1 : 0;
                    }
                    $s->forceFill(['last_uid' => max((int) $s->last_uid, $uid)])->save();   // resume after a crash
                }
                self::retryPending($s->team_id);
                $s->forceFill(['last_error' => null, 'last_count' => $count]);
            } catch (Throwable $e) {
                report($e);
                $s->forceFill(['last_error' => Str::limit($e->getMessage(), 290)]);
            } finally {
                $mailbox?->logout();
                $s->forceFill(['last_poll_at' => now()])->save();
            }

            return $s->last_error === null ? ['estado' => 'ok', 'nuevos' => $count] : ['estado' => 'error', 'error' => $s->last_error];
        }) ?: ['estado' => 'en_curso'];
    }

    /** Stores one message (idempotent by Message-ID) and triages it. */
    public static function ingest(int|string $teamId, string $raw, ?int $uidvalidity = null, ?int $uid = null): InboundMail
    {
        $msg = MimeMessage::parse($raw);
        $messageId = self::firstId((string) $msg->header('Message-ID'));
        $hash = sha1($messageId !== null ? strtolower($messageId) : $raw);
        if ($existing = InboundMail::query()->where('team_id', $teamId)->where('message_hash', $hash)->first()) {
            return $existing;
        }
        [$email, $name] = $msg->from();
        $date = rescue(fn () => filled($msg->header('Date')) ? Carbon::parse((string) $msg->header('Date')) : null, null, report: false);

        try {
            $mail = InboundMail::query()->create([
                'team_id' => $teamId, 'message_hash' => $hash, 'message_id' => $messageId !== null ? Str::limit($messageId, 495, '') : null,
                'uidvalidity' => $uidvalidity, 'uid' => $uid, 'from_email' => $email !== null ? Str::limit($email, 320, '') : null,
                'from_name' => $name !== null ? Str::limit($name, 195) : null, 'to' => Str::limit((string) $msg->header('To'), 995),
                'subject' => Str::limit(trim((string) $msg->header('Subject')), 995), 'sent_at' => $date,
                'in_reply_to' => $msg->header('In-Reply-To'), 'references' => $msg->header('References'),
                'is_auto' => self::isAutomatic($msg, $email), 'text_body' => Str::limit(trim($msg->text), 200000),
                'html_body' => $msg->html !== '' ? self::sanitize(self::cidToUrl($msg->html)) : null, 'status' => 'revisar',
            ]);
        } catch (UniqueConstraintViolationException) {
            return InboundMail::query()->where('team_id', $teamId)->where('message_hash', $hash)->firstOrFail();
        }

        $files = [];
        foreach ($msg->attachments as $i => $a) {
            $size = strlen($a['content']);
            $path = $size <= self::MAX_ATTACHMENT_BYTES ? 'clarto/correo/'.$teamId.'/'.$mail->getKey().'/'.($i + 1).'-'.$a['name'] : null;
            if ($path !== null) {
                Storage::disk(InboundMail::DISK)->put($path, $a['content']);
            }
            $files[] = ['name' => $a['name'], 'type' => $a['type'], 'size' => $size, 'path' => $path] + (filled($a['cid'] ?? null) ? ['cid' => $a['cid']] : []);
        }
        $mail->forceFill(['attachments' => $files ?: null])->save();

        // A bounce of a valuation e-mail: marks the request «rebotado» and is archived (never a client's message).
        if (rescue(fn (): bool => DeliveryBounce::handle($mail, $msg, $raw), false, report: true)) {
            return $mail;
        }
        try {
            self::triage($mail, $msg);
        } catch (Throwable $e) {
            report($e);
            $mail->forceFill(['status' => 'revisar', 'reason' => 'error'])->save();
        }

        return $mail;
    }

    /**
     * Messages left in review only because the AI was unavailable or rate-limited: classified again once it answers
     * (a few per poll, oldest first). Staff can still classify them by hand meanwhile.
     */
    public static function retryPending(int|string $teamId, int $limit = 10): int
    {
        $n = 0;
        foreach (InboundMail::query()->where('team_id', $teamId)->where('status', 'revisar')->where('reason', 'ia_no_disponible')->whereNull('archived_at')->whereNull('trashed_at')
            ->where('created_at', '>=', now()->subDays(self::AI_RETRY_DAYS))->oldest('id')->limit($limit)->get() as $mail) {
            if (Cache::has(self::AI_PAUSE)) {
                break;
            }
            try {
                self::triage($mail);
                $n += $mail->reason === 'ia_no_disponible' ? 0 : 1;
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $n;
    }

    // ── Classification ──────────────────────────────────────────────────────────────────────────────────────────

    /** Classifies and routes a stored message. */
    public static function triage(InboundMail $mail, ?MimeMessage $msg = null): void
    {
        $d = self::classify($mail, $msg);
        if ($mail->is_auto) {
            if ($d['category'] === 'solicitud') {
                self::toRequests($mail);   // logged there as a receipt, never as an answer
            }
            $mail->forceFill(['category' => 'automatico', 'method' => 'cabeceras', 'confidence' => 1, 'status' => 'archivado', 'route' => 'archivo'])->save();

            return;
        }
        if ($d['category'] === null) {
            $mail->forceFill(['status' => 'revisar', 'suggested_category' => $d['suggested'] ?? null, 'suggested_area' => $d['area'] ?? null,
                'reason' => $d['reason'], 'confidence' => $d['confidence'] ?? null, 'method' => $d['method'] ?? null, 'ai_model' => $d['model'] ?? null])->save();

            return;
        }
        $mail->forceFill(['method' => $d['method'], 'confidence' => $d['confidence'], 'ai_model' => $d['model'] ?? null])->save();
        // An answer in a thread someone has goes back to them, not to the person in charge of the area.
        $thread = $d['thread'] ?? null;
        $assignee = $thread?->assigned_to !== null && $mail->assigned_to === null ? User::query()->find($thread->assigned_to) : null;
        $assignee = $assignee !== null && InboundMailAccess::isTeamStaff($assignee, $mail->team_id) ? $assignee : null;
        self::route($mail, $d['category'], $d['area'] ?? null, $d['party_id'] ?? null, $d['related'] ?? null, autoAssign: $assignee === null);
        if ($assignee !== null) {
            self::assign($mail->refresh(), $assignee, null);
        }
    }

    /**
     * @return array{category: ?string, area?: ?string, confidence?: ?float, method?: ?string, reason?: string, suggested?: ?string, party_id?: ?int, related?: ?Model, model?: ?string}
     */
    public static function classify(InboundMail $mail, ?MimeMessage $msg = null): array
    {
        $teamId = $mail->team_id;
        $signals = array_fill_keys(array_keys(self::LEVELS), []);

        // 1. Reply threading: In-Reply-To / References point to a message we sent.
        $threadIds = self::messageIds($mail->in_reply_to.' '.$mail->references);
        $comIds = array_filter(array_map(fn (string $id) => preg_match('/^<clarto-com-(\d+)@/', $id, $m) ? (int) $m[1] : null, $threadIds));
        foreach (Communication::query()->where('team_id', $teamId)->where('direction', Communication::OUT)->whereKey($comIds ?: [0])->get() as $c) {
            $replied = $c->related_type === $mail->getMorphClass() ? InboundMail::query()->where('team_id', $teamId)->find($c->related_id) : null;
            if ($replied?->category !== null && ! in_array($replied->category, ['publicidad', 'automatico'], true)) {
                // Answer to a reply sent from this inbox: same category and area, and back to whoever had it.
                $signals['hilo'][] = ['category' => $replied->category, 'area' => $replied->area, 'party_id' => $c->party_id ?? $replied->party_id, 'thread' => $replied];
            } elseif ($c->related_type === (new CollaboratorNotice())->getMorphClass()) {
                $notice = CollaboratorNotice::query()->find($c->related_id);
                $signals['hilo'][] = ['category' => $notice?->subject_type === (new SearchRequest())->getMorphClass() ? 'solicitud' : 'colaborador'];
            } elseif ($c->related_type === (new ValuationRequest())->getMorphClass()) {
                $signals['hilo'][] = ['category' => 'propietario', 'related' => ValuationRequest::query()->find($c->related_id), 'party_id' => $c->party_id];
            } elseif ($c->party_id !== null) {
                $signals['hilo'][] = ['category' => self::isOwner((int) $c->party_id) ? 'propietario' : 'cliente', 'party_id' => (int) $c->party_id];
            }
        }
        foreach ($threadIds as $id) {
            if (preg_match('/^<clarto-val-(VAL-\d+)\./i', $id, $m) && ($v = ValuationRequest::query()->where('team_id', $teamId)->where('reference', strtoupper($m[1]))->first())) {
                $signals['hilo'][] = ['category' => 'propietario', 'related' => $v];
            }
        }

        // 2. References in subject or text.
        $haystack = $mail->subject."\n".$mail->text_body;
        preg_match_all(SearchRequests::REFERENCE_PATTERN, $haystack, $sol);
        if ($sol[0] !== [] && SearchRequest::query()->forTeam($teamId)->whereIn('reference', array_map('strtoupper', $sol[0]))->exists()) {
            $signals['referencia'][] = ['category' => 'solicitud'];
        }
        preg_match_all(self::VALUATION_PATTERN, $haystack, $val);
        foreach (ValuationRequest::query()->where('team_id', $teamId)->whereIn('reference', array_map('strtoupper', $val[0] ?: ['-']))->get() as $v) {
            $signals['referencia'][] = ['category' => 'propietario', 'related' => $v];
        }

        // 3. Staff rules (corrections).
        if ($rule = InboundMailRule::match($teamId, $mail->from_email)) {
            $signals['regla'][] = ['category' => $rule->category, 'area' => $rule->area];
        }

        // 4. Known sender: collaborator, client / owner, valuation requester (GHL contact).
        if (filled($mail->from_email)) {
            if ($collaborator = Collaborator::findByAddress($teamId, null, $mail->from_email)) {
                $withRequests = SearchRequestRecipient::query()->where('collaborator_id', $collaborator->getKey())->whereIn('status', ['enviada', 'respondida'])->exists();
                $signals['remitente'][] = ['category' => $withRequests ? 'solicitud' : 'colaborador'];
            }
            if ($partyId = Communications::partyFor($teamId, null, $mail->from_email)) {
                $signals['remitente'][] = ['category' => self::isOwner($partyId) ? 'propietario' : 'cliente', 'party_id' => $partyId];
            }
            if ($v = ValuationRequest::query()->where('team_id', $teamId)->where('contact->email', $mail->from_email)->latest('id')->first()) {
                $signals['remitente'][] = ['category' => 'propietario', 'related' => $v];
            }
        }

        // 5. Known service provider (DocuSeal, GHL, Google…), unless a staff rule above said otherwise.
        if (InboundMailRule::isServiceDomain($mail->from_email)) {
            $signals['servicio'][] = ['category' => 'servicio'];
        }

        // 6. Headers of mass mailings and spam filters.
        $spam = preg_match('/^\s*yes/i', (string) $msg?->header('X-Spam-Flag')) || preg_match('/^\s*yes/i', (string) $msg?->header('X-Spam-Status'));
        if ($spam || filled($msg?->header('List-Unsubscribe')) || preg_match('/^\s*(bulk|list|junk)\b/i', (string) $msg?->header('Precedence'))) {
            $signals['cabeceras'][] = ['category' => 'publicidad'];
        }

        foreach ($signals as $level => $found) {
            if ($found === []) {
                continue;
            }
            $categories = array_values(array_unique(array_column($found, 'category')));
            if (in_array('propietario', $categories, true) && in_array('cliente', $categories, true)) {
                $categories = array_values(array_diff($categories, ['cliente']));   // the same person seen as client and owner: owner
            }
            if (count($categories) > 1) {
                return ['category' => null, 'reason' => 'conflicto', 'suggested' => $categories[0], 'method' => $level];
            }
            $pick = fn (string $key) => collect($found)->pluck($key)->filter()->first();

            return ['category' => $categories[0], 'area' => $pick('area'), 'confidence' => self::LEVELS[$level], 'method' => $level,
                'party_id' => $pick('party_id') ?? ($pick('related') instanceof ValuationRequest && filled($mail->from_email) ? Communications::partyFor($teamId, null, $mail->from_email) : null),
                'related' => $pick('related'), 'thread' => $pick('thread')];
        }

        return $mail->is_auto ? ['category' => 'automatico'] : self::askAi($mail);
    }

    /** @return array{category: ?string, area?: ?string, confidence?: ?float, method?: string, reason?: string, suggested?: ?string, model?: ?string} */
    private static function askAi(InboundMail $mail): array
    {
        $settings = InboundMailSettings::forTeam($mail->team_id);
        if (! $settings->ai) {
            return ['category' => null, 'reason' => 'sin_ia'];
        }
        if (Cache::has(self::AI_PAUSE)) {
            return ['category' => null, 'reason' => 'ia_no_disponible'];   // retried by the next polls (retryPending)
        }
        $categories = array_values(array_diff(InboundMail::CATEGORIES, ['automatico']));
        $system = 'Clasificas correos que llegan al buzón general de CLARTO (abogados, consultores y gestores con área inmobiliaria). '
            .'Responde SOLO con JSON: {"categoria": uno de ['.implode(', ', $categories).'], "area": uno de ['.implode(', ', InboundMail::AREAS).'] o null, "confianza": número de 0 a 1}. '
            .'solicitud = respuesta de un colaborador a una búsqueda de inmueble; propietario = propietario que responde sobre su valoración o inmueble; '
            .'cliente = cliente con un asunto en curso; consulta = petición nueva de alguien (indica el área); proveedor = proveedor o factura; '
            .'servicio = aviso de una plataforma o servicio que usa la empresa (firma electrónica, facturación, CRM, Google, portales inmobiliarios, hosting); '
            .'administracion = notificación oficial (AEAT, Seguridad Social, juzgado, registro, ayuntamiento); publicidad = publicidad o spam; otros = lo demás.';
        $user = 'Asunto: '.self::redact((string) $mail->subject)."\nExtracto: ".self::excerpt((string) $mail->text_body);

        try {
            $reply = app(MailClassifier::class)->complete($system, $user, $settings->ai_model);
        } catch (AiQuotaExceeded $e) {
            Cache::put(self::AI_PAUSE, true, now()->addMinutes(max(1, (int) config('correo-entrante.ai_pause_minutes', 10))));

            return ['category' => null, 'reason' => 'ia_no_disponible'];
        } catch (Throwable $e) {
            report($e);

            return ['category' => null, 'reason' => 'ia_no_disponible'];
        }
        $json = preg_match('/\{.*\}/s', $reply['content'], $m) ? json_decode($m[0], true) : null;
        $category = is_array($json) ? Str::lower((string) ($json['categoria'] ?? '')) : '';
        $area = is_array($json) && in_array(Str::lower((string) ($json['area'] ?? '')), InboundMail::AREAS, true) ? Str::lower((string) $json['area']) : null;
        $confidence = is_array($json) && is_numeric($json['confianza'] ?? null) ? max(0.0, min(1.0, (float) $json['confianza'])) : 0.0;
        $base = ['area' => $area, 'confidence' => $confidence, 'method' => 'ia', 'model' => Str::limit($reply['model'], 115, '')];
        if (! in_array($category, $categories, true)) {
            return ['category' => null, 'reason' => 'ia_sin_respuesta'] + $base;
        }
        if (in_array($category, ['solicitud', 'propietario', 'cliente', 'colaborador'], true)) {
            return ['category' => null, 'reason' => 'sin_expediente', 'suggested' => $category] + $base;   // the AI cannot know the record
        }
        if ($confidence < self::MIN_CONFIDENCE) {
            return ['category' => null, 'reason' => 'baja_confianza', 'suggested' => $category] + $base;
        }

        return ['category' => $category] + $base;
    }

    /** What the AI sees of the body: the first lines of the new text (no quoted reply), personal data replaced. */
    public static function excerpt(string $text, int $length = 500): string
    {
        $text = (string) preg_replace('/(^|\n)(El .{3,200} escribi[oó]:|On .{3,200} wrote:|-{2,} ?(Original Message|Mensaje original|Forwarded message|Mensaje reenviado).*)[\s\S]*$/u', '', $text);
        $lines = array_filter(explode("\n", $text), fn (string $l) => ! str_starts_with(ltrim($l), '>'));

        return Str::limit(self::redact(trim((string) preg_replace('/\s+/u', ' ', implode(' ', $lines)))), $length);
    }

    public static function redact(string $text): string
    {
        return (string) preg_replace([
            '/[\w.+-]+@[\w-]+(\.[\w-]+)+/u',                              // e-mail addresses
            '#\b(https?://|www\.)\S+#i',                                    // links
            '/\b[A-Z]{2}\d{2}(?:[ ]?[A-Z0-9]{4}){3,7}(?:[ ]?[A-Z0-9]{1,4})?\b/i',   // IBAN
            '/\b[XYZ]?\d{7,8}[ -]?[A-Z]\b/i',                               // DNI / NIE
            '/\b[A-HJ-NP-SUVW]\d{7}[0-9A-J]\b/i',                           // CIF
            '/(\+|00)?\d[\d .-]{7,}\d/',                                    // phones and long numbers
        ], ['[correo]', '[enlace]', '[iban]', '[documento]', '[documento]', '[número]'], $text);
    }

    // ── Routing ─────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Sends a message where its category says. Returns false when it cannot be routed (it then waits for review).
     */
    public static function route(InboundMail $mail, string $category, ?string $area = null, ?int $partyId = null, ?Model $related = null, ?Authenticatable $user = null,
        bool $autoAssign = true): bool
    {
        $by = $user ? ['reviewed_by' => $user->getAuthIdentifier(), 'reviewed_at' => now()] : [];
        $done = fn (array $f) => $mail->forceFill($f + ['category' => $category, 'reason' => null] + $by)->save();

        switch ($category) {
            case 'solicitud':
                $result = SearchRequests::enabled() ? self::toRequests($mail) : 'modulo_desactivado';
                if (in_array($result, ['ignorada', 'modulo_desactivado'], true)) {
                    return self::review($mail, $result === 'ignorada' ? 'solicitud_sin_vincular' : 'solicitudes_desactivado', $category, $area);
                }
                $done(['status' => 'enrutado', 'route' => 'solicitud_'.$result, 'communication_id' => self::communicationId($mail)]);

                return true;

            case 'propietario':
            case 'cliente':
                $partyId ??= Communications::partyFor($mail->team_id, null, $mail->from_email);
                if ($partyId === null && $related === null) {
                    return self::review($mail, 'sin_expediente', $category, $area);
                }
                $c = self::toTimeline($mail, $partyId, $related);
                $done(['status' => 'enrutado', 'route' => 'cronologia', 'communication_id' => $c?->getKey(), 'party_id' => $partyId,
                    'related_type' => $related?->getMorphClass(), 'related_id' => $related ? (string) $related->getKey() : null]);

                return true;

            case 'publicidad':
            case 'automatico':
                $done(['status' => 'archivado', 'route' => 'archivo', 'area' => null]);

                return true;

            default:   // consulta, colaborador, proveedor, servicio, administracion, otros → «Entrada»
                $area = match ($category) {
                    'consulta' => $area ?? 'otros', 'colaborador' => 'inmobiliaria', default => null,
                };
                $done(['status' => 'entrada', 'route' => 'entrada', 'area' => $area]);
                if ($category !== 'servicio') {   // ponytail: platform notices get no TARMIO task nor owner (noise); add an owner key if one is wanted
                    if ($autoAssign) {
                        self::autoAssign($mail);
                    }
                    self::entryTask($mail);
                }

                return true;
        }
    }

    // ── Staff actions ───────────────────────────────────────────────────────────────────────────────────────────

    /** «Confirmar»: the suggestion is right. */
    public static function confirm(InboundMail $mail, Authenticatable $user): void
    {
        throw_if(blank($mail->suggested_category), new RuntimeException(__('correo.error.sin_sugerencia')));
        self::correct($mail, (string) $mail->suggested_category, $mail->suggested_area, null, null, $user);
    }

    /**
     * «Corregir» (review queue, «Entrada» or archive): routes it with the category chosen by staff and, with
     * $ruleScope, remembers it for this sender or domain.
     */
    public static function correct(InboundMail $mail, string $category, ?string $area, ?int $partyId, ?string $ruleScope, Authenticatable $user): void
    {
        throw_unless(in_array($category, InboundMail::CATEGORIES, true) && ($area === null || in_array($area, InboundMail::AREAS, true)), new RuntimeException(__('correo.error.categoria')));
        throw_if($partyId !== null && ! Party::query()->forTeam($mail->team_id)->whereKey($partyId)->exists(), new RuntimeException(__('correo.error.contacto')));
        throw_if($mail->status === 'enrutado', new RuntimeException(__('correo.error.ya_enrutado')));   // already in a request or a timeline
        $domain = substr(strrchr((string) $mail->from_email, '@') ?: '', 1);
        throw_if($ruleScope === InboundMailRule::DOMAIN && in_array($domain, InboundMailRule::PUBLIC_DOMAINS, true), new RuntimeException(__('correo.error.dominio_publico')));
        $related = $mail->related_type === (new ValuationRequest())->getMorphClass() ? ValuationRequest::query()->find($mail->related_id) : null;
        if (! self::route($mail->fresh(), $category, $area, $partyId, $related, $user)) {
            throw new RuntimeException(__('correo.motivo.'.$mail->fresh()->reason));
        }
        $mail->refresh()->forceFill(['method' => 'manual', 'confidence' => 1])->save();
        if ($ruleScope !== null && filled($mail->from_email) && $category !== 'automatico') {
            InboundMailRule::query()->updateOrCreate(['team_id' => $mail->team_id, 'kind' => $ruleScope, 'value' => $ruleScope === InboundMailRule::DOMAIN ? $domain : $mail->from_email],
                ['category' => $category, 'area' => $area, 'created_by' => $user->getAuthIdentifier()]);
        }
    }

    /** «Atendido»: an «Entrada» item somebody took care of. */
    public static function markHandled(InboundMail $mail, Authenticatable $user): void
    {
        $mail->forceFill(['status' => 'atendido', 'reviewed_by' => $user->getAuthIdentifier(), 'reviewed_at' => now()])->save();
    }

    /** «Archivar» / «Desarchivar»: out of the pending trays and the «Resumen» (status kept), and back. */
    public static function archive(InboundMail $mail, Authenticatable $user, bool $archived = true): void
    {
        throw_unless(InboundMailAccess::canAssign($user, $mail), new RuntimeException(__('correo.error.no_archivar')));
        $mail->forceFill($archived ? ['archived_at' => now(), 'archived_by' => $user->getAuthIdentifier()] : ['archived_at' => null, 'archived_by' => null])->save();
    }

    /**
     * «Eliminar» (owner, 02/12/2026): to the «Papelera», out of every other tray and count; «Recuperar» brings it back to
     * where it was. purge() deletes it for good, with its attachments, TRASH_DAYS after it was thrown away.
     */
    public static function trash(InboundMail $mail, Authenticatable $user, bool $trashed = true): void
    {
        throw_unless(InboundMailAccess::canAssign($user, $mail), new RuntimeException(__('correo.error.no_eliminar')));
        $mail->forceFill($trashed ? ['trashed_at' => now(), 'trashed_by' => $user->getAuthIdentifier()] : ['trashed_at' => null, 'trashed_by' => null])->save();
    }

    /**
     * «Reenviar»: the message (header block, text or sanitised HTML, and its saved attachments) to an address a person
     * types, with an optional note above, through the panel's outgoing mail. Logged on the message (not as a reply).
     */
    public static function forward(InboundMail $mail, Authenticatable $user, string $to, ?string $note = null, array $attachments = []): Communication
    {
        throw_unless(InboundMailAccess::canReadMail($user, $mail), new RuntimeException(__('correo.error.no_reenviar')));
        $to = filter_var(Str::lower(trim($to)), FILTER_VALIDATE_EMAIL) ?: throw new RuntimeException(__('The recipient is not a valid e-mail address.'));
        $note = trim((string) $note);
        $subject = trim((string) $mail->subject) ?: __('correo.sin_asunto');
        $subject = preg_match('/^\s*(fwd?|rv)\s*:/i', $subject) ? $subject : 'Fwd: '.$subject;
        $head = [__('correo.campo.de') => $mail->sender(), __('correo.campo.fecha') => ($mail->sent_at ?? $mail->created_at)?->timezone('Europe/Madrid')->format('d/m/Y H:i'),
            __('correo.campo.asunto') => (string) $mail->subject, __('correo.campo.para') => (string) $mail->to];
        $intro = '---------- '.__('correo.reenvio.cabecera').' ----------';
        $text = ($note !== '' ? $note."\n\n" : '').MailSignature::text($user, $mail->team_id)."\n\n".$intro."\n".collect($head)->map(fn ($v, $k) => $k.': '.$v)->implode("\n")."\n\n".trim((string) $mail->text_body);
        $html = '<div style="font-family:Arial,Helvetica,sans-serif;font-size:14px">'.($note !== '' ? '<p>'.nl2br(e($note), false).'</p>' : '')
            .MailSignature::html($user, $mail->team_id).'<p style="color:#666;margin-top:24px">'.e($intro).'<br>'.collect($head)->map(fn ($v, $k) => '<strong>'.e($k).':</strong> '.e((string) $v))->implode('<br>').'</p>'
            .(filled($mail->html_body) ? self::sanitize((string) $mail->html_body) : '<p>'.nl2br(e(trim((string) $mail->text_body)), false).'</p>').'</div>';
        $files = array_values(array_filter((array) $mail->attachments, fn (array $a) => filled($a['path'] ?? null) && Storage::disk(InboundMail::DISK)->exists($a['path'])));

        try {
            Mail::send(['html' => new HtmlString($html), 'text' => new HtmlString($text)], [], function ($m) use ($to, $subject, $files, $attachments): void {
                $m->to($to)->subject($subject);
                foreach ($files as $a) {
                    $m->attachData((string) Storage::disk(InboundMail::DISK)->get($a['path']), $a['name'], array_filter(['mime' => $a['type'] ?? null]));
                }
                foreach ($attachments as [$name, $bytes, $mime]) {
                    $m->attachData($bytes, $name, ['mime' => $mime]);
                }
            });
        } catch (Throwable $e) {
            report($e);
            throw new RuntimeException(__('correo.error.reenvio', ['e' => $e->getMessage()]));
        }

        return Communications::record($mail->team_id, 'email', Communication::OUT, ['email' => $to, 'subject' => Str::limit($subject, 240), 'body' => Str::limit($text, 20000),
            'source' => InboundMail::FORWARD_SOURCE, 'user_id' => $user->getAuthIdentifier(), 'party_id' => null, 'related' => $mail])
            ?? throw new RuntimeException(__('correo.error.reenvio', ['e' => 'registro']));
    }

    /**
     * «Nuevo correo»: an e-mail written from scratch by team staff, sent like a reply (outgoing mail, info@clarto.es) and
     * logged as a communication — of the contact too when the address belongs to one.
     */
    public static function compose(int|string $teamId, Authenticatable $user, string $to, string $subject, string $content, array $attachments = []): Communication
    {
        throw_unless(InboundMailAccess::isTeamStaff($user, $teamId), new RuntimeException(__('correo.nuevo.sin_permiso')));
        $to = filter_var(Str::lower(trim($to)), FILTER_VALIDATE_EMAIL) ?: throw new RuntimeException(__('The recipient is not a valid e-mail address.'));
        $html = $content === strip_tags($content) ? nl2br(e(trim($content)), false) : self::sanitize($content);
        $text = self::htmlToText($html);
        throw_if($text === '', new RuntimeException(__('The message is empty.')));
        $partyId = Communications::partyFor($teamId, null, $to);
        $party = $partyId !== null ? Party::query()->forTeam($teamId)->find($partyId) : null;

        $c = Communications::send($teamId, $party, 'email', $to, $text."\n\n".MailSignature::text($user, $teamId), [
            'subject' => Str::limit(trim($subject) ?: __('correo.sin_asunto'), 240), 'user_id' => $user->getAuthIdentifier(), 'source' => 'correo',
            'html' => '<div style="font-family:Arial,Helvetica,sans-serif;font-size:14px">'.$html.MailSignature::html($user, $teamId).'</div>', 'attachments' => $attachments,
        ]);
        throw_if($c->status === 'error', new RuntimeException(__('correo.error.envio', ['e' => (string) $c->error])));

        return $c;
    }

    /**
     * «Responder»: e-mail to the sender through the panel's outgoing mail (Platform settings → Outgoing mail), logged as a
     * communication of this message (and of the contact's timeline when there is one). The MessageSending listener adds
     * In-Reply-To / References, so the answer threads in the client's mailbox and their next answer comes back here.
     */
    public static function reply(InboundMail $mail, Authenticatable $user, string $content, array $attachments = []): Communication
    {
        throw_unless(InboundMailAccess::canReply($user, $mail), new RuntimeException(__('correo.error.no_responder')));
        $html = $content === strip_tags($content) ? nl2br(e(trim($content)), false) : self::sanitize($content);   // editor HTML, or plain text
        $text = self::htmlToText($html);
        throw_if($text === '', new RuntimeException(__('The message is empty.')));
        $partyId = $mail->party_id ?? Communications::partyFor($mail->team_id, null, $mail->from_email);
        $party = $partyId !== null ? Party::query()->forTeam($mail->team_id)->find($partyId) : null;
        [$quoteText, $quoteHtml] = self::quote($mail);

        $c = Communications::send($mail->team_id, $party, 'email', (string) $mail->from_email, $text."\n\n".MailSignature::text($user, $mail->team_id)."\n\n".$quoteText, [
            'subject' => self::replySubject($mail), 'user_id' => $user->getAuthIdentifier(), 'source' => 'correo', 'related' => $mail,
            'html' => '<div style="font-family:Arial,Helvetica,sans-serif;font-size:14px">'.$html.MailSignature::html($user, $mail->team_id).$quoteHtml.'</div>', 'attachments' => $attachments,
        ]);
        throw_if($c->status === 'error', new RuntimeException(__('correo.error.envio', ['e' => (string) $c->error])));

        return $c;
    }

    /**
     * Files attached in the panel to a reply, forward or new e-mail, as [name, bytes, MIME type] for the outgoing e-mail.
     * They are removed from the disk here, sent or not (the e-mail carries them; nothing else keeps them). Only paths
     * under OUTGOING_DIR count: the form's state comes from the browser, and nothing else on the disk may leave.
     *
     * @param  array<mixed>  $paths  FileUpload state
     * @param  array<mixed>  $names  stored path → name the file had on the person's computer
     * @return list<array{0: string, 1: string, 2: string}>
     *
     * @throws RuntimeException together over MAX_OUTGOING_BYTES
     */
    public static function outgoingAttachments(array $paths, array $names = []): array
    {
        $disk = Storage::disk(InboundMail::DISK);
        $paths = array_values(array_filter($paths, fn ($p) => is_string($p) && str_starts_with($p, self::OUTGOING_DIR.'/') && ! str_contains($p, '..')));

        try {
            $files = [];
            foreach (array_filter($paths, fn (string $p) => $disk->exists($p)) as $p) {
                $name = trim((string) preg_replace('/[\x00-\x1F\x7F\/\\\\]+/', ' ', (string) ($names[$p] ?? ''))) ?: basename($p);
                $files[] = [Str::limit($name, 150, ''), (string) $disk->get($p), $disk->mimeType($p) ?: 'application/octet-stream'];
            }
            throw_if(array_sum(array_map(fn (array $f) => strlen($f[1]), $files)) > self::MAX_OUTGOING_BYTES,
                new RuntimeException(__('correo.adjuntar.grande', ['mb' => self::MAX_OUTGOING_BYTES / 1024 / 1024])));

            return $files;
        } finally {
            $disk->delete($paths);
        }
    }

    /**
     * «Asignar»: a staff member of the team takes the message — they see it (body included) in «Asignados a mí», can
     * reply or pass it on, get an e-mail and a panel notice, and the TARMIO task of an «Entrada» item moves to them.
     * $by null: an answer to a reply of theirs that came back to them.
     */
    public static function assign(InboundMail $mail, User $assignee, ?Authenticatable $by, ?string $note = null): void
    {
        throw_if($by !== null && ! InboundMailAccess::canAssign($by, $mail), new RuntimeException(__('correo.error.no_asignar')));
        throw_unless(InboundMailAccess::isTeamStaff($assignee, $mail->team_id), new RuntimeException(__('correo.error.no_es_del_equipo')));
        $mail->forceFill(['assigned_to' => $assignee->getKey(), 'assigned_by' => $by?->getAuthIdentifier(), 'assigned_at' => now(),
            'assignment_note' => filled($note) ? Str::limit(trim((string) $note), 495) : null])->save();
        if ($mail->status === 'entrada') {
            self::entryTask($mail);
        }
        if ($by === null || (string) $by->getAuthIdentifier() !== (string) $assignee->getKey()) {
            self::notifyAssignee($mail, $assignee, $by);
        }
    }

    /**
     * Waiting for an answer («Resumen»): «Entrada» and «Pendiente de revisar» with no reply sent yet — the user's own,
     * plus the unassigned ones for whoever sees the whole inbox. Same team only.
     *
     * @return Builder<InboundMail>
     */
    public static function pendingFor(Authenticatable $user, int|string $teamId): Builder
    {
        $all = InboundMailAccess::canView($user, $teamId);

        return InboundMail::query()->where('team_id', $teamId)->whereIn('status', ['entrada', 'revisar'])->whereNull('archived_at')->whereNull('trashed_at')
            ->whereDoesntHave('replies', fn ($q) => $q->where('status', '!=', 'error'))
            ->where(fn ($q) => $q->where('assigned_to', $user->getAuthIdentifier())->when($all, fn ($q) => $q->orWhereNull('assigned_to')));
    }

    // ── Helpers ─────────────────────────────────────────────────────────────────────────────────────────────────

    /** MessageSending: our e-mails carry a Message-ID we recognise in replies (communication or valuation). */
    public static function stampMessageId(MessageSending $event): void
    {
        $headers = $event->message->getHeaders();
        $value = trim((string) $headers->get(Communications::MAIL_HEADER)?->getBodyAsString());
        if ($value === '') {
            return;
        }
        if ($headers->has('Message-ID')) {
            // already stamped (another listener)
        } elseif (ctype_digit($value)) {
            $headers->addIdHeader('Message-ID', SearchRequests::messageIdFor((int) $value));
        } elseif (preg_match('/^valoracion-(VAL-\d+)$/i', $value, $m)) {
            $headers->addIdHeader('Message-ID', 'clarto-val-'.strtoupper($m[1]).'.'.Str::lower(Str::random(12)).'@'.Str::after(SearchRequests::messageIdFor(0), '@'));
        }

        // A reply from «Correo entrante»: threads under the message it answers.
        $c = ctype_digit($value) && ! $headers->has('In-Reply-To') ? Communication::query()->find((int) $value) : null;
        $mail = $c?->related_type === (new InboundMail())->getMorphClass() ? InboundMail::query()->find($c->related_id) : null;
        if (filled($mail?->message_id)) {
            $strip = fn (string $id) => trim($id, '<>');
            $headers->addIdHeader('In-Reply-To', $strip((string) $mail->message_id));
            $headers->addIdHeader('References', array_map($strip, array_slice(array_values(array_unique([...self::messageIds((string) $mail->references), (string) $mail->message_id])), -10)));
        }
    }

    public static function isAutomatic(MimeMessage $msg, ?string $from): bool
    {
        $auto = Str::lower(trim((string) $msg->header('Auto-Submitted')));
        $type = Str::lower((string) $msg->header('Content-Type'));

        return ($auto !== '' && $auto !== 'no')
            || filled($msg->header('X-Autoreply')) || filled($msg->header('X-Autorespond'))
            || (bool) preg_match('/^\s*auto[_-]?reply/i', (string) $msg->header('Precedence'))
            || str_contains($type, 'multipart/report') || str_contains($type, 'disposition-notification') || str_contains($type, 'delivery-status')
            || (bool) preg_match('/^(mailer-daemon|postmaster|no-?reply-?dsn)@/i', (string) $from)
            || (bool) preg_match('/^\s*(le[ií]do|read|entregado|delivered|undeliverable|undelivered|no entregado|mail delivery failed|returned mail|delivery status notification|respuesta autom[aá]tica|automatic reply|auto(matic)?[- ]?reply|out of office|fuera de la oficina|ausente)\b/iu', (string) $msg->header('Subject'));
    }

    /** Where an inline image («cid:…», often with «@») points once stored: the sanitizer drops «cid:» URLs, «.invalid» never resolves, and the viewer swaps it for the attachment. */
    public const CID_URL = 'https://cid.invalid/';

    private static function cidToUrl(string $html): string
    {
        return (string) preg_replace_callback('#(src\s*=\s*["\']?)cid:([^"\'\s>]+)#i', fn (array $m) => $m[1].self::CID_URL.rawurlencode(html_entity_decode($m[2])), $html);
    }
    public static function sanitize(string $html): string
    {
        $config = (new HtmlSanitizerConfig())->allowSafeElements()->allowLinkSchemes(['https', 'http', 'mailto'])
            ->allowMediaSchemes(['data', 'cid', 'https'])->allowRelativeMedias(false)->allowRelativeLinks(false)
            ->forceAttribute('a', 'rel', 'noopener noreferrer nofollow')->forceAttribute('a', 'target', '_blank')->withMaxInputLength(2_000_000);

        // Images on the web stay (senders' footers, logos), except 1×1 / 0×0 «tracking pixels»; the viewer decides whether to load them.
        return (string) preg_replace('#<img\b(?=[^>]*\b(?:width|height)\s*=\s*"?[01](?:px)?"?[\s/>])[^>]*>#i', '', (new HtmlSanitizer($config))->sanitize($html));
    }

    /** Days a message stays in the «Papelera» before it is deleted for good. */
    public const TRASH_DAYS = 30;

    /** Deletes copies past the retention (advertising and automatic ones after SHORT_RETENTION days) and the old «Papelera». */
    public static function purge(InboundMailSettings $s): int
    {
        $n = 0;
        InboundMail::query()->where('team_id', $s->team_id)
            ->where(fn ($q) => $q->where('created_at', '<', now()->subDays(max(30, (int) $s->retention_days)))
                ->orWhere(fn ($q) => $q->whereIn('category', ['publicidad', 'automatico'])->where('created_at', '<', now()->subDays(InboundMailSettings::SHORT_RETENTION)))
                ->orWhere('trashed_at', '<', now()->subDays(self::TRASH_DAYS)))
            ->lazyById()->each(function (InboundMail $m) use (&$n): void {
                $m->delete();
                $n++;
            });

        return $n;
    }

    private static function review(InboundMail $mail, string $reason, ?string $suggested, ?string $area): bool
    {
        $mail->forceFill(['status' => 'revisar', 'reason' => $reason, 'suggested_category' => $suggested, 'suggested_area' => $area])->save();

        return false;
    }

    private static function toRequests(InboundMail $mail): string
    {
        return SearchRequests::inboundMail([
            'from' => (string) $mail->from_email, 'subject' => $mail->subject, 'text' => $mail->text_body, 'message_id' => $mail->message_id,
            'in_reply_to' => $mail->in_reply_to, 'references' => $mail->references, 'auto_submitted' => $mail->is_auto ? 'auto-replied' : null,
        ], $mail->team_id);
    }

    private static function toTimeline(InboundMail $mail, ?int $partyId, ?Model $related): ?Communication
    {
        $key = self::idempotencyKey($mail);
        if ($c = Communication::query()->where('idempotency_key', $key)->first()) {
            return $c;
        }
        $text = trim((string) $mail->text_body);

        return Communications::record($mail->team_id, 'email', Communication::IN, array_filter([
            'email' => $mail->from_email, 'subject' => Str::limit((string) $mail->subject, 240) ?: null,
            'body' => $text !== '' ? Str::limit($text, 20000) : '['.__('Message without text').']', 'status' => 'recibido', 'sent_at' => $mail->sent_at ?? now(),
            'source' => 'correo', 'idempotency_key' => $key, 'provider_id' => $mail->message_id ? Str::limit($mail->message_id, 180, '') : null,
            'party_id' => $partyId, 'related' => $related,
        ], fn ($v) => $v !== null));
    }

    /** Same key as the «Solicitudes» forwarder: a message seen by both paths is logged once. */
    private static function idempotencyKey(InboundMail $mail): string
    {
        return 'in-mail:'.$mail->team_id.':'.sha1($mail->message_id ?? Str::lower(trim((string) $mail->from_email)).trim((string) $mail->subject).trim((string) $mail->text_body));
    }

    private static function communicationId(InboundMail $mail): ?int
    {
        $id = Communication::query()->where('idempotency_key', self::idempotencyKey($mail))->value('id');

        return $id === null ? null : (int) $id;
    }

    /**
     * An «Entrada» item nobody has yet goes to the person in charge of its area (Ajustes → «Responsable de cada área»,
     * else the one of «Otros»; nobody: it stays unassigned, as before). They are told once per message — WhatsApp through
     * Responsible::whatsApp (number in «Informe semanal → Socios»; e-mail when there is none) and a panel notice — with
     * sender, subject and link, never the body.
     */
    private static function autoAssign(InboundMail $mail): void
    {
        $owner = $mail->assigned_to === null ? InboundMailSettings::forTeam($mail->team_id)->ownerFor($mail->area ?? $mail->category) : null;
        if ($owner === null) {
            return;
        }
        $mail->forceFill(['assigned_to' => $owner->getKey(), 'assigned_by' => null, 'assigned_at' => now(), 'assignment_note' => null])->save();
        $team = Team::query()->find($mail->team_id);
        $url = rescue(fn () => InboundMailInbox::getUrl(['bandeja' => 'mios'], panel: 'admin', tenant: $team), url('/admin'), report: false);
        $area = $mail->area ? $mail->areaLabel() : $mail->categoryLabel();
        $title = __('correo.asignacion.auto_asunto', ['area' => $area, 'n' => $mail->getKey()]);
        $body = __('correo.asignacion.auto', ['area' => $area, 'n' => $mail->getKey(), 'de' => $mail->sender(),
            'asunto' => Str::limit(trim((string) $mail->subject) ?: __('correo.sin_asunto'), 150), 'url' => $url]);

        if (Responsible::whatsApp($mail->team_id, $owner, $body, 'correo-asignado:'.$mail->getKey().':'.$owner->getKey()) !== null) {
            rescue(fn () => Mail::raw($body, fn ($m) => $m->to((string) $owner->email)->subject($title)), report: true);   // no WhatsApp for them
        }
        rescue(fn () => Notification::make()->title($title)->body($body)->icon('heroicon-o-envelope-open')
            ->actions([Action::make('abrir')->label(__('correo.accion.abrir'))->url($url)])->sendToDatabase($owner), report: true);
    }

    private static function entryTask(InboundMail $mail): void
    {
        $settings = InboundMailSettings::forTeam($mail->team_id);
        $team = Team::query()->find($mail->team_id);
        $owner = ($mail->assigned_to !== null ? User::query()->whereKey($mail->assigned_to)->value('email') : null)
            ?? $settings->ownerFor($mail->area ?? $mail->category)?->email ?? User::query()->whereKey($team?->user_id)->value('email');
        $url = rescue(fn () => InboundMailInbox::getUrl(panel: 'admin', tenant: $team), url('/admin'), report: false);
        // Only the category, area and number leave Liberu (no sender, no subject).
        rescue(fn () => TarmioTask::sync($mail, 'correo_entrada', 'Correo entrante · '.$mail->categoryLabel().($mail->area ? ' · '.$mail->areaLabel() : '').' · #'.$mail->getKey(),
            $owner, now()->addWeekday(), $url), report: true);
    }

    /** E-mail and panel notice to the new assignee: number, category and note only (no sender, no subject, no body). */
    private static function notifyAssignee(InboundMail $mail, User $assignee, ?Authenticatable $by): void
    {
        $team = Team::query()->find($mail->team_id);
        $url = rescue(fn () => InboundMailInbox::getUrl(['bandeja' => 'mios'], panel: 'admin', tenant: $team), url('/admin'), report: false);
        $what = '#'.$mail->getKey().' · '.$mail->categoryLabel().($mail->area ? ' · '.$mail->areaLabel() : '');
        $title = $by !== null ? __('correo.asignacion.asunto', ['n' => $mail->getKey()]) : __('correo.asignacion.asunto_respuesta', ['n' => $mail->getKey()]);
        $body = ($by !== null ? __('correo.asignacion.texto', ['quien' => $by->name ?? '', 'que' => $what]) : __('correo.asignacion.texto_respuesta', ['que' => $what]))
            .(filled($mail->assignment_note) && $by !== null ? "\n".__('correo.asignacion.nota', ['nota' => $mail->assignment_note]) : '');

        rescue(fn () => Mail::raw($body."\n\n".__('correo.asignacion.abrir', ['url' => $url]), fn ($m) => $m->to((string) $assignee->email)->subject($title)), report: true);
        rescue(fn () => Notification::make()->title($title)->body($body)->icon('heroicon-o-envelope-open')
            ->actions([Action::make('abrir')->label(__('correo.accion.abrir'))->url($url)])->sendToDatabase($assignee), report: true);
    }

    private static function replySubject(InboundMail $mail): string
    {
        $subject = trim((string) $mail->subject) ?: __('correo.sin_asunto');

        return preg_match('/^\s*(re|rv|aw)\s*:/i', $subject) ? $subject : 'Re: '.$subject;
    }

    /**
     * The message answered, quoted under the reply (as mail programs do).
     *
     * @return array{0: string, 1: string} text, HTML
     */
    private static function quote(InboundMail $mail): array
    {
        $original = Str::limit(trim(str_replace("\r\n", "\n", (string) $mail->text_body)), 5000);
        $intro = __('correo.respuesta.cita', ['fecha' => ($mail->sent_at ?? $mail->created_at)?->timezone('Europe/Madrid')->format('d/m/Y H:i'), 'de' => $mail->sender()]);

        return [
            $intro."\n".implode("\n", array_map(fn (string $l) => '> '.$l, explode("\n", $original))),
            '<p style="color:#666">'.e($intro).'</p><blockquote style="margin:0 0 0 .8ex;border-left:2px solid #ccc;padding-left:1ex;color:#555">'.nl2br(e($original), false).'</blockquote>',
        ];
    }

    /** Plain-text part of an HTML reply: paragraphs and line breaks kept, lists as dashes, links as «text (url)». */
    public static function htmlToText(string $html): string
    {
        $t = (string) preg_replace('#<a\s[^>]*href="([^"]+)"[^>]*>(.*?)</a>#is', '$2 ($1)', $html);
        $t = (string) preg_replace(['#<br\s*/?>#i', '#</(p|div|h[1-6]|tr|blockquote|ul|ol|table)>#i', '#<li[^>]*>#i', '#</(li)>#i', '#</t[dh]>#i'], ["\n", "\n", '- ', "\n", "\t"], $t);
        $t = html_entity_decode(strip_tags($t), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $t = (string) preg_replace(['/[ \t]+\n/', '/\n{3,}/'], ["\n", "\n\n"], str_replace("\u{a0}", ' ', $t));

        return trim((string) preg_replace('/ \(mailto:[^)]+\)/', '', $t));   // «info@clarto.es (mailto:info@clarto.es)» → the address once
    }

    private static function isOwner(int $partyId): bool
    {
        return OwnerProfile::query()->where('party_id', $partyId)->exists()
            || Party::query()->whereKey($partyId)->get()->contains(fn (Party $p) => in_array($p->getRawOriginal('type'), ['vendor', 'landlord'], true));
    }

    /** @return list<string> "<id@host>" values */
    private static function messageIds(string $headers): array
    {
        preg_match_all('/<[^<>\s]+>/', $headers, $m);

        return array_values(array_unique($m[0]));
    }

    private static function firstId(string $header): ?string
    {
        return self::messageIds($header)[0] ?? (trim($header) !== '' ? '<'.trim($header, " <>\t").'>' : null);
    }
}
