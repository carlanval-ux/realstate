<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Filament\Communications\CommunicationsUi;
use App\Filament\Pages\WhatsAppSentLog;
use App\Models\WhatsAppLine;
use App\Models\Communication;
use App\Models\User;
use App\WhatsApp\Phone;
use App\WhatsApp\Waha;
use App\WhatsApp\WhatsApp;
use Illuminate\Console\Command;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\RealEstate\Instructions\Models\Instruction;
use Liberu\RealEstate\Parties\Models\Party;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * WhatsApp (WAHA) end to end with a SIMULATED WAHA (Http::fake that keeps the session state) and the real webhook
 * route. Runs in a rolled-back transaction: nothing is kept and nothing reaches WhatsApp.
 *
 *   php artisan clarto:whatsapp-prueba
 */
final class TestWhatsApp extends Command
{
    protected $signature = 'clarto:whatsapp-prueba';

    protected $description = 'Test the WhatsApp (WAHA) integration with a simulated WAHA (nothing is kept)';

    private int $pass = 0;

    private int $fail = 0;

    /** @var array{exists: bool, status: string, sent: list<array<string, mixed>>, created: ?array<string, mixed>, put: int} */
    private array $waha = ['exists' => false, 'status' => 'STOPPED', 'sent' => [], 'created' => null, 'put' => 0];

    public function handle(): int
    {
        config(['whatsapp.url' => 'http://waha.prueba:3000', 'whatsapp.api_key' => 'clave-prueba', 'whatsapp.webhook_hmac_key' => 'hmac-prueba',
            'whatsapp.webhook_url' => 'http://liberu-app/api/v1/whatsapp/webhook', 'whatsapp.session' => 'default']);

        DB::beginTransaction();
        try {
            $this->scenarios();
        } finally {
            DB::rollBack();
        }

        $this->line(sprintf('RESULT: %d passed, %d failed (WAHA simulated with Http::fake; database rolled back)', $this->pass, $this->fail));

        return $this->fail === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function scenarios(): void
    {
        $this->fakeWaha();
        $team = Team::query()->oldest()->firstOrFail();
        $actor = (int) ($team->user_id ?? 1);
        DB::table('clarto_whatsapp_links')->where('team_id', $team->getKey())->delete();
        $line = WhatsAppLine::forTeam($team->getKey());
        $line->update(['status' => 'SIN_CREAR', 'phone' => null]);
        $waha = new Waha;

        // 1. Session: start, QR, status.
        $waha->start($line->session);
        $created = $this->waha['created'] ?? [];
        $hook = $created['config']['webhooks'][0] ?? [];
        $this->check('vincular: crea la sesión en WAHA con webhook interno firmado (HMAC) y la arranca',
            ($created['name'] ?? null) === 'default' && ($created['start'] ?? false) === true && ($hook['url'] ?? '') === 'http://liberu-app/api/v1/whatsapp/webhook'
            && ($hook['hmac']['key'] ?? '') === 'hmac-prueba' && in_array('message', $hook['events'] ?? [], true));
        $this->check('estado: esperando el escaneo del QR', $line->refreshFromWaha($waha)->status === 'SCAN_QR_CODE' && ! $line->connected());
        $this->check('QR obtenido en el servidor como imagen', str_starts_with((string) $waha->qr($line->session), 'data:image/png;base64,'));

        $this->check('webhook sin firma válida: 401', $this->webhook(['id' => 'evt_x', 'event' => 'session.status', 'session' => 'default', 'payload' => ['status' => 'WORKING']], sign: 'otra')->getStatusCode() === 401);
        $this->check('webhook llegado por el proxy público: 403', $this->webhook(['id' => 'evt_y', 'event' => 'session.status', 'session' => 'default', 'payload' => ['status' => 'WORKING']], viaProxy: true)->getStatusCode() === 403);
        $this->waha['status'] = 'WORKING';
        $this->webhook(['id' => 'evt_'.Str::ulid(), 'event' => 'session.status', 'session' => 'default', 'me' => ['id' => '34960000000@c.us', 'pushName' => 'CLARTO'], 'payload' => ['status' => 'WORKING']]);
        $line->refresh();
        $this->check('escaneado: línea conectada con su número (E.164)', $line->connected() && $line->phone === '+34960000000');

        // 2. Send from the owner's 360 profile (and from the file).
        $make = fn (string $name, string $phone): Party => Party::query()->create(['team_id' => $team->getKey(), 'created_by' => $actor, 'type' => 'vendor', 'name' => $name, 'phone' => $phone]);
        $ana = $make('Ana Prueba Ficticia', '600 111 222');
        $bea = $make('Bea Prueba Ficticia', '+34 611 000 333');
        $carla = $make('Carla Prueba Ficticia', '0034611000333');
        $file = Instruction::query()->create(['team_id' => $team->getKey(), 'created_by' => $actor, 'party_id' => $ana->getKey(), 'subject' => 'Encargo prueba WhatsApp', 'status' => 'draft']);

        $this->check('teléfonos normalizados a E.164', Phone::e164('600 111 222') === '+34600111222' && Phone::e164('0034611000333') === '+34611000333' && Phone::e164('abc') === null);
        $this->check('el expediente abre la conversación con su propietario', CommunicationsUi::party($file)?->is($ana) === true);
        $text = WhatsApp::render("Hola {nombre}, soy {agente} de {empresa}. {enlace_firma}", $ana, $file, 'Agente Prueba');
        $this->check('plantilla rellenada con la ficha; lo desconocido queda entre llaves', str_starts_with($text, 'Hola Ana, soy Agente Prueba de ') && str_contains($text, '{enlace_firma}'));
        $refused = false;
        try {
            WhatsApp::send($ana, '+34600111222', $text, (string) Str::uuid(), $actor);
        } catch (RuntimeException) {
            $refused = true;
        }
        $this->check('no se envía con campos sin completar', $refused && $this->waha['sent'] === []);

        $key = (string) Str::uuid();
        $sent = WhatsApp::send($ana, '600111222', 'Hola Ana, le escribimos de prueba.', $key, $actor, $file);
        $this->check('envío desde la ficha: enviado a 34600111222@c.us con su id de WhatsApp',
            $sent->status === 'enviado' && filled($sent->provider_id) && ($this->waha['sent'][0]['chatId'] ?? '') === '34600111222@c.us' && $sent->instruction_id === $file->getKey());
        $again = WhatsApp::send($ana, '600111222', 'Hola Ana, le escribimos de prueba.', $key, $actor, $file);
        $this->check('mismo envío repetido (doble clic / reintento): no se reenvía', $again->is($sent) && count($this->waha['sent']) === 1);

        $this->webhook(['id' => 'evt_'.Str::ulid(), 'event' => 'message.ack', 'session' => 'default', 'payload' => ['id' => $sent->provider_id, 'ack' => 2]]);
        $this->check('acuse de WhatsApp: entregado', $sent->refresh()->status === 'entregado');

        // 3. Inbound reply → the right owner.
        $reply = $this->inbound('34600111222@c.us', 'Perfecto, gracias');
        $msg = Communication::query()->where('provider_id', $reply['payload']['id'])->first();
        $this->check('respuesta entrante vinculada a la propietaria correcta', $msg?->party_id === $ana->getKey() && $msg->status === 'recibido' && $msg->phone === '+34600111222');
        $this->check('historial de la ficha: enviado y recibido en orden', WhatsApp::conversation($ana)->pluck('direction')->all() === ['out', 'in']);

        // 4. Duplicates: same event again, and the same message under another event id.
        $count = Communication::query()->count();
        $r1 = $this->webhook($reply);
        $r2 = $this->webhook(['id' => 'evt_'.Str::ulid()] + $reply);
        $this->check('webhook duplicado (mismo evento y otro evento del mismo mensaje): sin duplicados',
            json_decode((string) $r1->getContent(), true)['estado'] === 'duplicado' && $r2->getStatusCode() === 200 && Communication::query()->count() === $count);

        // 5. Ambiguous or unknown phone: stored without contact for GoHighLevel and the modules; no queue, no new contact.
        $amb = $this->inbound('34611000333@c.us', '¿Quién me escribe?');
        $amsg = Communication::query()->where('provider_id', $amb['payload']['id'])->first();
        $this->check('teléfono de dos contactos: se guarda como recibido, sin contacto ni candidatos (no hay cola «por vincular»)',
            $amsg?->party_id === null && $amsg->status === 'recibido' && $amsg->candidates === null);
        $unknown = $this->inbound('34699999999@c.us', 'Vi su anuncio');
        $this->check('número desconocido: recibido, sin crear contactos (la conversación sigue en GHL)',
            Communication::query()->where('provider_id', $unknown['payload']['id'])->value('status') === 'recibido' && Party::query()->where('phone', 'like', '%699999999%')->doesntExist());

        // 6. Disconnect, then reconnect.
        $waha->logout($line->session);
        $this->webhook(['id' => 'evt_'.Str::ulid(), 'event' => 'session.status', 'session' => 'default', 'payload' => ['status' => 'STOPPED']]);
        $blocked = false;
        try {
            WhatsApp::send($ana, '+34600111222', 'No debería salir', (string) Str::uuid(), $actor);
        } catch (RuntimeException) {
            $blocked = true;
        }
        $this->check('desconectada: no se envía nada', $blocked && $line->refresh()->status === 'STOPPED' && count($this->waha['sent']) === 1);
        $waha->start($line->session);
        $this->check('reconectar: reconfigura el webhook y arranca la sesión existente', $this->waha['put'] === 1 && $line->refreshFromWaha($waha)->status === 'SCAN_QR_CODE');
        $this->waha['status'] = 'WORKING';
        $this->webhook(['id' => 'evt_'.Str::ulid(), 'event' => 'session.status', 'session' => 'default', 'me' => ['id' => '34960000000@c.us'], 'payload' => ['status' => 'WORKING']]);
        $after = WhatsApp::send($ana, '+34600111222', 'De nuevo conectados', (string) Str::uuid(), $actor);
        $this->check('tras reconectar: se envía de nuevo', $after->status === 'enviado' && count($this->waha['sent']) === 2);

        // 7. Writing from Carla's record links her number: her replies reach her even though Bea shares it.
        WhatsApp::send($carla, '+34611000333', 'Hola Carla, te escribimos de prueba.', (string) Str::uuid(), $actor);
        $next = $this->inbound('34611000333@c.us', 'Soy Carla');
        $this->check('tras escribir desde la ficha de Carla, sus respuestas llegan a Carla', Communication::query()->where('provider_id', $next['payload']['id'])->value('party_id') === $carla->getKey());

        // 8. «WhatsApp enviados»: the outbox of the panel; «WhatsApp por vincular» no longer exists.
        $dani = Party::query()->create(['team_id' => $team->getKey(), 'created_by' => $actor, 'type' => 'buyer', 'name' => 'Dani Prueba Ficticia', 'phone' => '655 000 000']);
        $noWa = false;
        try {
            WhatsApp::send($dani, '655000000', 'Hola Dani, prueba sin WhatsApp.', (string) Str::uuid(), $actor);
        } catch (RuntimeException) {
            $noWa = Communication::query()->where('party_id', $dani->getKey())->value('status') === 'error';
        }
        $this->check('número sin WhatsApp: queda registrado como error', $noWa);
        $user = User::query()->findOrFail($actor);
        $user->forceFill(['current_team_id' => $team->getKey()])->save();
        Auth::forgetGuards();
        Auth::guard('web')->setUser($user);
        setPermissionsTeamId($team->getKey());
        $url = WhatsAppSentLog::getUrl(panel: 'admin', tenant: $team);
        $html = (string) ($page = app(Kernel::class)->handle(Request::create($url, 'GET')))->getContent();
        $expected = ['WhatsApp enviados', 'Ana Prueba Ficticia', '+34600111222', 'Ficha del cliente', 'Hola Ana, le escribimos de prueba.', 'Entregado', 'Dani Prueba Ficticia', 'No tiene WhatsApp'];
        $missing = array_values(array_filter($expected, fn (string $s): bool => ! str_contains($html, e($s))));
        $this->check('«WhatsApp enviados»: fecha, destinatario, origen, texto y estado (error con motivo)'.($missing ? ' → falta: '.implode(' | ', $missing) : ''),
            $page->getStatusCode() === 200 && $missing === []);
        $this->check('«WhatsApp enviados»: no muestra los recibidos', ! str_contains($html, e('Vi su anuncio')) && ! str_contains($html, e('Soy Carla')));
        $this->check('«WhatsApp por vincular» ya no existe (404)', app(Kernel::class)->handle(Request::create(str_replace('whatsapp-enviados', 'whatsapp-por-vincular', $url), 'GET'))->getStatusCode() === 404);
        $this->check('«Conversaciones» ya no existe (404): lo entrante vive en GoHighLevel', app(Kernel::class)->handle(Request::create(str_replace('whatsapp-enviados', 'conversaciones', $url), 'GET'))->getStatusCode() === 404);
        Auth::forgetGuards();
    }

    /** WAHA simulated: keeps whether the session exists, its status and what was sent. */
    private function fakeWaha(): void
    {
        Http::preventStrayRequests();
        Http::fake(function (ClientRequest $request) {
            if (! $request->hasHeader('X-Api-Key', 'clave-prueba')) {
                return Http::response(['message' => 'Unauthorized'], 401);
            }
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            $session = fn () => Http::response(['name' => 'default', 'status' => $this->waha['status'], 'me' => $this->waha['status'] === 'WORKING' ? ['id' => '34960000000@c.us', 'pushName' => 'CLARTO'] : null]);

            return match (true) {
                $request->method() === 'POST' && $path === '/api/sessions' => (function () use ($request, $session) {
                    $this->waha = ['exists' => true, 'status' => 'SCAN_QR_CODE', 'created' => $request->data()] + $this->waha;

                    return $session();
                })(),
                $request->method() === 'GET' && $path === '/api/sessions/default' => $this->waha['exists'] ? $session() : Http::response(['message' => 'not found'], 404),
                $request->method() === 'PUT' && $path === '/api/sessions/default' => (function () use ($session) {
                    $this->waha['put']++;

                    return $session();
                })(),
                $request->method() === 'POST' && in_array($path, ['/api/sessions/default/start', '/api/sessions/default/restart'], true) => (function () use ($session) {
                    $this->waha['status'] = 'SCAN_QR_CODE';

                    return $session();
                })(),
                $request->method() === 'POST' && in_array($path, ['/api/sessions/default/logout', '/api/sessions/default/stop'], true) => (function () use ($session) {
                    $this->waha['status'] = 'STOPPED';

                    return $session();
                })(),
                $path === '/api/default/auth/qr' => $this->waha['status'] === 'SCAN_QR_CODE'
                    // The real WAHA answers this client with the PNG itself, not the JSON form (staging, 2026-11-21).
                    ? Http::response('qr-prueba', 200, ['Content-Type' => 'image/png'])
                    : Http::response(['message' => 'not scanning'], 422),
                $request->method() === 'POST' && $path === '/api/sendText' => $this->waha['status'] !== 'WORKING'
                    ? Http::response(['message' => 'session not working'], 422)
                    : (($request->data()['chatId'] ?? '') === '34655000000@c.us'
                        ? Http::response('2 UNKNOWN: recipient is not on WhatsApp', 500)
                        : (function () use ($request) {
                            $this->waha['sent'][] = $request->data();

                            return Http::response(['id' => 'true_'.$request->data()['chatId'].'_'.Str::upper(Str::random(20)), 'body' => $request->data()['text']], 201);
                        })()),
                default => Http::response(['message' => 'unexpected '.$request->method().' '.$path], 500),
            };
        });
    }

    /** @return array<string, mixed> the event delivered */
    private function inbound(string $from, string $body): array
    {
        $event = ['id' => 'evt_'.Str::ulid(), 'timestamp' => now()->getTimestampMs(), 'event' => 'message', 'session' => 'default', 'engine' => 'GOWS',
            'payload' => ['id' => 'false_'.$from.'_'.Str::upper(Str::random(20)), 'timestamp' => now()->timestamp, 'from' => $from, 'fromMe' => false, 'body' => $body, 'hasMedia' => false]];
        $this->webhook($event);

        return $event;
    }

    /** @param array<string, mixed> $event */
    private function webhook(array $event, ?string $sign = null, bool $viaProxy = false): Response
    {
        $body = (string) json_encode($event);
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_WEBHOOK_HMAC' => hash_hmac('sha512', $body, $sign ?? 'hmac-prueba'), 'HTTP_X_WEBHOOK_HMAC_ALGORITHM' => 'sha512'];
        if ($viaProxy) {
            $server['HTTP_X_FORWARDED_FOR'] = '203.0.113.7';
        }

        return app(Kernel::class)->handle(Request::create('/api/v1/whatsapp/webhook', 'POST', [], [], [], $server, $body));
    }

    private function check(string $label, bool $ok): void
    {
        $ok ? $this->pass++ : $this->fail++;
        $this->line(($ok ? 'PASS  ' : 'FAIL  ').$label);
    }
}
