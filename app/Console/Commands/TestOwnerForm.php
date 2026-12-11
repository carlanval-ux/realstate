<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Filament\Owners\OwnerIntakeAction;
use App\Filament\Owners\OwnerPropertyAction;
use App\Filament\Owners\Pages\ViewOwner;
use App\Models\Communication;
use App\Models\PropertyTerms;
use App\Models\User;
use App\Owners\OwnerIntake;
use App\Owners\OwnerIntakes;
use App\Owners\OwnerProfile;
use App\Signing\FormTemplate;
use App\Signing\SignatureRequest;
use Filament\Facades\Filament;
use Illuminate\Console\Command;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\RealEstate\Parties\Application\CreateParty;
use Liberu\RealEstate\Parties\Models\Party;
use Livewire\Livewire;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * «Formulario del propietario»: the personal link sent from the owner file, the public page /p/{codigo} through the
 * real routes (valid, unknown, expired, reused, blocked), privacy and NIF checks, the owner file and property updated
 * with their trace, and the contract sent for signature with an active form or left ready (team notice) without one.
 * Signing, SMS and e-mail SIMULATED (simulated drivers, array mailer, any other HTTP call faked); fictitious people
 * and data in a rolled-back transaction: nothing is kept, nothing reaches anyone.
 *
 *   php artisan clarto:propietario-formulario-prueba
 */
final class TestOwnerForm extends Command
{
    protected $signature = 'clarto:propietario-formulario-prueba';

    protected $description = 'Test the owner self-service form, its link and the contract sending (simulated; nothing is kept)';

    private int $pass = 0;

    private int $fail = 0;

    public function handle(): int
    {
        config(['firma.driver' => 'simulado', 'firma.sms.driver' => 'simulado', 'mail.default' => 'array', 'app.url' => 'https://panel.prueba']);
        Http::preventStrayRequests();
        Http::fake(['*' => Http::response(['ok' => true])]);

        DB::beginTransaction();
        try {
            $this->scenarios();
        } catch (Throwable $e) {
            $this->check('sin errores inesperados', false, $e::class.': '.$e->getMessage().' @ '.basename($e->getFile()).':'.$e->getLine());
        } finally {
            DB::rollBack();
        }
        $this->check('ninguna llamada HTTP salió fuera (todo simulado)', Http::recorded()->isEmpty(), (string) Http::recorded()->map(fn ($p) => $p[0]->url())->implode(', '));

        $this->line(sprintf('RESULT: %d passed, %d failed (signing, SMS and e-mail simulated; database rolled back)', $this->pass, $this->fail));

        return $this->fail === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function scenarios(): void
    {
        $team = Team::query()->oldest()->firstOrFail();
        $user = $this->superAdmin($team);
        // Any real owner contract form stays out of the way (inside the rolled-back transaction).
        FormTemplate::query()->where('key', 'like', OwnerIntakes::TEMPLATE_KEY.'%')->update(['status' => 'retirado']);

        $owner = app(CreateParty::class)->handle($team->getKey(), (int) $user->getKey(), ['type' => 'vendor', 'name' => 'Lucía Ficticia', 'email' => 'lucia.ficticia@example.com', 'phone' => '+34 600 000 101']);
        OwnerProfile::for($owner);
        $property = OwnerPropertyAction::create($owner, ['address' => 'Calle Ficticia Formulario 9', 'postal_code' => '46500', 'deal_type' => 'rent', 'rent_mode' => 'fija', 'rent_fixed' => 780], (int) $user->getKey());

        // ── The link, sent from the owner file ─────────────────────────────────────────────────────────────────
        Auth::guard('web')->setUser($user);
        setPermissionsTeamId($team->getKey());
        Filament::setCurrentPanel('admin');
        Filament::setTenant($team, isQuiet: true);
        $this->check('la ficha del propietario tiene «Enviar formulario al propietario»', str_contains((string) Livewire::test(ViewOwner::class, ['record' => $owner->getKey()])->html(), e(__('propietarios.formulario.accion'))));
        $sent = OwnerIntakeAction::send($owner, ['property_id' => $property->getKey(), 'channel' => 'email', 'to' => 'lucia.ficticia@example.com', 'subject' => 'Tus datos',
            'body' => __('propietarios.formulario.mensaje', ['name' => 'Lucía']), 'key' => (string) Str::uuid()], (int) $user->getKey());
        $mail = Communication::query()->where('party_id', $owner->getKey())->latest('id')->first();
        $code = preg_match('#/p/([A-Za-z0-9_-]{22})#', (string) $mail?->body, $m) ? $m[1] : '';
        $intake = OwnerIntake::query()->where('party_id', $owner->getKey())->latest('id')->first();
        $this->check('el enlace se envía por correo con los canales del panel; en la URL solo va el código', $sent && $mail?->status === 'enviado' && $code !== ''
            && ! str_contains((string) $mail->body, '{enlace}') && $intake?->property_id === $property->getKey() && $intake->code_hash === hash('sha256', $code)
            && $intake->expires_at->between(now()->addDays(OwnerIntake::DAYS)->subMinute(), now()->addDays(OwnerIntake::DAYS)->addMinute()), (string) $mail?->body);

        // ── The public page ────────────────────────────────────────────────────────────────────────────────────
        $get = $this->http('GET', '/p/'.$code);
        $html = (string) $get->getContent();
        $this->check('enlace válido: formulario con lo que ya sabe el panel, sin cookies y sin indexar', $get->getStatusCode() === 200 && str_contains($html, 'lucia.ficticia@example.com')
            && str_contains($html, 'Calle Ficticia Formulario 9') && str_contains($html, OwnerIntakes::PRIVACY_URL) && $get->headers->getCookies() === []
            && str_contains((string) $get->headers->get('X-Robots-Tag'), 'noindex'));
        $this->check('la renta ya puesta por CLARTO no se le pregunta', ! str_contains($html, 'name="rent_mode"'));
        $this->check('enlace desconocido: 404', $this->http('GET', '/p/'.Str::random(22))->getStatusCode() === 404);

        $valid = ['first_name' => 'Lucía', 'last_name' => 'Ficticia Prueba', 'tax_id' => '12345678-z', 'phone' => '+34 600 000 102', 'email' => 'Lucia.Nueva@example.com',
            'fiscal_address' => 'Avenida Ficticia 4, 1.º', 'fiscal_postal_code' => '46520', 'fiscal_city' => 'Puerto de Sagunto',
            'property_address' => 'Calle Ficticia Formulario 9, 3.º A', 'property_postal_code' => '46500', 'property_city' => 'Sagunto',
            'cadastral_reference' => '9872023 VH5797S 0001 WX', 'expenses_included' => 'Comunidad incluida; suministros a cargo del inquilino.', 'privacy' => '1', 'early_start' => '1'];

        $r = $this->http('POST', '/p/'.$code, array_diff_key($valid, ['privacy' => 1]));
        $this->check('sin aceptar la privacidad: no se guarda nada', $r->getStatusCode() === 422 && str_contains((string) $r->getContent(), e(__('propietarios.formulario.campo.privacy')))
            && OwnerProfile::query()->where('party_id', $owner->getKey())->value('tax_id') === null && $intake->refresh()->failed_attempts === 1 && $intake->used_at === null);
        $r = $this->http('POST', '/p/'.$code, ['tax_id' => '12345678A'] + $valid);
        $this->check('NIF con letra errónea: lo explica y no se guarda nada', $r->getStatusCode() === 422 && str_contains((string) $r->getContent(), e(__('propietarios.formulario.nif')))
            && OwnerProfile::query()->where('party_id', $owner->getKey())->value('tax_id') === null);
        $r = $this->http('POST', '/p/'.$code, ['rent_mode' => 'negociable', 'rent_min' => 1, 'rent_max' => 2] + $valid);
        $this->check('no puede cambiar la renta que ya puso CLARTO', $r->getStatusCode() === 422 && (float) $property->clartoTerms()->first()->rent_fixed === 780.0);

        // Sending without an active owner contract form: everything saved, nothing sent, the team is told.
        $notices = fn (): int => DB::table('notifications')->where('notifiable_id', $user->getKey())->count();
        $before = $notices();
        $r = $this->http('POST', '/p/'.$code, $valid);
        $intake->refresh();
        $profile = OwnerProfile::query()->where('party_id', $owner->getKey())->first();
        $terms = PropertyTerms::query()->where('property_id', $property->getKey())->first();
        $this->check('envío correcto: gracias', $r->getStatusCode() === 200 && str_contains((string) $r->getContent(), e(__('propietarios.formulario.gracias'))), mb_substr(strip_tags((string) $r->getContent()), 0, 400));
        $this->check('ficha actualizada: nombre, NIF, domicilio, móvil y correo', $owner->fresh()->name === 'Lucía Ficticia Prueba' && $owner->fresh()->email === 'lucia.nueva@example.com'
            && $profile?->tax_id === '12345678Z' && $profile->fiscal_province === 'Valencia/València' && $profile->addressLine('fiscal') === 'Avenida Ficticia 4, 1.º, 46520 Puerto de Sagunto, Valencia/València');
        $this->check('consentimiento guardado: fecha, versión, origen «formulario» y prueba', $profile?->privacy_consent_at !== null && $profile->privacy_consent_version === OwnerProfile::CONSENT_VERSION
            && $profile->consent_source === 'formulario' && str_contains((string) $profile->consent_evidence, OwnerIntakes::PRIVACY_URL) && $intake->privacy_accepted_at !== null);
        $this->check('desistimiento: informado y elección de empezar ya registrada', $intake->withdrawal_informed_at !== null && $intake->early_start_requested === true);
        $this->check('inmueble: dirección, catastro y gastos; la renta de CLARTO intacta', $property->fresh()->address === 'Calle Ficticia Formulario 9, 3.º A' && $terms?->cadastral_reference === '9872023VH5797S0001WX'
            && $terms->expenses_included === 'Comunidad incluida; suministros a cargo del inquilino.' && $terms->rent_mode === 'fija' && (float) $terms->rent_fixed === 780.0);
        $logged = DB::table('activity_log')->where('log_name', 'propietarios')->where('event', 'owner_form_completed')->where('subject_id', $owner->getKey())->latest('id')->first();
        $fields = (array) (json_decode((string) $logged?->properties, true)['fields'] ?? []);
        $this->check('los cambios quedan en el historial de la ficha', $logged !== null && in_array('perfil.tax_id', $fields, true) && in_array('propietario.email', $fields, true)
            && in_array('inmueble.address', $fields, true) && in_array('inmueble.cadastral_reference', $fields, true), json_encode($fields));
        $this->check('sin formulario activo: no se envía nada, queda preparado y se avisa al equipo', $intake->outcome === 'sin_plantilla' && $intake->signature_request_id === null
            && SignatureRequest::query()->where('party_id', $owner->getKey())->doesntExist() && $notices() === $before + 1);
        $this->check('enlace reutilizado: ya no sirve', $this->http('GET', '/p/'.$code)->getStatusCode() === 410 && $this->http('POST', '/p/'.$code, $valid)->getStatusCode() === 410);

        // Expired and blocked links.
        [$old, $oldUrl] = OwnerIntake::issue($owner, $property, (int) $user->getKey());
        $old->forceFill(['expires_at' => now()->subMinute()])->save();
        $r = $this->http('GET', parse_url($oldUrl, PHP_URL_PATH));
        $this->check('enlace caducado: 410 y lo explica', $r->getStatusCode() === 410 && str_contains((string) $r->getContent(), e(__('propietarios.formulario.estado_caducado'))));
        [$blocked, $blockedUrl] = OwnerIntake::issue($owner, $property, (int) $user->getKey());
        $blocked->forceFill(['failed_attempts' => OwnerIntake::MAX_FAILED])->save();
        $this->check('enlace bloqueado tras '.OwnerIntake::MAX_FAILED.' envíos erróneos', $this->http('POST', parse_url($blockedUrl, PHP_URL_PATH), $valid)->getStatusCode() === 410);

        // ── With an active owner contract form: the contract goes out for signature ─────────────────────────────
        $template = $this->template();
        $second = app(CreateParty::class)->handle($team->getKey(), (int) $user->getKey(), ['type' => 'vendor', 'name' => 'Mario Ficticio', 'email' => 'mario.ficticio@example.com', 'phone' => null]);
        [$intake2, $url2] = OwnerIntake::issue($second, null, (int) $user->getKey(), 'whatsapp');
        $html2 = (string) $this->http('GET', parse_url($url2, PHP_URL_PATH))->getContent();
        $this->check('sin inmueble ni renta: se le pide la renta', str_contains($html2, 'name="rent_mode"'));
        $r = $this->http('POST', parse_url($url2, PHP_URL_PATH), ['rent_mode' => 'negociable', 'rent_min' => 900, 'rent_max' => 800] + $valid
            + ['first_name' => 'Mario'] + ['tax_id' => 'X1234567L', 'email' => 'mario.ficticio@example.com', 'phone' => '+34 600 000 103']);
        $this->check('renta mínima mayor que la máxima: no se guarda', $r->getStatusCode() === 422 && OwnerProfile::query()->where('party_id', $second->getKey())->value('tax_id') === null);
        $r = $this->http('POST', parse_url($url2, PHP_URL_PATH), ['first_name' => 'Mario', 'last_name' => 'Ficticio', 'tax_id' => 'X1234567L', 'email' => 'mario.ficticio@example.com',
            'phone' => '+34 600 000 103', 'property_address' => 'Calle Ficticia Nueva 1', 'cadastral_reference' => '2749704YJ0624N0001DI',
            'rent_mode' => 'negociable', 'rent_min' => 650, 'rent_max' => 750, 'early_start' => null] + $valid);
        $intake2->refresh();
        $request = SignatureRequest::query()->find($intake2->signature_request_id);
        $owner2Signer = $request?->signers()->where('role', 'propietario')->first();
        $this->check('inmueble nuevo dado de alta con su encargo y la horquilla 650–750 €', $r->getStatusCode() === 200 && $intake2->property_id !== null
            && OwnerProfile::propertyIds($second)->contains($intake2->property_id) && PropertyTerms::query()->where('property_id', $intake2->property_id)->value('rent_mode') === 'negociable');
        $this->check('con formulario activo: contrato enviado a firma (simulada) con los datos del formulario', $intake2->outcome === 'firma_enviada' && $request !== null
            && (int) $request->form_template_id === (int) $template->getKey() && ($request->values['referencia_catastral'] ?? null) === '2749704YJ0624N0001DI'
            && ($request->values['renta_minima'] ?? null) === '650' && array_key_exists('renta_fija', (array) $request->values) && $request->values['renta_fija'] === null && ($request->values['propietario_domicilio'] ?? '') !== '',
            json_encode([$intake2->outcome, $intake2->outcome_detail, $request?->values], JSON_UNESCAPED_UNICODE));
        $this->check('el propietario firma con código por SMS a su móvil', $owner2Signer !== null && $owner2Signer->require_phone_2fa && str_ends_with((string) $owner2Signer->phone, '600000103'), json_encode($request?->signers()->get(['role', 'phone', 'require_phone_2fa'])));
        $this->check('no pidió empezar antes: queda registrado así', $intake2->early_start_requested === false);
    }

    /** A fictitious active owner contract form (panel text) with the keys of the v0.3 model. */
    private function template(): FormTemplate
    {
        $fields = ['propietario_nombre' => 'propietario.name', 'propietario_nif' => 'propietario.perfil.tax_id', 'propietario_domicilio' => 'propietario.domicilio',
            'direccion_inmueble' => 'inmueble.domicilio', 'referencia_catastral' => 'inmueble.referencia_catastral', 'gastos_incluidos' => 'inmueble.gastos_incluidos',
            'renta_fija' => 'inmueble.renta_fija', 'renta_negociable' => 'inmueble.renta_negociable', 'renta_mensual' => 'inmueble.renta_mensual',
            'renta_minima' => 'inmueble.renta_minima', 'renta_maxima' => 'inmueble.renta_maxima'];
        $template = new FormTemplate;
        $template->forceFill([
            'key' => OwnerIntakes::TEMPLATE_KEY.'-prueba', 'version' => 1, 'name' => 'PRUEBA · Contrato de propietario ficticio', 'status' => 'activo',
            'signature_level' => 'simple', 'source' => 'panel', 'fictitious' => true,
            'body' => "DOCUMENTO FICTICIO\n{{propietario_nombre}} ({{propietario_nif}}), {{propietario_domicilio}}. Inmueble {{direccion_inmueble}}, RC {{referencia_catastral}}.\n"
                .'{{#renta_fija}}Renta {{renta_mensual}} €.{{/renta_fija}}{{#renta_negociable}}Renta entre {{renta_minima}} y {{renta_maxima}} €.{{/renta_negociable}} Gastos: {{gastos_incluidos}}.'
                ."\n{{Firma propietario;type=signature;role=Propietario}} {{Firma CLARTO;type=signature;role=CLARTO}}",
            'roles' => [['key' => 'propietario', 'label' => 'Propietario/a', 'docuseal_role' => 'Propietario', 'from' => 'owner'],
                ['key' => 'clarto', 'label' => 'CLARTO', 'docuseal_role' => 'CLARTO', 'from' => 'staff']],
            'fields' => collect($fields)->map(fn (string $source, string $key): array => ['key' => $key, 'label' => $key, 'source' => $source,
                'required' => in_array($key, ['propietario_nombre', 'propietario_nif', 'direccion_inmueble'], true), 'role' => 'propietario'])->values()->all(),
        ])->save();

        return $template;
    }

    /** @param array<string, mixed> $params */
    private function http(string $method, string $path, array $params = []): Response
    {
        $request = Request::create($path, $method, $params, [], [], ['REMOTE_ADDR' => '203.0.113.'.random_int(1, 250), 'HTTP_USER_AGENT' => 'Prueba CLARTO']);

        return app(Kernel::class)->handle($request);
    }

    private function superAdmin(Team $team): User
    {
        $user = User::withoutEvents(fn () => User::query()->forceCreate(['name' => 'Prueba Formulario', 'email' => 'prueba-formulario-'.bin2hex(random_bytes(5)).'@example.com',
            'password' => bcrypt(bin2hex(random_bytes(16))), 'locale' => 'es', 'email_verified_at' => now(), 'current_team_id' => $team->getKey()]));
        DB::table('team_user')->insert(['team_id' => $team->getKey(), 'user_id' => $user->getKey(), 'role' => 'editor', 'created_at' => now(), 'updated_at' => now()]);
        $role = (string) config('filament-shield.super_admin.name', 'super_admin');
        $roleId = DB::table('roles')->where(['team_id' => $team->getKey(), 'name' => $role, 'guard_name' => 'web'])->value('id')
            ?? DB::table('roles')->insertGetId(['team_id' => $team->getKey(), 'name' => $role, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('model_has_roles')->insert(['role_id' => $roleId, 'model_type' => $user->getMorphClass(), 'model_id' => $user->getKey(), 'team_id' => $team->getKey()]);

        return $user;
    }

    private function check(string $label, bool $ok, string $detail = ''): void
    {
        $ok ? $this->pass++ : $this->fail++;
        $this->line(($ok ? 'PASS  ' : 'FAIL  ').$label.(! $ok && $detail !== '' ? '  ['.$detail.']' : ''));
    }
}
