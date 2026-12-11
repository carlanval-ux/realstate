<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Collaborators\Collaborator;
use App\Signing\AutoSign;
use App\Signing\DocusealCheck;
use App\Signing\DocxPdf;
use App\Signing\DocusealProvider;
use App\Signing\FormTemplate;
use App\Signing\Signing;
use App\Signing\SigningFailed;
use App\Signing\SignatureEvent;
use App\Signing\SignatureRequest;
use App\Signing\SmsMessage;
use Illuminate\Console\Command;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\RealEstate\Instructions\Models\Instruction;
use Liberu\RealEstate\Parties\Models\Party;
use Liberu\RealEstate\Properties\Models\Property;
use Throwable;

/**
 * Formularios + signing end to end with SIMULATED DocuSeal and dealer-SMS answers (Http::fake), webhooks through the
 * real HTTP route. Fictitious owner and property; database rolled back; files on a throw-away disk.
 *
 *   php artisan clarto:firma-prueba
 */
final class TestSigning extends Command
{
    protected $signature = 'clarto:firma-prueba';

    protected $description = 'Test Formularios and signing with simulated DocuSeal and SMS answers (nothing is kept)';

    private const SECRET = 'whsec_prueba';

    private int $pass = 0;

    private int $fail = 0;

    public function handle(): int
    {
        config([
            'firma.driver' => 'docuseal', 'firma.disk' => 'firma-prueba',
            'firma.docuseal.environment' => 'sandbox', 'firma.docuseal.api_key' => 'ds-prueba', 'firma.docuseal.webhook_secret' => self::SECRET,
            'firma.sms.driver' => 'redtelecom', 'firma.sms.username' => 'usuario-prueba', 'firma.sms.password' => 'clave-prueba', 'firma.sms.sender' => 'CLARTO',
            'firma.sms.only_test_destinations' => true, 'firma.sms.test_destinations' => ['34600000001', '34611111111'],
            'firma.docuseal.send_email' => true, 'clarto.firma_automatica' => true, 'firma.docuseal.download_hosts' => ['docuseal.com', 'docuseal.eu', 'archivos.example.net'],
        ]);
        Storage::fake('firma-prueba');
        Notification::fake();

        DB::beginTransaction();
        try {
            $this->scenarios();
        } catch (Throwable $e) {
            $this->check('sin excepciones: '.get_class($e).': '.$e->getMessage(), false);
        } finally {
            DB::rollBack();
            File::deleteDirectory(storage_path('framework/testing/disks/firma-prueba'));
        }

        $this->line(sprintf('RESULT: %d passed, %d failed (DocuSeal and SMS simulated with Http::fake; database rolled back)', $this->pass, $this->fail));

        return $this->fail === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function scenarios(): void
    {
        // ── DocuSeal and dealer SMS, simulated ──────────────────────────────────────────────────────────────────
        $state = ['opened' => false, 'completed' => false];
        $calls = ['create' => 0, 'download' => 0, 'sms' => 0];
        $sms = [];
        $created = [];
        $dsTemplate = [];   // what DocuSeal answers for template 1000001 (filled from the form below)
        Http::preventStrayRequests();
        Http::fake(function (HttpRequest $r) use (&$state, &$calls, &$sms, &$created, &$dsTemplate) {
            $url = $r->url();
            if (str_starts_with($url, 'https://sms.redtelecom.es/')) {
                if (! $r->hasHeader('Authorization', 'Basic '.base64_encode('usuario-prueba:clave-prueba'))) {
                    return Http::response(['error' => ['code' => 103, 'description' => 'Username or password unknown']], 401);
                }
                $calls['sms']++;
                $sms[] = $r->data();

                return Http::response([['accepted' => true, 'to' => $r->data()['to'][0], 'id' => (string) (770 + $calls['sms'])]], 202);
            }
            if (preg_match('#^https://docuseal\.com/file/(signed|audit)\.pdf$#', $url, $m)) {
                $calls['download']++;

                return $r->hasHeader('X-Auth-Token') ? Http::response('token filtrado', 400) : Http::response('%PDF-1.4 '.$m[1].' ficticio', 200, ['Content-Type' => 'application/pdf']);
            }
            if ($url === 'https://cdn.archivos.example.net/firmado.pdf') {
                $calls['download']++;

                return Http::response('%PDF-1.4 host extra ficticio', 200, ['Content-Type' => 'application/pdf']);
            }
            if (str_starts_with($url, 'https://otro.example.org/')) {
                $calls['download'] += 100;   // must never be reached

                return Http::response('%PDF-1.4 no', 200);
            }
            if (! str_starts_with($url, 'https://api.docuseal.com/') || ! $r->hasHeader('X-Auth-Token', 'ds-prueba')) {
                return Http::response(['error' => 'unauthorized'], 401);
            }
            $path = parse_url($url, PHP_URL_PATH);
            if ($r->method() === 'GET' && $path === '/templates') {
                return Http::response(['data' => [], 'pagination' => ['next' => null]]);
            }
            if ($r->method() === 'GET' && $path === '/templates/1000001' && $dsTemplate !== []) {
                return Http::response($dsTemplate);
            }
            if ($r->method() === 'GET' && $path === '/submitters') {
                return Http::response(['data' => [], 'pagination' => ['next' => null]]);
            }
            if ($r->method() === 'POST' && $path === '/submissions/pdf') {
                $calls['create']++;
                $created = $r->data();

                $id = 9100 + $calls['create'];
                foreach ($created['submitters'] as $i => $s) {   // each signer of a PDF submission: completed or not (PUT /submitters)
                    $state['pdf'][$id][$id * 10 + $i] = ['external_id' => $s['external_id'], 'role' => $s['role'], 'completed' => false];
                }

                return Http::response(['id' => $id, 'submitters' => array_map(fn (array $s, int $i) => [
                    'id' => $id * 10 + $i, 'submission_id' => $id, 'external_id' => $s['external_id'], 'role' => $s['role'], 'slug' => 'colab'.$i, 'status' => 'sent',
                ], $created['submitters'], array_keys($created['submitters']))]);
            }
            if ($r->method() === 'PUT' && preg_match('#^/submitters/(\d+)$#', (string) $path, $m)) {
                $state['put'][] = ['id' => (int) $m[1], 'data' => $r->data()];
                foreach ($state['pdf'] ?? [] as $sid => $subs) {
                    if (isset($subs[(int) $m[1]]) && ($r->data()['completed'] ?? false)) {
                        $state['pdf'][$sid][(int) $m[1]]['completed'] = true;
                    }
                }

                return Http::response(['id' => (int) $m[1], 'status' => ($r->data()['completed'] ?? false) ? 'completed' : 'sent']);
            }
            if ($r->method() === 'PUT' && preg_match('#^/submissions/(\d+)$#', (string) $path, $m) && isset($state['pdf'][(int) $m[1]])) {
                $state['expiry'][(int) $m[1]] = $r->data()['expire_at'] ?? null;

                return Http::response(['id' => (int) $m[1], 'expire_at' => $r->data()['expire_at'] ?? null]);
            }
            if ($r->method() === 'DELETE' && preg_match('#^/submissions/(\d+)$#', (string) $path, $m) && isset($state['pdf'][(int) $m[1]])) {
                $state['archived'][(int) $m[1]] = true;

                return Http::response(['id' => (int) $m[1], 'archived_at' => '2026-11-30T20:00:00Z']);
            }
            if ($r->method() === 'GET' && preg_match('#^/submissions/(\d+)(/documents)?$#', (string) $path, $m) && isset($state['pdf'][(int) $m[1]])) {
                $subs = $state['pdf'][(int) $m[1]];
                $done = collect($subs)->every(fn ($s) => $s['completed']);
                if (($m[2] ?? '') === '/documents') {
                    return Http::response(['id' => (int) $m[1], 'documents' => [['name' => 'Acuerdo', 'url' => 'https://docuseal.com/file/signed.pdf']]]);
                }

                return Http::response(['id' => (int) $m[1], 'status' => $done ? 'completed' : 'pending', 'completed_at' => $done ? '2026-11-30T19:30:00Z' : null,
                    'audit_log_url' => $done ? 'https://docuseal.com/file/audit.pdf' : null, 'submission_events' => [], 'archived_at' => isset($state['archived'][(int) $m[1]]) ? '2026-11-30T20:00:00Z' : null,
                    'submitters' => collect($subs)->map(fn ($s, $sid) => ['id' => $sid, 'external_id' => $s['external_id'], 'status' => $s['completed'] ? 'completed' : (isset($s['declined']) ? 'declined' : 'sent'),
                        'sent_at' => '2026-11-30T19:00:00Z', 'opened_at' => null, 'completed_at' => $s['completed'] ? '2026-11-30T19:30:00Z' : null,
                        'declined_at' => isset($s['declined']) ? '2026-11-30T19:20:00Z' : null, 'decline_reason' => $s['declined'] ?? null])->values()->all()]);
            }
            if ($r->method() === 'POST' && $path === '/submissions') {
                $calls['create']++;
                $created = $r->data();

                return Http::response(array_map(fn (array $s, int $i) => [
                    'id' => 501 + $i, 'submission_id' => 9001, 'external_id' => $s['external_id'], 'role' => $s['role'],
                    'embed_src' => 'https://docuseal.com/s/firma'.$i.'abcdef', 'status' => 'sent',
                ], $created['submitters'], array_keys($created['submitters'])));
            }
            if ($r->method() === 'GET' && $path === '/submissions/9001') {
                $sub = fn (int $id, int $i) => [
                    'id' => $id, 'external_id' => $created['submitters'][$i]['external_id'] ?? null, 'status' => $state['completed'] ? 'completed' : ($state['opened'] && $i === 0 ? 'opened' : 'sent'),
                    'sent_at' => '2026-11-21T10:00:00Z', 'opened_at' => $state['opened'] && $i === 0 ? '2026-11-21T10:05:00Z' : null,
                    'completed_at' => $state['completed'] ? '2026-11-21T10:10:00Z' : null, 'declined_at' => null,
                ];

                return Http::response([
                    'id' => 9001, 'status' => $state['completed'] ? 'completed' : 'pending', 'completed_at' => $state['completed'] ? '2026-11-21T10:10:00Z' : null,
                    'audit_log_url' => $state['completed'] ? 'https://docuseal.com/file/audit.pdf' : null,
                    'submitters' => [$sub(501, 0), $sub(502, 1)],
                    'submission_events' => $state['completed'] ? [['submitter_id' => 501, 'event_type' => 'phone_verified', 'event_timestamp' => '2026-11-21T10:08:00Z']] : [],
                ]);
            }
            if ($r->method() === 'GET' && $path === '/submissions/9001/documents') {
                return Http::response(['id' => 9001, 'documents' => [['name' => 'Hoja de encargo', 'url' => 'https://docuseal.com/file/signed.pdf']]]);
            }

            return Http::response(['error' => 'not found'], 404);
        });

        // ── Fictitious owner, property and mandate ──────────────────────────────────────────────────────────────
        $team = Team::query()->oldest()->firstOrFail();
        $actor = (int) ($team->user_id ?? 1);
        $party = new Party;
        $party->forceFill(['team_id' => $team->getKey(), 'created_by' => $actor, 'type' => 'vendor', 'name' => 'Propietaria Ficticia Prueba',
            'email' => 'propietaria.ficticia@example.com', 'phone' => '600000001', 'metadata' => ['documento' => '00000000T']])->save();
        $property = new Property;
        $property->forceFill(['team_id' => $team->getKey(), 'created_by' => $actor, 'status' => 'draft', 'deal_type' => 'sale', 'property_type' => 'apartment',
            'address' => 'Calle Ficticia 12, 3º, 46520 Sagunto', 'postal_code' => '46520', 'area_sqft' => 96, 'price' => 185000, 'country' => 'ES', 'currency' => 'EUR'])->save();
        $instruction = new Instruction;
        $instruction->forceFill(['team_id' => $team->getKey(), 'created_by' => $actor, 'property_id' => $property->getKey(), 'party_id' => $party->getKey(),
            'subject' => 'Encargo de venta · prueba', 'status' => 'draft'])->save();

        // ── Catalogue: the fictitious template, a new version with a sandbox template id ───────────────────────
        $seed = FormTemplate::query()->where('key', 'prueba-hoja-de-encargo')->orderBy('version')->first();
        $this->check('plantilla ficticia sembrada', $seed !== null && $seed->fictitious);
        if ($seed === null) {
            return;
        }
        $template = $seed->newVersion();
        $template->forceFill(['status' => 'activo', 'docuseal_template_ids' => ['sandbox' => 1000001, 'production' => null]])->save();
        $this->check('nueva versión en borrador con número siguiente', $template->version > $seed->version);
        $listed = \App\Filament\Resources\FormTemplateResource::getEloquentQuery()->pluck('id');
        $this->check('las plantillas ficticias no salen en Formularios', ! $listed->contains($seed->getKey()) && ! $listed->contains($template->getKey()));

        // ── Server check (clarto:firma-comprobar): key, secret, templates of the active forms; only GETs ────────
        $dsTemplate = [
            'id' => 1000001, 'archived_at' => null,
            'submitters' => collect((array) $template->roles)->map(fn ($r) => ['name' => $r['docuseal_role'] ?? $r['key']])->values()->all(),
            'fields' => collect((array) $template->fields)->map(fn ($f) => ['name' => $f['docuseal_field'] ?? $f['key']])->values()->all(),
        ];
        $tag = "v{$template->version}";
        $find = fn (array $lines, string $level, string $text): bool => collect($lines)->contains(fn ($l) => $l[0] === $level && str_contains($l[1], $text));
        $lines = (new DocusealCheck)->run();
        $this->check('comprobación: clave aceptada, secreto guardado y plantilla con sus roles y campos', $find($lines, 'OK', 'DocuSeal acepta la clave')
            && $find($lines, 'OK', 'secreto del webhook guardado') && $find($lines, 'OK', "{$tag}: plantilla 1000001 con sus roles y campos")
            && $find($lines, 'OK', '/api/v1/firma/docuseal') && ! collect($lines)->contains(fn ($l) => str_contains($l[1], 'ds-prueba') || str_contains($l[1], self::SECRET)));
        $dsTemplate['submitters'] = array_slice($dsTemplate['submitters'], 0, 1);
        $this->check('comprobación: a la plantilla de DocuSeal le falta un rol → ERROR', $find((new DocusealCheck)->run(), 'ERROR', "{$tag}: a la plantilla 1000001 le faltan roles"));
        $dsTemplate['archived_at'] = '2026-11-27T10:00:00Z';
        $this->check('comprobación: plantilla archivada en DocuSeal → ERROR', $find((new DocusealCheck)->run(), 'ERROR', "{$tag}: la plantilla 1000001 está archivada"));
        $dsTemplate = [];
        $this->check('comprobación: plantilla que no existe en la cuenta → ERROR', $find((new DocusealCheck)->run(), 'ERROR', "{$tag}: la plantilla 1000001 no existe"));
        config(['firma.docuseal.api_key' => 'otra-clave']);
        $bad = (new DocusealCheck)->run();
        config(['firma.docuseal.api_key' => 'ds-prueba', 'firma.docuseal.webhook_secret' => '']);
        $noSecret = new DocusealCheck;
        $noSecretLines = $noSecret->run();
        config(['firma.docuseal.webhook_secret' => self::SECRET]);
        $this->check('comprobación: clave de otra cuenta o sin secreto del webhook → ERROR', $find($bad, 'ERROR', 'no acepta la clave (401)')
            && $find($noSecretLines, 'ERROR', 'DOCUSEAL_WEBHOOK_SECRET_SANDBOX') && $noSecret->failed() && $calls['create'] === 0);

        // ── Prefill from the 360 data, missing fields, preview ─────────────────────────────────────────────────
        $ctx = Signing::context(null, $property, null);
        ['values' => $values, 'missing' => $missing] = Signing::prefill($template, $ctx);
        $this->check('desde el inmueble: propietario y encargo deducidos', $ctx['_models']['party']?->is($party) && $ctx['_models']['instruction']?->is($instruction));
        $this->check('campos rellenados (nombre, DNI, referencia, precio 185.000, venta)', $values['propietario_nombre'] === 'Propietaria Ficticia Prueba' && $values['propietario_documento'] === '00000000T'
            && $values['inmueble_referencia'] === $property->reference() && $values['precio'] === '185.000' && $values['operacion'] === 'venta' && $missing === []);
        $partial = Signing::prefill($template, Signing::context(null, null, null));
        $this->check('sin propietario ni inmueble: faltan los campos obligatorios', in_array('Nombre del propietario', $partial['missing'], true) && in_array('Precio orientativo (€)', $partial['missing'], true));
        $pdf = Signing::documentPdf($template, $values, 'Hoja de encargo');
        $this->check('vista previa: PDF determinista con los datos', str_starts_with($pdf, '%PDF') && $pdf === Signing::documentPdf($template, $values, 'Hoja de encargo')
            && str_contains($pdf, 'Propietaria Ficticia Prueba'));

        $signing = Signing::make();
        $signers = [
            ['role' => 'propietario', 'name' => 'Propietaria Ficticia Prueba', 'email' => 'propietaria.ficticia@example.com', 'phone' => '600 000 001', 'require_phone_2fa' => true],
            ['role' => 'agencia', 'name' => 'Agente Ficticio', 'email' => 'agente@example.com', 'phone' => '611111111'],
        ];
        $input = ['template_id' => $template->getKey(), 'title' => 'Hoja de encargo', 'property_id' => $property->getKey(), 'values' => $values, 'signers' => $signers];

        try {
            $signing->send(['values' => array_merge($values, ['precio' => null])] + $input);
            $this->check('envío con datos obligatorios vacíos: rechazado', false);
        } catch (SigningFailed $e) {
            $this->check('envío con datos obligatorios vacíos: rechazado', str_contains($e->getMessage(), 'Precio') && $calls['create'] === 0);
        }
        $advanced = $template->replicate(['used_at']);
        $advanced->forceFill(['version' => $template->version + 1, 'signature_level' => 'avanzada'])->save();
        try {
            $signing->send(['template_id' => $advanced->getKey()] + $input);
            $this->check('firma avanzada en sandbox (docuseal.com): rechazada', false);
        } catch (SigningFailed) {
            $this->check('firma avanzada en sandbox (docuseal.com): rechazada', $calls['create'] === 0);
        }

        // ── The DocuSeal test account (global cloud) only gets fictitious contacts ──────────────────────────────
        foreach ([
            'correo real' => ['email' => 'propietaria@dominio-no-reservado.es'],
            'móvil que no es de prueba' => ['phone' => '622222222', 'require_phone_2fa' => false],
        ] as $what => $change) {
            try {
                $signing->send(['signers' => [array_merge($signers[0], $change), $signers[1]]] + $input);
                $this->check("pruebas de DocuSeal con {$what}: rechazado antes de enviar", false);
            } catch (SigningFailed $e) {
                $this->check("pruebas de DocuSeal con {$what}: rechazado antes de enviar", str_contains($e->getMessage(), 'DocuSeal') && $calls['create'] === 0);
            }
        }

        // ── Send ────────────────────────────────────────────────────────────────────────────────────────────────
        $request = $signing->send($input, $actor);
        $this->check('enviada a DocuSeal con plantilla, roles, valores y SMS-OTP del propietario', $request->status === 'enviada' && $request->provider_submission_id === '9001'
            && ($created['template_id'] ?? null) === 1000001 && ($created['submitters'][0]['role'] ?? null) === 'Propietario'
            && ($created['submitters'][0]['values']['Precio'] ?? null) === '185.000' && ($created['submitters'][0]['require_phone_2fa'] ?? false) === true
            && ($created['submitters'][0]['phone'] ?? null) === '+34600000001' && ! isset($created['submitters'][1]['require_phone_2fa']));
        $this->check('versión exacta guardada (plantilla, valores, hash del PDF)', $request->template_version === $template->version && $request->values === $values
            && $request->document_sha256 === hash('sha256', $pdf) && Storage::disk('firma-prueba')->get($request->document_path) === $pdf && $request->party_id === $party->getKey());
        $raw = DB::table('clarto_signature_signers')->where('signature_request_id', $request->getKey())->orderBy('position')->first();
        $this->check('firmantes con estado y enlace cifrado en la base de datos', $request->signers->pluck('status')->all() === ['enviado', 'enviado']
            && $request->signers[0]->sign_url === 'https://docuseal.com/s/firma0abcdef' && ! str_contains((string) $raw->sign_url, 'docuseal.com'));
        try {
            $template->refresh()->forceFill(['name' => 'Cambio'])->save();
            $this->check('versión usada inmutable', false);
        } catch (ValidationException) {
            $template->refresh();
            $template->forceFill(['status' => 'retirado'])->save();
            $this->check('versión usada inmutable (solo cambia el estado)', $template->refresh()->status === 'retirado' && $template->name !== 'Cambio');
        }

        // ── SMS: link, manual reminder, non-test destination ────────────────────────────────────────────────────
        [$owner, $agent] = [$request->signers[0], $request->signers[1]];
        $m1 = $signing->sendSms($owner, 'enlace', $actor);
        $m2 = $signing->sendSms($owner, 'recordatorio', $actor);
        $this->check('SMS con el enlace y recordatorio manual por la API del dealer', $m1->status === 'aceptado' && $m2->status === 'aceptado' && $m1->provider_message_id === '771'
            && $calls['sms'] === 2 && ($sms[0]['to'] ?? null) === ['34600000001'] && str_contains($sms[0]['text'], 'https://docuseal.com/s/firma0abcdef')
            && strlen($sms[0]['text']) <= 160 && ($sms[0]['from'] ?? null) === 'CLARTO' && str_contains($sms[1]['text'], 'recordatorio'));
        $this->check('el enlace no queda en el registro del SMS', ! str_contains($m1->text, 'docuseal.com') && SmsMessage::query()->where('signature_request_id', $request->getKey())->count() === 2);
        config(['firma.sms.test_destinations' => ['34600000001']]);   // the agent's mobile stops being a test number
        $m3 = $signing->sendSms($agent, 'recordatorio', $actor);
        $this->check('destino que no es de prueba: bloqueado, no se envía', $m3->status === 'bloqueado' && $calls['sms'] === 2);
        $this->check('un SMS nuestro no verifica nada ni sube el nivel', $owner->refresh()->otp_verified_at === null && $request->refresh()->signature_level === 'simple');

        // ── Webhooks through the real route ─────────────────────────────────────────────────────────────────────
        $kernel = app(Kernel::class);
        $hook = function (array $event, ?int $ts = null, ?string $secret = null) use ($kernel) {
            $body = (string) json_encode($event);
            $ts ??= time();
            $sig = $ts.'.'.hash_hmac('sha256', $ts.'.'.$body, $secret ?? self::SECRET);

            return $kernel->handle(Request::create('/api/v1/firma/docuseal', 'POST', [], [], [], [
                'HTTP_X_DOCUSEAL_SIGNATURE' => $sig, 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            ], $body));
        };
        $viewed = ['event_type' => 'form.viewed', 'timestamp' => '2026-11-21T10:05:00Z', 'data' => ['id' => 501, 'submission_id' => 9001, 'external_id' => $owner->external_id,
            'email' => 'propietaria.ficticia@example.com', 'ip' => '203.0.113.7', 'ua' => 'Navegador ficticio', 'values' => [['field' => 'Precio', 'value' => '185.000']],
            'documents' => [['name' => 'x', 'url' => 'https://docuseal.com/file/temporal.pdf']]]];

        $this->check('webhook con firma incorrecta: 401', $hook($viewed, secret: 'otro')->getStatusCode() === 401);
        $this->check('webhook fuera de la ventana de 300 s: 401', $hook($viewed, time() - 600)->getStatusCode() === 401);
        $foreign = ['event_type' => 'form.completed', 'timestamp' => 'x', 'data' => ['id' => 1, 'email' => 'cliente@otra-empresa.example', 'ip' => '198.51.100.9',
            'name' => 'Cliente De Otra Empresa', 'external_id' => 'otra-app-1', 'submission' => ['id' => 1, 'url' => 'https://docuseal.com/e/abc']]];
        $this->check('webhook de otra solicitud (otra empresa de la cuenta compartida): 200 huérfano', str_contains((string) $hook($foreign)->getContent(), 'huerfano'));
        $orphan = SignatureEvent::query()->where('result', 'huerfano')->latest('id')->first();
        $this->check('del evento ajeno solo se guardan tipo e ids, ningún dato personal', $orphan !== null && $orphan->signature_request_id === null
            && $orphan->payload === ['event_type' => 'form.completed', 'timestamp' => 'x', 'data' => ['id' => 1, 'submission_id' => 1]]);

        $state['opened'] = true;
        $r = $hook($viewed);
        $this->check('form.viewed: conciliado con GET, propietario «visto», solicitud en curso', $r->getStatusCode() === 200 && $owner->refresh()->status === 'visto'
            && $owner->viewed_at !== null && $request->refresh()->status === 'en_curso' && $agent->refresh()->status === 'enviado');
        $stored = (string) json_encode(SignatureEvent::query()->where('signature_request_id', $request->getKey())->where('event_type', 'form.viewed')->first()?->payload);
        $this->check('evento propio guardado sin correo, IP, navegador, valores ni enlaces', str_contains($stored, $owner->external_id)
            && ! str_contains($stored, 'example.com') && ! str_contains($stored, '203.0.113.7') && ! str_contains($stored, 'Navegador') && ! str_contains($stored, '185.000') && ! str_contains($stored, 'docuseal.com'));

        $state['completed'] = true;
        $completed = ['event_type' => 'submission.completed', 'timestamp' => '2026-11-21T10:10:00Z', 'data' => ['id' => 9001, 'status' => 'completed']];
        $r = $hook($completed);
        $request->refresh();
        $docs = $request->documents()->orderBy('kind')->get();
        $this->check('submission.completed: solicitud completada y firmantes firmados', $r->getStatusCode() === 200 && $request->status === 'completada' && $request->completed_at !== null
            && $request->signers()->pluck('status')->unique()->all() === ['firmado']);
        $this->check('PDF firmado y registro de auditoría guardados en privado con su sha256', $docs->pluck('kind')->all() === ['auditoria', 'firmado']
            && $docs->every(fn ($d) => Storage::disk('firma-prueba')->exists($d->path) && hash('sha256', Storage::disk('firma-prueba')->get($d->path)) === $d->sha256)
            && $calls['download'] === 2);
        $this->check('código SMS registrado solo porque DocuSeal lo confirma', $owner->refresh()->otp_verified_at !== null && $owner->otp_channel === 'sms' && $agent->refresh()->otp_verified_at === null);

        $before = [SignatureEvent::query()->count(), $calls['download'], $calls['sms'], $calls['create'], $request->documents()->count()];
        $r1 = $hook($completed);
        $r2 = $hook($completed);
        $this->check('webhook duplicado: no duplica documentos, descargas, envíos ni SMS', str_contains((string) $r1->getContent(), 'duplicado') && str_contains((string) $r2->getContent(), 'duplicado')
            && [SignatureEvent::query()->count(), $calls['download'], $calls['sms'], $calls['create'], $request->documents()->count()] === $before);
        $formDone = ['event_type' => 'form.completed', 'timestamp' => '2026-11-21T10:09:00Z', 'data' => ['id' => 502, 'submission_id' => 9001]];
        $hook($formDone);
        $this->check('otro evento del mismo envío: no vuelve a guardar los documentos', $request->documents()->count() === 2 && $calls['download'] === 2);
        $hook(['event_type' => 'form.viewed', 'timestamp' => '2026-11-21T10:11:00Z', 'data' => ['id' => 501, 'submission_id' => 9001]]);
        $this->check('evento tardío fuera de orden: no retrocede el estado', $request->refresh()->status === 'completada' && $owner->refresh()->status === 'firmado');

        try {
            $signing->sendSms($owner, 'recordatorio', $actor);
            $this->check('recordatorio tras la firma: rechazado', false);
        } catch (SigningFailed) {
            $this->check('recordatorio tras la firma: rechazado', $calls['sms'] === 2);
        }
        $this->check('registro de SMS: enlace, recordatorio y bloqueado', SmsMessage::query()->where('signature_request_id', $request->getKey())->pluck('kind')->sort()->values()->all() === ['enlace', 'recordatorio', 'recordatorio']);
        // ── Downloads: DocuSeal hosts plus the extra ones of DOCUSEAL_DOWNLOAD_HOSTS, never anywhere else ──────────
        $docuseal = new DocusealProvider;
        $before = $calls['download'];
        $extra = $docuseal->download('https://cdn.archivos.example.net/firmado.pdf');
        try {
            $docuseal->download('https://otro.example.org/firmado.pdf');
            $refused = false;
        } catch (SigningFailed) {
            $refused = true;
        }
        $this->check('descarga: subdominio de un host añadido sí, otro host no (ni se conecta)', str_starts_with($extra, '%PDF') && $refused && $calls['download'] === $before + 1);

        $this->check('solicitud consultable por inmueble y propietario', SignatureRequest::query()->where('property_id', $property->getKey())->where('party_id', $party->getKey())->count() === 1);

        $this->collaborationAgreement($team, $actor, $calls, $created, $state);
    }

    /**
     * Acuerdo de colaboración inmobiliaria, persona física and jurídica: one fictitious collaborator of each type as data
     * source and signer, CLARTO from config/clarto.php (fictitious values here),
     * PDF generated here with DocuSeal text tags and sent to /submissions/pdf (simulated). Never GoHighLevel.
     *
     * @param  array<string, int>  $calls
     * @param  array<string, mixed>  $created
     */
    private function collaborationAgreement(Team $team, int $actor, array &$calls, array &$created, array &$state): void
    {
        // The latest real versions (the owner's Word document, source «docx») are only the source of the content: the run
        // works on fictitious draft copies of them and keeps the real ones out of the way (status «retirado») inside its
        // transaction, which is rolled back. So the result never depends on the live forms' state.
        $real = FormTemplate::query()->where('key', 'like', 'acuerdo-colaboracion-inmobiliaria-persona-%')->orderBy('version')->get()
            ->keyBy(fn (FormTemplate $t) => $t->collaboratorKind());
        $this->check('acuerdo en dos versiones (persona física y jurídica) hechas con el Word del propietario', isset($real['persona'], $real['empresa'])
            && $real->every(fn (FormTemplate $t) => $t->source === 'docx' && filled($t->pdf_path) && ! $t->fictitious
                && collect((array) $t->roles)->pluck('docuseal_role')->all() === ['COLABORADOR', 'CLARTO']));
        if (! isset($real['persona'], $real['empresa'])) {
            return;
        }
        FormTemplate::query()->where('key', 'like', 'acuerdo-colaboracion-inmobiliaria-%')->update(['status' => 'retirado']);
        $copy = function (FormTemplate $t, string $suffix): FormTemplate {   // its Word file goes to the throw-away disk
            Storage::disk('firma-prueba')->put($path = "firma/plantillas/prueba-{$suffix}.docx", (string) file_get_contents(resource_path("firma/plantillas/{$t->key}.docx")));
            $c = $t->replicate(['used_at', 'created_at', 'updated_at']);
            $c->forceFill(['key' => 'acuerdo-colaboracion-inmobiliaria-prueba-'.$suffix, 'version' => 1, 'status' => 'borrador', 'fictitious' => true, 'pdf_path' => $path])->save();

            return $c;
        };
        [$fisica, $juridica] = [$copy($real['persona'], 'fisica'), $copy($real['empresa'], 'juridica')];
        $word = fn (FormTemplate $t, array $values): string => DocxPdf::text(DocxPdf::fill((string) Storage::disk('firma-prueba')->get($t->pdf_path), $values,
            collect((array) $t->fields)->pluck('label', 'key')->all(), collect((array) $t->fields)->pluck('required', 'key')->map(fn ($v) => (bool) $v)->all()));
        $parties = Party::query()->count();

        // ── Fictitious collaborators, one of each type ─────────────────────────────────────────────────────────
        $company = new Collaborator;
        $company->forceFill(['team_id' => $team->getKey(), 'kind' => 'empresa', 'name' => 'Inmobiliaria Ficticia', 'legal_name' => 'INMOBILIARIA FICTICIA PRUEBA, S.L.',
            'tax_id' => 'B00000000', 'email' => 'colaborador.ficticio@example.com', 'whatsapp' => '+34600000001', 'locale' => 'es', 'status' => 'pendiente',
            'address' => 'Calle Ficticia 1, 46000 Valencia', 'mercantile_registry' => 'de Valencia al tomo 1, folio 1, hoja V-000000', 'agent_registry' => 'CV-0000',
            'representative_name' => 'Representante Ficticio', 'representative_tax_id' => '00000000T', 'representative_capacity' => 'administrador solidario',
            'notes' => 'Nota interna ficticia',
            'contacts' => [['name' => 'Contacto Ficticio', 'role' => 'Comercial', 'email' => 'contacto.ficticio@example.com', 'phone' => '600000002']]])->save();
        $person = new Collaborator;
        $person->forceFill(['team_id' => $team->getKey(), 'kind' => 'persona', 'name' => 'Agente Ficticia Prueba', 'tax_id' => '11111111H',
            'email' => 'agente.ficticia@example.com', 'address' => 'Calle Inventada 2, 46520 Sagunto', 'locale' => 'es', 'status' => 'pendiente'])->save();

        // ── CLARTO: fixed data from config/clarto.php; what is not decided yet blocks the send ─────────────────
        $pending = Signing::prefill($juridica, Signing::context(null, null, null, $company));
        $undecided = collect((array) $juridica->fields)->filter(fn (array $f): bool => ($f['required'] ?? false) && str_starts_with($f['source'], 'clarto.')
            && blank(config('clarto.empresa.'.substr($f['source'], 7))))->pluck('label')->values()->all();
        $this->check('datos de CLARTO desde config/clarto.php; lo que está en null bloquea el envío', $pending['values']['clarto_razon_social'] === config('clarto.empresa.razon_social')
            && filled($pending['values']['clarto_razon_social']) && array_values(array_intersect($pending['missing'], $undecided)) === $undecided
            && ! in_array('Razón social', $pending['missing'], true));
        $realConfig = config('clarto.empresa');
        config(['clarto.empresa' => ['razon_social' => 'CLARTO SOLUTIONS SL', 'cif' => 'B00000001', 'domicilio' => 'Calle Ficticia de CLARTO 1, 46520 Sagunto',
            'registro_mercantil' => null, 'representante' => 'Representante Ficticio de CLARTO', 'representante_nif' => '22222222J', 'representante_cargo' => 'administrador único',
            'correo' => 'info@clarto.es', 'telefono' => '960 30 31 31', 'localidad' => 'Sagunto']]);

        try {
            // ── Persona jurídica: everything from its file ───────────────────────────────────────────────────────
            $ctx = Signing::context(null, null, null, $company);
            ['values' => $values, 'missing' => $missing] = Signing::prefill($juridica, $ctx);
            $this->check('persona jurídica: razón social, CIF, domicilio social y representante con su NIF y cargo, desde la ficha', $missing === []
                && $values['colaborador_razon_social'] === 'INMOBILIARIA FICTICIA PRUEBA, S.L.' && $values['colaborador_cif'] === 'B00000000'
                && $values['colaborador_domicilio'] === 'Calle Ficticia 1, 46000 Valencia' && $values['representante_nombre'] === 'Representante Ficticio'
                && $values['representante_nif'] === '00000000T' && $values['representante_cargo'] === 'administrador solidario'
                && $values['contacto_nombre'] === 'Contacto Ficticio' && $values['contacto_correo'] === 'contacto.ficticio@example.com' && $values['localidad'] === 'Sagunto');
            $this->check('la nota interna del colaborador no entra en los datos del documento', ! array_key_exists('notes', $ctx['colaborador']) && ! array_key_exists('user_id', $ctx['colaborador']));
            $gap = Signing::prefill($juridica, Signing::context(null, null, null, (clone $company)->forceFill(['representative_tax_id' => null, 'address' => null])));
            $this->check('a la ficha le faltan datos: se dice cuáles (domicilio social, NIF del representante)', $gap['missing'] === ['Domicilio social', 'NIF/NIE del representante']);
            $defaults = Signing::defaultSigners($juridica, $ctx, (object) ['name' => 'Personal Ficticio', 'email' => 'personal@example.com']);
            $this->check('firmantes por defecto: el representante de la empresa con código por SMS, y por CLARTO su representante en info@clarto.es (no quien envía)', $defaults[0]['role'] === 'colaborador'
                && $defaults[0]['name'] === 'Representante Ficticio' && $defaults[0]['email'] === 'colaborador.ficticio@example.com' && $defaults[0]['require_phone_2fa'] === true
                && $defaults[1]['name'] === 'Representante Ficticio de CLARTO' && $defaults[1]['email'] === 'info@clarto.es' && $defaults[1]['require_phone_2fa'] === false);

            $text = $word($juridica, $values);
            $this->check('Word persona jurídica: CLARTO SOLUTIONS SL, la empresa con su representante, sus datos registrales y las firmas de los dos roles',
                str_contains($text, 'De una parte, CLARTO SOLUTIONS SL, con NIF B00000001, domicilio social en Calle Ficticia de CLARTO 1, 46520 Sagunto, y representada por Representante Ficticio de CLARTO, con NIF 22222222J, en su condición de administrador único (en adelante, CLARTO).')
                && str_contains($text, 'De otra parte, INMOBILIARIA FICTICIA PRUEBA, S.L., con NIF B00000000, domicilio en Calle Ficticia 1, 46000 Valencia, inscrita en el Registro Mercantil de Valencia al tomo 1, folio 1, hoja V-000000, con número de inscripción CV-0000 en el registro de agentes inmobiliarios que corresponda, y representada por Representante Ficticio, con NIF/NIE 00000000T, en su condición de administrador solidario (en adelante, el COLABORADOR).')
                && str_contains($text, 'CLARTO  ·  INMOBILIARIA FICTICIA PRUEBA, S.L.') && str_contains($text, 'Fdo.: Representante Ficticio')
                && str_contains($text, 'NIF/NIE 00000000T · administrador solidario de INMOBILIARIA FICTICIA PRUEBA, S.L.')
                && str_contains($text, '{{Firma COLABORADOR;type=signature;role=COLABORADOR') && str_contains($text, '{{Firma CLARTO;type=signature;role=CLARTO')
                && str_contains($text, '{{FechaCLARTO;type=datenow;role=CLARTO') && str_contains($text, 'Tribunales de Sagunto.') && str_contains($text, 'Sagunto, a ')
                && ! str_contains($text, 'Carlos Landaeta') && ! str_contains($text, '{{colaborador_') && ! str_contains($text, '{{#') && ! str_contains($text, '[NOMBRE O RAZÓN SOCIAL]')
                && ! str_contains($text, '[CÓDIGO POSTAL') && str_contains($text, '[REFERENCIA]'));
            $pdf = Signing::documentPdf($juridica, $values, $juridica->name);
            $this->check('LibreOffice convierte el Word relleno en PDF con las tipografías de marca', str_starts_with($pdf, '%PDF') && strlen($pdf) > 20000
                && str_contains($pdf, 'DMSans') && str_contains($pdf, 'Manrope'));

            // ── Persona física ────────────────────────────────────────────────────────────────────────────────────
            $own = Signing::prefill($fisica, Signing::context(null, null, null, $person));
            $ownText = $word($fisica, $own['values']);
            $ownSigners = Signing::defaultSigners($fisica, Signing::context(null, null, null, $person), null);
            $this->check('persona física: nombre, NIF y domicilio desde la ficha; firma en su propio nombre, sin representación', $own['missing'] === []
                && str_contains($ownText, 'De otra parte, Agente Ficticia Prueba, con NIF 11111111H, domicilio en Calle Inventada 2, 46520 Sagunto (en adelante, el COLABORADOR).')
                && str_contains($ownText, 'NIF 11111111H · En su propio nombre') && ! str_contains($ownText, 'registro de agentes')
                && ! str_contains($ownText, 'Representante Ficticio,') && $ownSigners[0]['name'] === 'Agente Ficticia Prueba' && $ownSigners[0]['require_phone_2fa'] === false);

            // ── The version is chosen by the collaborator's type ─────────────────────────────────────────────────
            $this->check('sin versiones activas no se elige ninguna', FormTemplate::forCollaborator('persona') === null);
            $signers = [
                ['role' => 'colaborador', 'name' => 'Representante Ficticio', 'email' => 'colaborador.ficticio@example.com'],
                ['role' => 'clarto', 'name' => 'Personal Ficticio', 'email' => 'personal@example.com'],
            ];
            $input = ['template_id' => $juridica->getKey(), 'title' => $juridica->name, 'collaborator_id' => $company->getKey(), 'values' => $values, 'signers' => $signers];
            $before = $calls['create'];
            $this->check('versión en borrador: no se puede enviar', $this->refused(fn () => Signing::make()->send($input, $actor)) && $calls['create'] === $before);
            $fisica->forceFill(['status' => 'activo'])->save();
            $juridica->forceFill(['status' => 'activo'])->save();
            $this->check('la versión se elige sola por el tipo de la ficha', FormTemplate::forCollaborator('persona')?->is($fisica) && FormTemplate::forCollaborator('empresa')?->is($juridica));
            $this->check('versión de persona jurídica con un colaborador persona física: rechazada', $this->refused(fn () => Signing::make()->send(['collaborator_id' => $person->getKey()] + $input, $actor), 'Persona')
                && $this->refused(fn () => Signing::make()->send(['collaborator_id' => null] + $input, $actor)) && $calls['create'] === $before);
            $incomplete = (clone $company)->replicate()->forceFill(['email' => 'incompleta@example.com', 'representative_tax_id' => null]);
            $incomplete->save();
            $this->check('ficha incompleta: no se envía y dice qué falta', $this->refused(fn () => Signing::make()->send(['collaborator_id' => $incomplete->getKey()] + $input, $actor), 'NIF/NIE del representante')
                && $calls['create'] === $before);
            $this->check('firmante sin campo de firma en el documento: rechazado antes de enviar', $this->refused(fn () => Signing::make()->send(['signers' => [...$signers,
                ['role' => 'testigo', 'name' => 'Testigo Ficticio', 'email' => 'testigo@example.com']]] + $input, $actor), 'testigo') && $calls['create'] === $before);
            $this->check('campo de firma del documento sin firmante (p. ej. el segundo mancomunado): rechazado antes de enviar',
                $this->refused(fn () => Signing::make()->send(['signers' => [$signers[0]]] + $input, $actor), 'CLARTO') && $calls['create'] === $before);

            // ── Send: the data of the file wins over anything typed ─────────────────────────────────────────────
            $request = Signing::make()->send(['values' => ['colaborador_razon_social' => 'OTRA RAZON SOCIAL', 'clarto_cif' => 'X'] + $values] + $input, $actor);
            $sent = base64_decode((string) ($created['documents'][0]['file'] ?? ''), true);
            $this->check('lo escrito a mano no cambia los datos de la ficha ni los de CLARTO', $request->values['colaborador_razon_social'] === 'INMOBILIARIA FICTICIA PRUEBA, S.L.'
                && $request->values['clarto_cif'] === 'B00000001');
            $this->check('enviado a /submissions/pdf: el PDF del Word relleno, idéntico al guardado y con su hash', $calls['create'] === $before + 1
                && str_starts_with((string) $sent, '%PDF') && Storage::disk('firma-prueba')->get($request->document_path) === $sent
                && $request->document_sha256 === hash('sha256', (string) $sent) && ! isset($created['template_id']));

            $this->check('firmantes en orden: COLABORADOR y después CLARTO, sin valores aparte; respuestas a info@clarto.es', ($created['order'] ?? null) === 'preserved'
                && ($created['reply_to'] ?? null) === 'info@clarto.es'
                && array_column($created['submitters'], 'role') === ['COLABORADOR', 'CLARTO'] && ! isset($created['submitters'][0]['values']));
            $this->check('solicitud enlazada al colaborador y a su equipo, sin propietario', $request->status === 'enviada' && filled($request->provider_submission_id)
                && (int) $request->collaborator_id === $company->getKey() && (int) $request->team_id === (int) $team->getKey() && $request->party_id === null
                && $request->template_key === 'acuerdo-colaboracion-inmobiliaria-prueba-juridica' && $request->signers[0]->sign_url === 'https://docuseal.com/s/colab0');

            // ── CLARTO's automatic signature: no e-mail for CLARTO; once the collaborator signs, the panel signs for it ──
            $clartoSigner = $request->signers->firstWhere('role', 'clarto');
            $this->check('firma automática: CLARTO no recibe el correo de invitación; el colaborador sí', ($created['submitters'][1]['send_email'] ?? null) === false
                && ! array_key_exists('send_email', $created['submitters'][0]));
            $puts = count($state['put'] ?? []);
            Signing::make()->reconcile($request);
            $this->check('firma automática: mientras el colaborador no firma, CLARTO tampoco', count($state['put'] ?? []) === $puts && $request->refresh()->status !== 'completada');
            $state['pdf'][(int) $request->provider_submission_id][(int) $request->signers->firstWhere('role', 'colaborador')->provider_submitter_id]['completed'] = true;
            $downloads = $calls['download'];
            Signing::make()->reconcile($request);
            $company->refresh();
            $this->check('firmado por todos: el colaborador pasa a «activo» y recibe la invitación a la plataforma', $company->status === Collaborator::ACTIVE
                && $company->invited_at !== null && $company->user_id !== null
                && Notification::sent($company->user, \App\Collaborators\CollaboratorInvitation::class)->count() === 1);
            Signing::make()->reconcile($request);
            $this->check('una comprobación repetida no vuelve a invitar', Notification::sent($company->user, \App\Collaborators\CollaboratorInvitation::class)->count() === 1);
            $put = collect($state['put'] ?? [])->last();
            $this->check('firma automática: al firmar el colaborador, el panel firma por CLARTO (sin imagen, con el nombre del representante)', $put !== null
                && $put['id'] === (int) $clartoSigner->provider_submitter_id && ($put['data']['completed'] ?? false) === true
                && ($put['data']['fields'][0]['name'] ?? null) === 'Firma CLARTO' && ($put['data']['fields'][0]['default_value'] ?? null) === 'Representante Ficticio de CLARTO');
            $request->refresh();
            $this->check('firma automática: la solicitud se completa sola y guarda el PDF firmado y el registro de auditoría', $request->status === 'completada'
                && $request->signers()->pluck('status')->unique()->all() === ['firmado'] && $request->documents()->count() === 2 && $calls['download'] === $downloads + 2);
            Storage::disk('firma-prueba')->put(AutoSign::IMAGE, 'PNG ficticio');
            $this->check('firma automática con imagen subida: va la imagen', AutoSign::fields()[0]['default_value'] === base64_encode('PNG ficticio'));
            Storage::disk('firma-prueba')->delete(AutoSign::IMAGE);
            config(['clarto.firma_automatica' => false]);   // the next send: CLARTO signs from its link, as before

            $personal = Signing::make()->send(['template_id' => $fisica->getKey(), 'title' => $fisica->name, 'collaborator_id' => $person->getKey(), 'values' => ['fecha' => $values['fecha']],
                'signers' => [['role' => 'colaborador', 'name' => 'Agente Ficticia Prueba', 'email' => 'agente.ficticia@example.com'], $signers[1]]], $actor);
            $this->check('persona física enviada con su versión y sin escribir a mano sus datos', $personal->template_key === 'acuerdo-colaboracion-inmobiliaria-prueba-fisica'
                && $personal->values['colaborador_nif'] === '11111111H' && $calls['create'] === $before + 2
                && ! array_key_exists('send_email', $created['submitters'][1]));
            // ── Follow-up: who is missing and since when, the safety net, the «Resumen» card, cancelling ────────────────
            $personal->refresh();
            $this->check('seguimiento: falta el colaborador desde el envío; la completada no espera a nadie', $personal->waitingSigner()?->name === 'Agente Ficticia Prueba'
                && $personal->waitingSince()?->equalTo($personal->sent_at) && $request->refresh()->waitingSigner() === null
                && SignatureRequest::query()->open()->whereKey($personal->getKey())->exists() && ! SignatureRequest::query()->open()->whereKey($request->getKey())->exists());
            $state['pdf'][(int) $personal->provider_submission_id][(int) $personal->signers->firstWhere('role', 'colaborador')->provider_submitter_id]['completed'] = true;
            $net = Signing::make()->reconcileOpen();
            $personal->refresh();
            $this->check('comprobación periódica: trae lo que el webhook no avisó; ahora falta CLARTO desde la firma del colaborador', $net['failed'] === 0 && $net['checked'] >= 1
                && $personal->status === 'en_curso' && $personal->waitingSigner()?->role === 'clarto'
                && $personal->waitingSince()?->equalTo($personal->signers->firstWhere('role', 'colaborador')->signed_at));
            \Filament\Facades\Filament::setTenant($team, isQuiet: true);
            $this->check('«Firmas pendientes» del inicio: cuenta los abiertos de la empresa', \App\Filament\Widgets\SignaturesPending::query()->whereKey($personal->getKey())->exists()
                && ! \App\Filament\Widgets\SignaturesPending::query()->whereKey($request->getKey())->exists()
                && \App\Filament\Resources\SignatureRequestResource::counterpart($personal) === 'Agente Ficticia Prueba');
            Signing::make()->cancel($personal);
            $this->check('cancelar: DocuSeal archiva el envío, el panel lo deja «anulada» y no se puede cancelar dos veces', $personal->refresh()->status === 'anulada'
                && isset($state['archived'][(int) $personal->provider_submission_id]) && $this->refused(fn () => Signing::make()->cancel($personal))
                && $personal->waitingSigner() === null && ! \App\Filament\Widgets\SignaturesPending::query()->whereKey($personal->getKey())->exists());

            // ── From the panel, without entering DocuSeal ───────────────────────────────────────────────────────────
            $admins = collect($team->allUsers())->filter(fn ($u): bool => $u->isAdmin())->values();
            $noticed = fn (string $kind): bool => $admins->isNotEmpty() && $admins->every(fn ($u): bool => Notification::sent($u, \App\Signing\SignatureNotice::class, fn ($n) => $n->kind === $kind)->count() >= 1);
            $third = Signing::make()->send(['template_id' => $fisica->getKey(), 'title' => $fisica->name, 'collaborator_id' => $person->getKey(), 'values' => ['fecha' => $values['fecha']],
                'expires_at' => now()->addDays(20)->toDateString(), 'replaces_id' => $personal->getKey(),
                'signers' => [['role' => 'colaborador', 'name' => 'Agente Ficticia Prueba', 'email' => 'agente.ficticia@example.com'], $signers[1]]], $actor);
            $this->check('envío con caducidad y corrigiendo otro: DocuSeal recibe expire_at y la solicitud dice a cuál corrige', str_ends_with((string) ($created['expire_at'] ?? ''), ' UTC')
                && $third->expires_at?->isSameDay(now()->addDays(20)) && (int) $third->replaces_id === $personal->getKey());
            $colab = $third->signers->firstWhere('role', 'colaborador');
            Signing::make()->correctSigner($colab, 'Agente.Corregida@example.com', '611 111 111');
            $put = collect($state['put'] ?? [])->last();
            $this->check('corregir correo y móvil: DocuSeal los cambia y le reenvía correo y SMS; el panel los guarda', $put['id'] === (int) $colab->provider_submitter_id
                && $put['data'] === ['email' => 'agente.corregida@example.com', 'phone' => '+34611111111', 'send_email' => true, 'send_sms' => true]
                && $colab->refresh()->email === 'agente.corregida@example.com' && $colab->phone === '34611111111');
            Signing::make()->correctSigner($colab);
            $this->check('recordatorio a mano: solo el correo de firma otra vez', collect($state['put'])->last()['data'] === ['send_email' => true]
                && $this->refused(fn () => Signing::make()->correctSigner($colab, 'no-es-un-correo')));
            Signing::make()->setExpiry($third, now()->addDays(40));
            $this->check('ampliar la caducidad: DocuSeal y el panel; una fecha pasada no', str_ends_with((string) $state['expiry'][(int) $third->provider_submission_id], ' UTC')
                && $third->refresh()->expires_at->isSameDay(now()->addDays(40)) && $this->refused(fn () => Signing::make()->setExpiry($third, now()->subDay())));
            Signing::make()->setExpiry($third, null);
            $this->check('quitar la caducidad', array_key_exists((int) $third->provider_submission_id, $state['expiry']) && $state['expiry'][(int) $third->provider_submission_id] === null && $third->refresh()->expires_at === null);
            $this->check('firmar por CLARTO desde el panel: no antes que el colaborador', $this->refused(fn () => Signing::make()->signAsClarto($third), 'CLARTO'));
            $state['pdf'][(int) $third->provider_submission_id][(int) $colab->provider_submitter_id]['completed'] = true;
            Signing::make()->reconcile($third);
            $this->check('aviso al equipo: el colaborador ha firmado (campana y correo a los administradores)', $noticed('signed'));
            Signing::make()->signAsClarto($third);
            $third->refresh();
            $this->check('firmar por CLARTO desde el panel (con la firma automática apagada): completada, aviso al equipo y colaborador activo e invitado', $third->status === 'completada'
                && ($put = collect($state['put'])->last())['data']['completed'] === true && $put['data']['fields'][0]['name'] === 'Firma CLARTO'
                && $noticed('completed') && $person->refresh()->status === Collaborator::ACTIVE && $person->invited_at !== null
                && $person->signatureRequests()->whereKey($third->getKey())->exists());

            $fourth = Signing::make()->send(['template_id' => $fisica->getKey(), 'title' => $fisica->name, 'collaborator_id' => $person->getKey(), 'values' => ['fecha' => $values['fecha']],
                'signers' => [['role' => 'colaborador', 'name' => 'Agente Ficticia Prueba', 'email' => 'agente.ficticia@example.com'], $signers[1]]], $actor);
            $state['pdf'][(int) $fourth->provider_submission_id][(int) $fourth->signers->firstWhere('role', 'colaborador')->provider_submitter_id]['declined'] = 'La comisión no es la acordada';
            Signing::make()->reconcile($fourth);
            $this->check('rechazo: el panel guarda el motivo y avisa al equipo con él', $fourth->refresh()->status === 'rechazada'
                && $fourth->signers->firstWhere('role', 'colaborador')->decline_reason === 'La comisión no es la acordada'
                && $noticed('declined') && $admins->every(fn ($u): bool => Notification::sent($u, \App\Signing\SignatureNotice::class, fn ($n) => str_contains($n->params['reason'] ?? '', 'comisión'))->count() >= 1)
                && $this->refused(fn () => Signing::make()->setExpiry($fourth, now()->addDays(3))));

            $this->check('ni contactos nuevos ni GoHighLevel: el colaborador no se convierte en propietario', Party::query()->count() === $parties
                && Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), 'leadconnectorhq') || str_contains($r->url(), 'gohighlevel'))->isEmpty());
        } finally {
            config(['clarto.empresa' => $realConfig]);
        }
    }

    /** Whether the call is refused with SigningFailed (and, if given, a message containing $text). */
    private function refused(callable $call, ?string $text = null): bool
    {
        try {
            $call();

            return false;
        } catch (SigningFailed $e) {
            return $text === null || str_contains($e->getMessage(), $text);
        }
    }

    private function check(string $label, bool $ok): void
    {
        $ok ? $this->pass++ : $this->fail++;
        $this->line(($ok ? 'PASS  ' : 'FAIL  ').$label);
    }
}
