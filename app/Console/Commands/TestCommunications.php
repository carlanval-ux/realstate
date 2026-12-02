<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Collaborators\Collaborator;
use App\Communications\Communications;
use App\Filament\Communications\ClientTimeline;
use App\Filament\Communications\WhatsAppChat;
use App\Models\Communication;
use App\Models\WhatsAppLine;
use App\Rentals\Integration\CommunicationLog;
use App\Rentals\Models\Occupancy;
use App\Rentals\Models\RentalUnit;
use App\Rentals\Occupancies;
use App\WhatsApp\WhatsApp;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\RealEstate\Parties\Models\Party;
use Liberu\RealEstate\Properties\Models\Property;
use RuntimeException;
use Throwable;

/**
 * Communications end to end with every provider SIMULATED (WAHA via Http::fake, SMS simulated driver, e-mail to the
 * in-memory "array" mailer): send each channel from a client record, inbound WhatsApp in the same timeline, rentals
 * and signatures writing to the same log, team isolation, consent, failed sends shown as failed. Rolled back.
 *
 *   php artisan clarto:comunicaciones-prueba
 */
final class TestCommunications extends Command
{
    protected $signature = 'clarto:comunicaciones-prueba';

    protected $description = 'Test client communications (WhatsApp, SMS, e-mail, timeline, inbox) with simulated providers (nothing is kept)';

    private int $pass = 0;

    private int $fail = 0;

    private bool $wahaDown = false;

    /** @var list<array<string, mixed>> */
    private array $whatsappSent = [];

    public function handle(): int
    {
        config([
            'whatsapp.url' => 'http://waha.prueba:3000', 'whatsapp.api_key' => 'clave-prueba', 'whatsapp.webhook_hmac_key' => 'hmac-prueba', 'whatsapp.session' => 'default',
            'firma.sms.driver' => 'simulado', 'firma.sms.only_test_destinations' => true, 'firma.sms.test_destinations' => ['34600222333'],
            'mail.default' => 'array',
        ]);
        Mail::forgetMailers();
        $this->fakeWaha();

        DB::beginTransaction();
        try {
            $this->scenarios();
        } catch (Throwable $e) {
            $this->check('sin excepciones inesperadas', false, $e::class.': '.$e->getMessage().' @ '.basename($e->getFile()).':'.$e->getLine());
        } finally {
            DB::rollBack();
        }

        $this->line(sprintf('RESULT: %d passed, %d failed (WAHA, SMS and e-mail simulated; database rolled back)', $this->pass, $this->fail));

        return $this->fail === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function scenarios(): void
    {
        $team = Team::query()->oldest()->firstOrFail();
        $teamId = (int) $team->getKey();
        $otherTeamId = (int) Team::query()->max('id') + 1000;   // another company (no row needed: isolation is by team_id)
        $actor = (int) ($team->user_id ?? 1);
        DB::table('clarto_whatsapp_links')->where('team_id', $teamId)->delete();
        WhatsAppLine::forTeam($teamId)->update(['status' => WhatsAppLine::WORKING]);

        $make = fn (int $team, string $name, ?string $phone, ?string $email, bool $consent = false): Party => Party::query()->create([
            'team_id' => $team, 'created_by' => $actor, 'type' => 'vendor', 'name' => $name, 'phone' => $phone, 'email' => $email, 'consent_at' => $consent ? now() : null,
        ]);
        $marta = $make($teamId, 'Marta Cliente Ficticia', '600 222 333', 'marta.ficticia@example.test');
        $other = $make($otherTeamId, 'Cliente de Otra Empresa', '600 222 333', 'otra.empresa@example.test');

        // 1. Each channel from the client record.
        $wa = Communications::send($teamId, $marta, 'whatsapp', '600222333', 'Hola Marta, le escribimos por WhatsApp.', ['user_id' => $actor]);
        $sms = Communications::send($teamId, $marta, 'sms', '600222333', 'CLARTO: su visita es mañana a las 10:00.', ['user_id' => $actor]);
        $mail = Communications::send($teamId, $marta, 'email', 'marta.ficticia@example.test', "Hola Marta,\nle enviamos la documentación.", ['subject' => 'Documentación', 'user_id' => $actor]);
        $sentMail = collect(app(MailManager::class)->mailer('array')->getSymfonyTransport()->messages());
        $this->check('WhatsApp desde la ficha: enviado por la línea a 34600222333@c.us', $wa->status === 'enviado' && ($this->whatsappSent[0]['chatId'] ?? '') === '34600222333@c.us');
        $this->check('SMS desde la ficha: enviado (proveedor simulado, número de prueba)', $sms->status === 'enviado' && str_starts_with((string) $sms->provider_id, 'SIM-'));
        $this->check('correo desde la ficha: enviado con el buzón del panel', $mail->status === 'enviado' && $sentMail->count() === 1
            && $sentMail->first()->getOriginalMessage()->getSubject() === 'Documentación');

        $again = Communications::send($teamId, $marta, 'sms', '600222333', 'Repetido', ['key' => 'clave-fija-prueba']);
        $again2 = Communications::send($teamId, $marta, 'sms', '600222333', 'Repetido', ['key' => 'clave-fija-prueba']);
        $this->check('mismo envío repetido: una sola comunicación', $again->is($again2) && Communication::query()->where('idempotency_key', 'clave-fija-prueba')->count() === 1);

        // 2. Failed sends are logged and shown as failed.
        $this->wahaDown = true;
        $failedWa = Communications::send($teamId, $marta, 'whatsapp', '600222333', 'Esto no saldrá');
        $this->wahaDown = false;
        $failedSms = Communications::send($teamId, $marta, 'sms', '611999888', 'Número que no es de prueba');
        $this->check('WhatsApp rechazado por WAHA: «No enviado» con el motivo', $failedWa->status === 'error' && filled($failedWa->error));
        $this->check('SMS a un número que no es de prueba: «No enviado», no sale', $failedSms->status === 'error' && filled($failedSms->error) && $this->whatsappSent !== []);
        $html = view('filament.communications.thread', ['party' => $marta, 'items' => Communications::timeline($marta)])->render();
        $this->check('la ficha muestra los fallos como «No enviado»', substr_count($html, __('Not sent')) >= 2);

        // 3. Inbound WhatsApp lands in the same timeline (and counts as unread).
        $line = WhatsAppLine::forTeam($teamId);
        WhatsApp::handleEvent(['id' => 'evt_'.Str::ulid(), 'event' => 'message', 'session' => $line->session,
            'payload' => ['id' => 'false_34600222333@c.us_'.Str::upper(Str::random(16)), 'from' => '34600222333@c.us', 'fromMe' => false, 'body' => 'Recibido, gracias', 'timestamp' => now()->timestamp]]);
        $timeline = Communications::timeline($marta);
        $this->check('respuesta de WhatsApp en la misma línea de tiempo que SMS y correo',
            $timeline->last()?->direction === Communication::IN && $timeline->pluck('channel')->unique()->sort()->values()->all() === ['email', 'sms', 'whatsapp']);
        $inbox = Communications::inbox($teamId);
        $this->check('bandeja «Conversaciones»: el cliente arriba con 1 sin leer', (int) $inbox->first()?->party_id === $marta->id && (int) $inbox->first()->unread === 1);
        Communications::markRead($marta);
        $this->check('al abrir la conversación queda leída', (int) Communications::inbox($teamId)->first()?->unread === 0);

        // 4. Team isolation.
        $this->check('otra empresa no ve la conversación (ni en su bandeja ni en la ficha de su contacto con el mismo teléfono)',
            Communications::inbox($otherTeamId)->isEmpty() && Communications::timeline($other)->isEmpty());
        $blocked = false;
        try {
            Communications::send($teamId, $other, 'sms', '600222333', 'No');
        } catch (RuntimeException) {
            $blocked = true;
        }
        $this->check('no se puede escribir a un contacto de otra empresa', $blocked);
        $user = new \App\Models\User;
        $user->forceFill(['id' => $actor, 'current_team_id' => $teamId]);
        auth()->setUser($user);
        $hidden = false;
        try {
            $c = new ClientTimeline;
            $c->partyId = $other->id;
            $c->party();
        } catch (ModelNotFoundException) {
            $hidden = true;
        }
        $this->check('la ficha de comunicaciones de otra empresa no se abre (404)', $hidden);

        // 5. Purpose and consent.
        $refused = false;
        try {
            Communications::send($teamId, $marta, 'email', 'marta.ficticia@example.test', 'Nueva promoción', ['subject' => 'Oferta', 'purpose' => 'marketing']);
        } catch (RuntimeException) {
            $refused = true;
        }
        $marta->forceFill(['consent_at' => now()])->save();
        $ok = Communications::send($teamId, $marta, 'email', 'marta.ficticia@example.test', 'Nueva promoción', ['subject' => 'Oferta', 'purpose' => 'marketing']);
        $this->check('comercial sin consentimiento: rechazado; con consentimiento: enviado', $refused && $ok->status === 'enviado' && $ok->purpose === 'marketing');

        // 6. Other modules write to the same log: rentals, signatures, system e-mails.
        $property = Property::query()->create(['team_id' => $teamId, 'created_by' => $actor, 'address' => 'Calle Ficticia 1', 'title' => 'Calle Ficticia 1', 'property_type' => 'apartment', 'status' => 'available', 'deal_type' => 'rent']);
        $unit = RentalUnit::query()->create(['team_id' => $teamId, 'property_id' => $property->id, 'kind' => 'vivienda', 'name' => 'Vivienda', 'max_occupants' => 2]);
        $occupancy = Occupancies::book(['unit_id' => $unit->id, 'module' => 'tradicional', 'kind' => 'contrato', 'purpose' => 'habitual', 'planned_start' => '2027-01-01', 'planned_end' => '2032-01-01', 'occupants' => 1, 'rent_amount' => 900, 'rent_period' => 'mes', 'due_day' => 5],
            [['party_id' => $marta->id, 'role' => 'arrendatario', 'name' => $marta->name, 'phone' => '+34600222333']]);
        app(CommunicationLog::class)->log($occupancy, 'sms', 'cobro', '+34600222333', 'Recibo', 'CLARTO: recibo de enero pendiente.');
        $rental = Communication::query()->where('source', 'alquileres')->latest('id')->first();
        $this->check('Alquileres envía por el canal real y queda en la ficha del inquilino',
            $rental?->party_id === $marta->id && $rental->status === 'enviado' && $rental->related_type === (new Occupancy)->getMorphClass() && $occupancy->events()->where('type', 'comunicacion')->exists());

        Communications::record($teamId, 'sms', Communication::OUT, ['phone' => '+34600222333', 'body' => 'CLARTO: tiene un documento para firmar "Encargo": [enlace de firma]', 'purpose' => 'firma', 'source' => 'firma']);
        Mail::raw('Su documento está listo para firmar.', fn ($m) => $m->to('marta.ficticia@example.test')->subject('Documento para firmar'));
        $sources = Communications::timeline($marta)->pluck('source')->all();
        $system = Communication::query()->where('source', 'sistema')->where('party_id', $marta->id)->latest('id')->first();
        $this->check('SMS de firma y correo del sistema en la ficha (correo del sistema: solo el asunto)',
            in_array('firma', $sources, true) && $system?->subject === 'Documento para firmar' && ! str_contains((string) $system->body, 'listo para firmar'));
        $this->check('el correo enviado desde la ficha no se registra dos veces', Communication::query()->where('party_id', $marta->id)->where('subject', 'Documentación')->count() === 1);

        $this->whatsAppChat($team, $otherTeamId, $marta);
    }

    /** 7. WhatsApp window (chat) on the client's and the collaborator's records: WhatsApp only, in order, status, sending, access. */
    private function whatsAppChat(Team $team, int $otherTeamId, Party $marta): void
    {
        $teamId = (int) $team->getKey();
        $staff = \App\Models\User::query()->findOrFail($team->user_id);
        $staff->forceFill(['current_team_id' => $teamId]);
        auth()->setUser($staff);
        $line = WhatsAppLine::forTeam($teamId);
        $inbound = fn (string $from, string $body) => WhatsApp::handleEvent(['id' => 'evt_'.Str::ulid(), 'event' => 'message', 'session' => $line->session,
            'payload' => ['id' => 'false_'.$from.'_'.Str::upper(Str::random(16)), 'from' => $from, 'fromMe' => false, 'body' => $body, 'timestamp' => now()->timestamp]]);
        $ack = fn (Communication $c, int $ack) => WhatsApp::handleEvent(['id' => 'evt_'.Str::ulid(), 'event' => 'message.ack', 'session' => $line->session,
            'payload' => ['id' => $c->provider_id, 'ack' => $ack, 'from' => '34960000000@c.us']]);
        $access = function (callable $open): string {
            try {
                $open();

                return 'ok';
            } catch (ModelNotFoundException) {
                return '404';
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                return (string) $e->getStatusCode();
            }
        };

        // Client: send from the window, delivered / read, reply in order, WhatsApp only.
        $chat = new WhatsAppChat;
        $chat->mount(WhatsAppChat::CLIENT, $marta->id);
        $firstKey = $chat->key;
        $sentBefore = count($this->whatsappSent);
        $chat->body = 'Hola Marta, te escribo desde la ventana de WhatsApp.';
        $chat->send();
        $out = Communication::query()->where('party_id', $marta->id)->where('body', 'Hola Marta, te escribo desde la ventana de WhatsApp.')->first();
        $this->check('ventana del cliente: envía por la línea del equipo (servicio, con autor) y vacía el cuadro',
            $out?->status === 'enviado' && $out->channel === 'whatsapp' && $out->purpose === 'servicio' && (int) $out->user_id === (int) $staff->id
            && count($this->whatsappSent) === $sentBefore + 1 && ($this->whatsappSent[$sentBefore]['chatId'] ?? '') === '34600222333@c.us'
            && $chat->body === '' && $chat->key !== $firstKey);
        $again = WhatsAppChat::deliver($marta, 'Doble clic', 'clave-ventana-fija', (int) $staff->id);
        $again2 = WhatsAppChat::deliver($marta, 'Doble clic', 'clave-ventana-fija', (int) $staff->id);
        $this->check('ventana: un doble clic no envía dos veces', $again->is($again2) && count($this->whatsappSent) === $sentBefore + 2);

        $ack($out, 2);
        $delivered = $out->fresh()->status;
        $ack($out, 3);
        $inbound('34600222333@c.us', 'Perfecto, gracias por escribir');
        $items = WhatsAppChat::messages($marta);
        $this->check('ventana del cliente: «Entregado» y luego «Leído» con el acuse de WhatsApp', $delivered === 'entregado' && $out->fresh()->status === 'leido');
        $this->check('ventana del cliente: solo WhatsApp (ni SMS ni correo), en orden, con la respuesta al final',
            $items->pluck('channel')->unique()->all() === ['whatsapp'] && $items->pluck('id')->all() === $items->pluck('id')->sort()->values()->all()
            && $items->last()?->body === 'Perfecto, gracias por escribir' && $items->contains('id', $out->id));

        $this->check('la respuesta cuenta como no leída hasta que la ventana se ve', WhatsAppChat::unread($marta) === 1);
        $chat = new WhatsAppChat;   // a window just opened (another tab, not on screen yet)
        $chat->mount(WhatsAppChat::CLIENT, $marta->id);
        $chat->render();
        $unreadUnseen = WhatsAppChat::unread($marta);
        $chat->markSeen();
        $html = $chat->render()->render();
        $this->check('sin verla no se marca leída; vista, queda leída; muestra la respuesta y el estado y se actualiza sola', $unreadUnseen === 1 && WhatsAppChat::unread($marta) === 0
            && str_contains($html, 'Perfecto, gracias por escribir') && str_contains($html, e($out->fresh()->statusLabel())) && str_contains($html, 'wire:poll'),
            sprintf('sin leer: %d → %d; estado «%s» %s; poll %s', $unreadUnseen, WhatsAppChat::unread($marta), $out->fresh()->statusLabel(),
                str_contains($html, e($out->fresh()->statusLabel())) ? 'sí' : 'no', str_contains($html, 'wire:poll') ? 'sí' : 'no'));
        // In the browser $wire.x() resolves a property before a method: the view must call a method no property shadows.
        preg_match('/x-intersect[^=]*="\$wire\.(\w+)\(\)"/', $html, $seenCall);
        $this->check('al aparecer en pantalla la vista llama a un método (no a una propiedad con el mismo nombre)',
            isset($seenCall[1]) && method_exists(WhatsAppChat::class, $seenCall[1]) && ! property_exists(WhatsAppChat::class, $seenCall[1]), $seenCall[1] ?? 'sin x-intersect');

        $chat->body = 'Mensaje con {enlace_firma}';
        $chat->send();
        $this->check('un texto con un campo sin completar no sale (se queda en el cuadro)', $chat->body === 'Mensaje con {enlace_firma}' && count($this->whatsappSent) === $sentBefore + 2);
        $chat->body = '';

        // Collaborator: its WhatsApp number, also the requests assistant's messages; never linked to a contact, never GoHighLevel.
        $carla = Collaborator::query()->create(['team_id' => $teamId, 'kind' => 'persona', 'name' => 'Carla Colaboradora Ficticia', 'email' => 'carla.chat.'.Str::lower(Str::random(6)).'@example.test',
            'whatsapp' => '600 444 555', 'locale' => 'es', 'owner_id' => $staff->id, 'status' => Collaborator::ACTIVE, 'created_by' => $staff->id]);
        $httpBefore = count(Http::recorded());
        Communications::send($teamId, null, 'whatsapp', (string) $carla->whatsapp, 'Hola Carla, ¿tienes algo en Sagunto?', ['source' => 'solicitudes', 'related' => $carla]);
        $collabChat = new WhatsAppChat;
        $collabChat->mount(WhatsAppChat::COLLABORATOR, $carla->id);
        $collabChat->body = 'Te llamo esta tarde, Carla.';
        $collabChat->send();
        $inbound('34600444555@c.us', 'Sí, un piso de tres dormitorios');
        $sent = Communication::query()->where('team_id', $teamId)->where('body', 'Te llamo esta tarde, Carla.')->first();
        $carlaItems = WhatsAppChat::messages($carla);
        $this->check('ventana del colaborador: envía a su WhatsApp, sin vincularlo a ningún contacto',
            $sent?->status === 'enviado' && $sent->party_id === null && $sent->related_id === (string) $carla->id && $sent->source === 'colaboradores'
            && end($this->whatsappSent)['chatId'] === '34600444555@c.us'
            && ! DB::table('clarto_whatsapp_links')->where('team_id', $teamId)->where('phone', '+34600444555')->exists());
        $this->check('ventana del colaborador: asistente, equipo y respuesta, en orden; nada de otros clientes',
            $carlaItems->pluck('body')->all() === ['Hola Carla, ¿tienes algo en Sagunto?', 'Te llamo esta tarde, Carla.', 'Sí, un piso de tres dormitorios']
            && ! WhatsAppChat::messages($marta)->contains('body', 'Sí, un piso de tres dormitorios'));
        $newHttp = collect(Http::recorded())->slice($httpBefore)->map(fn (array $pair): string => $pair[0]->url());
        $this->check('los mensajes del colaborador no van a GoHighLevel (solo peticiones a la línea; número excluido del conector)',
            $newHttp->isNotEmpty() && $newHttp->every(fn (string $url): bool => str_starts_with($url, 'http://waha.prueba:3000')) && Collaborator::ownsAddress($teamId, '+34600444555'));
        $collabChat->markSeen();
        $collabHtml = $collabChat->render()->render();
        $this->check('la ventana del colaborador muestra quién escribió (asistente) y avisa de que no pasa a GoHighLevel',
            str_contains($collabHtml, e(__('chat_whatsapp.sources.solicitudes'))) && str_contains($collabHtml, e(__('chat_whatsapp.not_ghl'))) && WhatsAppChat::unread($carla) === 0);

        $noPhone = Collaborator::query()->create(['team_id' => $teamId, 'kind' => 'persona', 'name' => 'Sin WhatsApp Ficticio', 'locale' => 'es', 'status' => Collaborator::ACTIVE, 'created_by' => $staff->id]);
        try {
            WhatsAppChat::deliver($noPhone, 'Hola', (string) Str::uuid(), null);
            $refused = false;
        } catch (RuntimeException) {
            $refused = true;
        }
        $this->check('colaborador sin WhatsApp: la ventana lo avisa y no envía nada',
            $refused && str_contains(view('filament.communications.whatsapp-chat', WhatsAppChat::viewData($noPhone, WhatsAppChat::COLLABORATOR))->render(), e(__('chat_whatsapp.no_phone_collaborator'))));

        // Access: staff only, own team only, never a collaborator user.
        $foreign = Collaborator::query()->create(['team_id' => $otherTeamId, 'kind' => 'persona', 'name' => 'Colaborador de Otra Empresa', 'whatsapp' => '600 444 555', 'locale' => 'es', 'status' => Collaborator::ACTIVE]);
        $foreignParty = Party::query()->forTeam($otherTeamId)->first();
        $this->check('otra empresa: ni su colaborador ni su cliente se abren (404)',
            $access(fn () => (new WhatsAppChat)->mount(WhatsAppChat::COLLABORATOR, $foreign->id)) === '404'
            && $access(fn () => (new WhatsAppChat)->mount(WhatsAppChat::CLIENT, (int) $foreignParty?->id)) === '404');
        $carlaUser = \App\Models\User::withoutEvents(fn () => \App\Models\User::query()->forceCreate(['name' => 'Carla Colaboradora Ficticia', 'email' => 'carla.usuario.'.Str::lower(Str::random(8)).'@example.test',
            'password' => bcrypt(Str::random(32)), 'locale' => 'es', 'email_verified_at' => now(), 'current_team_id' => $teamId]));
        $carla->forceFill(['user_id' => $carlaUser->id])->save();
        auth()->setUser($carlaUser);
        $this->check('un usuario colaborador no puede abrir ninguna ventana (403)',
            $access(fn () => (new WhatsAppChat)->mount(WhatsAppChat::COLLABORATOR, $carla->id)) === '403'
            && $access(fn () => (new WhatsAppChat)->mount(WhatsAppChat::CLIENT, $marta->id)) === '403');
        $member = \App\Models\User::withoutEvents(fn () => \App\Models\User::query()->forceCreate(['name' => 'Miembro Sin Rol Ficticio', 'email' => 'miembro.'.Str::lower(Str::random(8)).'@example.test',
            'password' => bcrypt(Str::random(32)), 'locale' => 'es', 'email_verified_at' => now(), 'current_team_id' => $teamId]));
        auth()->setUser($member);
        $this->check('un miembro sin acceso de personal no abre la ventana del colaborador (403)',
            $access(fn () => (new WhatsAppChat)->mount(WhatsAppChat::COLLABORATOR, $carla->id)) === '403');
        auth()->setUser($staff);
    }

    private function fakeWaha(): void
    {
        Http::preventStrayRequests();
        Http::fake(function (ClientRequest $request) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            if (! str_starts_with($request->url(), 'http://waha.prueba:3000') || ! $request->hasHeader('X-Api-Key', 'clave-prueba')) {
                return Http::response(['message' => 'unexpected'], 500);
            }
            if ($path === '/api/sendText') {
                if ($this->wahaDown) {
                    return Http::response(['message' => 'session not working'], 422);
                }
                $this->whatsappSent[] = $request->data();

                return Http::response(['id' => 'true_'.$request->data()['chatId'].'_'.Str::upper(Str::random(16))], 201);
            }

            return Http::response(['name' => 'default', 'status' => 'WORKING', 'me' => ['id' => '34960000000@c.us']]);
        });
    }

    private function check(string $label, bool $ok, string $detail = ''): void
    {
        $ok ? $this->pass++ : $this->fail++;
        $this->line(($ok ? 'PASS  ' : 'FAIL  ').$label.(! $ok && $detail !== '' ? '  ['.$detail.']' : ''));
    }
}
