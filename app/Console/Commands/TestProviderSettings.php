<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Filament\Pages\AiSettings;
use App\Filament\Pages\MailSettings;
use App\Filament\Pages\ServiceProviders;
use App\Models\AiSetting;
use App\Models\ProviderSetting;
use App\Models\ProviderSettingEvent;
use App\Models\User;
use App\Support\ProviderSettings;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Throwable;

/**
 * «Proveedores de servicios» end to end with fictitious keys and every provider SIMULATED (Http::fake, stray
 * requests refused): the panel overrides the .env and an empty panel keeps it, keys encrypted and never shown or
 * logged, switches need confirmation, «Probar conexión» per provider, back to the server values, admins only, old
 * pages redirect. Rolled back.
 *
 *   php artisan clarto:proveedores-prueba
 */
final class TestProviderSettings extends Command
{
    protected $signature = 'clarto:proveedores-prueba';

    protected $description = 'Test «Proveedores de servicios» (panel over .env, encrypted keys, tests, log) with fictitious keys (nothing is kept)';

    /** Fictitious keys: none may ever appear on screen or in the log. */
    private const SECRETS = ['ghl-token-servidor-2222', 'ghl-token-panel-9876', 'ds-prod-panel-5555', 'ds-sandbox-servidor-1111', 'pisos-key-servidor-4444',
        'fact-key-servidor-3333', 'tarmio-pass-servidor-6666', 'sk-or-prueba-panel-7777', 'waha-key-servidor-8888',
        'places-key-servidor-1313', 'places-key-panel-2424'];

    private int $pass = 0;

    private int $fail = 0;

    public function handle(): int
    {
        Http::preventStrayRequests();
        config([
            'ghl.api_url' => 'https://ghl.prueba', 'ghl.token' => 'ghl-token-servidor-2222', 'ghl.location_id' => 'LOC-SERVIDOR', 'ghl.pipeline_id' => 'PIPE-1', 'ghl.webhook_secret' => 'ghl-hook-servidor',
            'firma.driver' => 'simulado', 'firma.docuseal.environment' => 'sandbox', 'firma.docuseal.urls' => ['sandbox' => 'https://docuseal-global.prueba', 'production' => 'https://docuseal-ue.prueba'],
            'firma.docuseal.api_key_sandbox' => 'ds-sandbox-servidor-1111', 'firma.docuseal.webhook_secret_sandbox' => 'whsec_servidor', 'firma.docuseal.api_key_prod' => null, 'firma.docuseal.webhook_secret_prod' => null,
            'firma.docuseal.api_key' => 'ds-sandbox-servidor-1111', 'firma.docuseal.webhook_secret' => 'whsec_servidor', 'firma.docuseal.send_email' => true,
            'pisos.driver' => 'api', 'pisos.enabled' => false, 'pisos.base_url' => 'https://pisos.prueba/v5', 'pisos.api_key' => 'pisos-key-servidor-4444', 'pisos.user_id' => '77',
            'facturador.driver' => 'simulado', 'facturador.base_url' => 'https://facturalo.prueba', 'facturador.api_key' => 'fact-key-servidor-3333',
            'tarmio.url' => 'https://tarmio.prueba', 'tarmio.api_key' => 'sb_publishable_prueba', 'tarmio.user' => 'integracion@example.test', 'tarmio.password' => 'tarmio-pass-servidor-6666',
            'whatsapp.url' => 'http://waha.prueba:3000', 'whatsapp.api_key' => 'waha-key-servidor-8888', 'whatsapp.session' => 'default',
            'correo-entrante.username' => null, 'correo-entrante.password' => null,
            'services.google.client_id' => null, 'services.google.client_secret' => null, 'services.google_places.key' => 'places-key-servidor-1313',
            'mail.default' => 'array',
        ]);
        Mail::forgetMailers();
        $this->fakeProviders();

        DB::beginTransaction();
        try {
            \App\Models\MailSetting::query()->update(['enabled' => false]);   // never log in to the real mailbox
            ProviderSetting::query()->delete();
            ProviderSettingEvent::query()->delete();
            ProviderSettings::rememberServerValues();
            ProviderSettings::apply();
            $this->scenarios();
        } catch (Throwable $e) {
            $this->check('sin excepciones inesperadas', false, $e::class.': '.$e->getMessage().' @ '.basename($e->getFile()).':'.$e->getLine());
        } finally {
            DB::rollBack();
            Auth::logout();
        }

        $this->line(sprintf('RESULT: %d passed, %d failed (fictitious keys, providers simulated; database rolled back)', $this->pass, $this->fail));

        return $this->fail === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function scenarios(): void
    {
        $admin = User::query()->get()->first(fn (User $u): bool => $u->isAdmin());
        $by = 'admin.ficticio@example.test';

        // 1. Nothing saved in the panel: the .env applies (nothing changes in production).
        $this->check('sin nada en el panel se usa el .env', config('ghl.token') === 'ghl-token-servidor-2222' && config('firma.docuseal.api_key') === 'ds-sandbox-servidor-1111'
            && ProviderSettings::source('ghl', 'token') === 'servidor' && ProviderSettings::source('google', 'client_id') === 'vacio');
        $state = ProviderSettings::formState();
        $this->check('el formulario nunca trae claves, sí el resto', $state['ghl']['token'] === null && $state['ghl']['location_id'] === 'LOC-SERVIDOR' && $state['pisos']['driver'] === 'api'
            && $state['firma']['send_email'] === true && ! str_contains((string) json_encode($state), 'servidor-'));
        $this->check('la clave del servidor se ve como «guardada» y sus 4 últimos', ProviderSettings::mask('ghl', 'token') === __('proveedores.guardada', ['fin' => '2222']));

        // 2. Saved in the panel: wins over the .env, encrypted, logged without the key.
        $changes = ProviderSettings::save('ghl', ['token' => 'ghl-token-panel-9876', 'location_id' => 'LOC-PANEL', 'pipeline_id' => 'PIPE-1'], $by);
        $raw = (string) DB::table('clarto_provider_settings')->where('key', 'ghl.token')->value('value');
        $this->check('lo guardado en el panel manda sobre el .env', config('ghl.token') === 'ghl-token-panel-9876' && config('ghl.location_id') === 'LOC-PANEL' && config('ghl.pipeline_id') === 'PIPE-1'
            && count($changes) === 2 && ProviderSettings::source('ghl', 'token') === 'panel');
        $this->check('la clave se guarda cifrada en la base de datos', $raw !== '' && ! str_contains($raw, 'ghl-token-panel') && Crypt::decryptString($raw) === 'ghl-token-panel-9876');
        $this->check('registro: quién y qué, sin la clave', ProviderSettingEvent::query()->where('provider', 'ghl')->where('action', 'cambio')->where('user', $by)->count() === 2
            && ProviderSettingEvent::query()->where('field', 'token')->value('detail') === __('proveedores.registro.clave_sustituida')
            && ProviderSettingEvent::query()->where('field', 'location_id')->value('detail') === 'LOC-SERVIDOR → LOC-PANEL');
        $this->check('la clave nueva solo se ve como ••••9876', ProviderSettings::mask('ghl', 'token') === __('proveedores.guardada', ['fin' => '9876']) && ProviderSettings::formState()['ghl']['token'] === null);

        // 3. Empty key field keeps the key; the server's value back removes the panel's.
        $before = ProviderSettingEvent::query()->count();
        ProviderSettings::save('ghl', ['token' => '', 'location_id' => 'LOC-PANEL'], $by);
        $this->check('campo de clave vacío: se conserva la clave y no hay cambio', config('ghl.token') === 'ghl-token-panel-9876' && ProviderSettingEvent::query()->count() === $before);
        ProviderSettings::save('ghl', ['location_id' => 'LOC-SERVIDOR'], $by);
        $this->check('volver a poner el valor del servidor quita el del panel', ! ProviderSetting::query()->where('key', 'ghl.location_id')->exists() && config('ghl.location_id') === 'LOC-SERVIDOR');

        // 4. Next request: the boot applies the panel again over the .env.
        config(['ghl.token' => 'ghl-token-servidor-2222']);
        ProviderSettings::apply();
        $this->check('en cada arranque el panel vuelve a mandar (un único sitio)', config('ghl.token') === 'ghl-token-panel-9876');
        DB::table('clarto_provider_settings')->insert(['key' => 'ghl.pipeline_id', 'value' => 'no-cifrado', 'created_at' => now(), 'updated_at' => now()]);
        ProviderSettings::apply();
        $this->check('un valor ilegible (otra APP_KEY) no rompe el arranque: se usa el del servidor', config('ghl.pipeline_id') === 'PIPE-1' && config('ghl.token') === 'ghl-token-panel-9876');
        DB::table('clarto_provider_settings')->where('key', 'ghl.pipeline_id')->delete();

        // 5. Switches: DocuSeal real/simulated and environment need confirmation; the active key follows the environment.
        $this->check('cambiar el modo pide confirmación', ProviderSettings::switchChanges('firma', ['driver' => 'docuseal', 'environment' => 'sandbox', 'send_email' => true])
            === [ProviderSettings::label('firma', 'driver').': '.__('proveedores.opciones.simulado').' → '.__('proveedores.opciones.docuseal')]);
        $this->check('sin cambiar interruptores no se pide confirmación', ProviderSettings::switchChanges('firma', ['driver' => 'simulado', 'environment' => 'sandbox', 'send_email' => true, 'api_key_prod' => 'x']) === []);
        ProviderSettings::save('firma', ['driver' => 'docuseal', 'environment' => 'production', 'api_key_prod' => 'ds-prod-panel-5555', 'webhook_secret_prod' => 'whsec_panel_prod', 'send_email' => true], $by);
        $this->check('DocuSeal real en producción desde el panel, con su clave', config('firma.driver') === 'docuseal' && config('firma.docuseal.environment') === 'production'
            && config('firma.docuseal.api_key') === 'ds-prod-panel-5555' && config('firma.docuseal.webhook_secret') === 'whsec_panel_prod'
            && app(\App\Signing\SignatureProvider::class) instanceof \App\Signing\DocusealProvider);
        ProviderSettings::save('firma', ['environment' => 'sandbox'], $by);
        $this->check('de vuelta a pruebas: clave de pruebas del servidor', config('firma.docuseal.api_key') === 'ds-sandbox-servidor-1111');
        ProviderSettings::save('pisos', ['enabled' => true], $by);
        ProviderSettings::save('facturalo', ['driver' => 'facturalo', 'enabled' => true], $by);
        $status = ProviderSettings::status('pisos');
        $this->check('estado: modo y activación de cada pestaña', config('pisos.enabled') === true && config('facturador.driver') === 'facturalo' && config('facturador.enabled') === true
            && in_array(ProviderSettings::label('pisos', 'enabled').': '.__('proveedores.si'), $status['mode'], true) && $status['missing'] === []);
        $this->check('estado: lo que falta, por su nombre', ProviderSettings::status('google')['missing'] === [ProviderSettings::label('google', 'client_id'), ProviderSettings::label('google', 'client_secret')]);
        ProviderSettings::save('sms', ['test_destinations' => '34600111222, 34600333444'], $by);
        $this->check('listas (números de prueba) y sí/no con su tipo', config('firma.sms.test_destinations') === ['34600111222', '34600333444']);

        // 6. AI tab: the old «Ajustes de IA» (AiSetting), same rules.
        AiSetting::current()->forceFill(['opencode_api_key' => null, 'opencode_model' => null, 'paid_fallback_authorized' => false, 'paid_fallback_authorized_by' => null])->save();
        ProviderSettings::save('ia', ['provider' => 'openrouter', 'openrouter_api_key' => 'sk-or-prueba-panel-7777', 'paid_fallback_authorized' => true], $by);
        $ai = AiSetting::current();
        $this->check('IA: clave cifrada en AiSetting y autorización de pago con quién y cuándo', $ai->openrouter_api_key === 'sk-or-prueba-panel-7777' && $ai->paid_fallback_authorized
            && $ai->paid_fallback_authorized_by === $by && ProviderSettings::mask('ia', 'openrouter_api_key') === __('proveedores.guardada', ['fin' => '7777'])
            && ProviderSettingEvent::query()->where('provider', 'ia')->where('field', 'openrouter_api_key')->value('detail') === __('proveedores.registro.clave_sustituida'));

        // 7. «Probar conexión» per provider (simulated answers), last result kept.
        foreach (['ia' => true, 'whatsapp' => true, 'ghl' => true, 'tarmio' => true, 'facturalo' => true, 'correo' => true, 'pisos' => false] as $tab => $expected) {
            $result = ProviderSettings::test($tab, $by);
            $this->check("probar conexión: {$tab} ".($expected ? 'correcta' : 'falla con su motivo'), $result['ok'] === $expected && $result['lines'] !== [], implode(' | ', $result['lines']));
        }
        $pisos = ProviderSettings::status('pisos')['test'];
        $this->check('el fallo no enseña la clave aunque el proveedor la ponga en la URL', $pisos?->ok === false && str_contains((string) $pisos->detail, 'pisos.com')
            && ! str_contains((string) $pisos->detail, 'pisos-key-servidor'), (string) $pisos?->detail);
        $ghl = ProviderSettings::status('ghl')['test'];
        $this->check('último resultado con fecha y quién', $ghl?->ok === true && $ghl->user === $by && str_contains((string) $ghl->detail, 'CLARTO Prueba Ficticia'));
        $firma = ProviderSettings::test('firma', $by);
        $this->check('probar DocuSeal: comprueba la clave de su entorno', $firma['ok'] && str_contains(implode(' ', $firma['lines']), 'DocuSeal acepta la clave'), implode(' | ', $firma['lines']));
        $this->check('SMS y Google: sin botón de prueba (no se envía nada real)', ! ProviderSettings::testable('sms') && ! ProviderSettings::testable('google') && ProviderSettings::testable('firma'));
        $this->places($by);
        $this->check('ninguna petición salió fuera (todo simulado)', collect(Http::recorded())->every(fn (array $pair): bool => str_contains($pair[0]->url(), '.prueba') || str_contains($pair[0]->url(), 'openrouter.ai')
            || str_contains($pair[0]->url(), 'places.googleapis.com')));

        // 8. Back to the server values.
        $restored = ProviderSettings::restore('ghl', $by);
        $this->check('«Volver a los valores del servidor»: el .env manda otra vez', $restored === 1 && config('ghl.token') === 'ghl-token-servidor-2222'
            && ProviderSettingEvent::query()->where('provider', 'ghl')->where('action', 'restablecer')->exists());

        // 9. Screens: admins only, keys never in the page, old pages redirect.
        Auth::login($admin);
        Filament::setCurrentPanel('admin');
        Filament::setTenant(\Liberu\Foundation\Organizations\Models\Team::query()->oldest()->firstOrFail(), isQuiet: true);
        $page = Livewire::withQueryParams(['pestana' => 'firma'])->test(ServiceProviders::class);
        $html = (string) $page->html();
        $this->check('pantalla con una pestaña por proveedor', str_contains($html, __('proveedores.titulo')) && collect(array_keys(ProviderSettings::FIELDS))->every(fn (string $t): bool => str_contains($html, e(__("proveedores.pestanas.{$t}")))));
        $this->check('la pantalla enseña estado, «guardada ••••» y nunca una clave', str_contains($html, e(__('proveedores.guardada', ['fin' => '5555']))) && str_contains($html, e(__('proveedores.estado.configurado')))
            && collect(self::SECRETS)->every(fn (string $s): bool => ! str_contains($html, $s)));

        $actionsKey = $page->instance()->form->getComponent(fn (mixed $c): bool => $c instanceof Actions && $c->getKey(isAbsolute: false) === 'acciones_ghl')?->getKey();
        $page->set('data.ghl.location_id', 'LOC-PANTALLA')->call('mountAction', 'guardar_ghl', [], ['schemaComponent' => $actionsKey]);
        $this->check('guardar desde la pantalla', config('ghl.location_id') === 'LOC-PANTALLA' && ProviderSettingEvent::query()->where('detail', 'LOC-SERVIDOR → LOC-PANTALLA')->value('user') === $admin->email,
            json_encode($page->instance()->getErrorBag()->toArray()));
        $page->set('data.firma.driver', 'simulado')->call('mountAction', 'guardar_firma', [], ['schemaComponent' => str_replace('ghl', 'firma', (string) $actionsKey)]);
        $waiting = config('firma.driver') === 'docuseal' && ($page->instance()->mountedActions[0]['name'] ?? null) === 'guardar_firma';
        $page->call('callMountedAction');
        $this->check('cambiar un interruptor desde la pantalla pide confirmación y se aplica al confirmar', $waiting && config('firma.driver') === 'simulado'
            && ProviderSettingEvent::query()->where('provider', 'firma')->where('field', 'driver')->latest('id')->value('user') === $admin->email,
            json_encode([$waiting, config('firma.driver'), $page->instance()->mountedActions, $page->instance()->getErrorBag()->toArray()]));

        $redirect = Livewire::test(AiSettings::class);
        $mail = Livewire::test(MailSettings::class);
        $this->check('«Ajustes de IA» y «Correo saliente» llevan a su pestaña y salen del menú', $this->redirectOf($redirect) === ServiceProviders::tabUrl('ia')
            && $this->redirectOf($mail) === ServiceProviders::tabUrl('correo') && ! AiSettings::shouldRegisterNavigation() && ! MailSettings::shouldRegisterNavigation(), (string) $this->redirectOf($redirect));

        $user = User::query()->create(['name' => 'Persona Sin Permisos Ficticia', 'email' => 'sin.permisos.proveedores@example.test']);
        Auth::login($user);
        $this->check('solo administradores', ! ServiceProviders::canAccess() && ! AiSettings::canAccess());
        Auth::login($admin);

        // 10. The log never holds a key.
        $log = ProviderSettingEvent::query()->pluck('detail')->implode("\n");
        $this->check('el registro nunca guarda una clave', collect(self::SECRETS)->every(fn (string $s): bool => ! str_contains($log, $s)));
    }

    /** Google Places (address autocomplete): panel > .env > off, «Probar conexión» from the panel's origin, the key never shown. */
    private function places(string $by): void
    {
        $this->check('Google Places: sin nada en el panel, la clave del servidor', config('services.google_places.key') === 'places-key-servidor-1313'
            && ProviderSettings::source('places', 'key') === 'servidor' && ProviderSettings::formState()['places']['key'] === null);
        $refused = ProviderSettings::test('places', $by);
        $this->check('Google Places: si Google la rechaza, se dice por qué y sin la clave', ! $refused['ok'] && str_contains(implode(' ', $refused['lines']), 'API_KEY_HTTP_REFERRER_BLOCKED')
            && ! str_contains(implode(' ', $refused['lines']), 'places-key'), implode(' | ', $refused['lines']));

        ProviderSettings::save('places', ['key' => 'places-key-panel-2424'], $by);
        $raw = (string) DB::table('clarto_provider_settings')->where('key', 'services.google_places.key')->value('value');
        $this->check('Google Places: la del panel manda, cifrada y enmascarada', config('services.google_places.key') === 'places-key-panel-2424' && ProviderSettings::source('places', 'key') === 'panel'
            && ! str_contains($raw, 'places-key') && Crypt::decryptString($raw) === 'places-key-panel-2424' && ProviderSettings::mask('places', 'key') === __('proveedores.guardada', ['fin' => '2424']));
        $ok = ProviderSettings::test('places', $by);
        $sent = collect(Http::recorded())->last(fn (array $pair): bool => str_contains($pair[0]->url(), 'places.googleapis.com'))[0] ?? null;
        $this->check('Google Places: «Probar conexión» con la clave del panel y el origen del panel', $ok['ok'] && $sent?->header('X-Goog-Api-Key') === ['places-key-panel-2424']
            && $sent->header('Referer') === [rtrim((string) config('app.url'), '/').'/'], implode(' | ', $ok['lines']));

        $this->check('Google Places: «Volver a los valores del servidor» la borra del panel', ProviderSettings::restore('places', $by) === 1 && config('services.google_places.key') === 'places-key-servidor-1313');
        config(['services.google_places.key' => null]);
        $off = ProviderSettings::test('places', $by);
        $this->check('Google Places: sin clave en ningún sitio, apagado', ! $off['ok'] && $off['lines'] === [__('proveedores.prueba.places_sin_clave')], implode(' | ', $off['lines']));
        ProviderSettings::apply();   // the server's key again
    }

    private function fakeProviders(): void
    {
        Http::fake(function (ClientRequest $request) {
            $url = $request->url();

            return match (true) {
                str_contains($url, 'ghl.prueba/locations/') => Http::response(['location' => ['id' => 'LOC-PANEL', 'name' => 'CLARTO Prueba Ficticia']]),
                str_contains($url, 'pisos.prueba') => throw new ConnectionException('cURL error 6: Could not resolve host: pisos.prueba for '.$url),
                str_contains($url, 'facturalo.prueba/api/3/clientes') => Http::response([]),
                str_contains($url, 'tarmio.prueba/auth/v1/token') => Http::response(['access_token' => 'jwt-ficticio', 'expires_in' => 3600, 'user' => ['id' => 'u-1']]),
                str_contains($url, 'waha.prueba:3000/api/sessions/') => Http::response(['name' => 'default', 'status' => 'WORKING']),
                str_contains($url, 'docuseal-global.prueba/templates') || str_contains($url, 'docuseal-ue.prueba/templates') => Http::response(['data' => [], 'pagination' => ['count' => 0]]),
                str_contains($url, 'openrouter.ai/api/v1/key') => Http::response(['data' => ['label' => 'prueba', 'usage' => 0, 'limit' => null, 'is_free_tier' => true]]),
                str_contains($url, 'places.googleapis.com/v1/places:autocomplete') => $request->header('X-Goog-Api-Key') === ['places-key-panel-2424']
                    ? Http::response(['suggestions' => [['placePrediction' => ['placeId' => 'ficticio-1', 'text' => ['text' => 'Sagunto, Valencia, España']]]]])
                    : Http::response(['error' => ['code' => 403, 'message' => 'Requests from this referer are blocked.', 'status' => 'PERMISSION_DENIED', 'details' => [['reason' => 'API_KEY_HTTP_REFERRER_BLOCKED']]]], 403),
                str_contains($url, 'openrouter.ai/api/v1/chat/completions') => Http::response(['model' => $request->data()['model'] ?? 'x', 'choices' => [['message' => ['content' => 'OK']]]]),
                default => Http::response(['message' => 'no simulado: '.$url], 599),
            };
        });
    }

    private function redirectOf(\Livewire\Features\SupportTesting\Testable $component): ?string
    {
        return \Livewire\invade($component)->lastState->getResponse()?->headers->get('Location');
    }

    private function check(string $label, bool $ok, string $detail = ''): void
    {
        $ok ? $this->pass++ : $this->fail++;
        $this->line(($ok ? 'PASS  ' : 'FAIL  ').$label.(! $ok && $detail !== '' ? '  ['.$detail.']' : ''));
    }
}
