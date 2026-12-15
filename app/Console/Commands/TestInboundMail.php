<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Collaborators\Collaborator;
use App\Communications\Communications;
use App\Filament\Pages\InboundMailInbox;
use App\Filament\Pages\InboundMailSettingsPage;
use App\Filament\Widgets\InboundMailPendingStats;
use App\Filament\Widgets\InboundMailPendingTable;
use App\Http\Controllers\InboundMailAttachmentController;
use App\InboundMail\ImapMailbox;
use Carbon\Carbon;
use App\InboundMail\InboundMail;
use App\InboundMail\InboundMailAccess;
use App\InboundMail\InboundMailRule;
use App\InboundMail\InboundMails;
use App\InboundMail\InboundMailSettings;
use App\InboundMail\MailClassifier;
use App\InboundMail\MailSignature;
use App\InboundMail\RecipientSearch;
use App\InboundMail\MimeMessage;
use App\InboundMail\OpenRouterMailClassifier;
use App\InboundMail\ReplyRewriter;
use App\Models\AiSetting;
use App\Models\Communication;
use App\Models\User;
use App\Models\WhatsAppLine;
use App\Modules\ClartoModules;
use App\Owners\Responsible;
use App\SearchRequests\SearchRequest;
use App\SearchRequests\SearchRequests;
use App\Tarmio\TarmioTask;
use App\Valuations\ValuationRequest;
use App\WeeklyReport\WeeklySettings;
use Filament\Actions\ActionGroup;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\Section;
use Illuminate\Console\Command;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Liberu\Foundation\ModuleManager\ModuleActivations;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\RealEstate\Parties\Models\Party;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\Mime\Email;
use Throwable;

/**
 * «Correo entrante» end to end with a FAKE mailbox (canned IMAP server on a local socket pair: the real client code
 * talks to it), fake AI (Http::fake) and simulated TARMIO, fictitious people only. Nothing is kept (rolled back).
 *
 *   php artisan clarto:correo-prueba
 */
final class TestInboundMail extends Command
{
    protected $signature = 'clarto:correo-prueba';

    protected $description = 'Test inbound mail triage with a fake IMAP mailbox and fake AI (nothing is kept)';

    private int $pass = 0;

    private int $fail = 0;

    /** @var list<string> user messages sent to the AI */
    private array $aiPrompts = [];

    /** @var array<string, array<string, mixed>> AI answer by a word of the subject */
    private array $aiAnswers = [];

    /** @var list<string> model of every AI request */
    private array $aiModels = [];

    /** @var list<array{system: string, user: string, model: string}> requests of «Volver a redactar con IA» */
    private array $rewritePrompts = [];

    /** The free tier answers 429 (rate limit). */
    private bool $aiDown = false;

    /** @var list<string> models withdrawn from the free tier (404) */
    private array $missingModels = [];

    /** @var list<string> every line the fake IMAP server received */
    private array $imapLog = [];

    private const WAHA = 'http://waha.prueba-correo.test:3000';

    /** @var list<array<string, mixed>> WhatsApps the simulated WAHA received (notices to the person in charge of an area) */
    private array $whatsappSent = [];

    public function handle(): int
    {
        // GHL configured on purpose: collaborators and property requests must never reach it (owner decision).
        config(['mail.default' => 'array', 'queue.default' => 'sync', 'tarmio.driver' => 'simulado', 'app.staff_only' => false, 'ghl.token' => 'clave-prueba', 'correo-entrante.ai_pause_minutes' => 10,
            'whatsapp.url' => self::WAHA, 'whatsapp.api_key' => 'clave-prueba']);
        Cache::forget(InboundMails::AI_PAUSE);
        Http::fake(['openrouter.ai/*' => function (ClientRequest $r) {
            if (! str_contains($r->url(), 'chat/completions')) {
                return Http::response(['data' => []]);
            }
            $model = (string) data_get($r->data(), 'model');
            $system = (string) data_get($r->data(), 'messages.0.content');
            if (str_contains($system, 'Reescribes')) {   // «Volver a redactar con IA»
                $this->rewritePrompts[] = ['system' => $system, 'user' => (string) data_get($r->data(), 'messages.1.content'), 'model' => $model];

                return Http::response(['model' => $model, 'choices' => [['message' => ['content' => 'Versión '.count($this->rewritePrompts).": Gracias por escribirnos.\n\nTe llamo al [dato 1] mañana."]]]]);
            }
            $this->aiModels[] = $model;
            if ($this->aiDown) {
                return Http::response(['error' => ['message' => 'Rate limit exceeded: free-models-per-min']], 429);
            }
            if (in_array($model, $this->missingModels, true)) {
                return Http::response(['error' => ['message' => 'No endpoints found for '.$model]], 404);
            }
            $prompt = (string) data_get($r->data(), 'messages.1.content');
            $this->aiPrompts[] = $prompt;
            $answer = collect($this->aiAnswers)->first(fn ($a, string $word) => str_contains($prompt, $word)) ?? ['categoria' => 'otros', 'confianza' => 0.3];

            return Http::response(['model' => $model, 'choices' => [['message' => ['content' => json_encode($answer)]]]]);
        }, self::WAHA.'/*' => function (ClientRequest $r) {   // simulated WAHA: nothing reaches a real number
            if (str_ends_with(parse_url($r->url(), PHP_URL_PATH) ?: '', '/api/sendText')) {
                $this->whatsappSent[] = $r->data();

                return Http::response(['id' => 'true_'.($r->data()['chatId'] ?? '').'_PRUEBA'], 201);
            }

            return Http::response(['name' => 'default', 'status' => 'WORKING', 'me' => ['id' => '34960000000@c.us']]);
        }, '*/contacts/?locationId=*' => Http::response(['contacts' => [   // simulated GHL contact search («Para» of new e-mails)
            ['contactName' => 'Fontanería Ficticia SL', 'email' => 'Facturas@Fontaneria-Ficticia.test'],
            ['firstName' => 'Clienta', 'lastName' => 'Ficticia', 'email' => 'clienta@ficticia.test'],
            ['contactName' => 'Sin correo', 'email' => null],
        ]]), '*' => Http::response([], 404)]);
        app()->instance(ClartoModules::CHOICES, ['clarto-correo' => true, 'clarto-solicitudes' => true, 'clarto-colaboradores' => true, 'clarto-whatsapp' => true] + app(ModuleActivations::class)->all());

        DB::beginTransaction();
        try {
            $this->scenarios();
        } catch (Throwable $e) {
            $this->check('sin excepciones inesperadas', false, $e::class.': '.$e->getMessage().' @ '.basename($e->getFile()).':'.$e->getLine());
        } finally {
            $paths = InboundMail::query()->pluck('attachments')->flatten(1)->pluck('path')->filter()->all();
            DB::rollBack();
            Cache::forget(InboundMails::AI_PAUSE);
            Storage::disk(InboundMail::DISK)->delete($paths);
            Auth::logout();
        }
        $this->line(sprintf('RESULT: %d passed, %d failed (IMAP, AI and TARMIO simulated; database rolled back)', $this->pass, $this->fail));

        return $this->fail === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function scenarios(): void
    {
        $team = Team::query()->oldest('id')->firstOrFail();
        $teamId = (int) $team->getKey();
        $staff = User::query()->findOrFail($team->user_id);
        $tag = Str::lower(Str::random(6));
        // Real inbound mail may already exist: hide it (rolled back) so the scenarios start empty and the
        // cleanup in handle() only deletes the attachments these scenarios wrote.
        InboundMail::query()->delete();
        InboundMailSettings::query()->delete();
        // People in charge of two areas (fictitious): Extranjería with a WhatsApp in «Informe semanal → Socios», official notices without one.
        $extOwner = $this->user('Responsable Extranjería Ficticia', $team, 'staff');
        $adminOwner = $this->user('Responsable Notificaciones Ficticia', $team, 'staff');
        WeeklySettings::forTeam($teamId)->fill(['partners' => [['user_id' => $extOwner->getKey(), 'area' => null, 'whatsapp' => '+34600000177', 'idioma' => 'es']]])->save();
        WhatsAppLine::forTeam($teamId)->forceFill(['status' => WhatsAppLine::WORKING])->save();
        InboundMailSettings::query()->create(['team_id' => $teamId, 'polling' => true, 'interval_minutes' => 5, 'ai' => true, 'ai_model' => 'prueba/gratis:free',
            'area_owners' => ['extranjeria' => (int) $extOwner->getKey(), 'administracion' => (int) $adminOwner->getKey()]]);
        AiSetting::current()->forceFill(['provider' => 'openrouter', 'openrouter_api_key' => 'clave-prueba', 'opencode_api_key' => null, 'opencode_model' => null, 'translation_model' => 'modelo/traduccion', 'writing_model' => 'modelo/redaccion',
            'paid_fallback_model' => 'pago/modelo-prueba', 'paid_fallback_authorized' => true])->save();
        $this->check('módulo «Correo entrante» registrado e implementado', in_array('correo', ClartoModules::keys(), true) && ClartoModules::isImplemented('correo'));

        // ── MIME reader ────────────────────────────────────────────────────────────────────────────────────────
        $m = MimeMessage::parse($this->message(['From' => '=?UTF-8?Q?Jos=C3=A9_Ficticio?= <jose.ficticio@example.test>', 'Subject' => '=?UTF-8?B?w5NyZGVuIGRlIHBydWViYQ==?='],
            'multipart', [['text/plain; charset=ISO-8859-1', 'quoted-printable', "Se=F1or, adjunto el plano.\n"], ['application/pdf', 'base64', base64_encode('%PDF-1.4 prueba'), "attachment; filename*=UTF-8''plano%20n%C3%BAmero%201.pdf"]]));
        $this->check('MIME: cabeceras codificadas, texto en ISO-8859-1 y adjunto con nombre RFC 2231',
            $m->from() === ['jose.ficticio@example.test', 'José Ficticio'] && $m->header('Subject') === 'Órden de prueba' && trim($m->text) === 'Señor, adjunto el plano.'
            && ($m->attachments[0]['name'] ?? '') === 'plano número 1.pdf' && ($m->attachments[0]['content'] ?? '') === '%PDF-1.4 prueba', json_encode([$m->from(), $m->header('Subject'), $m->text, $m->attachments[0]['name'] ?? null]));

        // ── Fixtures (fictitious) ──────────────────────────────────────────────────────────────────────────────
        $collabUser = User::query()->create(['name' => 'Colaboradora Ficticia', 'email' => "colab.{$tag}@example.test"]);
        $collab = Collaborator::query()->create(['team_id' => $teamId, 'kind' => 'persona', 'name' => 'Colaboradora Ficticia', 'email' => "colab.{$tag}@example.test",
            'locale' => 'es', 'user_id' => $collabUser->getKey(), 'status' => Collaborator::ACTIVE]);
        Auth::login($staff);
        $request = SearchRequest::query()->create(['team_id' => $teamId, 'title' => 'Piso de prueba para cliente ficticio', 'operation' => 'compra', 'property_type' => 'piso', 'municipality' => 'Valencia']);
        SearchRequests::addRecipients($request, [$collab->getKey()], $staff);
        $request->forceFill(['status' => 'abierta', 'respond_by' => now()->addDays(10)])->save();
        $request->recipients()->update(['status' => 'enviada', 'sent_at' => now()]);
        Auth::logout();

        $valuation = ValuationRequest::query()->create(['request_id' => (string) Str::uuid(), 'reference' => 'VAL-9'.random_int(10000, 99999), 'team_id' => $teamId, 'status' => 'entregada',
            'property' => ['municipio' => 'Valencia'], 'contact' => ['nombre' => 'Propietaria Ficticia', 'email' => "propietaria.{$tag}@example.test"]]);
        $sentToOwner = Communications::record($teamId, 'email', Communication::OUT, ['email' => "propietaria.{$tag}@example.test", 'subject' => 'Tu valoración', 'body' => 'Informe', 'source' => 'valoraciones', 'related' => $valuation]);
        $client = Party::query()->forceCreate(['team_id' => $teamId, 'created_by' => $staff->getKey(), 'type' => 'buyer', 'name' => 'Cliente Ficticio', 'email' => "cliente.{$tag}@example.test"]);

        // Our valuation e-mails get a Message-ID that replies point back to.
        $email = (new Email())->from('info@example.test')->to('x@example.test')->subject('x')->text('x');
        $email->getHeaders()->addTextHeader(Communications::MAIL_HEADER, 'valoracion-'.$valuation->reference);
        InboundMails::stampMessageId(new MessageSending($email));
        $valMsgId = '<'.$email->getHeaders()->get('Message-ID')?->getBodyAsString().'>';
        $valMsgId = '<'.trim($valMsgId, '<>').'>';
        $this->check('Message-ID propio en los correos de valoración', str_starts_with($valMsgId, '<clarto-val-'.$valuation->reference.'.'), $valMsgId);

        // ── First poll: cursor at the newest message, history not imported ─────────────────────────────────────
        $r = InboundMails::poll($this->imap(777, 101, null, []), force: true);
        $s = InboundMailSettings::forTeam($teamId);
        $this->check('primera lectura: cursor en el último correo, sin importar el histórico', $r['estado'] === 'ok' && (int) $s->uidvalidity === 777 && (int) $s->last_uid === 100 && InboundMail::query()->doesntExist(), json_encode($r));

        // ── Second poll: one message per scenario ──────────────────────────────────────────────────────────────
        $this->aiAnswers = [
            'renovación' => ['categoria' => 'consulta', 'area' => 'extranjeria', 'confianza' => 0.92],
            'propuesta comercial' => ['categoria' => 'proveedor', 'confianza' => 0.4],
        ];
        $msgs = [
            101 => $this->message(['From' => "Colaboradora <colab.{$tag}@example.test>", 'Subject' => 'Re: Búsqueda '.$request->reference, 'Message-ID' => "<sol-{$tag}@example.test>"],
                'text', "Tengo un piso en Benimaclet de 95 m² por 240.000 €.\n\n> Mensaje anterior citado"),
            102 => $this->message(['From' => "propietaria.{$tag}@example.test", 'Subject' => 'Re: Tu valoración', 'Message-ID' => "<val-{$tag}@example.test>", 'In-Reply-To' => $valMsgId],
                'text', 'Gracias, ¿podemos hablar del precio?'),
            103 => $this->message(['From' => "Persona Nueva <nueva.{$tag}@example.test>", 'Subject' => 'Consulta renovación de residencia', 'Message-ID' => "<nueva-{$tag}@example.test>"],
                'text', "Hola, necesito la renovación de mi tarjeta. Mi teléfono es 600 123 456, NIE X1234567L, IBAN ES91 2100 0418 4502 0005 1332 y escribidme a otra.{$tag}@example.test"),
            104 => $this->message(['From' => "ofertas@tienda-{$tag}.example", 'Subject' => '¡Descuentos de invierno!', 'Message-ID' => "<pub-{$tag}@example.test>", 'List-Unsubscribe' => '<mailto:baja@tienda.example>'],
                'text', 'Solo hoy 50 %.'),
            105 => $this->message(['From' => "comercial@proveedor-{$tag}.example", 'Subject' => 'Nuestra propuesta comercial', 'Message-ID' => "<amb-{$tag}@example.test>"],
                'multipart', [['text/plain; charset=UTF-8', '8bit', "Le enviamos nuestra tarifa.\n"], ['application/pdf', 'base64', base64_encode('%PDF-1.4 tarifa'), 'attachment; filename="tarifa.pdf"']]),
            106 => $this->message(['From' => "Colaboradora <colab.{$tag}@example.test>", 'Subject' => 'Respuesta automática: fuera de la oficina', 'Message-ID' => "<auto-{$tag}@example.test>",
                'Auto-Submitted' => 'auto-replied'], 'text', 'Estoy fuera hasta el lunes. '.$request->reference),
            107 => $this->message(['From' => "cliente.{$tag}@example.test", 'Subject' => 'Documentación del expediente', 'Message-ID' => "<cli-{$tag}@example.test>"], 'text', 'Os adjunto lo pedido.'),
        ];
        $box = $this->imap(777, 108, array_keys($msgs), $msgs);
        $r = InboundMails::poll($box, force: true);
        $get = fn (string $id) => InboundMail::query()->where('team_id', $teamId)->where('message_id', "<{$id}-{$tag}@example.test>")->first();
        $this->check('segunda lectura: 7 correos nuevos, cursor en el último', $r['estado'] === 'ok' && ($r['nuevos'] ?? 0) === 7 && (int) InboundMailSettings::forTeam($teamId)->last_uid === 107, json_encode($r));

        $sol = $get('sol');
        $this->check('respuesta a solicitud (referencia SOL-) vinculada a la solicitud', $sol?->status === 'enrutado' && $sol->route === 'solicitud_vinculada' && $sol->category === 'solicitud'
            && $request->responses()->where('collaborator_id', $collab->getKey())->where('channel', 'email')->exists(), $sol?->status.' '.$sol?->route.' '.$sol?->reason);

        $val = $get('val');
        $valComm = $val?->communication_id ? Communication::query()->find($val->communication_id) : null;
        $this->check('respuesta de propietario a la valoración (hilo) en su cronología', $val?->route === 'cronologia' && $val->category === 'propietario' && $val->method === 'hilo'
            && $valComm?->direction === Communication::IN && $valComm->related_type === $valuation->getMorphClass() && (string) $valComm->related_id === (string) $valuation->getKey(), $val?->route.' '.$val?->reason);

        $new = $get('nueva');
        $task = TarmioTask::query()->where('source_type', (new InboundMail())->getMorphClass())->where('source_id', $new?->getKey())->first();
        $this->check('consulta nueva → «Entrada» de Extranjería clasificada por IA', $new?->status === 'entrada' && $new->category === 'consulta' && $new->area === 'extranjeria' && $new->method === 'ia', $new?->status.' '.$new?->reason);
        $this->check('…con tarea TARMIO al responsable del área (sin remitente ni asunto)', $task !== null && $task->assignee_email === Str::lower($extOwner->email)
            && ! str_contains($task->title, 'renovación') && ! str_contains($task->title, 'nueva.'), (string) $task?->title);
        $wa = collect($this->whatsappSent)->filter(fn (array $m) => str_contains((string) ($m['text'] ?? ''), '#'.$new?->getKey().')'))->values();
        $text = (string) ($wa[0]['text'] ?? '');
        $this->check('…asignada sola al responsable de Extranjería (asignación del buzón, sin «asignado por»)', (int) $new?->assigned_to === (int) $extOwner->getKey()
            && $new->assigned_by === null && $new->assigned_at !== null && InboundMails::pendingFor($extOwner, $teamId)->whereKey($new->getKey())->exists(), json_encode([$new?->assigned_to, $extOwner->getKey()]));
        $this->check('…aviso por WhatsApp (WAHA simulado) a su número de Socios: remitente, asunto y enlace al panel, sin el texto del correo', $wa->count() === 1
            && ($wa[0]['chatId'] ?? '') === '34600000177@c.us' && str_contains($text, "nueva.{$tag}@example.test") && str_contains($text, 'Consulta renovación de residencia')
            && str_contains($text, '/correo-entrante') && ! preg_match('/necesito|600 123 456|X1234567L|ES91/', $text), $text);
        $this->check('…y aviso en el panel', DB::table('notifications')->where('notifiable_id', $extOwner->getKey())->where('notifiable_type', $extOwner->getMorphClass())
            ->where('data', 'like', '%#'.$new?->getKey().'%')->count() === 1);
        $sentBefore = count($this->whatsappSent);
        InboundMails::route($new->fresh(), 'consulta', 'extranjeria');   // classified again: already assigned, no second notice
        Responsible::whatsApp($teamId, $extOwner, $text, 'correo-asignado:'.$new->getKey().':'.$extOwner->getKey());   // same key: never twice
        $this->check('…una sola vez: volver a clasificarlo o repetir el aviso no envía otro WhatsApp ni cambia la asignación', count($this->whatsappSent) === $sentBefore
            && (int) $new->fresh()->assigned_to === (int) $extOwner->getKey(), (string) (count($this->whatsappSent) - $sentBefore));
        $prompt = collect($this->aiPrompts)->first(fn (string $p) => str_contains($p, 'renovación')) ?? '';
        $this->check('la IA usa el modelo gratuito elegido para el correo (no el de traducción)', $this->aiModels !== [] && collect($this->aiModels)->every(fn ($m) => $m === 'prueba/gratis:free')
            && $new?->ai_model === 'prueba/gratis:free', implode(',', $this->aiModels));
        $this->check('a la IA solo van asunto y extracto sin datos personales', $prompt !== '' && ! preg_match('/600 123 456|X1234567L|ES91|@example\.test|nueva\./', $prompt)
            && str_contains($prompt, '[número]') && str_contains($prompt, '[documento]'), $prompt);

        $pub = $get('pub');
        $this->check('publicidad archivada en el panel sin llamar a la IA', $pub?->status === 'archivado' && $pub->category === 'publicidad'
            && collect($this->aiPrompts)->doesntContain(fn (string $p) => str_contains($p, 'Descuentos')), $pub?->status.' '.$pub?->category);

        $amb = $get('amb');
        $this->check('ambiguo (confianza baja) → «Pendiente de revisar» con la categoría sugerida', $amb?->status === 'revisar' && $amb->suggested_category === 'proveedor' && $amb->reason === 'baja_confianza', $amb?->status.' '.$amb?->reason);
        $file = $amb?->attachments[0] ?? null;
        $this->check('adjunto guardado en el disco privado', $file !== null && $file['name'] === 'tarifa.pdf' && Storage::disk(InboundMail::DISK)->get((string) $file['path']) === '%PDF-1.4 tarifa');

        $auto = $get('auto');
        $this->check('respuesta automática reconocida: archivada y no cuenta como respuesta', $auto?->status === 'archivado' && $auto->category === 'automatico'
            && $request->responses()->count() === 1 && $request->events()->where('action', 'acuse')->exists(), $auto?->status.' '.$request->responses()->count());

        $cli = $get('cli');
        $this->check('cliente con expediente → su cronología', $cli?->route === 'cronologia' && $cli->category === 'cliente' && (int) $cli->party_id === (int) $client->getKey()
            && Communication::query()->whereKey($cli->communication_id)->where('party_id', $client->getKey())->exists(), $cli?->route.' '.$cli?->reason);

        // ── The mailbox is never modified ──────────────────────────────────────────────────────────────────────
        $commands = array_map(fn (string $l) => preg_replace('/^A\d+ /', '', $l), $this->imapLog);
        $readOnly = collect($commands)->every(fn (string $c) => (bool) preg_match('/^(EXAMINE "INBOX"|UID SEARCH (UID \d+:\*|SINCE \S+)|UID FETCH \d+ \(BODY\.PEEK\[\]\)|LOGOUT)$/', $c));
        $this->check('buzón intacto: solo EXAMINE (solo lectura), búsqueda y BODY.PEEK', $readOnly && count($commands) > 3 && ! preg_grep('/STORE|EXPUNGE|MOVE|COPY|DELETE|SELECT|APPEND|\\\\Seen/i', $commands), implode(' | ', $commands));
        $refused = false;
        try {
            (fn () => $this->command('UID STORE 101 +FLAGS (\Seen)'))->call($box);
        } catch (\LogicException) {
            $refused = true;
        }
        $this->check('el cliente IMAP rechaza cualquier orden que modifique el buzón', $refused);

        // ── Idempotent re-poll (UIDVALIDITY changed: re-reads since the last poll) ─────────────────────────────
        $before = [InboundMail::query()->count(), Communication::query()->count(), $request->responses()->count(), TarmioTask::query()->count()];
        $r = InboundMails::poll($this->imap(778, 108, array_keys($msgs), $msgs), force: true);
        $this->check('volver a leer los mismos correos no duplica nada', $r['estado'] === 'ok' && ($r['nuevos'] ?? -1) === 0
            && $before === [InboundMail::query()->count(), Communication::query()->count(), $request->responses()->count(), TarmioTask::query()->count()], json_encode([$r, $before]));

        // ── Review: correct → routed, and becomes a rule for the domain ────────────────────────────────────────
        $sentBefore = count($this->whatsappSent);
        InboundMails::correct($amb, 'administracion', null, null, InboundMailRule::DOMAIN, $staff);
        $amb->refresh();
        $this->check('corregir desde «Pendiente de revisar» la envía a «Entrada» con tarea', $amb->status === 'entrada' && $amb->category === 'administracion' && $amb->method === 'manual'
            && TarmioTask::query()->where('source_id', $amb->getKey())->where('source_type', $amb->getMorphClass())->value('assignee_email') === Str::lower($adminOwner->email));
        $mailNotice = app('mail.manager')->mailer('array')->getSymfonyTransport()->messages()->map(fn ($m) => $m->getOriginalMessage())
            ->first(fn (Email $m) => $m->getTo()[0]->getAddress() === $adminOwner->email && str_contains((string) $m->getSubject(), '#'.$amb->getKey()));
        $this->check('responsable sin WhatsApp en Socios: se le asigna igual y el aviso le llega por correo', (int) $amb->assigned_to === (int) $adminOwner->getKey()
            && count($this->whatsappSent) === $sentBefore && $mailNotice !== null && str_contains((string) $mailNotice->getTextBody(), 'Nuestra propuesta comercial'));
        $calls = count($this->aiPrompts);
        $next = InboundMails::ingest($teamId, $this->message(['From' => "facturas@proveedor-{$tag}.example", 'Subject' => 'Requerimiento', 'Message-ID' => "<regla-{$tag}@example.test>"], 'text', 'Texto.'));
        $this->check('la corrección se convierte en regla de dominio (sin IA)', $next->category === 'administracion' && $next->method === 'regla' && count($this->aiPrompts) === $calls, $next->category.' '.$next->method);
        $gmail = InboundMails::ingest($teamId, $this->message(['From' => "fulano.{$tag}@gmail.com", 'Subject' => 'Hola', 'Message-ID' => "<gm-{$tag}@example.test>"], 'text', 'Una pregunta.'));
        $threw = false;
        try {
            InboundMails::correct($gmail, 'consulta', 'fiscal', null, InboundMailRule::DOMAIN, $staff);
        } catch (\RuntimeException) {
            $threw = true;
        }
        $this->check('no se crean reglas para dominios públicos (y el correo no se mueve)', $threw && $gmail->fresh()->status === 'revisar'
            && InboundMailRule::query()->where('value', 'gmail.com')->doesntExist(), $gmail->fresh()->status);

        // ── Free AI: withdrawn model, rate limit (pause, never paid), retry later ──────────────────────────────
        $this->aiAnswers += ['fiscal' => ['categoria' => 'consulta', 'area' => 'fiscal', 'confianza' => 0.9], 'sociedad' => ['categoria' => 'consulta', 'area' => 'mercantil', 'confianza' => 0.85]];
        $this->missingModels = ['prueba/gratis:free'];
        $fiscal = InboundMails::ingest($teamId, $this->message(['From' => "otra.persona.{$tag}@example.org", 'Subject' => 'Duda fiscal sobre una venta', 'Message-ID' => "<fis-{$tag}@example.test>"], 'text', 'Quiero saber qué impuestos pago.'));
        $this->check('modelo retirado del plan gratuito → enrutador gratuito de OpenRouter', $fiscal->status === 'entrada' && $fiscal->area === 'fiscal' && $fiscal->ai_model === 'openrouter/free', $fiscal->status.' '.$fiscal->ai_model);
        $this->missingModels = [];
        $this->aiDown = true;
        $models = count($this->aiModels);
        $started = microtime(true);
        $busy = InboundMails::ingest($teamId, $this->message(['From' => "socio.{$tag}@example.org", 'Subject' => 'Constituir una sociedad', 'Message-ID' => "<soc1-{$tag}@example.test>"], 'text', 'Queremos crear una SL.'));
        $tried = array_slice($this->aiModels, $models);
        $this->check('límite de uso (429): reintenta con espera, sin modelo de pago, y queda en revisión', $busy->status === 'revisar' && $busy->reason === 'ia_no_disponible'
            && count($tried) === 3 && ! in_array('pago/modelo-prueba', $this->aiModels, true) && microtime(true) - $started >= 30 && Cache::has(InboundMails::AI_PAUSE), json_encode($tried));
        $models = count($this->aiModels);
        $busy2 = InboundMails::ingest($teamId, $this->message(['From' => "socia.{$tag}@example.org", 'Subject' => 'Otra sociedad', 'Message-ID' => "<soc2-{$tag}@example.test>"], 'text', 'Ampliación de capital de la sociedad.'));
        $this->check('…durante la pausa no se llama a la IA (solo reglas → revisión)', $busy2->reason === 'ia_no_disponible' && count($this->aiModels) === $models);
        $this->aiDown = false;
        Cache::forget(InboundMails::AI_PAUSE);
        $retried = InboundMails::retryPending($teamId);
        $this->check('pasada la pausa, la siguiente lectura los clasifica solos', $retried === 2 && $busy->fresh()->area === 'mercantil' && $busy2->fresh()->status === 'entrada', (string) $retried);
        $this->check('la clasificación pasa por una interfaz sustituible (MAIL_IN_CLASIFICADOR)', app(MailClassifier::class) instanceof OpenRouterMailClassifier);

        // ── GHL: collaborators and property requests never reach it ────────────────────────────────────────────
        $ghlHost = (string) parse_url((string) config('ghl.api_url'), PHP_URL_HOST);
        $ghlCalls = collect(Http::recorded())->filter(fn (array $pair) => str_contains($pair[0]->url(), $ghlHost))->count();
        $this->check('correos de colaboradores y respuestas a solicitudes no crean ni tocan nada en GHL', $ghlHost !== '' && $ghlCalls === 0
            && InboundMail::query()->whereIn('category', ['solicitud', 'colaborador'])->exists(), "{$ghlHost}: {$ghlCalls}");

        // ── Screens ────────────────────────────────────────────────────────────────────────────────────────────
        Auth::login($staff);
        Filament::setCurrentPanel('admin');
        Filament::setTenant($team, isQuiet: true);
        $inbox = Livewire::withQueryParams(['bandeja' => 'entrada'])->test(InboundMailInbox::class)->html();
        $review = Livewire::withQueryParams(['bandeja' => 'revisar'])->test(InboundMailInbox::class)->html();
        $settings = Livewire::test(InboundMailSettingsPage::class)->html();
        $preview = (string) (fn (InboundMail $m) => self::preview($m))->call(new InboundMailInbox(), $new);
        $this->check('pantallas: «Entrada», «Pendiente de revisar» y ajustes se muestran', str_contains($inbox, 'Consulta renovación de residencia') && str_contains($review, 'Hola')
            && ! str_contains($review, 'Consulta renovación') && str_contains($settings, $extOwner->name),
            json_encode([str_contains($inbox, 'Consulta renovación de residencia'), str_contains($review, 'Hola'), ! str_contains($review, 'Consulta renovación'), str_contains($settings, $extOwner->name)]));
        $this->check('vista del cuerpo: un correo sin HTML se ve como texto con sus saltos de línea (sin marco)', str_contains($preview, 'necesito la renovación')
            && str_contains($preview, 'white-space:pre-wrap') && ! str_contains($preview, 'srcdoc='));
        $html = InboundMails::sanitize('<p onclick="x()">Hola<script>alert(1)</script><img src="https://rastreo.example/p.gif" width="1" height="1"><img src="http://inseguro.example/a.png"><img src="https://firma.example/logo.png" width="120"></p>');
        $this->check('HTML saneado: sin scripts, eventos, píxeles de seguimiento ni imágenes http; las imágenes https (logos de pie) se quedan',
            ! preg_match('/script|onclick|rastreo|inseguro/i', $html) && str_contains($html, 'Hola') && str_contains($html, 'https://firma.example/logo.png'), $html);
        Auth::logout();

        // ── Permissions: other team, staff without content permission ──────────────────────────────────────────
        $other = $this->team('Empresa Ajena Ficticia');
        $outsider = $this->user('Admin Ajeno Ficticio', $other, 'admin');
        $this->check('otra empresa no ve el correo entrante ni sus adjuntos', ! InboundMailAccess::canView($outsider, $teamId) && $this->get(route('clarto.correo.adjunto', ['mail' => $amb->getKey(), 'index' => 0], false), $outsider) === 404);
        $this->check('el equipo con permiso descarga el adjunto', InboundMailAccess::canReadContent($staff, $teamId) && $this->get(route('clarto.correo.adjunto', ['mail' => $amb->getKey(), 'index' => 0], false), $staff) === 200);
        $this->attachmentViewer($amb, $staff);
        $viewer = $this->user('Recepción Ficticia', $team, 'staff');
        // The real «staff» role may already hold correo.* (granted from the panel): start it without them (rolled back).
        $staffRole = DB::table('roles')->where(['team_id' => $teamId, 'name' => 'staff'])->value('id');
        DB::table('role_has_permissions')->where('role_id', $staffRole)
            ->whereIn('permission_id', DB::table('permissions')->where('name', 'like', 'correo.%')->pluck('id'))->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $before = InboundMailAccess::canView($viewer, $teamId);
        DB::table('role_has_permissions')->insert(['role_id' => $staffRole,
            'permission_id' => DB::table('permissions')->where('name', InboundMailAccess::VIEW)->value('id')]);
        $this->check('personal sin permiso no ve la bandeja; con «correo.ver» la ve pero sin cuerpos ni adjuntos', ! $before && InboundMailAccess::canView($viewer, $teamId)
            && ! InboundMailAccess::canReadContent($viewer, $teamId) && $this->get(route('clarto.correo.adjunto', ['mail' => $amb->getKey(), 'index' => 0], false), $viewer) === 404);
        $this->check('un colaborador nunca ve esta bandeja', ! InboundMailAccess::canView($collabUser, $teamId));

        $this->replyAndAssign($team, $staff, $new, $amb, $collabUser, $outsider, $tag);
        $this->serviceProviders($teamId, $staff, $tag);
        $this->rewriteForwardArchive($team, $staff, $amb->fresh(), $outsider, $tag);
        $this->menuViewAttachments($team, $staff, $new->fresh(), $amb->fresh(), $tag);
        $this->areaOwnerSettings($team, $staff, $collabUser, $extOwner);

        // ── Retention ──────────────────────────────────────────────────────────────────────────────────────────
        $pub->forceFill(['created_at' => now()->subDays(40)])->saveQuietly();
        $purged = InboundMails::purge(InboundMailSettings::forTeam($teamId));
        $this->check('la publicidad se borra pasados 30 días', $purged === 1 && InboundMail::query()->whereKey($pub->getKey())->doesntExist());
        $old = InboundMail::query()->where('team_id', $teamId)->where('message_id', "<gm-{$tag}@example.test>")->firstOrFail();
        $old->forceFill(['trashed_at' => now()->subDays(InboundMails::TRASH_DAYS + 1)])->saveQuietly();
        $amb->forceFill(['trashed_at' => now()->subDays(InboundMails::TRASH_DAYS - 1)])->saveQuietly();
        $purged = InboundMails::purge(InboundMailSettings::forTeam($teamId));
        $this->check('la Papelera se vacía sola a los 30 días; lo más reciente sigue recuperable', $purged === 1
            && InboundMail::query()->whereKey($old->getKey())->doesntExist() && InboundMail::query()->whereKey($amb->getKey())->exists());
    }

    /**
     * «Responder» and «Asignar»: the reply goes out through the panel's mailer ('array' here, nothing leaves) with
     * In-Reply-To/References and stays on the thread; the assignee (staff without correo.* permissions) is told, sees
     * only that message, replies to it, and the client's answer comes back to them.
     */
    private function replyAndAssign(Team $team, User $staff, InboundMail $new, InboundMail $amb, User $collabUser, User $outsider, string $tag): void
    {
        $teamId = (int) $team->getKey();
        $sent = fn () => app('mail.manager')->mailer('array')->getSymfonyTransport()->messages()->map(fn ($m) => $m->getOriginalMessage())->values();
        $to = fn (Email $m) => $m->getTo()[0]->getAddress();
        $header = fn (Email $m, string $name) => (string) $m->getHeaders()->get($name)?->getBodyAsString();
        $staffRole = DB::table('roles')->where(['team_id' => $teamId, 'name' => 'staff'])->value('id');
        DB::table('role_has_permissions')->where('role_id', $staffRole)
            ->whereIn('permission_id', DB::table('permissions')->where('name', 'like', 'correo.%')->pluck('id'))->delete();
        $lawyer = $this->user('Abogada Ficticia', $team, 'staff');
        $this->check('personal sin permisos de correo no ve la bandeja ni puede responder', ! InboundMailAccess::canOpen($lawyer, $teamId)
            && ! InboundMailAccess::canReadMail($lawyer, $new) && ! InboundMailAccess::canReply($lawyer, $new));

        // Reply by the company administrator.
        $n = $sent()->count();
        $c = InboundMails::reply($new->fresh(), $staff, "Hola, te ayudamos con la renovación.\nUn saludo.");
        $out = $sent()->slice($n)->first(fn (Email $m) => $to($m) === "nueva.{$tag}@example.test");
        $this->check('responder: sale por el correo del panel al remitente, con «Re:» y el original citado', $c->status === 'enviado' && $out !== null
            && $out->getSubject() === 'Re: Consulta renovación de residencia' && str_contains((string) $out->getTextBody(), 'te ayudamos')
            && str_contains((string) $out->getTextBody(), '> Hola, necesito la renovación'), $c->status.' '.$c->error.' '.$out?->getSubject());
        $this->check('…con In-Reply-To y References al correo recibido y Message-ID propio', $out !== null && $header($out, 'In-Reply-To') === "<nueva-{$tag}@example.test>"
            && str_contains($header($out, 'References'), "<nueva-{$tag}@example.test>") && str_contains($header($out, 'Message-ID'), 'clarto-com-'.$c->getKey().'@'),
            $out ? $header($out, 'In-Reply-To').' | '.$header($out, 'References').' | '.$header($out, 'Message-ID') : 'sin correo');
        $this->check('…y queda registrada en el hilo del correo (autor, sin duplicar el registro)', $new->replies()->count() === 1 && (int) $c->user_id === (int) $staff->getKey()
            && $c->direction === Communication::OUT && $c->source === 'correo' && Communication::query()->where('related_type', $new->getMorphClass())->where('related_id', (string) $new->getKey())->count() === 1);
        $preview = (string) (fn (InboundMail $m) => self::preview($m))->call(new InboundMailInbox(), $new->fresh());
        $this->check('la respuesta se ve en el correo (vista)', str_contains($preview, 'te ayudamos') && str_contains($preview, e((string) $staff->name)));
        $auto = InboundMail::query()->where('team_id', $teamId)->where('category', 'automatico')->first();
        $this->check('no se puede responder a un correo automático', $auto !== null && ! InboundMailAccess::canReply($staff, $auto));

        // «Nuevo correo»: from scratch, from the panel's address; collaborators cannot.
        $n = $sent()->count();
        $c = InboundMails::compose($teamId, $staff, "Destino.{$tag}@Example.test", 'Solicitud de acceso (prueba)', '<p>Hola, os escribimos desde CLARTO.</p>');
        $out = $sent()->slice($n)->first(fn (Email $m) => $to($m) === "destino.{$tag}@example.test");
        $this->check('nuevo correo: sale por el correo del panel con su asunto, sin «Re:», y queda registrado como enviado por esa persona',
            $c->status === 'enviado' && $out !== null && $out->getSubject() === 'Solicitud de acceso (prueba)' && str_contains((string) $out->getTextBody(), 'os escribimos desde CLARTO')
            && (int) $c->user_id === (int) $staff->getKey() && $c->source === 'correo', $c->status.' '.$c->error.' '.$out?->getSubject());
        try {
            InboundMails::compose($teamId, $collabUser, "destino.{$tag}@example.test", 'No', 'No debe salir');
            $refused = false;
        } catch (\RuntimeException) {
            $refused = true;
        }
        $this->check('nuevo correo: un colaborador no puede enviarlo desde el panel', $refused);

        // Assignment.
        $refused = 0;
        foreach ([$collabUser, $outsider] as $wrong) {
            try {
                InboundMails::assign($new->fresh(), $wrong, $staff);
            } catch (\RuntimeException) {
                $refused++;
            }
        }
        $this->check('no se puede asignar a un colaborador ni a alguien de otra empresa', $refused === 2 && (int) $new->fresh()->assigned_to === (int) $new->assigned_to
            && ! array_key_exists((int) $collabUser->getKey(), InboundMailAccess::assignableUsers($teamId)) && array_key_exists((int) $lawyer->getKey(), InboundMailAccess::assignableUsers($teamId)));
        $n = $sent()->count();
        InboundMails::assign($new->fresh(), $lawyer, $staff, 'Llámala antes de contestar, por favor.');
        $new->refresh();
        $notice = $sent()->slice($n)->first(fn (Email $m) => $to($m) === $lawyer->email);
        $task = TarmioTask::query()->where('source_type', $new->getMorphClass())->where('source_id', $new->getKey())->first();
        $this->check('asignar: aviso por correo y en el panel (sin remitente ni asunto) y la tarea TARMIO pasa a esa persona', (int) $new->assigned_to === (int) $lawyer->getKey()
            && $notice !== null && str_contains((string) $notice->getTextBody(), 'Llámala') && ! str_contains((string) $notice->getTextBody(), 'renovación') && ! str_contains((string) $notice->getTextBody(), 'nueva.')
            && DB::table('notifications')->where('notifiable_id', $lawyer->getKey())->where('notifiable_type', $lawyer->getMorphClass())->exists()
            && $task?->assignee_email === Str::lower($lawyer->email), json_encode([$new->assigned_to, $notice?->getSubject(), $task?->assignee_email]));
        $this->check('la persona asignada ve ese correo con su texto, puede responderlo y reasignarlo; los demás no', InboundMailAccess::canOpen($lawyer, $teamId)
            && ! InboundMailAccess::canView($lawyer, $teamId) && InboundMailAccess::canReadMail($lawyer, $new) && InboundMailAccess::canReply($lawyer, $new) && InboundMailAccess::canAssign($lawyer, $new)
            && ! InboundMailAccess::canReadMail($lawyer, $amb) && $this->get(route('clarto.correo.adjunto', ['mail' => $amb->getKey(), 'index' => 0], false), $lawyer) === 404);

        // «Pie de correo»: a default from the panel's data until saved; the administrator edits the lawyer's from the panel.
        $default = MailSignature::html($lawyer, $teamId);
        $this->check('pie de correo visual: nombre, logotipo de CLARTO SOLUTIONS, barra naranja y datos de empresa (sin guardar nada)', str_contains($default, e($lawyer->name))
            && str_contains($default, asset('brand/clarto-solutions-correo.png')) && str_contains($default, '#EF6500') && str_contains($default, 'mailto:')
            && MailSignature::line($lawyer, $teamId) === '' && MailSignature::query()->where('user_id', $lawyer->getKey())->doesntExist(), $default);
        MailSignature::query()->create(['team_id' => $teamId, 'user_id' => $lawyer->getKey(), 'html' => '<p>--<br><strong>CLARTO SOLUTIONS</strong></p>']);
        $this->check('…un pie guardado antes en HTML cuenta como sin línea personal', MailSignature::line($lawyer, $teamId) === '');
        Auth::login($staff);
        Filament::setCurrentPanel('admin');
        Filament::setTenant($team, isQuiet: true);
        $admin = Livewire::withQueryParams(['bandeja' => 'entrada'])->test(InboundMailInbox::class);
        $admin->mountAction('signature')->set('mountedActions.0.data.user_id', $lawyer->getKey())
            ->set('mountedActions.0.data.line', 'Área de Extranjería · Tel. 600 000 000<script>alert(1)</script>')->call('callMountedAction');
        $saved = MailSignature::line($lawyer, $teamId);
        $this->check('el administrador edita la línea personal de otra persona desde el panel (guardada sin etiquetas)', $saved === 'Área de Extranjería · Tel. 600 000 000alert(1)'
            && str_contains(MailSignature::html($lawyer, $teamId), 'Área de Extranjería'),
            json_encode([$saved, $admin->instance()->getErrorBag()->all()]));
        $this->check('quien no administra solo puede editar su propio pie', ! InboundMailAccess::canEditSignatures($lawyer, $teamId) && InboundMailAccess::canEditSignatures($staff, $teamId));
        // «Actualizar ahora»: reads the mailbox on demand; with a read already running it says so (lock held here, no IMAP contacted).
        $lock = Cache::lock('clarto:correo-sondeo', 30);
        $lock->get();
        $refresh = $admin->instance()->getAction('refresh');
        $admin->mountAction('refresh');
        $busy = InboundMails::poll(force: true);
        $lock->release();
        $this->check('botón «Actualizar ahora» en la bandeja: lee el buzón al momento, sin esperar al intervalo', $refresh?->isVisible() === true
            && $admin->instance()->getErrorBag()->isEmpty() && in_array($busy['estado'], ['en_curso', 'sin_buzon', 'sin_sondeo'], true), json_encode($busy));
        Auth::logout();

        // The assignee's screen: only «Asignados a mí» (whatever tray is asked for); replies from it.
        Auth::login($lawyer);
        Filament::setCurrentPanel('admin');
        Filament::setTenant($team, isQuiet: true);
        $page = Livewire::withQueryParams(['bandeja' => 'entrada'])->test(InboundMailInbox::class);
        $html = $page->html();
        $this->check('pantalla de la persona asignada: solo su correo, sin otras bandejas ni ajustes', str_contains($html, 'Consulta renovación de residencia')
            && ! str_contains($html, 'Duda fiscal') && ! str_contains($html, e(__('correo.ajustes.titulo'))) && str_contains($html, e(__('correo.bandeja.mios'))),
            json_encode([str_contains($html, 'Consulta renovación'), ! str_contains($html, 'Duda fiscal'), ! str_contains($html, e(__('correo.ajustes.titulo')))]));
        $n = $sent()->count();
        // Same steps as Filament's callAction(), without its PHPUnit assertions (PHPUnit is not installed on the server).
        $page->mountAction(TestAction::make('reply')->table($new));
        $filled = json_encode($page->get('mountedActions.0.data.body'), JSON_UNESCAPED_UNICODE);
        $this->check('al abrir «Responder» el editor está limpio: el pie se añade al enviar', ! str_contains((string) $filled, 'Área de Extranjería'), (string) $filled);
        $page->set('mountedActions.0.data.body', '<p><strong>Soy la abogada</strong> que lleva tu caso:</p><ul><li>te llamo mañana</li></ul>'
            .'<table><tbody><tr><td>Cita</td><td>lunes</td></tr></tbody></table>')->call('callMountedAction');
        $mine = $new->replies()->latest('id')->first();
        $out = $sent()->slice($n)->first(fn (Email $m) => $to($m) === "nueva.{$tag}@example.test");
        $this->check('la persona asignada responde desde la pantalla (botón «Responder»)', $mine !== null && (int) $mine->user_id === (int) $lawyer->getKey()
            && $mine->status === 'enviado' && $out !== null && $header($out, 'In-Reply-To') === "<nueva-{$tag}@example.test>", json_encode([$page->instance()->getErrorBag()->all(), $mine?->status, $mine?->error]));
        $htmlPart = (string) $out?->getHtmlBody();
        $textPart = (string) $out?->getTextBody();
        $this->check('la respuesta sale en HTML (negrita, lista, tabla, pie y cita) y con su versión en texto', str_contains($htmlPart, '<strong>Soy la abogada</strong>')
            && str_contains($htmlPart, '<li>') && str_contains($htmlPart, '<table') && str_contains($htmlPart, 'Área de Extranjería') && str_contains($htmlPart, '<blockquote')
            && str_contains($htmlPart, 'brand/clarto-solutions-correo.png') && strpos($htmlPart, 'clarto-solutions-correo.png') < strpos($htmlPart, '<blockquote')
            && ! preg_match('#</?(p|strong|li|ul|table|td|br)\b#i', $textPart) && str_contains($textPart, 'Soy la abogada') && str_contains($textPart, '- te llamo mañana')
            && str_contains($textPart, 'Tel. 600 000 000') && str_contains($textPart, '> Hola, necesito la renovación')
            && trim(str_replace("\r\n", "\n", $textPart)) === trim((string) $mine?->body), $htmlPart.' ||| '.$textPart);
        Auth::logout();

        // The client's answer to that reply: same category and area, back to the assignee (who is told).
        $n = $sent()->count();
        $answer = InboundMails::ingest($teamId, $this->message(['From' => "Persona Nueva <nueva.{$tag}@example.test>", 'Subject' => 'Re: Consulta renovación de residencia',
            'Message-ID' => "<nueva2-{$tag}@example.test>", 'In-Reply-To' => '<'.trim($header($out ?? new Email(), 'Message-ID'), '<>').'>'], 'text', 'Perfecto, espero la llamada.'));
        $answer->refresh();
        $this->check('la respuesta del cliente vuelve por el hilo a la misma área y a la misma persona (con aviso)', $answer->method === 'hilo' && $answer->category === 'consulta'
            && $answer->area === 'extranjeria' && $answer->status === 'entrada' && (int) $answer->assigned_to === (int) $lawyer->getKey()
            && $sent()->slice($n)->contains(fn (Email $m) => $to($m) === $lawyer->email), json_encode([$answer->method, $answer->category, $answer->area, $answer->assigned_to, $answer->reason]));

        // «Resumen» (dashboard): counter and list of what waits for an answer.
        $fiscal = InboundMail::query()->where('team_id', $teamId)->where('message_id', "<fis-{$tag}@example.test>")->first();
        Auth::login($lawyer);
        $lawyerList = Livewire::test(InboundMailPendingTable::class)->html();
        $lawyerCount = InboundMails::pendingFor($lawyer, $teamId)->pluck('id')->all();
        $lawyerCard = Livewire::test(InboundMailPendingStats::class)->html();
        Auth::logout();
        Auth::login($staff);
        $dashboard = Livewire::test('Liberu\\RealEstate\\Application\\Filament\\Pages\\Dashboard')->html();
        $adminPending = InboundMails::pendingFor($staff, $teamId)->pluck('id')->all();
        Auth::logout();
        $this->check('Resumen de la persona asignada: solo lo suyo pendiente (la respuesta del cliente), con contador', $lawyerCount === [$answer->getKey()]
            && str_contains($lawyerList, 'Re: Consulta renovación') && ! str_contains($lawyerList, 'Duda fiscal') && str_contains($lawyerCard, e(__('correo.resumen.contador'))),
            json_encode([$lawyerCount, $answer->getKey()]));
        $this->check('Resumen del administrador: también lo sin asignar, no lo ya respondido ni lo asignado a otra persona', $fiscal !== null && in_array($fiscal->getKey(), $adminPending, true)
            && ! in_array($new->getKey(), $adminPending, true) && ! in_array($answer->getKey(), $adminPending, true)
            && str_contains($dashboard, e(__('correo.resumen.titulo'))) && str_contains($dashboard, e(__('correo.resumen.contador'))), json_encode([$adminPending, $fiscal?->status]));
        Auth::login($staff);
        $n = $sent()->count();
        Livewire::test(InboundMailPendingTable::class)->mountAction(TestAction::make('reply')->table($fiscal))
            ->set('mountedActions.0.data.body', '<p>Le respondemos desde el Resumen.</p>')->call('callMountedAction');
        Auth::logout();
        $this->check('desde el Resumen se abre y se responde la consulta (deja de estar pendiente)', $sent()->slice($n)->contains(fn (Email $m) => $to($m) === "otra.persona.{$tag}@example.org")
            && ! InboundMails::pendingFor($staff, $teamId)->whereKey($fiscal->getKey())->exists());
        $tenantPath = parse_url(Filament::getPanel('admin')->getUrl($team), PHP_URL_PATH) ?: '/admin/'.$teamId;
        $this->check('la página de inicio (Resumen) carga con el correo pendiente', $this->get($tenantPath, $staff) === 200, $tenantPath);

        $hidden = [];
        foreach ([$outsider, $collabUser] as $who) {
            Auth::login($who);
            $hidden[] = ! InboundMailPendingTable::shows() && ! InboundMailPendingStats::canView();
            Auth::logout();
        }
        $this->check('el Resumen no muestra el correo a otra empresa ni a colaboradores', $hidden === [true, true], json_encode($hidden));

        // Removed from the team: no access any more.
        DB::table('team_user')->where(['team_id' => $teamId, 'user_id' => $lawyer->getKey()])->delete();
        $this->check('si deja el equipo, pierde el acceso a lo que tenía asignado', ! InboundMailAccess::canOpen($lawyer, $teamId) && ! InboundMailAccess::canReadMail($lawyer, $new->fresh()));
    }

    /** «Proveedor de servicios»: known provider domains classify themselves (no AI, no TARMIO task); others by hand + domain rule. */
    private function serviceProviders(int $teamId, User $staff, string $tag): void
    {
        $calls = count($this->aiPrompts);
        $tasks = TarmioTask::query()->count();
        $ds = InboundMails::ingest($teamId, $this->message(['From' => "DocuSeal <avisos.{$tag}@docuseal.com>", 'Subject' => 'Documento firmado por Persona Ficticia', 'Message-ID' => "<ds-{$tag}@example.test>"], 'text', 'El documento ha sido firmado.'));
        $this->check('proveedor de servicios conocido (DocuSeal): se clasifica solo, a «Entrada», sin IA ni tarea TARMIO', $ds->category === 'servicio' && $ds->method === 'servicio'
            && $ds->status === 'entrada' && count($this->aiPrompts) === $calls && TarmioTask::query()->count() === $tasks, json_encode([$ds->category, $ds->method, $ds->status, $ds->reason]));
        $sub = InboundMails::ingest($teamId, $this->message(['From' => "no-reply.{$tag}@accounts.google.com", 'Subject' => 'Alerta de seguridad', 'Message-ID' => "<gg-{$tag}@example.test>"], 'text', 'Nuevo inicio de sesión.'));
        $this->check('…también con subdominio (accounts.google.com), y no con un dominio parecido', $sub->category === 'servicio'
            && ! InboundMailRule::isServiceDomain('x@notgoogle.com') && ! InboundMailRule::isServiceDomain('x@docuseal.com.example'), $sub->category.' '.$sub->reason);

        $tool = InboundMails::ingest($teamId, $this->message(['From' => "avisos@herramienta-{$tag}.example", 'Subject' => 'Tu factura mensual de la herramienta', 'Message-ID' => "<tool-{$tag}@example.test>"], 'text', 'Ya está disponible.'));
        Auth::login($staff);
        Filament::setCurrentPanel('admin');
        Filament::setTenant(Team::query()->find($teamId), isQuiet: true);
        $form = Livewire::withQueryParams(['bandeja' => 'revisar'])->test(InboundMailInbox::class)
            ->mountAction(TestAction::make('correct')->table($tool))->html();
        Auth::logout();
        InboundMails::correct($tool->fresh(), 'servicio', null, null, InboundMailRule::DOMAIN, $staff);
        $next = InboundMails::ingest($teamId, $this->message(['From' => "otra@herramienta-{$tag}.example", 'Subject' => 'Aviso', 'Message-ID' => "<tool2-{$tag}@example.test>"], 'text', 'Texto.'));
        $this->check('«Proveedor de servicios» se elige a mano en «Clasificar» y con «Todo su dominio» los siguientes se clasifican solos', $tool->getOriginal('status') === 'revisar'
            && str_contains($form, e(__('correo.categoria.servicio'))) && $tool->fresh()->category === 'servicio' && $tool->fresh()->status === 'entrada'
            && $next->category === 'servicio' && $next->method === 'regla', json_encode([$tool->getOriginal('status'), $tool->fresh()->category, $next->category, $next->method]));
    }

    /** «Responder» with the original below and «Volver a redactar con IA»; «Reenviar» with attachments; «Archivar» / «Desarchivar». */
    private function rewriteForwardArchive(Team $team, User $staff, InboundMail $amb, User $outsider, string $tag): void
    {
        $teamId = (int) $team->getKey();
        $sent = fn () => app('mail.manager')->mailer('array')->getSymfonyTransport()->messages()->map(fn ($m) => $m->getOriginalMessage())->values();
        $to = fn (Email $m) => $m->getTo()[0]->getAddress();
        $login = function () use ($staff, $team): void {
            Auth::login($staff);
            Filament::setCurrentPanel('admin');
            Filament::setTenant($team, isQuiet: true);
        };
        $login();
        $page = Livewire::withQueryParams(['bandeja' => 'entrada'])->test(InboundMailInbox::class);
        $page->mountAction(TestAction::make('reply')->table($amb));
        // The modal's components (the test client does not render modals): a section «Mensaje original» under the editor.
        $components = $page->instance()->getSchema('mountedActionSchema0')?->getFlatComponents(withHidden: true) ?? [];
        $kinds = array_map(fn ($c) => class_basename($c), array_values($components));
        $section = collect($components)->first(fn ($c) => $c instanceof Section && $c->getHeading() === __('correo.respuesta.original'));
        $html = collect($components)->filter(fn ($c) => $c instanceof Html)->map(fn ($c) => (string) $c->getContent())->implode('');
        $this->check('al responder se ve debajo el mensaje original (fecha, remitente, adjuntos y texto)', $section?->getHeading() === __('correo.respuesta.original')
            && array_search('RichEditor', $kinds, true) < array_search('Section', $kinds, true)
            && str_contains($html, 'Le enviamos nuestra tarifa') && str_contains($html, 'tarifa.pdf') && str_contains($html, e("comercial@proveedor-{$tag}.example")), json_encode($kinds));

        // «Volver a redactar con IA».
        $page->set('mountedActions.0.data.body', '<p>Hola, te llamo al 600 111 222 mañana y lo vemos.</p>');
        $n = $sent()->count();
        $asked = count($this->rewritePrompts);
        $page->mountAction(TestAction::make('rewrite')->schemaComponent('body'));
        $first = (string) $page->get('mountedActions.1.data.proposal');
        $req = $this->rewritePrompts[$asked] ?? ['system' => '', 'user' => '', 'model' => ''];
        $this->check('«Volver a redactar con IA» propone otra versión al abrirlo (tono profesional, modelo de redacción)', str_starts_with($first, 'Versión ')
            && str_contains($req['system'], 'Tono profesional') && $req['model'] === 'modelo/redaccion' && $page->get('mountedActions.1.data.tone') === 'profesional',
            json_encode([$first, $req['model'], $page->instance()->getErrorBag()->all()], JSON_UNESCAPED_UNICODE));
        $this->check('…a la IA no llegan el teléfono ni el pie de correo, y el dato vuelve en la propuesta', $req['user'] !== '' && ! str_contains($req['user'], '600 111 222')
            && str_contains($req['user'], '[dato 1]') && str_contains($req['user'], 'te llamo al') && ! str_contains($req['user'], 'CLARTO SOLUTIONS')
            && str_contains($first, '600 111 222') && ! str_contains($first, '[dato'), $req['user']);
        $page->set('mountedActions.1.data.tone', 'corto');
        $short = (string) $page->get('mountedActions.1.data.proposal');
        $this->check('…al cambiar de tono propone otra versión con ese tono', $short !== $first && str_contains((string) end($this->rewritePrompts)['system'], 'Versión corta'), $short);
        $page->mountAction(TestAction::make('regenerate')->schemaComponent('proposal'));   // no modal: runs on click
        $again = (string) $page->get('mountedActions.1.data.proposal');
        $last = end($this->rewritePrompts);
        $this->check('…«Regenerar» pide una versión distinta de la anterior con el mismo tono', $again !== $short && str_contains($last['user'], 'NO sirve')
            && str_contains($last['system'], 'Versión corta') && ! str_contains($last['user'], '600 111 222'), $again);
        $page->set('mountedActions.1.data.proposal', $again."\n\nUn saludo.")->call('callMountedAction');
        $body = (string) json_encode($page->get('mountedActions.0.data.body'), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->check('«Usar esta versión» la pone en el editor (sin pie: se añade al enviar); la IA no envía nada', str_contains($body, 'Gracias por escribirnos') && str_contains($body, 'Un saludo')
            && ! str_contains($body, 'CLARTO SOLUTIONS') && $sent()->count() === $n && count($page->instance()->mountedActions) === 1, $body.' '.json_encode([$page->instance()->mountedActions, session()->get('filament.notifications'), $page->instance()->getErrorBag()->all()], JSON_UNESCAPED_UNICODE));
        $page->call('callMountedAction');
        $out = $sent()->slice($n)->first(fn (Email $m) => $to($m) === "comercial@proveedor-{$tag}.example");
        $this->check('…y al pulsar «Enviar respuesta» sale la versión elegida, con el original citado', $out !== null && str_contains((string) $out->getTextBody(), 'Gracias por escribirnos')
            && str_contains((string) $out->getTextBody(), '600 111 222') && str_contains((string) $out->getTextBody(), '> Le enviamos nuestra tarifa')
            && substr_count((string) $out->getHtmlBody(), 'clarto-solutions-correo.png') === 1 && str_contains((string) $out->getTextBody(), $staff->name) && str_contains((string) $out->getTextBody(), 'CLARTO SOLUTIONS'), (string) $out?->getTextBody());

        // Without AI: clear warning, the text stays.
        $ai = AiSetting::current();
        $key = $ai->openrouter_api_key;
        $ai->forceFill(['openrouter_api_key' => null])->save();
        $asked = count($this->rewritePrompts);
        $message = '';
        try {
            ReplyRewriter::rewrite($amb, 'Hola, gracias.', 'cercano');
        } catch (\RuntimeException $e) {
            $message = $e->getMessage();
        }
        $page = Livewire::withQueryParams(['bandeja' => 'entrada'])->test(InboundMailInbox::class);
        $page->mountAction(TestAction::make('reply')->table($amb))->set('mountedActions.0.data.body', '<p>Mi borrador sin tocar.</p>')
            ->mountAction(TestAction::make('rewrite')->schemaComponent('body'));
        $this->check('sin IA configurada: aviso claro, sin llamadas y el texto queda como estaba', str_contains($message, 'no está configurada') && count($this->rewritePrompts) === $asked
            && (string) $page->get('mountedActions.1.data.proposal') === '' && str_contains((string) json_encode($page->get('mountedActions.0.data.body'), JSON_UNESCAPED_UNICODE), 'Mi borrador sin tocar'), $message);
        $ai->forceFill(['openrouter_api_key' => $key])->save();
        $empty = '';
        try {
            ReplyRewriter::rewrite($amb, '  ', 'cercano');
        } catch (\RuntimeException $e) {
            $empty = $e->getMessage();
        }
        $this->check('sin borrador escrito no se llama a la IA', $empty === __('correo.ia.vacio') && count($this->rewritePrompts) === $asked, $empty);

        // «Reenviar».
        $n = $sent()->count();
        $repliesBefore = $amb->replies()->count();
        $fwPage = Livewire::withQueryParams(['bandeja' => 'entrada'])->test(InboundMailInbox::class)
            ->mountAction(TestAction::make('forward')->table($amb))
            ->set('mountedActions.0.data.to', "socia.{$tag}@example.test")->set('mountedActions.0.data.note', 'Échale un vistazo a la tarifa.')->call('callMountedAction');
        $fw = $sent()->slice($n)->first(fn (Email $m) => $to($m) === "socia.{$tag}@example.test");
        $file = $fw?->getAttachments()[0] ?? null;
        $this->check('reenviar: sale a la dirección escrita con «Fwd:», la nota, el original y sus adjuntos', $fw !== null && $fw->getSubject() === 'Fwd: Nuestra propuesta comercial'
            && str_contains((string) $fw->getTextBody(), 'Échale un vistazo') && str_contains((string) $fw->getTextBody(), 'Le enviamos nuestra tarifa')
            && str_contains((string) $fw->getTextBody(), "comercial@proveedor-{$tag}.example") && $file?->getFilename() === 'tarifa.pdf' && $file->getBody() === '%PDF-1.4 tarifa',
            json_encode([$fw?->getSubject(), $file?->getFilename(), $fwPage->instance()->mountedActions, $fwPage->instance()->getErrorBag()->all(), session()->get('filament.notifications')], JSON_UNESCAPED_UNICODE));
        $log = $amb->thread()->where('source', InboundMail::FORWARD_SOURCE)->first();
        $preview = (string) (fn (InboundMail $m) => self::preview($m))->call(new InboundMailInbox(), $amb->fresh());
        $this->check('…queda anotado en el correo como «Reenviado», sin contar como respuesta', $log !== null && $log->email === "socia.{$tag}@example.test" && (int) $log->user_id === (int) $staff->getKey()
            && $log->party_id === null && $amb->replies()->count() === $repliesBefore && str_contains($preview, e(__('correo.reenvio.etiqueta'))));
        $refused = false;
        try {
            InboundMails::forward($amb, $outsider, "x.{$tag}@example.test");
        } catch (\RuntimeException) {
            $refused = true;
        }
        $this->check('…quien no puede leer el correo no puede reenviarlo', $refused && $amb->thread()->where('source', InboundMail::FORWARD_SOURCE)->count() === 1);

        // «Archivar» / «Desarchivar».
        $gmail = InboundMail::query()->where('team_id', $teamId)->where('message_id', "<gm-{$tag}@example.test>")->firstOrFail();
        $before = InboundMails::pendingFor($staff, $teamId)->whereKey($gmail->getKey())->exists();
        $review = Livewire::withQueryParams(['bandeja' => 'revisar'])->test(InboundMailInbox::class);
        $review->mountAction(TestAction::make('archive')->table($gmail));
        $gmail->refresh();
        $hidden = Livewire::withQueryParams(['bandeja' => 'revisar'])->test(InboundMailInbox::class)->html();
        $filtered = Livewire::withQueryParams(['bandeja' => 'revisar'])->test(InboundMailInbox::class)->set('tableFilters.archived.value', true);
        $this->check('archivar: sale de la bandeja pendiente y del Resumen, sin cambiar su clasificación', $before && $gmail->archived_at !== null && $gmail->status === 'revisar'
            && (int) $gmail->archived_by === (int) $staff->getKey() && ! InboundMails::pendingFor($staff, $teamId)->whereKey($gmail->getKey())->exists()
            && ! str_contains($hidden, "fulano.{$tag}@gmail.com"), json_encode([$before, $gmail->archived_at, $gmail->status]));
        $this->check('…se ve con el filtro «Archivados»', str_contains($filtered->html(), "fulano.{$tag}@gmail.com"));
        $filtered->mountAction(TestAction::make('unarchive')->table($gmail));
        $this->check('…y «Desarchivar» lo devuelve a su bandeja', $gmail->fresh()->archived_at === null && InboundMails::pendingFor($staff, $teamId)->whereKey($gmail->getKey())->exists()
            && str_contains(Livewire::withQueryParams(['bandeja' => 'revisar'])->test(InboundMailInbox::class)->html(), "fulano.{$tag}@gmail.com"));
        $refused = false;
        try {
            InboundMails::archive($gmail, $outsider);
        } catch (\RuntimeException) {
            $refused = true;
        }
        $this->check('…otra empresa no puede archivar', $refused && $gmail->fresh()->archived_at === null);

        // «Eliminar» → «Papelera» → «Recuperar».
        Livewire::withQueryParams(['bandeja' => 'revisar'])->test(InboundMailInbox::class)
            ->mountAction(TestAction::make('trash')->table($gmail))->call('callMountedAction');
        $gmail->refresh();
        $trash = Livewire::withQueryParams(['bandeja' => 'papelera'])->test(InboundMailInbox::class)->html();
        $this->check('eliminar: va a la Papelera (con su fecha de borrado) y sale de su bandeja y del Resumen', $gmail->trashed_at !== null && (int) $gmail->trashed_by === (int) $staff->getKey()
            && $gmail->status === 'revisar' && ! InboundMails::pendingFor($staff, $teamId)->whereKey($gmail->getKey())->exists()
            && ! str_contains(Livewire::withQueryParams(['bandeja' => 'revisar'])->test(InboundMailInbox::class)->html(), "fulano.{$tag}@gmail.com")
            && str_contains($trash, "fulano.{$tag}@gmail.com") && str_contains($trash, e(__('correo.papelera.se_borra', ['fecha' => now('Europe/Madrid')->addDays(InboundMails::TRASH_DAYS)->format('d/m/Y')]))),
            json_encode([$gmail->trashed_at, $gmail->status]));
        Livewire::withQueryParams(['bandeja' => 'papelera'])->test(InboundMailInbox::class)->mountAction(TestAction::make('restore')->table($gmail));
        $this->check('…y «Recuperar» lo devuelve a su bandeja tal como estaba', $gmail->fresh()->trashed_at === null && $gmail->fresh()->status === 'revisar'
            && InboundMails::pendingFor($staff, $teamId)->whereKey($gmail->getKey())->exists()
            && ! str_contains(Livewire::withQueryParams(['bandeja' => 'papelera'])->test(InboundMailInbox::class)->html(), "fulano.{$tag}@gmail.com"));
        $refused = false;
        try {
            InboundMails::trash($gmail, $outsider);
        } catch (\RuntimeException) {
            $refused = true;
        }
        Auth::logout();
        $this->check('…otra empresa no puede eliminar', $refused && $gmail->fresh()->trashed_at === null);
    }

    /** Row actions in one menu, one formatted view of the message, and files attached to a reply, a forward or a new e-mail. */
    private function menuViewAttachments(Team $team, User $staff, InboundMail $new, InboundMail $amb, string $tag): void
    {
        $teamId = (int) $team->getKey();
        $disk = Storage::disk(InboundMail::DISK);
        $sent = fn () => app('mail.manager')->mailer('array')->getSymfonyTransport()->messages()->map(fn ($m) => $m->getOriginalMessage())->values();
        $to = fn (Email $m) => $m->getTo()[0]->getAddress();
        $files = fn (?Email $m) => collect($m?->getAttachments() ?? [])->mapWithKeys(fn ($a) => [(string) $a->getFilename() => (string) $a->getBody()])->all();
        Auth::login($staff);
        Filament::setCurrentPanel('admin');
        Filament::setTenant($team, isQuiet: true);

        // One «⋮» menu per row (Ver and Responder stay as icons): the table fits without scrolling sideways.
        $page = Livewire::withQueryParams(['bandeja' => 'entrada'])->test(InboundMailInbox::class);
        $row = $page->instance()->getTable()->getRecordActions();
        $group = collect($row)->first(fn ($a) => $a instanceof ActionGroup);
        $inGroup = $group ? array_keys($group->getFlatActions()) : [];
        $widget = Livewire::test(InboundMailPendingTable::class)->instance()->getTable()->getRecordActions();
        $this->check('acciones de cada correo: «Ver» y «Responder» como iconos y el resto en un solo desplegable (también en el Resumen)', count($row) === 3
            && $row[0]->getName() === 'view' && $row[0]->isIconButton() && $row[1]->getName() === 'reply' && $row[1]->isIconButton() && $group !== null
            && array_diff(['forward', 'assign', 'trash', 'restore', 'archive', 'unarchive', 'confirm', 'correct', 'handled'], $inGroup) === []
            && count($widget) === 3 && end($widget) instanceof ActionGroup && str_contains($page->html(), e(__('correo.accion.mas'))), json_encode($inGroup));

        // One view, with format: the sanitised HTML in a sandboxed frame and never the plain-text copy as well.
        $html = InboundMails::ingest($teamId, $this->message(['From' => "Arquitecta <arq.{$tag}@example.test>", 'Subject' => 'Plano con formato', 'Message-ID' => "<html-{$tag}@example.test>"],
            'multipart', [['text/plain; charset=UTF-8', '8bit', "COPIA EN TEXTO del plano.\n"],
                ['text/html; charset=UTF-8', '8bit', '<p>Te paso el <strong>plano reformado</strong>.</p><script>alert(1)</script><img src="https://rastreo.example/p.gif" width="1" height="1">']]));
        $preview = (string) (fn (InboundMail $m) => self::preview($m))->call(new InboundMailInbox(), $html);
        $this->check('ver un correo con HTML: solo la versión con formato (aislada y saneada), sin la copia en texto ni selector', filled($html->html_body)
            && substr_count($preview, 'srcdoc=') === 1 && str_contains($preview, '<iframe sandbox=""') && str_contains($preview, e('<strong>plano reformado</strong>'))
            && ! str_contains($preview, 'COPIA EN TEXTO') && ! str_contains($preview, '<details><summary') && ! preg_match('/alert\(1\)|rastreo/', $preview), $preview);
        // Senders' footers: the logo inside the message («cid:») is shown from its attachment; web images load (not in advertising).
        $png = base64_encode((string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
        $footer = InboundMails::ingest($teamId, $this->message(['From' => "Gestoría Ficticia <pie.{$tag}@example.test>", 'Subject' => 'Con pie', 'Message-ID' => "<pie-{$tag}@example.test>"],
            'multipart', [['text/html; charset=UTF-8', '8bit', '<p>Un saludo.</p><img src="cid:logo-'.$tag.'@firma" width="120"><img src="https://firma.example/sello.png" width="80">'],
                ['image/png', 'base64', $png, "inline; filename=\"image001.png\"\r\nContent-ID: <logo-{$tag}@firma>"]]));
        $footerView = (string) (fn (InboundMail $m) => self::preview($m))->call(new InboundMailInbox(), $footer);
        $this->check('pie del remitente: la imagen incrustada (cid) se ve en su sitio y las de la web se cargan', ($footer->attachments[0]['cid'] ?? null) === "logo-{$tag}@firma"
            && str_contains($footerView, e('data:image/png;base64,')) && ! str_contains($footerView, 'cid.invalid') && str_contains($footerView, 'img-src data: https:')
            && str_contains($footerView, 'firma.example/sello.png'), $footerView);
        $footer->forceFill(['category' => 'publicidad'])->save();
        $this->check('…en publicidad no se cargan imágenes de la web', str_contains((string) (fn (InboundMail $m) => self::preview($m))->call(new InboundMailInbox(), $footer), 'img-src data:;'));
        $tray = collect(InboundMailInbox::TRAYS)->except(['mios', 'papelera'])->search(fn (array $statuses) => in_array($html->status, $statuses, true));
        $page = Livewire::withQueryParams(['bandeja' => $tray])->test(InboundMailInbox::class)->mountAction(TestAction::make('reply')->table($html));
        $components = $page->instance()->getSchema('mountedActionSchema0')?->getFlatComponents(withHidden: true) ?? [];
        $original = collect($components)->filter(fn ($c) => $c instanceof Html)->map(fn ($c) => (string) $c->getContent())->implode('');
        $upload = collect($components)->first(fn ($c) => $c instanceof FileUpload);
        $this->check('al responder, el original también se ve con formato (sin la copia en texto)', str_contains($original, e('<strong>plano reformado</strong>')) && ! str_contains($original, 'COPIA EN TEXTO'));
        $this->check('«Responder» tiene campo de adjuntos: varios archivos, disco privado, 10 MB cada uno', $upload !== null && $upload->isMultiple()
            && $upload->getDiskName() === InboundMail::DISK && $upload->getVisibility() === 'private' && (int) $upload->getMaxSize() === 10 * 1024 && $upload->getMaxFiles() === 10,
            json_encode([$upload?->getDiskName(), $upload?->getVisibility(), $upload?->getMaxSize()]));

        // Reply with two files from the panel: both go out attached, through the same outgoing mail, and leave no copy.
        $n = $sent()->count();
        $page->set('mountedActions.0.data.body', '<p>Te adjunto el presupuesto y la nota.</p>')
            ->set('mountedActions.0.data.files', [UploadedFile::fake()->createWithContent('presupuesto.pdf', '%PDF-1.4 presupuesto'), UploadedFile::fake()->createWithContent('nota.txt', 'Nota ficticia')])
            ->call('callMountedAction');
        $out = $sent()->slice($n)->first(fn (Email $m) => $to($m) === "arq.{$tag}@example.test");
        $reply = $html->replies()->latest('id')->first();
        $this->check('responder con adjuntos: salen los dos archivos con su nombre en el correo de respuesta', $files($out) === ['presupuesto.pdf' => '%PDF-1.4 presupuesto', 'nota.txt' => 'Nota ficticia']
            && $reply?->status === 'enviado' && (string) $out?->getHeaders()->get(Communications::MAIL_HEADER)?->getBodyAsString() === (string) $reply->getKey() && str_contains((string) $out?->getHtmlBody(), 'presupuesto'),
            json_encode([array_keys($files($out)), $reply?->status, $reply?->error, $page->instance()->getErrorBag()->all(), session()->get('filament.notifications')], JSON_UNESCAPED_UNICODE));
        $this->check('…y no quedan copias de esos archivos en el disco', $disk->files(InboundMails::OUTGOING_DIR) === [], json_encode($disk->files(InboundMails::OUTGOING_DIR)));

        // Forward: the original's attachments plus the files added.
        $n = $sent()->count();
        Livewire::withQueryParams(['bandeja' => 'entrada'])->test(InboundMailInbox::class)->mountAction(TestAction::make('forward')->table($amb))
            ->set('mountedActions.0.data.to', "gestoria.{$tag}@example.test")
            ->set('mountedActions.0.data.files', [UploadedFile::fake()->createWithContent('contrato.pdf', '%PDF-1.4 contrato')])->call('callMountedAction');
        $fw = $sent()->slice($n)->first(fn (Email $m) => $to($m) === "gestoria.{$tag}@example.test");
        $this->check('reenviar con adjuntos: van los del correo original y los añadidos', $files($fw) === ['tarifa.pdf' => '%PDF-1.4 tarifa', 'contrato.pdf' => '%PDF-1.4 contrato'], json_encode(array_keys($files($fw))));

        // New e-mail with a file.
        $n = $sent()->count();
        InboundMails::compose($teamId, $staff, "nuevo.{$tag}@example.test", 'Documentación', '<p>Adjunto la nota simple.</p>', [['nota-simple.pdf', '%PDF-1.4 nota', 'application/pdf']]);
        $this->check('nuevo correo con adjunto', $files($sent()->slice($n)->first(fn (Email $m) => $to($m) === "nuevo.{$tag}@example.test")) === ['nota-simple.pdf' => '%PDF-1.4 nota']);

        // Limits: together at most 20 MB (refused, files removed); only files uploaded for sending can leave.
        $disk->put(InboundMails::OUTGOING_DIR."/a-{$tag}.bin", str_repeat('a', 11 * 1024 * 1024));
        $disk->put(InboundMails::OUTGOING_DIR."/b-{$tag}.bin", str_repeat('b', 11 * 1024 * 1024));
        $refused = false;
        try {
            InboundMails::outgoingAttachments([InboundMails::OUTGOING_DIR."/a-{$tag}.bin", InboundMails::OUTGOING_DIR."/b-{$tag}.bin"]);
        } catch (\RuntimeException) {
            $refused = true;
        }
        $this->check('más de 20 MB de adjuntos en total: no se envía y los archivos se borran', $refused && ! $disk->exists(InboundMails::OUTGOING_DIR."/a-{$tag}.bin") && ! $disk->exists(InboundMails::OUTGOING_DIR."/b-{$tag}.bin"));
        $disk->put("prueba-{$tag}.txt", 'no debe salir');
        $got = InboundMails::outgoingAttachments(["prueba-{$tag}.txt", InboundMails::OUTGOING_DIR."/../prueba-{$tag}.txt"]);
        $this->check('solo salen archivos subidos para enviar: otro archivo del disco no se adjunta ni se borra', $got === [] && $disk->get("prueba-{$tag}.txt") === 'no debe salir');
        $disk->delete("prueba-{$tag}.txt");
        Auth::logout();
    }

    /** «Responsable de cada área»: a dropdown of the team's people, and the e-mails typed before become those people. */
    private function areaOwnerSettings(Team $team, User $staff, User $collabUser, User $extOwner): void
    {
        $teamId = (int) $team->getKey();
        Auth::login($staff);
        Filament::setCurrentPanel('admin');
        Filament::setTenant($team, isQuiet: true);
        $page = Livewire::test(InboundMailSettingsPage::class);
        $fields = collect($page->instance()->form->getFlatComponents(withHidden: true))->filter(fn ($c) => str_starts_with((string) $c->getStatePath(), 'data.owners.'));
        $this->check('ajustes: cada área se elige en un desplegable con las personas del equipo (sin colaboradores)', $fields->count() === count(InboundMail::OWNER_KEYS)
            && $fields->every(fn ($c) => $c instanceof Select && $c->getOptions() === InboundMailAccess::assignableUsers($teamId))
            && isset($fields->first()->getOptions()[(int) $extOwner->getKey()]) && ! isset($fields->first()->getOptions()[(int) $collabUser->getKey()]),
            json_encode($fields->map(fn ($c) => class_basename($c))->values()));
        $page->set('data.owners.fiscal', (string) $extOwner->getKey())->call('save');
        $saved = (array) InboundMailSettings::forTeam($teamId)->area_owners;
        $page->set('data.owners.gestoria', (string) $collabUser->getKey())->call('save');
        $owners = (array) InboundMailSettings::forTeam($teamId)->area_owners;
        $this->check('…al guardar queda la persona (su id); a quien no es del equipo no se le puede dar un área', ($saved['fiscal'] ?? null) === (int) $extOwner->getKey()
            && ($saved['extranjeria'] ?? null) === (int) $extOwner->getKey() && $owners === $saved && $page->instance()->getErrorBag()->has('data.owners.gestoria'),
            json_encode([$saved, $owners, $page->instance()->getErrorBag()->keys()]));
        Auth::logout();

        // Upgrade: the e-mails typed before become the user with that address; one of nobody is dropped (→ «Otros»).
        InboundMailSettings::query()->whereKey($teamId)->update(['area_owners' => json_encode(['fiscal' => ' '.Str::upper($extOwner->email), 'gestoria' => 'nadie.ficticio@example.test'])]);
        (require database_path('migrations/2027_01_18_000001_inbound_mail_area_owners_to_users.php'))->up();
        $owners = (array) InboundMailSettings::forTeam($teamId)->area_owners;
        $this->check('migración: el correo escrito antes pasa a ser la persona con ese correo; el que no es de nadie se quita', $owners === ['fiscal' => (int) $extOwner->getKey()], json_encode($owners));

        // ── «Para» de «Nuevo correo» y «Reenviar»: buscador en GHL, el panel y quien ya escribió ─────────────────────
        config(['ghl.location_id' => 'LOC-PRUEBA']);
        InboundMail::query()->create(['team_id' => $teamId, 'message_hash' => 'buscador-'.Str::random(8), 'from_email' => 'proveedor@ficticio.test', 'from_name' => 'Fontanería Pérez Ficticia',
            'subject' => 'Factura', 'status' => 'entrada', 'category' => 'proveedor', 'is_auto' => false]);
        $hits = RecipientSearch::find($teamId, 'fontaner');
        $this->check('buscador de destinatarios: contactos de GHL (sin los que no tienen correo) y quien ya escribió, en minúsculas',
            array_keys($hits) === ['facturas@fontaneria-ficticia.test', 'clienta@ficticia.test', 'proveedor@ficticio.test']
            && str_contains($hits['proveedor@ficticio.test'], 'Fontanería Pérez Ficticia'), json_encode($hits, JSON_UNESCAPED_UNICODE));
        $typed = RecipientSearch::find($teamId, 'nuevo@ficticio.test');
        $this->check('buscador de destinatarios: una dirección completa escrita a mano también se ofrece', isset($typed['nuevo@ficticio.test']), json_encode($typed, JSON_UNESCAPED_UNICODE));
        config(['ghl.token' => null]);
        $this->check('buscador de destinatarios: sin GHL sigue buscando en el panel; menos de 2 letras no busca',
            array_keys(RecipientSearch::find($teamId, 'fontaner')) === ['proveedor@ficticio.test'] && RecipientSearch::find($teamId, 'f') === []);
        config(['ghl.token' => 'clave-prueba']);

        // ── Gestor de correo: ordenar por remitente y filtros (fechas, remitente, adjuntos, asignado, respuesta) ─────
        Auth::login($staff);
        Filament::setTenant($team, isQuiet: true);
        $r = Str::lower(Str::random(5));
        $zoe = InboundMail::query()->forceCreate(['team_id' => $teamId, 'message_hash' => 'filtros-a-'.$r, 'from_email' => "zoe.{$r}@ficticio.test", 'from_name' => 'Zoe Ficticia',
            'subject' => 'Con adjunto', 'status' => 'entrada', 'category' => 'consulta', 'is_auto' => false, 'attachments' => [['name' => 'plano.pdf']],
            'created_at' => Carbon::parse('2026-01-10 10:00', 'Europe/Madrid')->utc()]);
        $ana = InboundMail::query()->forceCreate(['team_id' => $teamId, 'message_hash' => 'filtros-b-'.$r, 'from_email' => "ana.{$r}@ficticio.test", 'from_name' => null,
            'subject' => 'Sin adjunto', 'status' => 'entrada', 'category' => 'consulta', 'is_auto' => false, 'assigned_to' => $staff->getKey(),
            'created_at' => Carbon::parse('2026-01-20 23:30', 'Europe/Madrid')->utc()]);
        $mine = fn ($c): array => $c->instance()->getTableRecords()->pluck('from_email')->filter(fn ($e) => str_contains((string) $e, ".{$r}@"))->values()->all();
        $inbox = fn () => Livewire::withQueryParams(['bandeja' => 'entrada'])->test(InboundMailInbox::class)->set('tableFilters.from_email.values', [$zoe->from_email, $ana->from_email]);
        $byName = $inbox()->call('sortTable', 'from_email', 'asc');
        $this->check('gestor de correo: filtro por remitente y orden por nombre (sin distinguir mayúsculas)', $mine($byName) === [$ana->from_email, $zoe->from_email], json_encode($mine($byName)));
        $this->check('…orden por nombre al revés', $mine($inbox()->call('sortTable', 'from_email', 'desc')) === [$zoe->from_email, $ana->from_email]);
        $this->check('…filtro de fechas (el último día entero, hora de Madrid)', $mine($inbox()->set('tableFilters.fecha.desde', '2026-01-15')->set('tableFilters.fecha.hasta', '2026-01-20')) === [$ana->from_email]
            && $mine($inbox()->set('tableFilters.fecha.hasta', '2026-01-10')) === [$zoe->from_email]);
        $this->check('…filtros «con adjuntos» y «sin asignar»', $mine($inbox()->set('tableFilters.adjuntos.value', true)) === [$zoe->from_email]
            && $mine($inbox()->set('tableFilters.adjuntos.value', false)) === [$ana->from_email] && $mine($inbox()->set('tableFilters.assigned_to.value', 'sin')) === [$zoe->from_email]);
        $this->check('…filtro «Sin responder»', count($mine($inbox()->set('tableFilters.respondido.value', false))) === 2 && $mine($inbox()->set('tableFilters.respondido.value', true)) === []);
    }

    /**
     * A fake IMAP server: its whole answer is written in advance to one end of a socket pair; the real client
     * reads it from the other end. What the client sent is captured for the read-only checks.
     *
     * @param  list<int>|null  $search
     * @param  array<int, string>  $messages
     */
    private function imap(int $uidvalidity, int $uidnext, ?array $search, array $messages): ImapMailbox
    {
        [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $t = 0;
        $out = "* OK [CAPABILITY IMAP4rev1] servidor de prueba\r\n* ".count($messages)." EXISTS\r\n* OK [UIDVALIDITY {$uidvalidity}] UIDs\r\n* OK [UIDNEXT {$uidnext}] next\r\nA".(++$t)." OK [READ-ONLY] EXAMINE completed\r\n";
        if ($search !== null) {
            $out .= '* SEARCH '.implode(' ', $search)."\r\nA".(++$t)." OK SEARCH completed\r\n";
            foreach ($messages as $uid => $raw) {
                $out .= "* {$uid} FETCH (UID {$uid} BODY[] {".strlen($raw)."}\r\n".$raw.")\r\nA".(++$t)." OK FETCH completed\r\n";
            }
        }
        $out .= "* BYE\r\nA".(++$t)." OK LOGOUT completed\r\n";
        fwrite($server, $out);
        $box = new ImapMailbox($client);
        $this->pendingLog[] = [$server, $box];   // what the client sent is collected once it has logged out

        return $box;
    }

    /** @var list<array{0: resource, 1: ImapMailbox}> */
    private array $pendingLog = [];

    private function flushLog(): void
    {
        foreach ($this->pendingLog as $i => [$server, $box]) {
            if (! empty($box->sent) && str_contains(implode("\n", $box->sent), 'LOGOUT')) {
                stream_set_blocking($server, false);
                array_push($this->imapLog, ...array_filter(explode("\r\n", (string) stream_get_contents($server))));
                unset($this->pendingLog[$i]);
            }
        }
    }

    /**
     * @param  array<string, string>  $headers
     * @param  string|list<array{0: string, 1: string, 2: string, 3?: string}>  $body  text, or parts [type, encoding, body, disposition]
     */
    private function message(array $headers, string $kind, string|array $body): string
    {
        $headers += ['To' => 'info@example.test', 'Date' => now()->toRfc2822String(), 'MIME-Version' => '1.0'];
        if ($kind === 'text') {
            $headers['Content-Type'] = 'text/plain; charset=UTF-8';
            $headers['Content-Transfer-Encoding'] = '8bit';
        } else {
            $boundary = 'b-'.Str::random(12);
            $headers['Content-Type'] = 'multipart/mixed; boundary="'.$boundary.'"';
            $parts = '';
            foreach ($body as $p) {
                $parts .= "--{$boundary}\r\nContent-Type: {$p[0]}\r\nContent-Transfer-Encoding: {$p[1]}\r\n".(isset($p[3]) ? "Content-Disposition: {$p[3]}\r\n" : '')."\r\n{$p[2]}\r\n";
            }
            $body = "Preámbulo MIME\r\n".$parts."--{$boundary}--\r\n";
        }
        $head = '';
        foreach ($headers as $k => $v) {
            $head .= "{$k}: {$v}\r\n";
        }

        return $head."\r\n".str_replace(["\r\n", "\n"], ["\n", "\r\n"], (string) $body);
    }

    private function team(string $name): Team
    {
        $owner = $this->newUser("Titular {$name}");
        $team = Team::withoutEvents(fn () => Team::query()->forceCreate(['user_id' => $owner->id, 'name' => $name, 'personal_team' => false]));
        $owner->forceFill(['current_team_id' => $team->id])->saveQuietly();

        return $team;
    }

    private function user(string $name, Team $team, string $role): User
    {
        $user = $this->newUser($name);
        $user->forceFill(['current_team_id' => $team->id])->saveQuietly();
        DB::table('team_user')->insert(['team_id' => $team->id, 'user_id' => $user->id, 'role' => 'editor', 'created_at' => now(), 'updated_at' => now()]);
        $roleId = DB::table('roles')->where(['team_id' => $team->id, 'name' => $role, 'guard_name' => 'web'])->value('id')
            ?? DB::table('roles')->insertGetId(['team_id' => $team->id, 'name' => $role, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('model_has_roles')->insert(['role_id' => $roleId, 'model_type' => $user->getMorphClass(), 'model_id' => $user->id, 'team_id' => $team->id]);

        return $user;
    }

    private function newUser(string $name): User
    {
        return User::withoutEvents(fn () => User::query()->forceCreate([
            'name' => $name, 'email' => 'prueba-correo-'.bin2hex(random_bytes(5)).'@example.com', 'password' => bcrypt(bin2hex(random_bytes(16))),
            'locale' => 'es', 'email_verified_at' => now(),
        ]));
    }

    /** A PDF or an image opens inside the panel; anything else (whatever the sender declares) is only downloaded. */
    private function attachmentViewer(InboundMail $mail, User $staff): void
    {
        $url = route('clarto.correo.adjunto', ['mail' => $mail->getKey(), 'index' => 0], false);
        Auth::login($staff);
        $inline = app(HttpKernel::class)->handle(Request::create($url, 'GET'));
        $download = app(HttpKernel::class)->handle(Request::create($url.'?descargar=1', 'GET'));
        $preview = (string) (new \ReflectionMethod(InboundMailInbox::class, 'preview'))->invoke(null, $mail);
        Auth::logout();
        $this->check('adjunto PDF: se ve dentro del panel (en línea, enmarcable solo por el panel) y se puede descargar',
            $inline->getStatusCode() === 200 && str_starts_with((string) $inline->headers->get('Content-Disposition'), 'inline')
            && $inline->headers->get('Content-Type') === 'application/pdf' && $inline->headers->get('X-Frame-Options') === 'SAMEORIGIN'
            && str_starts_with((string) $download->headers->get('Content-Disposition'), 'attachment') && $download->headers->get('Content-Type') === 'application/octet-stream',
            json_encode([$inline->headers->get('Content-Disposition'), $inline->headers->get('Content-Type'), $inline->headers->get('X-Frame-Options'), $download->headers->get('Content-Disposition')]));
        $this->check('al ver el correo, el PDF sale en un visor desplegable y con enlace de descarga',
            str_contains($preview, '<iframe src="'.e(url($url)).'"') && str_contains($preview, e(url($url).'?descargar=1')), $preview);
        $this->check('solo PDF e imágenes se muestran: HTML, SVG o un tipo genérico con otra extensión se descargan',
            InboundMailAttachmentController::inlineType(['name' => 'foto.JPG', 'type' => 'image/jpeg; name=foto.JPG']) === 'image/jpeg'
            && InboundMailAttachmentController::inlineType(['name' => 'plano.pdf', 'type' => 'application/octet-stream']) === 'application/pdf'
            && InboundMailAttachmentController::inlineType(['name' => 'factura.pdf', 'type' => 'text/html']) === null
            && InboundMailAttachmentController::inlineType(['name' => 'logo.svg', 'type' => 'image/svg+xml']) === null
            && InboundMailAttachmentController::inlineType(['name' => 'pagina.html', 'type' => 'application/octet-stream']) === null
            && InboundMailAttachmentController::inlineType(['name' => 'contrato.docx', 'type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document']) === null);
    }

    private function get(string $uri, User $user): int
    {
        Auth::login($user);
        $status = app(HttpKernel::class)->handle(Request::create($uri, 'GET'))->getStatusCode();
        Auth::logout();

        return $status;
    }

    private function check(string $label, bool $ok, string $detail = ''): void
    {
        $this->flushLog();
        $ok ? $this->pass++ : $this->fail++;
        $this->line(($ok ? 'PASS  ' : 'FAIL  ').$label.(! $ok && $detail !== '' ? '  ['.$detail.']' : ''));
    }
}
