<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Capture\Clock;
use App\Collaborators\Collaborations;
use App\Collaborators\Collaborator;
use App\Collaborators\Import\CollaboratorImports;
use App\Collaborators\Import\ImportScope;
use App\Documents\RecordDocument;
use App\Filament\Owners\OwnerContracts;
use App\Filament\Owners\OwnerIntakeAction;
use App\Filament\Owners\OwnerPropertyAction;
use App\Filament\Owners\Pages\EditOwner;
use App\Filament\Owners\Pages\ListOwners;
use App\Filament\Owners\Pages\ViewOwner;
use App\Filament\Resources\AlbaranResource\Pages\CreateAlbaran;
use App\Filament\Resources\SearchRequestResource\Pages\CreateSearchRequest;
use App\Models\Communication;
use App\Models\PropertyTerms;
use App\Models\User;
use App\Models\WhatsAppLine;
use App\Modules\ClartoModules;
use App\Owners\KeyHandover;
use App\Owners\OwnerDocuments;
use App\Owners\OwnerIntake;
use App\Owners\OwnerIntakes;
use App\Owners\OwnerProfile;
use App\Owners\Responsible;
use App\Owners\RgpdConsentDocument;
use App\Signing\FormTemplate;
use App\Signing\SignatureRequest;
use App\Signing\Signing;
use App\Signing\SigningFailed;
use App\Support\Brand;
use App\Support\Places;
use App\WeeklyReport\WeeklySettings;
use Carbon\CarbonInterface;
use Filament\Facades\Filament;
use Filament\Forms\Components\Field;
use Filament\Schemas\Components\Actions;
use Illuminate\Console\Command;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\RealEstate\Parties\Application\CreateParty;
use Liberu\RealEstate\Parties\Models\Party;
use Liberu\RealEstate\Properties\Models\City;
use Liberu\RealEstate\Properties\Models\Property;
use Liberu\RealEstate\PropertiesFilament\Resources\CityResource\Pages\CreateCity;
use Liberu\RealEstate\PropertiesFilament\Resources\DistrictResource\Pages\CreateDistrict;
use Liberu\RealEstate\PropertiesFilament\Resources\PropertyResource\Pages\EditProperty;
use Livewire\Livewire;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * «Formulario del propietario» and «Link de registro»: the short link /alta/{codigo} sent from the owner file or created
 * from the owners list, the public page through the real routes (valid, unknown, expired, reused, blocked; anti-CSRF
 * token and Origin), privacy, document and IBAN checks, the owner file and property updated with their trace (or
 * created, marked for review), the contract keys, and the contract sent for signature with an active form or left
 * ready (team notice) without one. Signing, SMS and e-mail SIMULATED (simulated drivers, array mailer, any other HTTP
 * call faked); fictitious people and data in a rolled-back transaction: nothing is kept, nothing reaches anyone.
 *
 *   php artisan clarto:propietario-formulario-prueba
 */
final class TestOwnerForm extends Command
{
    protected $signature = 'clarto:propietario-formulario-prueba';

    protected $description = 'Test the owner self-service form, its short link, the registration link and the contract sending (simulated; nothing is kept)';

    /** Standard example IBANs (valid check digits, no real account). */
    private const IBAN_1 = 'ES9121000418450200051332';

    private const IBAN_2 = 'ES7921000813610123456789';

    private int $pass = 0;

    private int $fail = 0;

    public function handle(): int
    {
        // In working hours, whatever the time is: outside them the notices to the team wait.
        $wait = (int) now()->diffInSeconds(Clock::next(now(), ...Clock::TEAM));
        Carbon::setTestNow(fn (CarbonInterface $real): CarbonInterface => $real->addSeconds($wait));
        config(['firma.driver' => 'simulado', 'firma.sms.driver' => 'simulado', 'mail.default' => 'array', 'app.url' => 'https://panel.prueba', 'whatsapp.url' => 'https://waha.prueba']);   // every WhatsApp (sign-ups, signed mandates) to a fake WAHA
        // Whatever the server has (a Places key, its own CATASTRO_URL): the suite checks without a key and with Catastro's own URL.
        config(['services.google_places.key' => null, 'valoraciones.catastro.url' => 'https://ovc.catastro.meh.es/OVCServWeb/OVCWcfCallejero',
            'valoraciones.catastro.url_navegador' => 'https://ovc.catastro.meh.es/OVCServWeb/OVCWcfCallejero']);
        Http::preventStrayRequests();
        // Both Catastro hosts: the server's (url) and the browser's (url_navegador), whatever they are.
        $hosts = array_filter([parse_url((string) config('valoraciones.catastro.url'), PHP_URL_HOST), parse_url((string) config('valoraciones.catastro.url_navegador'), PHP_URL_HOST)]);
        $catastro = fn (HttpRequest $r): bool => in_array(parse_url($r->url(), PHP_URL_HOST), $hosts, true);
        Http::fake(fn (HttpRequest $r) => $catastro($r) ? TestValuations::catastroRecording($r) : Http::response(['ok' => true]));   // Catastro: recorded answers

        DB::beginTransaction();
        try {
            $this->scenarios();
        } catch (Throwable $e) {
            $this->check('sin errores inesperados', false, $e::class.': '.$e->getMessage().' @ '.basename($e->getFile()).':'.$e->getLine());
        } finally {
            DB::rollBack();
        }
        // waha.prueba: the fake WAHA of the sale notice (scenario «venta»), never a real line.
        $out = Http::recorded()->reject(fn (array $p): bool => $catastro($p[0]) || parse_url($p[0]->url(), PHP_URL_HOST) === 'waha.prueba');
        $this->check('ninguna llamada HTTP salió fuera (todo simulado; el Catastro, con respuestas grabadas)', $out->isEmpty(), (string) $out->map(fn ($p) => $p[0]->url())->implode(', '));

        $this->line(sprintf('RESULT: %d passed, %d failed (signing, SMS and e-mail simulated; database rolled back)', $this->pass, $this->fail));

        return $this->fail === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function scenarios(): void
    {
        app()->setLocale('es');
        $team = Team::query()->oldest()->firstOrFail();
        $user = $this->superAdmin($team);
        // Any real owner contract form stays out of the way (inside the rolled-back transaction).
        FormTemplate::query()->where('key', 'like', OwnerIntakes::TEMPLATE_KEY.'%')->update(['status' => 'retirado']);

        $owner = app(CreateParty::class)->handle($team->getKey(), (int) $user->getKey(), ['type' => 'vendor', 'name' => 'Lucía Ficticia', 'email' => 'lucia.ficticia@example.com', 'phone' => '+34 600 000 101']);
        OwnerProfile::for($owner)->fill(['iban' => self::IBAN_1, 'iban_holder' => 'Lucía Ficticia', 'notes' => 'NOTA INTERNA DEL EQUIPO'])->save();
        $property = OwnerPropertyAction::create($owner, ['address' => 'Calle Ficticia Formulario 9', 'postal_code' => '46500', 'deal_type' => 'rent', 'property_type' => 'apartment',
            'rent_mode' => 'fija', 'rent_fixed' => 780], (int) $user->getKey());

        // ── The link, sent from the owner file ─────────────────────────────────────────────────────────────────
        Auth::guard('web')->setUser($user);
        setPermissionsTeamId($team->getKey());
        Filament::setCurrentPanel('admin');
        Filament::setTenant($team, isQuiet: true);
        $this->check('la ficha del propietario tiene «Enviar formulario al propietario»', str_contains((string) Livewire::test(ViewOwner::class, ['record' => $owner->getKey()])->html(), e(__('propietarios.formulario.accion'))));
        $sent = OwnerIntakeAction::send($owner, ['property_id' => $property->getKey(), 'channel' => 'email', 'to' => 'lucia.ficticia@example.com', 'subject' => 'Tus datos',
            'body' => __('propietarios.formulario.mensaje', ['name' => 'Lucía']), 'key' => (string) Str::uuid()], (int) $user->getKey());
        $mail = Communication::query()->where('party_id', $owner->getKey())->latest('id')->first();
        $code = preg_match('#https://panel\.prueba/alta/([A-Z0-9]+)#', (string) $mail?->body, $m) ? $m[1] : '';
        $intake = OwnerIntake::query()->where('party_id', $owner->getKey())->latest('id')->first();
        $this->check('enlace corto de CLARTO por correo: /alta/ + 8 caracteres sin ambiguos (ni 0/O ni 1/I/L)', $sent && $mail?->status === 'enviado'
            && preg_match('/^[A-HJKMNP-Z2-9]{8}$/', $code) === 1 && ! str_contains((string) $mail->body, '{enlace}'), (string) $mail?->body);
        $this->check('solo se guarda la huella del código; caduca en '.OwnerIntake::DAYS.' días', $intake?->property_id === $property->getKey() && $intake->code_hash === hash('sha256', $code)
            && $intake->expires_at->between(now()->addDays(OwnerIntake::DAYS)->subMinute(), now()->addDays(OwnerIntake::DAYS)->addMinute()));
        $codes = collect(range(1, 300))->map(fn (): string => OwnerIntake::newCode());
        $this->check('códigos aleatorios: 300 seguidos, todos distintos y con el alfabeto sin ambiguos', $codes->unique()->count() === 300
            && $codes->every(fn (string $c): bool => preg_match('/^[A-HJKMNP-Z2-9]{8}$/', $c) === 1));

        // ── The public page ────────────────────────────────────────────────────────────────────────────────────
        $get = $this->http('GET', '/alta/'.$code);
        $html = (string) $get->getContent();
        $this->check('enlace válido: formulario con lo que ya sabe el panel, sin cookies y sin indexar', $get->getStatusCode() === 200 && str_contains($html, 'lucia.ficticia@example.com')
            && str_contains($html, 'Calle Ficticia Formulario 9') && str_contains($html, OwnerIntakes::PRIVACY_URL) && $get->headers->getCookies() === []
            && str_contains((string) $get->headers->get('X-Robots-Tag'), 'noindex'));
        $this->check('imagen corporativa v2.0: logotipo y favicon de la aguja naranja (incrustados), colores y pie con los datos de CLARTO SOLUTIONS SL',
            str_contains($html, 'alt="CLARTO SOLUTIONS"') && str_contains($html, base64_encode((string) file_get_contents(public_path(Brand::LOGO))))
            && str_contains($html, 'rel="icon" type="image/svg+xml" href="data:image/svg+xml;base64,'.base64_encode((string) file_get_contents(public_path(Brand::ISOTIPO))))
            && str_contains($html, '#108474') && str_contains($html, '#EF6500') && str_contains($html, "'DM Sans'")
            && str_contains($html, e((string) config('clarto.empresa.razon_social'))) && str_contains($html, (string) config('clarto.empresa.cif'))
            && preg_match('/\ssrc="https?:|<link[^>]+href="https?:/i', $html) === 0);
        $en = (string) $this->http('GET', '/alta/'.$code.'?lang=en')->getContent();
        $tr = (string) $this->http('GET', '/alta/'.$code.'?lang=tr')->getContent();
        $this->check('selector de idioma ES / EN / TR: la página entera cambia, también los textos de privacidad', str_contains($html, 'hreflang="en"') && str_contains($html, 'hreflang="tr"')
            && str_contains($html, '<html lang="es">') && str_contains($en, '<html lang="en">') && str_contains($en, e(trans('propietarios.formulario.titulo', [], 'en')))
            && str_contains($en, e(trans('propietarios.formulario.privacidad_resumen', [], 'en'))) && str_contains($tr, '<html lang="tr">')
            && str_contains($tr, e(trans('propietarios.formulario.privacidad_resumen', [], 'tr'))) && str_contains($tr, 'name="lang" value="tr"'));
        $this->check('sin ?lang, el idioma del navegador (turco)', str_contains((string) $this->http('GET', '/alta/'.$code, [], ['HTTP_ACCEPT_LANGUAGE' => 'tr-TR,tr;q=0.9'])->getContent(), '<html lang="tr">'));
        $this->check('asterisco de obligatorio en todos los campos obligatorios y en la casilla de privacidad, con la leyenda', str_contains($html, e(__('propietarios.formulario.obligatorios')))
            && str_contains($html, 'label:has(+ :is(input, select, textarea)[required]') && str_contains($html, '.check:has(input[required]) > span::after')
            && preg_match('/name="privacy" value="1" required/', $html) === 1 && str_contains($en, e(trans('propietarios.formulario.obligatorios', [], 'en'))));
        $this->check('selector físico/jurídico: física marcada, jurídica disponible', str_contains($html, 'value="fisica" checked')
            && str_contains($html, 'value="juridica"') && ! str_contains($html, 'value="juridica" disabled'));
        $this->check('no enseña las notas internas ni el IBAN entero (solo enmascarado)', ! str_contains($html, 'NOTA INTERNA') && ! str_contains($html, self::IBAN_1)
            && ! str_contains($html, '0200051332') && str_contains($html, '1332'));
        $this->check('la renta ya puesta por CLARTO no se le pregunta', ! str_contains($html, 'name="rent_mode"'));
        $this->check('el código vale en minúsculas (escrito a mano)', $this->http('GET', '/alta/'.strtolower($code))->getStatusCode() === 200);
        $this->check('enlace desconocido: 404', $this->http('GET', '/alta/ABCDEFGH')->getStatusCode() === 404);
        $token = preg_match('/name="_token" value="([^"]+)"/', $html, $m) ? $m[1] : '';

        $valid = ['person_type' => 'fisica', 'tax_id_type' => 'nif', 'tax_id' => '12345678-z', 'first_name' => 'Lucía', 'last_name' => 'Ficticia', 'second_last_name' => 'Prueba',
            'phone' => '+34 600 000 102', 'email' => 'Lucia.Nueva@example.com',
            'fiscal_address' => 'Avenida Ficticia 4, 1.º', 'fiscal_postal_code' => '46520', 'fiscal_city' => 'Puerto de Sagunto', 'fiscal_province' => '', 'fiscal_country' => 'ES',
            'property_type' => 'house', 'property_address' => 'Calle Ficticia Formulario 9, 3.º A', 'property_postal_code' => '46500', 'property_city' => 'Sagunto',
            'cadastral_reference' => '9872023 VH5797S 0001 WX', 'expenses_included' => 'Comunidad incluida; suministros a cargo del inquilino.',
            'iban' => '', 'iban_holder' => 'Lucía Ficticia Prueba', 'notes' => 'Llamadme por las tardes.', 'privacy' => '1', '_token' => $token];

        // Anti-CSRF: no token, a forged one, or a POST from another site's page.
        $nothing = fn (): bool => OwnerProfile::query()->where('party_id', $owner->getKey())->value('tax_id') === null && $intake->refresh()->used_at === null;
        $this->check('sin token anti-CSRF: 419 y no se guarda nada', $this->http('POST', '/alta/'.$code, array_diff_key($valid, ['_token' => 1]))->getStatusCode() === 419 && $nothing());
        $this->check('token falsificado: 419', $this->http('POST', '/alta/'.$code, ['_token' => (now()->getTimestamp()).'.'.str_repeat('a', 64)] + $valid)->getStatusCode() === 419 && $nothing());
        $this->check('token de otro enlace: 419', $this->http('POST', '/alta/'.$code, ['_token' => OwnerIntake::issue($owner, null, null)[0]->formToken()] + $valid)->getStatusCode() === 419 && $nothing());
        $this->check('envío desde la página de otra web (Origin ajeno): 419', $this->http('POST', '/alta/'.$code, $valid, ['HTTP_ORIGIN' => 'https://malo.example'])->getStatusCode() === 419 && $nothing());
        $this->check('el token caduca a las 24 horas', ! $intake->validToken($intake->formToken(now()->subHours(25)->getTimestamp())) && $intake->validToken($token));

        $r = $this->http('POST', '/alta/'.$code, array_diff_key($valid, ['privacy' => 1]));
        $this->check('sin aceptar la privacidad: no se guarda nada', $r->getStatusCode() === 422 && str_contains((string) $r->getContent(), e(__('propietarios.formulario.campo.privacy')))
            && $nothing() && $intake->failed_attempts === 1);
        $r = $this->http('POST', '/alta/'.$code, ['tax_id' => '12345678A'] + $valid);
        $this->check('DNI con letra errónea: lo explica y no se guarda nada', $r->getStatusCode() === 422 && str_contains((string) $r->getContent(), e(__('propietarios.formulario.documento_invalido'))) && $nothing());
        $this->check('tipo de documento que no cuadra (NIE con un DNI): no se guarda', $this->http('POST', '/alta/'.$code, ['tax_id_type' => 'nie'] + $valid)->getStatusCode() === 422 && $nothing());
        $this->check('persona jurídica sin los datos de la sociedad: no se guarda', $this->http('POST', '/alta/'.$code, ['person_type' => 'juridica'] + $valid)->getStatusCode() === 422 && $nothing());
        $r = $this->http('POST', '/alta/'.$code, ['iban' => 'ES0000000000000000000000'] + $valid);
        $this->check('IBAN erróneo: lo explica y no se guarda; el IBAN tecleado no se devuelve en la página', $r->getStatusCode() === 422
            && str_contains((string) $r->getContent(), e(__('propietarios.validation.iban'))) && ! str_contains((string) $r->getContent(), 'ES0000000000000000000000') && $nothing());
        $r = $this->http('POST', '/alta/'.$code, ['rent_mode' => 'negociable', 'rent_min' => 1, 'rent_max' => 2] + $valid);
        $this->check('no puede cambiar la renta que ya puso CLARTO', $r->getStatusCode() === 422 && (float) $property->clartoTerms()->first()->rent_fixed === 780.0);

        // Sending without an active owner contract form: everything saved, nothing sent, the team is told.
        $notices = fn (): int => DB::table('notifications')->where('notifiable_id', $user->getKey())->count();
        $before = $notices();
        $r = $this->http('POST', '/alta/'.$code, $valid);
        $intake->refresh();
        $profile = OwnerProfile::query()->where('party_id', $owner->getKey())->first();
        $terms = PropertyTerms::query()->where('property_id', $property->getKey())->first();
        $this->check('envío correcto: gracias', $r->getStatusCode() === 200 && str_contains((string) $r->getContent(), e(__('propietarios.formulario.gracias'))), mb_substr(strip_tags((string) $r->getContent()), 0, 400));
        $this->check('ficha: nombre y dos apellidos por separado, tipo y número de documento, correo y móvil', $owner->fresh()->name === 'Lucía Ficticia Prueba'
            && $owner->fresh()->email === 'lucia.nueva@example.com' && $profile?->first_name === 'Lucía' && $profile->last_name === 'Ficticia' && $profile->second_last_name === 'Prueba'
            && $profile->tax_id_type === 'nif' && $profile->tax_id === '12345678Z' && $profile->person_type === 'fisica');
        $this->check('domicilio fiscal en formato INE: «Puerto de Sagunto» es Sagunt/Sagunto (46220), provincia por el código y país España', $profile?->fiscal_province === 'Valencia/València'
            && $profile->fiscal_country === 'ES' && $profile->fiscal_city === 'Sagunt/Sagunto' && $profile->fiscal_city_ine === '46220'
            && $profile->addressLine('fiscal') === 'Avenida Ficticia 4, 1.º, 46520 Sagunt/Sagunto, Valencia/València', (string) $profile?->addressLine('fiscal'));
        $this->check('IBAN en blanco: se conserva el que había; el titular se actualiza', $profile?->iban === self::IBAN_1 && $profile->iban_holder === 'Lucía Ficticia Prueba');
        $this->check('notas del propietario: añadidas con fecha, sin borrar las del equipo', str_contains((string) $profile?->notes, 'NOTA INTERNA DEL EQUIPO')
            && str_contains((string) $profile->notes, 'formulario del propietario] Llamadme por las tardes.'));
        $consent = (array) $intake->consent;
        $this->check('consentimiento: fecha, versión y origen «formulario»', $profile?->privacy_consent_at !== null && $profile->privacy_consent_version === OwnerProfile::CONSENT_VERSION
            && $profile->consent_source === 'formulario' && $intake->privacy_accepted_at !== null);
        $this->check('prueba del consentimiento completa (art. 7.1 RGPD): hora de Madrid, versión, enlace, solicitud, a quién y quién, idioma, textos con SHA-256, IP y navegador',
            ($consent['link'] ?? null) === '/alta/'.$code && ($consent['intake_id'] ?? null) === $intake->getKey() && ($consent['version'] ?? null) === OwnerProfile::CONSENT_VERSION
            && ($consent['locale'] ?? null) === 'es' && $intake->locale === 'es' && ($consent['notice'] ?? null) === trans('propietarios.formulario.privacidad_resumen', [], 'es')
            && str_contains((string) ($consent['checkbox'] ?? ''), OwnerIntakes::PRIVACY_URL) && ($consent['sha256'] ?? null) === hash('sha256', $consent['notice']."\n".$consent['checkbox'])
            && ($consent['channel'] ?? null) === 'email' && ($consent['sent_to'] ?? null) === 'l•••@example.com' && ($consent['sent_by'] ?? null) === $user->name
            && str_starts_with((string) ($consent['ip'] ?? ''), '203.0.113.') && ($consent['user_agent'] ?? null) === 'Prueba CLARTO'
            && preg_match('#^\d{2}/\d{2}/\d{4} \d{2}:\d{2}:\d{2} CES?T$#', (string) ($consent['at'] ?? '')) === 1, json_encode($consent, JSON_UNESCAPED_UNICODE));
        $evidence = (string) $profile?->consent_evidence;
        $this->check('«Prueba del consentimiento» legible en la ficha, con la referencia a la solicitud', str_contains($evidence, '/alta/'.$code) && str_contains($evidence, 'n.º '.$intake->getKey())
            && str_contains($evidence, (string) ($consent['sha256'] ?? '-')) && str_contains($evidence, 'castellano') && str_contains($evidence, 'l•••@example.com')
            && str_contains($evidence, 'Prueba CLARTO') && str_contains($evidence, (string) ($consent['at'] ?? '-')), $evidence);
        $this->check('sin desistimiento (no es un contrato a distancia): no se informa ni se pide «empezar ya»', $intake->withdrawal_informed_at === null && $intake->early_start_requested === null
            && ! str_contains($html, 'name="early_start"') && ! str_contains($html, '14'.' días') && ! array_key_exists('early_start', (array) $intake->answers));
        $type = $property->fresh()->property_type;
        $this->check('inmueble: tipo, dirección, catastro y gastos; la renta de CLARTO intacta', ($type instanceof \BackedEnum ? $type->value : $type) === 'house'
            && $property->fresh()->address === 'Calle Ficticia Formulario 9, 3.º A' && $terms?->cadastral_reference === '9872023VH5797S0001WX'
            && $terms->expenses_included === 'Comunidad incluida; suministros a cargo del inquilino.' && $terms->rent_mode === 'fija' && (float) $terms->rent_fixed === 780.0);
        $logged = DB::table('activity_log')->where('log_name', 'propietarios')->where('event', 'owner_form_completed')->where('subject_id', $owner->getKey())->latest('id')->first();
        $fields = (array) (json_decode((string) $logged?->properties, true)['fields'] ?? []);
        $this->check('los cambios quedan en el historial de la ficha (también las notas)', $logged !== null && in_array('perfil.tax_id', $fields, true) && in_array('propietario.email', $fields, true)
            && in_array('perfil.notes', $fields, true) && in_array('inmueble.property_type', $fields, true) && in_array('inmueble.cadastral_reference', $fields, true), json_encode($fields));
        $this->check('sin formulario activo: no se envía nada, queda preparado y se avisa al equipo', $intake->outcome === 'sin_plantilla' && $intake->signature_request_id === null
            && SignatureRequest::query()->where('party_id', $owner->getKey())->doesntExist() && $notices() === $before + 1);
        $reused = $this->http('GET', '/alta/'.$code);
        $this->check('enlace ya usado: 410, lo dice y da el contacto de CLARTO', $reused->getStatusCode() === 410 && str_contains((string) $reused->getContent(), e(__('propietarios.formulario.estado_usado')))
            && str_contains((string) $reused->getContent(), (string) config('clarto.empresa.telefono')) && $this->http('POST', '/alta/'.$code, $valid)->getStatusCode() === 410);

        // A new acceptance (another link, by WhatsApp, the page in English): added below, the earlier one kept as it was.
        [$again, $againUrl] = OwnerIntake::issue($owner, $property, (int) $user->getKey(), 'whatsapp', sentTo: '+34 600 000 101');
        $r = $this->http('POST', (string) parse_url($againUrl, PHP_URL_PATH), ['_token' => $again->formToken(), 'lang' => 'en'] + $valid);
        $evidence2 = (string) $profile->fresh()->consent_evidence;
        $this->check('si vuelve a aceptar, se añade debajo y no se reemplaza', $r->getStatusCode() === 200 && str_starts_with($evidence2, $evidence) && mb_strlen($evidence2) > mb_strlen($evidence) + 100
            && str_contains(mb_substr($evidence2, mb_strlen($evidence)), 'inglés') && str_contains($evidence2, '••• ••• 101'), $evidence2);
        $this->check('formulario en inglés: responde en inglés, guarda el texto inglés que aceptó; la ficha sigue en castellano', str_contains((string) $r->getContent(), e(trans('propietarios.formulario.gracias', [], 'en')))
            && $again->refresh()->locale === 'en' && ($again->consent['notice'] ?? null) === trans('propietarios.formulario.privacidad_resumen', [], 'en')
            && ($again->consent['sha256'] ?? null) !== ($consent['sha256'] ?? null) && str_contains($evidence2, 'aceptó la política'));

        // Expired and blocked links.
        [$old, $oldUrl] = OwnerIntake::issue($owner, $property, (int) $user->getKey());
        $old->forceFill(['expires_at' => now()->subMinute()])->save();
        $r = $this->http('GET', parse_url($oldUrl, PHP_URL_PATH));
        $this->check('enlace caducado: 410 y lo explica', $r->getStatusCode() === 410 && str_contains((string) $r->getContent(), e(__('propietarios.formulario.estado_caducado'))));
        [$blocked, $blockedUrl] = OwnerIntake::issue($owner, $property, (int) $user->getKey());
        $blocked->forceFill(['failed_attempts' => OwnerIntake::MAX_FAILED])->save();
        $this->check('enlace bloqueado tras '.OwnerIntake::MAX_FAILED.' envíos erróneos', $this->http('POST', parse_url($blockedUrl, PHP_URL_PATH), ['_token' => $blocked->formToken()] + $valid)->getStatusCode() === 410);

        // ── «Link de registro» from the owners list: a new owner registers; with an active form, the contract goes out ──
        $physical = $this->template();
        $companyTemplate = $this->companyTemplate(1, false);
        $this->check('cada tipo de propietario toma su plantilla (física / jurídica)', OwnerIntakes::template('fisica')?->getKey() === $physical->getKey()
            && OwnerIntakes::template('juridica')?->getKey() === $companyTemplate->getKey());

        $list = Livewire::test(ListOwners::class);
        $this->check('la lista de propietarios tiene «Link de registro»', str_contains((string) $list->html(), e(__('propietarios.formulario.registro'))));
        $list->call('mountAction', 'registrationLink')->call('callMountedAction');
        $mounted = collect((array) $list->get('mountedActions'))->last();
        $regUrl = (string) ($mounted['arguments']['url'] ?? '');
        $regIntake = OwnerIntake::query()->latest('id')->first();
        $this->check('al generarlo, el panel enseña el enlace corto (para copiar o compartir por WhatsApp)', ($mounted['name'] ?? null) === 'registrationLinkReady'
            && preg_match('#^https://panel\.prueba/alta/[A-HJKMNP-Z2-9]{8}$#', $regUrl) === 1 && $regIntake?->party_id === null
            && (int) $regIntake->team_id === (int) $team->getKey() && (int) $regIntake->sent_by === (int) $user->getKey(), json_encode($mounted));
        $regPath = (string) parse_url($regUrl, PHP_URL_PATH);
        $regHtml = (string) $this->http('GET', $regPath)->getContent();
        $this->check('el link de registro abre el formulario vacío (sin datos de nadie) y pide renta e IBAN', str_contains($regHtml, 'name="first_name" value=""')
            && ! str_contains($regHtml, 'Lucía') && str_contains($regHtml, 'name="rent_mode"') && preg_match('/name="iban"[^>]*required/', $regHtml) === 1);

        $pages = ['es' => $regHtml, 'en' => (string) $this->http('GET', $regPath.'?lang=en')->getContent(), 'tr' => (string) $this->http('GET', $regPath.'?lang=tr')->getContent()];
        $this->check('bajo la referencia catastral: dónde encontrarla y enlace a la consulta del Catastro (pestaña nueva) en ES/EN/TR', collect($pages)->every(fn (string $page, string $l): bool => str_contains($page, 'href="'.OwnerIntakes::CATASTRO_URL.'" target="_blank" rel="noopener noreferrer">'.e(trans('propietarios.formulario.catastro_enlace', [], $l)).'</a>')
            && str_contains($page, e(trans('propietarios.formulario.catastro_pasos', [], $l))) && str_contains($page, e(trans('propietarios.cadastral_reference_help', [], $l)))));
        $this->findReference($regPath, $pages['es']);
        config(['services.google_places.key' => 'clave-ficticia-places']);
        $withKey = $this->http('GET', $regPath);
        config(['services.google_places.key' => null]);
        $this->check('Google Places: solo con GOOGLE_PLACES_KEY (CSP con places.googleapis.com y el script); sin clave, la página como antes',
            str_contains((string) $withKey->headers->get('Content-Security-Policy'), "connect-src 'self' https://ovc.catastro.meh.es https://places.googleapis.com;") && str_contains((string) $withKey->getContent(), 'places:autocomplete')
            // our own list under the field (a <datalist> was invisible), keyboard and screen readers, Google's attribution
            && str_contains((string) $withKey->getContent(), "setAttribute('role', 'listbox')") && str_contains((string) $withKey->getContent(), 'aria-activedescendant')
            && str_contains((string) $withKey->getContent(), "'Google Maps'") && ! str_contains((string) $withKey->getContent(), "setAttribute('list', id)")
            && str_contains((string) $withKey->getContent(), '"clave-ficticia-places"') && ! str_contains($pages['es'], 'places:autocomplete') && ! str_contains($pages['es'], 'googleapis')
            && collect(['property', 'fiscal', 'registered'])->every(fn (string $p): bool => str_contains($pages['es'], 'id="'.$p.'_address"') && str_contains($pages['es'], '"ine":"'.$p.'_city_ine"')),
            (string) $withKey->headers->get('Content-Security-Policy'));
        $list = (array) json_decode((string) $this->http('GET', $regPath.'/municipios?q='.rawurlencode('puerto sagunto').'&cp=46500')->getContent(), true);
        $this->check('autocompletado de municipios (lista oficial del INE): «puerto sagunto» → Sagunt/Sagunto 46220; sin CP no busca; campos con su lista y su código',
            ($list['municipios'][0]['ine'] ?? null) === '46220' && ($list['municipios'][0]['nombre'] ?? null) === 'Sagunt/Sagunto'
            && $this->http('GET', $regPath.'/municipios?q=sagunt')->getStatusCode() === 422 && $this->http('GET', '/alta/NOEXISTE99/municipios?q=sagunt&cp=46500')->getStatusCode() === 404
            && collect(['property', 'fiscal', 'registered'])->every(fn (string $p): bool => str_contains($pages['es'], 'list="'.$p.'-municipios" data-municipio="'.$p.'"')
                && str_contains($pages['es'], '<input type="hidden" name="'.$p.'_city_ine"')), json_encode(array_slice($list['municipios'] ?? [], 0, 3), JSON_UNESCAPED_UNICODE));
        $left = [...$this->untranslated($pages['en'], 'en'), ...$this->untranslated($pages['tr'], 'tr')];
        $this->check('ningún texto de la página queda en castellano (ni sin traducir) en EN ni en TR', $left === [], implode(', ', $left));

        $mario = ['person_type' => 'fisica', 'tax_id_type' => 'nie', 'tax_id' => 'X1234567L', 'first_name' => 'Mario', 'last_name' => 'Ficticio', 'second_last_name' => 'Segundo',
            'phone' => '+34 600 000 103', 'email' => 'mario.ficticio@example.com',
            'fiscal_address' => '1 Rue Fictive', 'fiscal_postal_code' => '75001', 'fiscal_city' => 'París', 'fiscal_province' => 'Île-de-France', 'fiscal_country' => 'FR',
            'property_type' => 'apartment', 'property_address' => 'Calle Ficticia Nueva 1, 2.º', 'property_postal_code' => '46149', 'property_city' => 'gilet',
            'cadastral_reference' => '2749704YJ0624N0001DI', 'rent_mode' => 'negociable', 'rent_min' => 650, 'rent_max' => 750,
            'expenses_included' => 'Ninguno.', 'iban' => 'es79 2100 0813 6101 2345 6789', 'iban_holder' => '', 'notes' => '', 'privacy' => '1', '_token' => $regIntake->formToken()];
        $this->check('DNI que ya está en otra ficha: no da de alta una segunda', $this->http('POST', $regPath, ['tax_id_type' => 'nif', 'tax_id' => '12345678Z'] + $mario)->getStatusCode() === 422
            && $regIntake->refresh()->party_id === null);
        $bad = $this->http('POST', $regPath, ['property_city' => 'Municipio Inexistente Ficticio', 'property_city_ine' => ''] + $mario);
        $this->check('formulario: municipio del inmueble que no está en la lista del INE: lo explica y no se guarda', $bad->getStatusCode() === 422
            && str_contains((string) $bad->getContent(), e(__('clarto.valoraciones.municipio_no_encontrado', ['municipio' => 'Municipio Inexistente Ficticio', 'provincia' => 'Valencia/València'])))
            && $regIntake->refresh()->party_id === null);
        $this->check('formulario: municipio de otra provincia que la de su CP: no se guarda', $this->http('POST', $regPath, ['property_city' => 'Madrid', 'property_city_ine' => '28079'] + $mario)->getStatusCode() === 422
            && $regIntake->refresh()->party_id === null);
        $this->check('renta mínima mayor que la máxima: no se guarda', $this->http('POST', $regPath, ['rent_min' => 900, 'rent_max' => 800] + $mario)->getStatusCode() === 422
            && $regIntake->refresh()->party_id === null);
        $this->check('domicilio en el extranjero sin provincia: la pide', $this->http('POST', $regPath, ['fiscal_province' => ''] + $mario)->getStatusCode() === 422);
        $r = $this->http('POST', $regPath, ['lang' => 'tr'] + array_diff_key($mario, ['privacy' => 1]));
        $this->check('errores de validación en el idioma de la página (TR)', $r->getStatusCode() === 422 && str_contains((string) $r->getContent(), '<html lang="tr">')
            && str_contains((string) $r->getContent(), e(trans('validation.accepted', ['attribute' => '«'.trans('propietarios.formulario.campo.privacy', [], 'tr').'»'], 'tr'))),
            preg_match('#role="alert">(.*?)</div></div>#s', (string) $r->getContent(), $m) ? strip_tags($m[1]) : '');
        // Courtesy translation (EN) of the active form, a Word document with the same keys.
        $disk = Storage::disk(config('firma.disk'));
        $translationPath = 'firma/plantillas/traducciones/prueba-'.Str::uuid().'.docx';
        $disk->put($translationPath, $this->docx('COURTESY TRANSLATION · {{propietario_nombre}} · {{inmueble_tipo}} · {{propietario_pais}}'));
        $physical->forceFill(['translations' => ['en' => $translationPath]])->save();
        $mails = fn () => collect(app('mailer')->getSymfonyTransport()->messages())->map(fn ($m) => $m->getOriginalMessage());
        $mailsBefore = $mails()->count();
        $before = $notices();
        try {
            $r = $this->http('POST', $regPath, ['lang' => 'en'] + $mario);   // the page in English; the contract still in Spanish
        } finally {
            $disk->delete($translationPath);
        }
        $regIntake->refresh();
        $new = Party::query()->find($regIntake->party_id);
        $newProfile = $new ? OwnerProfile::query()->where('party_id', $new->getKey())->first() : null;
        $newProperty = Property::query()->find($regIntake->property_id);
        $this->check('se crea la ficha del propietario nuevo, marcada «Pendiente de revisar»', $r->getStatusCode() === 200 && $new !== null && (int) $new->team_id === (int) $team->getKey()
            && $new->name === 'Mario Ficticio Segundo' && in_array(__('propietarios.formulario.etiqueta_revisar'), (array) $newProfile?->tags, true)
            && $newProfile->tax_id_type === 'nie' && $newProfile->fiscal_country === 'FR' && $newProfile->fiscal_province === 'Île-de-France', $r->getStatusCode().' '.(preg_match('#role="alert">(.*?)</div></div>#s', (string) $r->getContent(), $m) ? strip_tags($m[1]) : mb_substr(strip_tags((string) $r->getContent()), -600)));
        $this->check('IBAN guardado cifrado y titular por defecto el propietario; en la prueba del envío, solo enmascarado', $newProfile?->iban === self::IBAN_2
            && DB::table('clarto_owner_profiles')->where('id', $newProfile->getKey())->value('iban') !== self::IBAN_2 && $newProfile->iban_holder === 'Mario Ficticio Segundo'
            && ! str_contains((string) json_encode($regIntake->answers), '0123456789') && str_contains((string) ($regIntake->answers['iban'] ?? ''), '6789'));
        $this->check('formulario rellenado en inglés: la ficha queda con «Idioma de preferencia» inglés', $newProfile?->preferred_language === 'en', (string) $newProfile?->preferred_language);
        $this->check('inmueble nuevo como borrador, con su encargo y la horquilla 650–750 €', $newProperty !== null && strtolower((string) ($newProperty->status instanceof \BackedEnum ? $newProperty->status->value : $newProperty->status)) === 'draft'
            && OwnerProfile::propertyIds($new)->contains($newProperty->getKey()) && PropertyTerms::query()->where('property_id', $newProperty->getKey())->value('rent_mode') === 'negociable');
        $notice = DB::table('notifications')->where('notifiable_id', $user->getKey())->orderByDesc(DB::raw('rowid'))->first();
        $body = (string) (json_decode((string) $notice?->data, true)['body'] ?? '');
        $this->check('aviso al equipo: ficha nueva por revisar e inmueble por completar', $notices() === $before + 1
            && str_contains($body, __('propietarios.formulario.aviso_registro')) && str_contains($body, __('propietarios.formulario.aviso_borrador')), (string) $notice?->data);
        $translation = $mails()->slice($mailsBefore)->first(fn ($m) => $m->getSubject() === trans('propietarios.formulario.traduccion_asunto', [], 'en'));
        $attachment = $translation ? collect($translation->getAttachments())->first() : null;
        $this->check('formulario en inglés: la traducción de cortesía (EN) se envía por correo en PDF, y el equipo lo sabe', $translation !== null
            && $translation->getTo()[0]->getAddress() === 'mario.ficticio@example.com' && $attachment?->getFilename() === trans('propietarios.formulario.traduccion_archivo', [], 'en')
            && str_starts_with((string) $attachment->getBody(), '%PDF') && str_contains($body, __('propietarios.formulario.traduccion_enviada', ['language' => 'inglés', 'email' => 'mario.ficticio@example.com'])),
            $body);
        $translated = Signing::context($new, $newProperty, null, locale: 'en')['contrato'] ?? [];
        $this->check('en la traducción, los valores de lista van en inglés (tipo de inmueble, país)', ($translated['inmueble_tipo'] ?? null) === 'Apartment'
            && ($translated['propietario_pais'] ?? null) === 'France' && ($translated['propietario_tipo_documento'] ?? null) === 'NIE', json_encode($translated, JSON_UNESCAPED_UNICODE));
        $this->check('link de registro: la prueba del consentimiento dice quién generó el enlace', str_contains((string) $newProfile?->consent_evidence,
            __('propietarios.formulario.evidencia.enlace', ['by' => $user->name])) && $regIntake->locale === 'en');

        $request = SignatureRequest::query()->find($regIntake->signature_request_id);
        $values = (array) $request?->values;
        $this->check('con formulario activo: contrato de persona física enviado a firma (simulada)', $regIntake->outcome === 'firma_enviada' && $request !== null
            && (int) $request->form_template_id === (int) $physical->getKey(), json_encode([$regIntake->outcome, $regIntake->outcome_detail], JSON_UNESCAPED_UNICODE));
        $this->check('claves de la plantilla sin fuente: nombre, apellidos, tipo y número de documento, país por su nombre', ($values['propietario_nombre'] ?? null) === 'Mario'
            && ($values['propietario_apellido1'] ?? null) === 'Ficticio' && ($values['propietario_apellido2'] ?? null) === 'Segundo' && ($values['propietario_tipo_documento'] ?? null) === 'NIE'
            && ($values['propietario_documento'] ?? null) === 'X1234567L' && ($values['propietario_pais'] ?? null) === 'Francia' && ($values['propietario_provincia'] ?? null) === 'Île-de-France',
            json_encode($values, JSON_UNESCAPED_UNICODE));
        $this->check('claves del inmueble y la renta: tipo «Piso», provincia por el CP, catastro, horquilla', ($values['inmueble_tipo'] ?? null) === 'Piso'
            && ($values['inmueble_provincia'] ?? null) === 'Valencia/València' && ($values['referencia_catastral'] ?? null) === '2749704YJ0624N0001DI'
            && ($values['renta_minima'] ?? null) === '650' && ($values['renta_maxima'] ?? null) === '750' && array_key_exists('renta_fija', $values) && $values['renta_fija'] === null
            && filled($values['renta_negociable'] ?? null) && filled($values['clarto_razon_social'] ?? null), json_encode($values, JSON_UNESCAPED_UNICODE));
        $this->check('el IBAN no va al contrato', ! str_contains((string) json_encode($values), '0123456789'));
        $gilet = $regIntake->property()->first()?->city;
        $this->check('municipio que el panel no tenía («gilet»): se crea con su nombre y código INE en su provincia y va al contrato', ($values['inmueble_municipio'] ?? null) === 'Gilet'
            && $gilet?->name === 'Gilet' && $gilet->ine_code === '46134' && Str::slug((string) $gilet->region?->name) === 'valencia' && (int) $regIntake->property()->first()->region_id === (int) $gilet->region_id,
            json_encode([$values['inmueble_municipio'] ?? null, $gilet?->only(['id', 'name', 'region_id'])], JSON_UNESCAPED_UNICODE));
        $this->places();
        $this->platform($team, $user);
        $this->retryFailedContract($regIntake, $team);
        $ownerSigner = $request?->signers()->where('role', 'propietario')->first();
        $this->check('el propietario firma con código por SMS a su móvil', $ownerSigner !== null && $ownerSigner->require_phone_2fa && str_ends_with((string) $ownerSigner->phone, '600000103'),
            json_encode($request?->signers()->get(['role', 'phone', 'require_phone_2fa'])));
        $this->check('el link de registro ya no sirve tras usarlo', $this->http('GET', $regPath)->getStatusCode() === 410);

        $ctx = Signing::context($owner->fresh(), $property->fresh(), null);
        $this->check('anexo de llaves: nombre completo, firmante y su documento', ($ctx['contrato']['propietario_nombre_completo'] ?? null) === 'Lucía Ficticia Prueba'
            && ($ctx['contrato']['propietario_firmante'] ?? null) === 'Lucía Ficticia Prueba' && ($ctx['contrato']['propietario_firmante_documento'] ?? null) === 'NIF 12345678Z'
            && ($ctx['contrato']['propietario_fisica'] ?? null) !== null && array_key_exists('propietario_juridica', $ctx['contrato']) && $ctx['contrato']['propietario_juridica'] === null
            && ! array_key_exists('iban', $ctx['contrato']),
            json_encode($ctx['contrato'] ?? null, JSON_UNESCAPED_UNICODE));

        $this->companies($team, $user, $companyTemplate, $notices);
        $this->rgpdDocument($team, $user);
        $this->contractsAndKeys($team, $user);
        $this->languagePreference($team, $user);
        $this->sale($team, $user);
    }

    /**
     * «Alta de propietario para venta»: the same link and page with operation «venta», from the owner file and as a
     * registration link. The owners, the property (type, Places, INE, Catastro) and their papers: no account, rent,
     * expenses or notes, and no contract on sending. The property is created for sale and the sales manager (Susel,
     * config clarto.responsable_venta) gets a WhatsApp with its link through the company line (a fake WAHA here).
     */
    private function sale(Team $team, User $user): void
    {
        $manager = $this->superAdmin($team);
        config(['clarto.responsable_venta' => $manager->getKey(), 'whatsapp.url' => 'https://waha.prueba']);
        WeeklySettings::forTeam($team->getKey())->fill(['partners' => [['user_id' => $manager->getKey(), 'whatsapp' => '+34 600 000 190']]])->save();
        WhatsAppLine::forTeam($team->getKey())->forceFill(['status' => WhatsAppLine::WORKING])->save();
        $whatsAppOn = ClartoModules::refusal(ClartoModules::WHATSAPP) === null;

        $owner = app(CreateParty::class)->handle($team->getKey(), (int) $user->getKey(), ['type' => 'vendor', 'name' => 'Marta Ficticia', 'email' => 'marta.ficticia@example.com', 'phone' => '+34 600 000 191']);
        $sent = OwnerIntakeAction::send($owner, ['operation' => 'venta', 'channel' => 'email', 'to' => 'marta.ficticia@example.com', 'subject' => __('propietarios.formulario.venta.asunto'),
            'body' => __('propietarios.formulario.venta.mensaje', ['name' => 'Marta']), 'key' => (string) Str::uuid()], (int) $user->getKey());
        $intake = OwnerIntake::query()->where('party_id', $owner->getKey())->latest('id')->first();
        $mail = Communication::query()->where('party_id', $owner->getKey())->latest('id')->first();
        $path = preg_match('#https://panel\.prueba(/alta/[A-Z0-9]+)#', (string) $mail?->body, $m) ? $m[1] : '/alta/X';
        $this->check('venta: enlace de alta de venta enviado (mismo /alta/ y mismo sistema de enlaces)', $sent && $intake?->operation === 'venta' && $intake->isSale()
            && OwnerIntake::resolve(substr($path, 6))['intake']?->is($intake) && str_contains((string) $mail->body, 'la venta de tu inmueble'), (string) $mail?->body);

        $page = (string) $this->http('GET', $path)->getContent();
        $token = preg_match('/name="_token" value="([^"]+)"/', $page, $m) ? $m[1] : '';
        $this->check('venta: la página pide los datos de los propietarios, el inmueble y sus papeles (sin cuenta, renta, gastos ni notas)',
            str_contains($page, e(__('propietarios.formulario.venta.titulo'))) && str_contains($page, 'name="person_type"') && str_contains($page, 'name="tax_id"')
            && str_contains($page, 'id="property_address"') && str_contains($page, 'name="property_city_ine"') && str_contains($page, 'id="buscar-rc"') && ! str_contains($page, 'name="iban"')
            && str_contains($page, e(__('propietarios.formulario.venta.privacidad_resumen'))) && str_contains($page, 'name="property_type"') && str_contains($page, 'id="anadir-titular"') && ! str_contains($page, 'name="rent_mode"')
            && ! str_contains($page, 'name="expenses_included"') && ! str_contains($page, 'name="notes"') && ! str_contains($page, 'name="sale_price"'));
        $this->check('venta: dirección del inmueble con Google Places (desplegable propio) y municipio INE, como en alquiler', collect(['property', 'fiscal'])
            ->every(fn (string $p): bool => str_contains($page, 'id="'.$p.'_address"') && str_contains($page, '"ine":"'.$p.'_city_ine"')));
        $this->check('venta: la página en inglés y turco también es la de venta', str_contains((string) $this->http('GET', $path.'?lang=en')->getContent(), e(trans('propietarios.formulario.venta.titulo', [], 'en')))
            && str_contains((string) $this->http('GET', $path.'?lang=tr')->getContent(), e(trans('propietarios.formulario.venta.titulo', [], 'tr'))));

        $valid = ['person_type' => 'fisica', 'tax_id_type' => 'nif', 'tax_id' => '33333333P', 'first_name' => 'Marta', 'last_name' => 'Ficticia', 'second_last_name' => 'Venta',
            'phone' => '+34 600 000 191', 'email' => 'marta.ficticia@example.com',
            'fiscal_address' => 'Calle Ficticia Venta 1', 'fiscal_postal_code' => '46500', 'fiscal_city' => 'Sagunto', 'fiscal_country' => 'ES',
            'property_type' => 'house', 'property_address' => 'Calle Ficticia Venta 7, 2.º', 'property_postal_code' => '46520', 'property_city' => 'Puerto de Sagunto',
            'cadastral_reference' => '9872023 VH5797S 0001 WX', 'privacy' => '1', '_token' => $token];
        $notices = fn (User $u): int => DB::table('notifications')->where('notifiable_id', $u->getKey())->count();
        $before = $notices($manager);
        $faked = Http::recorded()->count();
        // What the agency sets, if someone sends it anyway, is ignored.
        $r = $this->http('POST', $path, $valid + ['iban' => self::IBAN_2, 'rent_mode' => 'fija', 'rent_fixed' => '999', 'expenses_included' => 'X', 'notes' => 'X']);
        $intake->refresh();
        $property = $intake->property()->first();
        $terms = PropertyTerms::query()->where('property_id', $property?->getKey())->first();
        $deal = $property?->deal_type;
        $profile = OwnerProfile::query()->where('party_id', $owner->getKey())->first();
        $this->check('venta: enviado, gracias con el texto de venta', $r->getStatusCode() === 200 && str_contains((string) $r->getContent(), e(__('propietarios.formulario.venta.gracias_texto'))),
            mb_substr(strip_tags((string) $r->getContent()), 0, 400));
        $this->check('venta: ficha del propietario actualizada (nombre, documento; la cuenta no se guarda) y consentimiento con el texto de venta', $owner->fresh()->name === 'Marta Ficticia Venta'
            && $profile?->tax_id === '33333333P' && $profile->iban === null && ! array_key_exists('iban', (array) $intake->answers) && $profile->privacy_consent_at !== null
            && ($intake->consent['notice'] ?? null) === trans('propietarios.formulario.venta.privacidad_resumen', [], 'es') && ! array_key_exists('rent_mode', (array) $intake->answers));
        $this->check('venta: ficha del inmueble precreada en venta, municipio INE y referencia catastral; sin renta ni gastos', $property !== null
            && ($deal instanceof \BackedEnum ? $deal->value : $deal) === 'sale' && $property->address === 'Calle Ficticia Venta 7, 2.º' && $property->city?->ine_code === '46220'
            && $terms?->cadastral_reference === '9872023VH5797S0001WX' && $terms->rent_mode === null && $terms->rent_fixed === null && $terms->expenses_included === null
            && $terms->sale_price === null && $terms->sale_commission_pct === null, json_encode([$deal, $property?->address, $property?->city?->ine_code, $terms?->toArray()], JSON_UNESCAPED_UNICODE));
        $this->check('venta: no se envía contrato; queda pendiente de la agencia', $intake->outcome === 'pendiente_agencia' && $intake->signature_request_id === null
            && SignatureRequest::query()->where('party_id', $owner->getKey())->doesntExist(), (string) $intake->outcome.' '.$intake->outcome_detail);
        $url = Collaborations::propertyUrl($property);
        $wa = Communication::query()->where('channel', 'whatsapp')->where('phone', '+34600000190')->latest('id')->first();
        $waha = Http::recorded()->slice($faked)->first(fn (array $p): bool => parse_url($p[0]->url(), PHP_URL_HOST) === 'waha.prueba' && str_ends_with($p[0]->url(), '/api/sendText'));
        $this->check('venta: WhatsApp a Susel (responsable de ventas) por la línea de la empresa, con el inmueble y el enlace a su ficha', $whatsAppOn
            && $wa?->status === 'enviado' && str_contains((string) $wa->body, $url) && str_contains((string) $wa->body, 'Marta Ficticia Venta') && str_contains((string) $wa->body, $property->reference())
            && ($waha[0]['chatId'] ?? null) === '34600000190@c.us' && $intake->outcome_detail === null, json_encode([$whatsAppOn, $wa?->only(['status', 'error', 'body']), $intake->outcome_detail], JSON_UNESCAPED_UNICODE));
        $this->check('venta: aviso también en el panel a Susel, con «Abrir el inmueble»', $notices($manager) === $before + 1
            && str_contains((string) DB::table('notifications')->where('notifiable_id', $manager->getKey())->latest('created_at')->value('data'), __('propietarios.formulario.venta.abrir_inmueble')));

        // «Link de registro» for a sale, from the owners list; Susel without a WhatsApp number: the panel notice says so.
        WeeklySettings::forTeam($team->getKey())->fill(['partners' => []])->save();
        $list = Livewire::test(ListOwners::class)->call('mountAction', 'registrationLink')->set('mountedActions.0.data.operation', 'venta')->call('callMountedAction');
        $mounted = collect((array) $list->get('mountedActions'))->last();
        $regPath = (string) parse_url((string) ($mounted['arguments']['url'] ?? ''), PHP_URL_PATH);
        $reg = OwnerIntake::query()->latest('id')->first();
        $this->check('venta: «Link de registro» de venta (sin propietario aún) y mensaje de WhatsApp de venta', $reg?->operation === 'venta' && $reg->party_id === null
            && ($mounted['arguments']['operation'] ?? null) === 'venta' && str_starts_with($regPath, '/alta/'), json_encode($mounted));
        $regPage = (string) $this->http('GET', $regPath)->getContent();
        $regToken = preg_match('/name="_token" value="([^"]+)"/', $regPage, $m) ? $m[1] : '';
        $r = $this->http('POST', $regPath, ['tax_id' => '44444444A', 'first_name' => 'Nuria', 'email' => 'nuria.ficticia@example.com', 'phone' => '+34 600 000 192', '_token' => $regToken] + $valid);
        $reg->refresh();
        $newOwner = $reg->party()->first();
        $this->check('venta: con el link de registro se crea el propietario (pendiente de revisar) y el inmueble en venta', $r->getStatusCode() === 200 && $newOwner?->name === 'Nuria Ficticia Venta'
            && in_array(__('propietarios.formulario.etiqueta_revisar'), (array) OwnerProfile::query()->where('party_id', $newOwner->getKey())->first()?->tags, true)
            && ($reg->property()->first()?->deal_type?->value ?? null) === 'sale' && $reg->outcome === 'pendiente_agencia', (string) $reg->outcome);
        $this->check('venta: sin número de Susel no hay WhatsApp y el aviso del panel lo dice', $reg->outcome_detail === __('propietarios.responsable.sin_whatsapp', ['name' => $manager->name])
            && Communication::query()->where('channel', 'whatsapp')->where('phone', '+34600000190')->count() === 1, (string) $reg->outcome_detail);

        $this->responsible($team, $user, $manager, $valid);
    }

    /**
     * «Persona responsable»: chosen in the owner file among the team's staff; the client's notices (sale sign-up, signed
     * mandate) go to them, else to the head of the department (Susel); the owners and properties lists show and filter
     * it, the property inheriting its owner's when it has no agent. A signed mandate tells them once, however many
     * times the webhook comes.
     *
     * @param  array<string, mixed>  $valid  a valid sale sign-up
     */
    private function responsible(Team $team, User $user, User $susel, array $valid): void
    {
        $jorge = $this->superAdmin($team);
        $jorge->forceFill(['name' => 'Jorge Ficticio Responsable'])->save();
        WeeklySettings::forTeam($team->getKey())->fill(['partners' => [
            ['user_id' => $susel->getKey(), 'whatsapp' => '+34 600 000 190'], ['user_id' => $jorge->getKey(), 'whatsapp' => '+34 600 000 193']]])->save();
        $options = Responsible::options($team->getKey());
        $this->check('responsable: el desplegable sale del equipo (no fijo en el código)', isset($options[$jorge->getKey()], $options[$susel->getKey()])
            && collect($options)->keys()->every(fn ($id): bool => DB::table('team_user')->where('team_id', $team->getKey())->where('user_id', $id)->exists() || (int) $team->user_id === (int) $id));

        $pablo = app(CreateParty::class)->handle($team->getKey(), (int) $user->getKey(), ['type' => 'vendor', 'name' => 'Pablo Ficticio', 'email' => 'pablo.ficticio@example.com', 'phone' => '+34 600 000 194']);
        OwnerProfile::for($pablo)->forceFill(['responsible_user_id' => $jorge->getKey()])->save();
        $html = (string) Livewire::test(ViewOwner::class, ['record' => $pablo->getKey()])->html();
        $this->check('responsable: en la pestaña principal de la ficha, con «Asignar responsable»', str_contains($html, e(__('propietarios.responsable.campo')))
            && str_contains($html, 'Jorge Ficticio Responsable') && str_contains($html, e(__('propietarios.responsable.asignar'))));

        // The sale sign-up of a client with a responsible other than Susel: the WhatsApp goes to them.
        [$intake, $url] = OwnerIntake::issue($pablo, null, (int) $user->getKey(), 'email', sentTo: 'pablo.ficticio@example.com', operation: 'venta');
        $path = (string) parse_url($url, PHP_URL_PATH);
        $r = $this->http('POST', $path, ['_token' => $intake->formToken(), 'tax_id' => '55555555K', 'first_name' => 'Pablo', 'email' => 'pablo.ficticio@example.com', 'phone' => '+34 600 000 194'] + $valid);
        $toJorge = Communication::query()->where('channel', 'whatsapp')->where('phone', '+34600000193')->latest('id')->first();
        $property = $intake->refresh()->property()->first();
        $this->check('responsable: el alta de venta de su cliente le llega a él, no a Susel', $r->getStatusCode() === 200 && $toJorge?->status === 'enviado'
            && str_contains((string) $toJorge->body, 'Pablo Ficticia Venta') && Communication::query()->where('phone', '+34600000190')->where('id', '>', $toJorge->getKey() - 1)->doesntExist()
            && $intake->outcome_detail === null, (string) $intake->outcome_detail);

        // Properties: their own agent, else the owner's responsible, else Susel; the lists show and filter it.
        $orphan = OwnerPropertyAction::create(app(CreateParty::class)->handle($team->getKey(), (int) $user->getKey(), ['type' => 'vendor', 'name' => 'Rosa Ficticia']),
            ['address' => 'Calle Ficticia Responsable 2', 'postal_code' => '46500', 'deal_type' => 'sale'], (int) $user->getKey());
        $agented = OwnerPropertyAction::create($pablo, ['address' => 'Calle Ficticia Responsable 3', 'postal_code' => '46500', 'deal_type' => 'rent'], (int) $user->getKey());
        $agented->forceFill(['agent_id' => $susel->getKey()])->save();
        $this->check('responsable: el inmueble hereda el del cliente; su propio agente manda; sin nadie, Susel', Responsible::forProperty($property)?->is($jorge)
            && Responsible::forProperty($agented)?->is($susel) && Responsible::forProperty($orphan)?->is($susel));
        $byJorge = Property::query()->whereRaw(Responsible::propertySql($team->getKey()).' = ?', [$jorge->getKey()])->pluck('id');
        $bySusel = Property::query()->whereRaw(Responsible::propertySql($team->getKey()).' = ?', [$susel->getKey()])->pluck('id');
        $this->check('responsable: filtro de inmuebles por responsable efectivo (para estadísticas)', $byJorge->contains($property->getKey()) && ! $byJorge->contains($agented->getKey())
            && $bySusel->contains($agented->getKey()) && $bySusel->contains($orphan->getKey()) && ! $bySusel->contains($property->getKey()));
        $list = Livewire::test(ListOwners::class)->set('tableFilters.responsible.value', (string) $jorge->getKey());
        $this->check('responsable: columna y filtro en la lista de propietarios', str_contains((string) $list->html(), 'Pablo Ficticia Venta') && ! str_contains((string) $list->html(), 'Rosa Ficticia')
            && str_contains((string) $list->html(), e(__('propietarios.responsable.columna'))));

        // A signed mandate (the webhook's path: Signing::reconcile), with a responsible, without one, and the webhook again.
        $signed = function (Party $party, ?Property $prop, string $key) use ($team, $user): SignatureRequest {
            $request = SignatureRequest::query()->forceCreate(['team_id' => $team->getKey(), 'template_key' => $key, 'title' => 'PRUEBA · '.$key, 'party_id' => $party->getKey(),
                'property_id' => $prop?->getKey(), 'driver' => 'simulado', 'provider_submission_id' => 'sim-resp-'.Str::random(8), 'status' => 'completada', 'created_by' => $user->getKey()]);
            Signing::make()->reconcile($request);

            return $request;
        };
        $sale = $signed($pablo, $property, OwnerIntakes::SALE_TEMPLATE_KEY);
        $wa = fn (SignatureRequest $r) => Communication::query()->where('idempotency_key', 'encargo-firmado:'.$r->getKey().':whatsapp')->get();
        $first = $wa($sale)->first();
        $this->check('encargo firmado (venta) con responsable: WhatsApp a él con cliente, tipo, inmueble y enlace a la ficha', $wa($sale)->count() === 1 && $first?->phone === '+34600000193'
            && $first->status === 'enviado' && str_contains((string) $first->body, 'Pablo Ficticia Venta') && str_contains((string) $first->body, 'encargo de venta')
            && str_contains((string) $first->body, $property->reference()) && str_contains((string) $first->body, '/propietarios/'.$pablo->getKey()), (string) $first?->body);
        Signing::make()->reconcile($sale->refresh());
        Signing::make()->reconcile($sale->refresh());
        $this->check('encargo firmado: el webhook repetido no vuelve a avisar', $wa($sale)->count() === 1 && Communication::query()->where('phone', '+34600000193')
            ->where('body', 'like', '%encargo de venta%')->count() === 1);
        $company = $signed($pablo, $property, OwnerIntakes::SALE_TEMPLATE_KEY.'-juridica');   // #16: by key prefix, not by template id
        $this->check('encargo firmado (venta, persona jurídica «encargo-venta-juridica»): también avisa al responsable', $wa($company)->count() === 1
            && $wa($company)->first()?->phone === '+34600000193' && str_contains((string) $wa($company)->first()?->body, 'encargo de venta'));
        $rosa = Party::query()->where('name', 'Rosa Ficticia')->where('team_id', $team->getKey())->latest('id')->first();
        $rent = $signed($rosa, $orphan, OwnerIntakes::TEMPLATE_KEY.'-juridica-v3');
        $this->check('encargo firmado (alquiler) sin responsable: a Susel', $wa($rent)->first()?->phone === '+34600000190'
            && str_contains((string) $wa($rent)->first()?->body, 'encargo de alquiler') && str_contains((string) $wa($rent)->first()?->body, 'Rosa Ficticia'));
        $other = $signed($rosa, $orphan, 'consentimiento-rgpd-propietario');
        $this->check('otros documentos (consentimiento, llaves) no son encargos: sin aviso', $wa($other)->isEmpty());
    }

    /**
     * Company owners: the same page with «Persona jurídica»; the representative signs (with a power of attorney here),
     * joint directors need a second owner signer in the form, otherwise nothing is sent and the team is told.
     */
    private function companies(Team $team, User $user, FormTemplate $companyTemplate, \Closure $notices): void
    {
        $base = ['person_type' => 'juridica', 'tax_id_type' => 'cif', 'tax_id' => 'b-12345674', 'legal_name' => 'Ficticia Inversiones SL', 'legal_form' => 'sl',
            'incorporation_date' => '2015-03-02', 'phone' => '+34 960 000 001', 'email' => 'Administracion@ficticia-inversiones.example',
            'fiscal_address' => 'Calle Ficticia Empresa 1', 'fiscal_postal_code' => '46001', 'fiscal_city' => 'Valencia', 'fiscal_country' => 'ES',
            'registered_address' => 'Avenida Ficticia Social 2', 'registered_postal_code' => '46002', 'registered_city' => 'Valencia', 'registered_country' => 'ES',
            'registry_name' => 'Registro Mercantil de Valencia', 'registry_volume' => '10000', 'registry_folio' => '100', 'registry_sheet' => 'V-100000', 'registry_entry' => '1',
            'board_type' => 'unico',
            'representative_first_name' => 'Ana', 'representative_last_name' => 'Ficticia', 'representative_second_last_name' => 'Apoderada',
            'representative_tax_id_type' => 'nif', 'representative_tax_id' => '11111111H', 'representative_position' => 'apoderada', 'representative_capacity' => 'apoderado',
            'representative_appointed_at' => '2024-05-10', 'representative_notary' => 'Notario Ficticio Pérez', 'representative_power_protocol' => '1234',
            'representative_email' => 'ana.ficticia@example.com', 'representative_phone' => '+34 600 000 201',
            'property_type' => 'commercial', 'property_address' => 'Calle Ficticia Local 3', 'property_postal_code' => '46500', 'property_city' => 'Sagunto',
            'cadastral_reference' => '9872023VH5797S0001WX', 'rent_mode' => 'fija', 'rent_fixed' => 1250.5, 'expenses_included' => 'Ninguno.',
            'iban' => 'ES9121000418450200051332', 'privacy' => '1'];
        [$intake, $url] = OwnerIntake::issue(null, null, (int) $user->getKey(), 'enlace', $team->getKey());
        $path = (string) parse_url($url, PHP_URL_PATH);
        $html = (string) $this->http('GET', $path)->getContent();
        $this->check('la página tiene «Persona jurídica» activa con los bloques de empresa', str_contains($html, 'value="juridica"') && ! str_contains($html, 'value="juridica" disabled')
            && str_contains($html, 'name="legal_name"') && str_contains($html, 'name="representative_notary"') && str_contains($html, 'data-mancomunados'));
        $post = fn (array $data): Response => $this->http('POST', $path, ['_token' => $intake->formToken()] + $data);
        $this->check('empresa con un DNI en vez de CIF: no se guarda', $post(['tax_id' => '12345678Z'] + $base)->getStatusCode() === 422 && $intake->refresh()->party_id === null);
        $r = $post(array_diff_key($base, ['representative_notary' => 1]));
        $this->check('apoderado sin notario del poder: lo pide', $r->getStatusCode() === 422 && str_contains((string) $r->getContent(), e(__('propietarios.fields.rep_notary'))));
        $this->check('representante sin móvil (para el código de firma): lo pide', $post(array_diff_key($base, ['representative_phone' => 1]))->getStatusCode() === 422);
        $r = $post(['lang' => 'tr'] + $base);
        $intake->refresh();
        $profile = OwnerProfile::query()->where('party_id', $intake->party_id)->first();
        $this->check('empresa dada de alta: razón social, forma, CIF, domicilio social, registro y representante por partes', $r->getStatusCode() === 200
            && $profile?->person_type === 'juridica' && $profile->legal_name === 'Ficticia Inversiones SL' && $profile->legal_form === 'sl' && $profile->tax_id === 'B12345674'
            && $profile->tax_id_type === 'cif' && $profile->registered_same_as_fiscal === false && $profile->registered_province === 'Valencia/València'
            && $profile->registry_sheet === 'V-100000' && $profile->representative_name === 'Ana Ficticia Apoderada' && $profile->representative_tax_id === '11111111H'
            && $profile->representative_capacity === 'apoderado' && $profile->representative_appointed_at?->format('Y-m-d') === '2024-05-10'
            && Party::query()->find($intake->party_id)?->name === 'Ficticia Inversiones SL', mb_substr(strip_tags((string) $r->getContent()), -500));
        $request = SignatureRequest::query()->find($intake->signature_request_id);
        $values = (array) $request?->values;
        $this->check('contrato de persona jurídica enviado a firma (simulada)', $intake->outcome === 'firma_enviada' && (int) $request?->form_template_id === (int) $companyTemplate->getKey(),
            json_encode([$intake->outcome, $intake->outcome_detail], JSON_UNESCAPED_UNICODE));
        $this->check('claves de empresa: forma en minúsculas, domicilio social y datos registrales', ($values['propietario_forma_juridica'] ?? null) === 'sociedad limitada'
            && ($values['propietario_documento'] ?? null) === 'B12345674' && ($values['propietario_domicilio_social'] ?? null) === 'Avenida Ficticia Social 2, 46002 València, Valencia/València'
            && ($values['propietario_datos_registrales'] ?? null) === 'Registro Mercantil de Valencia, tomo 10000, folio 100, hoja V-100000, inscripción 1.ª', json_encode($values, JSON_UNESCAPED_UNICODE));
        $this->check('claves del representante: nombre, documento, cargo y escritura de poder', ($values['representante_nombre_completo'] ?? null) === 'Ana Ficticia Apoderada'
            && ($values['representante_tipo_documento'] ?? null) === 'NIF' && ($values['representante_documento'] ?? null) === '11111111H' && ($values['representante_cargo'] ?? null) === 'apoderada'
            && ($values['representante_titulo'] ?? null) === 'escritura de poder otorgada el 10/05/2024 ante el notario Notario Ficticio Pérez, con el número 1234 de su protocolo'
            && ($values['renta_mensual'] ?? null) === '1.250,50' && array_key_exists('representante2_nombre_completo', $values) && $values['representante2_nombre_completo'] === null,
            json_encode($values, JSON_UNESCAPED_UNICODE));
        $notice = DB::table('notifications')->where('notifiable_id', $user->getKey())->orderByDesc(DB::raw('rowid'))->first();
        $this->check('formulario en turco sin traducción TR en el formulario: el contrato sale igual y se avisa al equipo', str_contains((string) (json_decode((string) $notice?->data, true)['body'] ?? ''),
            __('propietarios.formulario.traduccion_falta', ['language' => 'turco'])), (string) $notice?->data);
        $translated = Signing::context(Party::query()->find($intake->party_id), null, null, locale: 'tr')['contrato'] ?? [];
        $this->check('traducción TR: forma jurídica y título del representante en turco', ($translated['propietario_forma_juridica'] ?? null) === trans('propietarios.legal_forms_contract.sl', [], 'tr')
            && str_contains((string) ($translated['representante_titulo'] ?? ''), 'vekâletname') && str_contains((string) ($translated['representante_titulo'] ?? ''), '10/05/2024'),
            json_encode($translated, JSON_UNESCAPED_UNICODE));
        $signer = $request?->signers()->where('role', 'propietario')->first();
        $this->check('firma la representante con su correo y su móvil (código por SMS)', $signer?->name === 'Ana Ficticia Apoderada' && $signer->email === 'ana.ficticia@example.com'
            && $signer->require_phone_2fa && str_ends_with((string) $signer->phone, '600000201'), json_encode($request?->signers()->get(['role', 'name', 'email', 'phone'])));

        // Joint directors: without a second owner signer in the form nothing is sent; with it, both sign.
        $joint = ['board_type' => 'mancomunados', 'representative_capacity' => 'administrador', 'representative_position' => 'administradora mancomunada',
            'representative2_first_name' => 'Bruno', 'representative2_last_name' => 'Ficticio', 'representative2_tax_id_type' => 'nif', 'representative2_tax_id' => '22222222J',
            'representative2_position' => 'administrador mancomunado', 'representative2_capacity' => 'administrador',
            'representative2_email' => 'bruno.ficticio@example.com', 'representative2_phone' => '+34 600 000 202', 'registered_same_as_fiscal' => '1'];
        [$intake2, $url2] = OwnerIntake::issue(null, null, (int) $user->getKey(), 'enlace', $team->getKey());
        $path2 = (string) parse_url($url2, PHP_URL_PATH);
        $before = $notices();
        $this->check('mancomunados sin segundo representante: lo pide', $this->http('POST', $path2, ['_token' => $intake2->formToken(), 'tax_id' => 'B87654323', 'legal_name' => 'Ficticia Dos SL']
            + array_diff_key($joint, ['representative2_tax_id' => 1]) + $base)->getStatusCode() === 422);
        $r = $this->http('POST', $path2, ['_token' => $intake2->formToken(), 'tax_id' => 'B87654323', 'legal_name' => 'Ficticia Dos SL'] + $joint + $base);
        $intake2->refresh();
        $notice = DB::table('notifications')->where('notifiable_id', $user->getKey())->orderByDesc(DB::raw('rowid'))->first();
        $profile2 = OwnerProfile::query()->where('party_id', $intake2->party_id)->first();
        $this->check('mancomunados y el formulario sin segundo firmante: no se envía nada y se avisa', $r->getStatusCode() === 200 && $intake2->outcome === 'sin_plantilla'
            && $intake2->outcome_detail === 'mancomunados' && $intake2->signature_request_id === null && $notices() === $before + 1
            && str_contains((string) (json_decode((string) $notice?->data, true)['body'] ?? ''), __('propietarios.formulario.aviso_mancomunados'))
            && $profile2?->representative2_name === 'Bruno Ficticio' && $profile2->registered_same_as_fiscal === true && $profile2->registered_address === null);

        $jointTemplate = $this->companyTemplate(2, true);
        [$intake3, $url3] = OwnerIntake::issue(null, null, (int) $user->getKey(), 'enlace', $team->getKey());
        $this->http('POST', (string) parse_url($url3, PHP_URL_PATH), ['_token' => $intake3->formToken(), 'tax_id' => 'B11111119', 'legal_name' => 'Ficticia Tres SL'] + $joint + $base);
        $intake3->refresh();
        $request3 = SignatureRequest::query()->find($intake3->signature_request_id);
        $signers = $request3?->signers()->get()->keyBy('role');
        $values3 = (array) $request3?->values;
        $this->check('mancomunados con segundo firmante: firman los dos, cada uno con su móvil', $intake3->outcome === 'firma_enviada' && (int) $request3?->form_template_id === (int) $jointTemplate->getKey()
            && $signers?->get('propietario')?->name === 'Ana Ficticia Apoderada' && $signers->get('propietario_2')?->name === 'Bruno Ficticio'
            && $signers->get('propietario_2')->require_phone_2fa && str_ends_with((string) $signers->get('propietario_2')->phone, '600000202'),
            json_encode([$intake3->outcome, $intake3->outcome_detail, $request3?->signers()->get(['role', 'name', 'phone'])], JSON_UNESCAPED_UNICODE));
        $this->check('claves: nombramiento inscrito y segundo representante', ($values3['representante_titulo'] ?? null) === 'nombramiento inscrito en el Registro Mercantil'
            && ($values3['representante2_nombre_completo'] ?? null) === 'Bruno Ficticio' && ($values3['representante2_documento'] ?? null) === '22222222J'
            && ($values3['representante2_cargo'] ?? null) === 'administrador mancomunado' && ($values3['propietario_domicilio_social'] ?? null) === 'Calle Ficticia Empresa 1, 46001 València, Valencia/València',
            json_encode($values3, JSON_UNESCAPED_UNICODE));

        // The owner file in the panel and its documents.
        $html = (string) Livewire::test(EditOwner::class, ['record' => $intake3->party_id])->html();
        $this->check('ficha del panel de una empresa: domicilio social, registro, representante y segundo representante', str_contains($html, e(__('propietarios.sections.registry')))
            && str_contains($html, e(__('propietarios.sections.registered_address'))) && str_contains($html, e(__('propietarios.sections.representative2')))
            && str_contains($html, e(__('propietarios.fields.rep_notary'))) === false);
        $this->check('pestaña Documentos: tarjeta CIF, escritura, nombramiento o poderes y DNI del representante', count(array_intersect(['tarjeta_cif', 'escritura_constitucion', 'nombramiento_poderes', 'dni_representante'],
            array_keys(RecordDocument::categories('party')))) === 4);
        $missing = $profile2->missingFields();
        $this->check('datos que faltan de una empresa: incluye el órgano y los representantes', ! in_array('board_type', $missing, true) && ! in_array('representative2_name', $missing, true)
            && in_array('representative2_name', (new OwnerProfile(['person_type' => 'juridica', 'board_type' => 'mancomunados']))->missingFields(new Party()), true), json_encode($missing));
    }

    /**
     * «Consentimientos (RGPD)» of the owner file: generate (data from the file), print, send for signature (simulated);
     * signed electronically or on paper, the consent goes into the file and its evidence is added, never replaced.
     */
    private function rgpdDocument(Team $team, User $user): void
    {
        FormTemplate::query()->where('key', 'like', RgpdConsentDocument::TEMPLATE_KEY.'%')->update(['status' => 'retirado']);   // the real one, out of the way
        $owner = app(CreateParty::class)->handle($team->getKey(), (int) $user->getKey(), ['type' => 'vendor', 'name' => 'Rocío Ficticia Prueba',
            'email' => 'rocio.ficticia@example.com', 'phone' => '+34 600 000 107']);
        OwnerProfile::for($owner)->forceFill(['person_type' => 'fisica', 'first_name' => 'Rocío', 'last_name' => 'Ficticia', 'second_last_name' => 'Prueba',
            'tax_id_type' => 'nif', 'tax_id' => '87654321X', 'consent_evidence' => 'PRUEBA ANTERIOR: consentimiento por teléfono.'])->save();
        Filament::setTenant($team, isQuiet: true);
        $html = (string) Livewire::test(ViewOwner::class, ['record' => $owner->getKey()])->html();
        $this->check('ficha: «Generar documento de consentimiento» y «Subir el firmado en papel» en Consentimientos (RGPD)', str_contains($html, e(__('propietarios.rgpd.generar')))
            && str_contains($html, e(__('propietarios.rgpd.subir'))));
        $this->check('sin plantilla activa (la real sigue en borrador): no se genera nada', RgpdConsentDocument::template() === null && $this->fails(fn () => RgpdConsentDocument::pdf($owner)));

        $template = new FormTemplate();
        $template->forceFill(['key' => RgpdConsentDocument::TEMPLATE_KEY.'-prueba', 'version' => 1, 'name' => 'PRUEBA · Consentimiento RGPD ficticio', 'status' => 'activo',
            'signature_level' => 'simple', 'source' => 'panel', 'fictitious' => true,
            'body' => "DOCUMENTO FICTICIO\n{{propietario_firmante}} ({{propietario_firmante_documento}}) acepta la política (versión {{politica_version}}) de {{clarto_razon_social}}."
                ."\n{{Comunicaciones comerciales;type=radio;options=Sí,No;role=PROPIETARIO}}\n{{Firma PROPIETARIO;type=signature;role=PROPIETARIO}} {{Firma CLARTO;type=signature;role=CLARTO}}",
            'roles' => [['key' => 'propietario', 'label' => 'Propietario', 'docuseal_role' => 'PROPIETARIO', 'from' => 'owner'],
                ['key' => 'clarto', 'label' => 'CLARTO', 'docuseal_role' => 'CLARTO', 'from' => 'staff']],
            'fields' => collect(['propietario_firmante' => true, 'propietario_firmante_documento' => true, 'politica_version' => true, 'clarto_razon_social' => true])
                ->map(fn (bool $req, string $k): array => ['key' => $k, 'label' => $k, 'source' => '', 'required' => $req, 'role' => 'propietario'])->values()->all(),
        ])->save();
        $filled = RgpdConsentDocument::fill($template, $owner);
        $this->check('generar: rellenado con la ficha y la versión de la política vigente, sin huecos', ($filled['values']['propietario_firmante'] ?? null) === 'Rocío Ficticia Prueba'
            && ($filled['values']['propietario_firmante_documento'] ?? null) === 'NIF 87654321X' && ($filled['values']['politica_version'] ?? null) === OwnerProfile::CONSENT_VERSION
            && $filled['missing'] === [], json_encode($filled['values'], JSON_UNESCAPED_UNICODE));
        $this->check('imprimir: PDF listo para firmar en papel', str_starts_with(RgpdConsentDocument::pdf($owner), '%PDF'));

        [$request, $sent] = RgpdConsentDocument::send($owner, 'whatsapp', (int) $user->getKey());
        $signer = $request->signers()->where('role', 'propietario')->first();
        $this->check('enviar: a firma (simulada) con su ficha, código por SMS al móvil; sin enlace simulado no se manda mensaje', $request->status === 'enviada'
            && (int) $request->party_id === (int) $owner->getKey() && $request->template_key === $template->key && ($request->values['politica_version'] ?? null) === OwnerProfile::CONSENT_VERSION
            && $signer?->require_phone_2fa === true && $sent === false);

        // Signed by everyone: the provider's state goes through Signing::reconcile (the webhook's path).
        $request->forceFill(['status' => 'completada', 'completed_at' => null])->save();
        Signing::make()->reconcile($request);
        $profile = OwnerProfile::query()->where('party_id', $owner->getKey())->first();
        $evidence = (string) $profile?->consent_evidence;
        $this->check('firmado: consentimiento en la ficha (fecha de la firma, versión, origen «firma electrónica»), prueba añadida debajo', $profile?->privacy_consent_at !== null
            && $profile->privacy_consent_at->equalTo($request->refresh()->completed_at) && $profile->privacy_consent_version === OwnerProfile::CONSENT_VERSION && $profile->consent_source === 'firma'
            && str_starts_with($evidence, 'PRUEBA ANTERIOR') && str_contains($evidence, 'n.º '.$request->getKey()) && str_contains($evidence, (string) $request->document_sha256)
            && str_contains($evidence, __('propietarios.rgpd.comerciales_sin_marcar')) && $profile->marketing_consent_at === null, $evidence);
        RgpdConsentDocument::signed($request, ['submitters' => [['external_id' => $signer->external_id, 'values' => [RgpdConsentDocument::MARKETING_FIELD => 'Sí']]]]);
        $profile->refresh();
        $this->check('marcó «Sí» a comunicaciones comerciales: queda el consentimiento comercial con fecha, versión y canal', $profile->marketing_consent_at !== null
            && $profile->marketing_consent_version === OwnerProfile::CONSENT_VERSION && $profile->marketing_consent_channel === 'any'
            && str_contains((string) $profile->consent_evidence, __('propietarios.rgpd.comerciales_si')) && str_starts_with((string) $profile->consent_evidence, $evidence));

        // Paper: the signed scan is uploaded.
        $disk = Storage::disk(RecordDocument::DISK);
        $scan = 'documentos/'.$team->getKey().'/prueba-'.Str::uuid().'.pdf';
        $bad = 'documentos/'.$team->getKey().'/prueba-'.Str::uuid().'.pdf';
        $disk->put($scan, RgpdConsentDocument::pdf($owner));
        $disk->put($bad, 'esto no es un PDF');
        try {
            $this->check('escaneado que no es PDF ni foto: rechazado y borrado', $this->fails(fn () => RgpdConsentDocument::paper($owner, $bad, 'x.pdf', 'si', now(), (int) $user->getKey()))
                && ! $disk->exists($bad));
            $before = (string) $profile->consent_evidence;
            $doc = RgpdConsentDocument::paper($owner, $scan, 'consentimiento-firmado.pdf', 'no', Carbon::parse('2026-12-01 12:00', 'Europe/Madrid'), (int) $user->getKey());
            $profile->refresh();
            $this->check('firmado en papel: en Documentos («Consentimiento RGPD firmado»), origen «papel», y su «No» retira el consentimiento comercial', $doc->category === 'consentimiento_rgpd'
                && (int) $doc->party_id === (int) $owner->getKey() && $doc->sha256 === hash('sha256', (string) $disk->get($scan)) && $profile->consent_source === 'papel'
                && $profile->privacy_consent_at?->format('Y-m-d') === '2026-12-01' && $profile->marketing_consent_at === null && $profile->marketing_consent_channel === null
                && str_starts_with((string) $profile->consent_evidence, $before) && str_contains((string) $profile->consent_evidence, 'documento n.º '.$doc->getKey())
                && str_contains((string) $profile->consent_evidence, $doc->sha256) && str_contains((string) $profile->consent_evidence, __('propietarios.rgpd.comerciales_no')), (string) $profile->consent_evidence);
            $this->check('el historial de la ficha recoge las tres firmas', DB::table('activity_log')->where('log_name', 'propietarios')->where('event', 'rgpd_consent')
                ->where('subject_id', $owner->getKey())->count() === 3, (string) DB::table('activity_log')->where('event', 'rgpd_consent')->get(['subject_id', 'log_name', 'properties'])->toJson());
            $evidence = (string) $profile->consent_evidence;
            RgpdConsentDocument::signed($request->replicate()->forceFill(['template_key' => OwnerIntakes::TEMPLATE_KEY.'-prueba']), []);
            $this->check('otro documento firmado (no el de consentimiento) no toca la ficha', $profile->refresh()->consent_evidence === $evidence);
        } finally {
            $disk->delete([$scan, $bad]);
        }
    }

    /**
     * «Contratos» of the owner file and «Entrega de llaves»: every document sent to the owner, its PDF for paper, the
     * paper-signed scan marking it signed (and, for the RGPD document, the consent into the file); the key handover
     * asks place, date, what the file lacks and which property, and goes to the owner (simulated) with the courtesy
     * translation for an owner who reads English.
     */
    private function contractsAndKeys(Team $team, User $user): void
    {
        FormTemplate::query()->where('key', 'like', KeyHandover::TEMPLATE_KEY.'%')->update(['status' => 'retirado']);   // the real one, out of the way
        $owner = app(CreateParty::class)->handle($team->getKey(), (int) $user->getKey(), ['type' => 'vendor', 'name' => 'Tomás Ficticio Llaves',
            'email' => 'tomas.ficticio@example.com', 'phone' => '+34 600 000 108']);
        OwnerProfile::for($owner)->forceFill(['person_type' => 'fisica', 'first_name' => 'Tomás', 'last_name' => 'Ficticio', 'second_last_name' => 'Llaves',
            'tax_id_type' => 'nif', 'tax_id' => '23456789D', 'preferred_language' => 'en', 'preferred_channel' => 'email'])->save();
        $first = OwnerPropertyAction::create($owner, ['address' => 'Calle Ficticia Llaves 1', 'postal_code' => '46500', 'deal_type' => 'rent', 'property_type' => 'apartment',
            'rent_mode' => 'fija', 'rent_fixed' => 700], (int) $user->getKey());
        $second = OwnerPropertyAction::create($owner, ['address' => 'Calle Ficticia Llaves 2', 'postal_code' => '46520', 'deal_type' => 'rent', 'property_type' => 'house',
            'rent_mode' => 'fija', 'rent_fixed' => 900], (int) $user->getKey());
        // The owner's contract for the second property, signed on 20/11/2026 (the agreement date of the key handover).
        SignatureRequest::query()->forceCreate(['team_id' => $team->getKey(), 'template_key' => OwnerIntakes::TEMPLATE_KEY.'-prueba', 'title' => 'PRUEBA · contrato firmado',
            'party_id' => $owner->getKey(), 'property_id' => $second->getKey(), 'driver' => 'simulado', 'status' => 'completada', 'completed_at' => Carbon::parse('2026-11-20 10:00')]);

        Filament::setTenant($team, isQuiet: true);
        $html = (string) Livewire::test(ViewOwner::class, ['record' => $owner->getKey()])->html();
        $this->check('ficha: pestaña «Contratos» con «Entrega de llaves» (desactivado sin plantilla activa)', str_contains($html, e(__('propietarios.contratos.tab')))
            && str_contains($html, e(__('propietarios.llaves.accion'))) && KeyHandover::template() === null && $this->fails(fn () => KeyHandover::send($owner, $second, [], 'email', null)));

        $template = new FormTemplate();
        $template->forceFill(['key' => KeyHandover::TEMPLATE_KEY.'-prueba', 'version' => 1, 'name' => 'PRUEBA · Entrega de llaves ficticia', 'status' => 'activo',
            'signature_level' => 'simple', 'source' => 'panel', 'fictitious' => true,
            'body' => "DOCUMENTO FICTICIO\nEn {{lugar_entrega}}, a {{fecha_entrega_llaves}}, {{propietario_firmante}} entrega {{llaves_descripcion}} del inmueble {{inmueble_direccion}}"
                ." a {{clarto_receptor}} (acuerdo de {{fecha_acuerdo}}).\n{{Firma PROPIETARIO;type=signature;role=PROPIETARIO}} {{Firma CLARTO;type=signature;role=CLARTO}}",
            'roles' => [['key' => 'propietario', 'label' => 'Propiedad', 'docuseal_role' => 'PROPIETARIO', 'from' => 'owner'],
                ['key' => 'clarto', 'label' => 'CLARTO', 'docuseal_role' => 'CLARTO', 'from' => 'staff']],
            'fields' => [
                ['key' => 'lugar_entrega', 'label' => 'Lugar de entrega', 'source' => 'clarto.localidad', 'required' => true],
                ['key' => 'fecha_entrega_llaves', 'label' => 'Fecha de entrega', 'source' => 'hoy', 'required' => true],
                ['key' => 'fecha_acuerdo', 'label' => 'Fecha del acuerdo', 'source' => null, 'required' => true],
                ['key' => 'propietario_firmante', 'label' => 'Quién entrega', 'source' => 'contrato.propietario_firmante|propietario.name', 'required' => true],
                ['key' => 'clarto_receptor', 'label' => 'Quién recibe por CLARTO', 'source' => 'contrato.clarto_receptor', 'required' => true],
                ['key' => 'llaves_descripcion', 'label' => 'Llaves entregadas', 'source' => null, 'required' => true],
                ['key' => 'inmueble_direccion', 'label' => 'Dirección del inmueble', 'source' => 'contrato.inmueble_direccion|inmueble.address', 'required' => true],
            ],
        ])->save();
        $questions = KeyHandover::questions($template, $owner, $second, $user->name);
        $this->check('entrega de llaves: pide lugar y fecha, y lo que falta en la ficha con valores por defecto (acuerdo firmado, quien recibe)',
            array_keys($questions) === ['lugar_entrega', 'fecha_entrega_llaves', 'fecha_acuerdo', 'clarto_receptor', 'llaves_descripcion']
            && $questions['fecha_entrega_llaves']['default'] === now('Europe/Madrid')->format('d/m/Y') && $questions['fecha_acuerdo']['default'] === '20/11/2026'
            && $questions['clarto_receptor']['default'] === $user->name && $questions['llaves_descripcion']['default'] === null, json_encode($questions, JSON_UNESCAPED_UNICODE));

        $disk = Storage::disk(config('firma.disk'));
        $translationPath = 'firma/plantillas/traducciones/prueba-'.Str::uuid().'.docx';
        $disk->put($translationPath, $this->docx('KEY HANDOVER · {{lugar_entrega}} · {{fecha_entrega_llaves}} · {{llaves_descripcion}}'));
        $template->forceFill(['translations' => ['en' => $translationPath]])->save();
        $mails = fn () => collect(app('mailer')->getSymfonyTransport()->messages())->map(fn ($m) => $m->getOriginalMessage());
        $mailsBefore = $mails()->count();
        $scans = [];
        try {
            [$request, $sent, $translation] = KeyHandover::send($owner, $second, ['lugar_entrega' => 'Puerto de Sagunto', 'fecha_entrega_llaves' => '15/12/2026',
                'fecha_acuerdo' => '20/11/2026', 'clarto_receptor' => $user->name, 'llaves_descripcion' => '2 llaves del portal y 2 de la vivienda'], 'email', (int) $user->getKey());
            $values = (array) $request->values;
            $this->check('entrega de llaves enviada a firma (simulada) para el inmueble elegido, con lugar, fecha y llaves', $request->status === 'enviada'
                && (int) $request->property_id === (int) $second->getKey() && ($values['lugar_entrega'] ?? null) === 'Puerto de Sagunto' && ($values['fecha_entrega_llaves'] ?? null) === '15/12/2026'
                && ($values['inmueble_direccion'] ?? null) === 'Calle Ficticia Llaves 2' && ($values['propietario_firmante'] ?? null) === 'Tomás Ficticio Llaves'
                && $request->signers()->where('role', 'propietario')->value('require_phone_2fa') == true, json_encode($values, JSON_UNESCAPED_UNICODE));
            $mail = $mails()->slice($mailsBefore)->first(fn ($m) => $m->getSubject() === trans('propietarios.formulario.traduccion_asunto', [], 'en'));
            $this->check('propietario que lee inglés: traducción de cortesía (EN) por correo, con lo que se tecleó', $mail !== null
                && $mail->getTo()[0]->getAddress() === 'tomas.ficticio@example.com' && str_starts_with((string) collect($mail->getAttachments())->first()?->getBody(), '%PDF')
                && str_contains((string) $translation, 'inglés'), (string) $translation);
        } finally {
            $disk->delete($translationPath);
        }

        // «Contratos»: the list, the PDF for paper, the scan.
        Auth::guard('web')->setUser($user);
        $tab = Livewire::test(OwnerContracts::class, ['partyId' => $owner->getKey()]);
        $this->check('Contratos: todos los documentos del propietario con su estado; PDF para papel aunque ya se haya enviado', str_contains($tab->html(), e($request->title))
            && str_contains($tab->html(), 'PRUEBA · contrato firmado') && $this->downloads($tab->instance(), 'paper_pdf', $request, 'para-firmar-'.$request->getKey().'.pdf')
            && $tab->instance()->getTable()->getAction('paper_upload')->record($request)->isVisible());
        try {
            $scans[] = $bad = 'firma/firmados/papel/prueba-'.Str::uuid().'.pdf';
            $disk->put($bad, 'esto no es un escaneado');
            $this->check('escaneado que no es PDF ni foto: rechazado y borrado, la solicitud sigue abierta', $this->fails(fn () => Signing::make()->signedOnPaper($request, $bad, 'x.pdf', Carbon::parse('2026-12-15')))
                && ! $disk->exists($bad) && $request->refresh()->status === 'enviada');
            $scans[] = $scan = 'firma/firmados/papel/prueba-'.Str::uuid().'.pdf';
            $disk->put($scan, Signing::documentPdf($template, (array) $request->values, 'escaneado'));
            Signing::make()->signedOnPaper($request, $scan, 'entrega-llaves-firmada.pdf', Carbon::parse('2026-12-15 12:00', 'Europe/Madrid'));
            $request->refresh();
            $doc = $request->documents()->where('kind', 'papel')->first();
            $this->check('escaneado firmado: la solicitud queda firmada en papel con esa fecha, el escaneado guardado con su SHA-256 y todos los firmantes firmados',
                $request->status === 'completada' && $request->completed_at?->equalTo(Carbon::parse('2026-12-15 12:00', 'Europe/Madrid')) && $doc?->sha256 === hash('sha256', (string) $disk->get($scan))
                && $request->signers()->where('status', '!=', 'firmado')->doesntExist()
                && str_contains(Livewire::test(OwnerContracts::class, ['partyId' => $owner->getKey()])->html(), e(__('propietarios.contratos.firmado_papel')))
                && ! $tab->instance()->getTable()->getAction('paper_upload')->record($request)->isVisible());
            $scans[] = $again = 'firma/firmados/papel/prueba-'.Str::uuid().'.pdf';
            $disk->put($again, (string) $disk->get($scan));
            $this->check('ya firmada: no se puede volver a subir', $this->fails(fn () => Signing::make()->signedOnPaper($request, $again, 'x.pdf', now())));

            // The RGPD consent document signed on paper from «Contratos»: the consent into the file, with the Sí/No read on the paper.
            [$rgpd] = RgpdConsentDocument::send($owner, 'whatsapp', (int) $user->getKey());
            $scans[] = $rgpdScan = 'firma/firmados/papel/prueba-'.Str::uuid().'.pdf';
            $disk->put($rgpdScan, Signing::documentPdf($rgpd->template, (array) $rgpd->values, 'escaneado'));
            Signing::make()->signedOnPaper($rgpd, $rgpdScan, 'rgpd-firmado.pdf', Carbon::parse('2026-12-14 10:00', 'Europe/Madrid'), [RgpdConsentDocument::MARKETING_FIELD => 'Sí']);
            $profile = OwnerProfile::query()->where('party_id', $owner->getKey())->first();
            $this->check('consentimiento RGPD firmado en papel desde Contratos: en la ficha con origen «papel», su «Sí» comercial y la prueba con la solicitud',
                $profile?->consent_source === 'papel' && $profile->privacy_consent_at?->equalTo(Carbon::parse('2026-12-14 10:00', 'Europe/Madrid')) && $profile->marketing_consent_at !== null
                && str_contains((string) $profile->consent_evidence, 'n.º '.$rgpd->getKey()) && str_contains((string) $profile->consent_evidence, 'firmó en papel'), (string) $profile?->consent_evidence);
        } finally {
            $disk->delete($scans);
        }
    }

    /**
     * INE municipalities across the platform: the panel's search, «Añadir inmueble» with any INE municipality, the
     * collaborator's address in parts, the import's scope and towns, GHL's town, the panel's lookup and the read-only review.
     */
    /**
     * «Idioma de preferencia» of the owner file (first tab), for rental and sale: the button saves it, it decides the
     * courtesy translation (before the language of the latest form), and «Preparar documento» sends that translation
     * too, while only the Spanish document is signed.
     */
    private function languagePreference(Team $team, User $user): void
    {
        $owner = app(CreateParty::class)->handle($team->getKey(), (int) $user->getKey(), ['type' => 'vendor', 'name' => 'Selin Ficticia Dil',
            'email' => 'selin.ficticia@example.com', 'phone' => '+34 600 000 109']);
        OwnerProfile::for($owner)->forceFill(['person_type' => 'fisica', 'first_name' => 'Selin', 'last_name' => 'Ficticia', 'tax_id_type' => 'nie', 'tax_id' => 'Y1234567X'])->save();
        Auth::guard('web')->setUser($user);
        Filament::setTenant($team, isQuiet: true);
        $view = Livewire::test(ViewOwner::class, ['record' => $owner->getKey()]);
        $this->check('ficha, primera pestaña: botón «Idioma de preferencia» (sin elegir: español)',
            str_contains((string) $view->html(), e(__('propietarios.idioma.boton', ['language' => __('propietarios.languages.es')]))));
        $key = $view->instance()->getSchema('infolist')?->getComponent(fn (mixed $c): bool => $c instanceof Actions && $c->getKey(isAbsolute: false) === 'owner_language_actions')?->getKey();
        $view->call('mountAction', 'preferred_language', [], ['schemaComponent' => $key])->set('mountedActions.0.data.preferred_language', 'tr')->call('callMountedAction');
        $this->check('el botón guarda el idioma (turco) y la ficha lo enseña', OwnerProfile::query()->where('party_id', $owner->getKey())->value('preferred_language') === 'tr'
            && str_contains((string) Livewire::test(ViewOwner::class, ['record' => $owner->getKey()])->html(), e(__('propietarios.idioma.boton', ['language' => __('propietarios.languages.tr')]))));

        // The file's preference wins over the language of an older form; a language without documents reads Spanish.
        OwnerIntake::query()->forceCreate(['team_id' => $team->getKey(), 'party_id' => $owner->getKey(), 'code_hash' => hash('sha256', Str::random(40)), 'expires_at' => now()->addDay(), 'locale' => 'en']);
        $tr = OwnerDocuments::locale($owner);
        OwnerProfile::query()->where('party_id', $owner->getKey())->update(['preferred_language' => null]);
        $fromForm = OwnerDocuments::locale($owner);
        OwnerProfile::query()->where('party_id', $owner->getKey())->update(['preferred_language' => 'fr']);
        $french = OwnerDocuments::locale($owner);
        $this->check('idioma del propietario: el de la ficha manda; sin él, el del último formulario; francés (sin traducción) = castellano', [$tr, $fromForm, $french] === ['tr', 'en', 'es'],
            json_encode([$tr, $fromForm, $french]));
        OwnerProfile::query()->where('party_id', $owner->getKey())->update(['preferred_language' => 'tr']);

        // «Preparar documento» (a sale mandate here): the Spanish one goes for signature, the Turkish copy by e-mail for review.
        $template = $this->template('encargo-venta-prueba');
        $disk = Storage::disk(config('firma.disk'));
        $path = 'firma/plantillas/traducciones/prueba-'.Str::uuid().'.docx';
        $disk->put($path, $this->docx('NEZAKET ÇEVİRİSİ · {{propietario_nombre}} · {{inmueble_direccion}}'));
        $template->forceFill(['translations' => ['tr' => $path]])->save();
        $mails = fn () => collect(app('mailer')->getSymfonyTransport()->messages())->map(fn ($m) => $m->getOriginalMessage());
        $mailsBefore = $mails()->count();
        try {
            $ctx = Signing::context($owner->fresh(), null, null);
            $values = Signing::prefill($template, $ctx)['values'];
            $request = Signing::make()->send(['template_id' => $template->getKey(), 'title' => 'PRUEBA · encargo de venta', 'party_id' => $owner->getKey(),
                'values' => ['inmueble_direccion' => 'Calle Ficticia Venta 3', 'propietario_documento' => 'Y1234567X'] + $values,
                'signers' => Signing::defaultSigners($template, $ctx, $user)], (int) $user->getKey());
            $line = OwnerDocuments::courtesyAfterSend($request, (int) $user->getKey());
        } finally {
            $disk->delete($path);
        }
        $mail = $mails()->slice($mailsBefore)->first(fn ($m) => $m->getSubject() === trans('propietarios.formulario.traduccion_asunto', [], 'tr'));
        $this->check('«Preparar documento»: se firma el castellano y la copia en turco va por correo en PDF, con lo tecleado', $request->status === 'enviada'
            && $mail !== null && $mail->getTo()[0]->getAddress() === 'selin.ficticia@example.com' && str_starts_with((string) collect($mail->getAttachments())->first()?->getBody(), '%PDF')
            && str_contains((string) $line, __('propietarios.formulario.evidencia.idiomas.tr')), (string) $line);
        $this->check('sin propietario (p. ej. un colaborador), «Preparar documento» no envía copia de cortesía',
            OwnerDocuments::courtesyAfterSend($request->replicate(['party_id'])->forceFill(['party_id' => null]), null) === null);
    }

    private function platform(Team $team, User $user): void
    {
        $search = Places::search('puerto sagunto', '46500');
        $this->check('panel: buscador de municipios INE por la provincia del CP (o en toda España), con nombre oficial y provincia',
            str_starts_with((string) ($search['46220'] ?? ''), 'Sagunt/Sagunto (Valencia/València)') && isset(Places::search('gilet')['46134'])
            && Places::label('46250') === 'València (Valencia/València)' && ! isset(Places::search('gilet', '28001')['46134']), json_encode(array_slice($search, 0, 3, true), JSON_UNESCAPED_UNICODE));

        $owner = app(CreateParty::class)->handle($team->getKey(), (int) $user->getKey(), ['type' => 'vendor', 'name' => 'Propietario Ficticio INE', 'email' => 'ine.ficticio@example.com']);
        $added = OwnerPropertyAction::create($owner, ['address' => 'Calle Ficticia Panel 9', 'postal_code' => '46149', 'city_ine' => '46134', 'property_type' => 'apartment', 'deal_type' => 'rent'], (int) $user->getKey());
        $this->check('«Añadir inmueble»: cualquier municipio INE; la ciudad del panel sale (o se crea) por su código', $added->city?->ine_code === '46134'
            && Places::cityName($added->city) === 'Gilet' && (int) $added->region_id === (int) $added->city->region_id, json_encode($added->city?->only(['id', 'name', 'ine_code'])));

        $parts = Collaborator::query()->forceCreate(['team_id' => $team->getKey(), 'kind' => 'persona', 'name' => 'Colaborador Ficticio INE', 'address_street' => 'Calle Ficticia 1',
            'address_postal_code' => '46500', 'address_city' => 'Sagunt/Sagunto', 'address_city_ine' => '46220']);
        $legacy = Collaborator::query()->forceCreate(['team_id' => $team->getKey(), 'kind' => 'persona', 'name' => 'Colaborador Ficticio Antiguo', 'address' => 'Calle Vieja Ficticia 2, Sagunto']);
        $this->check('colaborador: domicilio por partes con municipio INE; la línea del contrato se compone; la guardada antes no se toca',
            $parts->address === 'Calle Ficticia 1, 46500 Sagunt/Sagunto, Valencia/València' && $legacy->refresh()->address === 'Calle Vieja Ficticia 2, Sagunto', (string) $parts->address);

        $cities = City::query()->count();
        $gilet = CollaboratorImports::attributes(['municipio' => 'gilet', 'cp' => '46149', 'provincia' => 'Valencia', 'operacion' => 'venta']);
        $invented = CollaboratorImports::attributes(['municipio' => 'Zona Ficticia Inventada', 'provincia' => 'Valencia', 'operacion' => 'venta']);
        $this->check('importación de colaboradores: el municipio del anuncio pasa por la lista INE; lo que no es un municipio no crea ciudades',
            City::query()->find($gilet['city_id'] ?? 0)?->ine_code === '46134' && ! isset($invented['city_id']) && City::query()->count() === $cities,
            json_encode([$gilet['city_id'] ?? null, $invented['city_id'] ?? null, $cities, City::query()->count()]));
        $this->check('ámbito de importación: «Sagunt/Sagunto» abarca «Puerto de Sagunto» y «Sagunto»; el antiguo «Sagunto» abarca «Sagunt»; Gilet queda fuera',
            ImportScope::reason(['municipios' => ['Sagunt/Sagunto']], ['municipio' => 'Puerto de Sagunto', 'cp' => '46520']) === null
            && ImportScope::reason(['municipios' => ['Sagunt/Sagunto']], ['municipio' => 'Sagunto']) === null
            && ImportScope::reason(['municipios' => ['Sagunto']], ['municipio' => 'Sagunt', 'cp' => '46500']) === null
            && ImportScope::reason(['municipios' => ['Sagunt/Sagunto']], ['municipio' => 'Gilet', 'cp' => '46149']) === 'zona'
            && ImportScope::reason(['provincias' => ['Valencia/València']], ['municipio' => 'Gilet', 'provincia' => 'Valencia']) === null);

        $lookup = Places::lookup('gilet', '46149');
        $anonymous = $this->http('GET', '/clarto/municipios?q=gilet&cp=46149')->getStatusCode();
        $this->check('panel: el municipio INE de una dirección (para Google Places); sin sesión no responde', ($lookup[0]['ine'] ?? null) === '46134'
            && ($lookup[0]['nombre'] ?? null) === 'Gilet' && $anonymous !== 200, $anonymous.' '.json_encode($lookup));

        $this->addressForms($team, $user, $added);
        $this->catastroPanel($owner, $added);

        $unknown = City::query()->create(['region_id' => $added->city->region_id, 'name' => 'Puçol', 'slug' => 'pucol-ficticio']);
        Artisan::call('clarto:municipios-revisar');
        $report = Artisan::output();
        $this->check('clarto:municipios-revisar: lista lo que no está en formato INE con su sugerencia y no cambia nada', str_contains($report, 'Puçol')
            && str_contains($report, 'Calle Vieja Ficticia 2, Sagunto') && str_contains($report, 'No se ha cambiado nada') && $unknown->refresh()->ine_code === null, mb_substr($report, 0, 600));
    }

    /**
     * Every address form of the panel with Google Places (data-places) and the municipality in the INE's form: the
     * property's «Ubicación» (module, hooked), the panel's cities and districts (module, hooked), search requests,
     * the collaborators' proposals and the delivery notes (one-line addresses).
     */
    private function addressForms(Team $team, User $user, Property $added): void
    {
        Auth::login($user);
        Filament::setCurrentPanel('admin');
        Filament::setTenant($team, isQuiet: true);
        // A whole attribute (no \" inside: Filament escapes quotes that way, which used to cut the JSON short).
        $places = fn (string $html, string $fill): bool => (bool) preg_match('/data-places="[^"\\\\]*'.preg_quote($fill, '/').'[^"\\\\]*"/', $html);
        $sagunt = Places::city(null, null, ine: '46220');

        $property = Livewire::test(EditProperty::class, ['record' => $added->getKey()]);
        $hydrated = $property->get('data.city_ine');
        $property->set('data.city_ine', '46220');
        $this->check('inmueble («Ubicación»): dirección con Google Places (CP y municipio INE) y municipio INE que pone ciudad y región', $places((string) $property->html(), 'cp=postal_code;ine=city_ine')
            && $hydrated === '46134' && (int) $property->get('data.city_id') === (int) $sagunt?->getKey() && (int) $property->get('data.region_id') === (int) $sagunt?->region_id,
            json_encode([$hydrated, $property->get('data.city_id'), $sagunt?->getKey(), $property->get('data.region_id'), $sagunt?->region_id, $this->placesAttributes((string) $property->html())]));

        $city = Livewire::test(CreateCity::class)->set('data.ine_code', '46134');
        $this->check('ciudades: el municipio INE pone el nombre oficial y la región de su provincia', $city->get('data.name') === 'Gilet'
            && (int) $city->get('data.region_id') === (int) $added->city->region_id, json_encode([$city->get('data.name'), $city->get('data.region_id')]));
        $district = Livewire::test(CreateDistrict::class)->set('data.city_ine', '46220');
        $this->check('distritos: la ciudad se elige de la lista del INE', (int) $district->get('data.city_id') === (int) $sagunt?->getKey(), json_encode($district->get('data.city_id')));

        $search = (string) Livewire::test(CreateSearchRequest::class)->html();
        $albaran = (string) Livewire::test(CreateAlbaran::class)->html();
        $this->check('solicitudes y albaranes: dirección con Google Places (la del albarán en una línea con CP y municipio INE)',
            $places($search, 'ine=municipality_ine') && $places($albaran, 'line=1'), json_encode([$this->placesAttributes($search), $this->placesAttributes($albaran)]));
    }

    /**
     * The Catastro inside the panel (recorded answers): on the property file, «Buscar referencia catastral» lists the
     * building's dwellings from address, postcode and INE municipality and puts the chosen reference; «Traer datos del
     * Catastro» ticks only what was empty and replaces nothing unticked. On the owner file's «Añadir inmueble» the same,
     * nested in its modal; without an address it says so instead of opening.
     */
    private function catastroPanel(Party $owner, Property $added): void
    {
        $rc = '9342915YJ3994S0002ZR';
        $field = fn (mixed $page, string $schema): ?string => $page->instance()->getSchema($schema)
            ?->getComponent(fn (mixed $c): bool => $c instanceof Field && $c->getName() === 'cadastral_reference')?->getKey();
        // What the open modal offers: the options of its select or checkbox list, and its texts.
        $offer = fn (mixed $page, string $name): array => (array) ($page->instance()->getSchema($page->instance()->getMountedActionSchemaName())
            ?->getComponent(fn (mixed $c): bool => $c instanceof Field && $c->getName() === $name)?->getOptions() ?? []);

        $edit = Livewire::test(EditProperty::class, ['record' => $added->getKey()])
            ->set('data.address', 'Calle Castellón 2')->set('data.postal_code', '46520')->set('data.city_ine', '46220');
        $key = $field($edit, 'form');
        $edit->call('mountAction', 'buscar_rc', [], ['schemaComponent' => $key]);
        $listed = ($offer($edit, 'rc')[$rc] ?? null) === 'Escalera 1 · Planta 1 · Puerta 2 — '.$rc;
        $edit->set('mountedActions.0.data.rc', $rc)->call('callMountedAction');
        $this->check('inmueble: «Buscar referencia catastral» lista las viviendas del edificio y pone la elegida', $listed
            && $edit->get('data.clartoTerms.cadastral_reference') === $rc, json_encode([$key, $listed, $edit->get('data.clartoTerms.cadastral_reference')]));

        $edit->set('data.address', 'Calle Ficticia Distinta 1')->set('data.area_sqft', null)->set('data.year_built', null)
            ->call('mountAction', 'traer_catastro', [], ['schemaComponent' => $key]);
        $ticked = $edit->get('mountedActions.0.data.campos');
        $offered = ($offer($edit, 'campos')['address'] ?? null) === __('propietarios.catastro_panel.campo.address').': Calle Ficticia Distinta 1 → Calle Castellon, 2, Escalera 1, Planta 1, Puerta 2'
            && ! isset($offer($edit, 'campos')['postal_code']);
        $edit->call('callMountedAction');
        $this->check('inmueble: «Traer datos del Catastro» rellena lo vacío (superficie, año) y no cambia la dirección escrita sin marcarla', $offered
            && $ticked == ['area_sqft', 'year_built'] && $edit->get('data.address') === 'Calle Ficticia Distinta 1' && (float) $edit->get('data.area_sqft') > 0
            && (int) $edit->get('data.year_built') === 1979, json_encode([$ticked, $offered, $edit->get('data.address'), $edit->get('data.area_sqft'), $edit->get('data.year_built')]));
        $edit->call('mountAction', 'traer_catastro', [], ['schemaComponent' => $key])->set('mountedActions.0.data.campos', ['address'])->call('callMountedAction');
        $this->check('inmueble: marcada, la dirección pasa a la normalizada del Catastro', $edit->get('data.address') === 'Calle Castellon, 2, Escalera 1, Planta 1, Puerta 2',
            (string) $edit->get('data.address'));

        $view = Livewire::test(ViewOwner::class, ['record' => $owner->getKey()]);
        $actions = $view->instance()->getSchema('infolist')?->getComponent(fn (mixed $c): bool => $c instanceof Actions && $c->getKey(isAbsolute: false) === 'owner_property_actions')?->getKey();
        $view->call('mountAction', 'add_property', [], ['schemaComponent' => $actions]);
        $inner = $field($view, 'mountedActionSchema0');
        $view->call('mountAction', 'buscar_rc', [], ['schemaComponent' => $inner]);
        $refused = count($view->get('mountedActions')) === 1;
        $view->set('mountedActions.0.data.address', 'Calle Castellón 2')->set('mountedActions.0.data.postal_code', '46520')->set('mountedActions.0.data.city_ine', '46220')
            ->call('mountAction', 'buscar_rc', [], ['schemaComponent' => $inner])->set('mountedActions.1.data.rc', $rc)->call('callMountedAction');
        $view->call('mountAction', 'traer_catastro', [], ['schemaComponent' => $inner]);
        $kept = count($view->get('mountedActions')) === 2 && $view->get('mountedActions.1.data.campos') === [] && array_keys($offer($view, 'campos')) === ['address'];
        $this->check('ficha del propietario, «Añadir inmueble»: sin dirección avisa; con ella pone la referencia; «Traer» solo ofrece la dirección (CP y municipio ya coinciden), sin marcar',
            $refused && $view->get('mountedActions.0.data.cadastral_reference') === $rc && $kept && $inner !== null,
            json_encode([$inner, $refused, $view->get('mountedActions.0.data.cadastral_reference'), $view->get('mountedActions'), $offer($view, 'campos')], JSON_UNESCAPED_UNICODE));
    }

    /** @return list<string> the data-places attributes of a page (for the failure detail) */
    private function placesAttributes(string $html): array
    {
        preg_match_all('/data-places="[^"]*"/', $html, $found);

        return array_slice($found[0], 0, 4);
    }

    /** Places::city: the same town however it is written (capitals, accents, bilingual, Valencian spelling); a new one only when it is not there. */
    private function places(): void
    {
        $sagunto = Places::city('Sagunto', '46500');
        $same = collect(['SAGUNTO', 'sagunto', 'Sagunt', 'Sagunto/Sagunt', ' sagunt '])->map(fn (string $n): ?int => Places::city($n, '46500')?->getKey())->unique()->all();
        $valencia = Places::city('Valencia', '46001');
        $this->check('municipio en formato INE sin distinguir mayúsculas, tildes, grafía valenciana ni núcleo; el del panel toma su código; sin duplicados', $sagunto !== null
            && $same === [$sagunto->getKey()] && Places::city('Puerto de Sagunto', '46520')?->getKey() === $sagunto->getKey() && $sagunto->refresh()->ine_code === '46220'
            && Places::cityName($sagunto) === 'Sagunt/Sagunto' && Places::city('VALÈNCIA', '46001')?->getKey() === $valencia?->getKey() && Places::cityName($valencia) === 'València'
            && City::query()->where('ine_code', '46220')->count() === 1 && Places::city('Municipio Inexistente Ficticio', '46500') === null && Places::city('', '46500') === null, json_encode($same));
        $this->check('validación: lo que no es un municipio del INE, o es de otra provincia, no vale', Places::official('Municipio Inexistente Ficticio', null, '46500')[1]
            === __('clarto.valoraciones.municipio_no_encontrado', ['municipio' => 'Municipio Inexistente Ficticio', 'provincia' => 'Valencia/València'])
            && Places::official('Madrid', '28079', '46500')[0] === null && Places::official(null, '46134', '46149')[0] === ['nombre' => 'Gilet', 'ine' => '46134'],
            json_encode([Places::official('Municipio Inexistente Ficticio', null, '46500'), Places::official('Madrid', '28079', '46500')], JSON_UNESCAPED_UNICODE));
    }

    /** «Reintentar envío del contrato»: a form whose contract failed is sent again with what was written, the lost town taken from the answers. */
    private function retryFailedContract(OwnerIntake $intake, Team $team): void
    {
        $property = $intake->property()->first();
        $before = $intake->signature_request_id;
        $intake->forceFill(['outcome' => 'error_firma', 'outcome_detail' => 'Faltan datos: Municipio del inmueble'])->save();
        $property->forceFill(['city_id' => null])->save();   // as in production (intake 5): the town was dropped
        Filament::setTenant($team, isQuiet: true);
        $html = (string) Livewire::test(ViewOwner::class, ['record' => $intake->party_id])->html();
        $outcome = OwnerIntakes::retry($intake);
        $request = SignatureRequest::query()->find($intake->refresh()->signature_request_id);
        $this->check('alta con error de firma: botón «Reintentar envío del contrato» en la ficha; reenvía sin pedir nada y recupera el municipio escrito',
            str_contains($html, e(__('propietarios.formulario.reintentar'))) && $outcome === 'firma_enviada' && $request !== null && $request->getKey() !== $before
            && ($request->values['inmueble_municipio'] ?? null) === 'Gilet' && $property->refresh()->city?->name === 'Gilet', json_encode([$outcome, $intake->outcome_detail], JSON_UNESCAPED_UNICODE));
        $this->check('reintentar un alta que no falló: no hace nada', $this->fails(fn () => OwnerIntakes::retry($intake)) && $intake->refresh()->signature_request_id === $request->getKey());
    }

    /** Whether a row action of a table component, run on $record, downloads a PDF named $name. */
    private function downloads(object $component, string $action, Model $record, string $name): bool
    {
        $response = $component->getTable()->getAction($action)->record($record)->call();
        if (! $response instanceof StreamedResponse) {
            return false;
        }
        ob_start();
        $response->sendContent();
        $body = (string) ob_get_clean();

        return str_contains((string) $response->headers->get('Content-Disposition'), $name) && str_starts_with($body, '%PDF');
    }

    /**
     * «Buscar mi referencia» (Catastro answers recorded from the real service): the dwellings at the address with
     * staircase, floor and door to pick from, in the page's language; a clear message when there is nothing or Catastro
     * fails; only with the form's token; its own limiter.
     */
    private function findReference(string $path, string $page): void
    {
        preg_match('/name="_token" value="([^"]+)"/', $page, $m);
        $token = $m[1] ?? '';
        $ask = fn (array $address, string $query = '', array $server = []) => $this->http('POST', $path.'/catastro'.$query, ['_token' => $token] + $address, $server);
        $sagunto = ['direccion' => 'Calle Castellón 2', 'municipio' => 'Sagunto', 'cp' => '46520'];
        $this->check('página: botón «Buscar mi referencia» y la página puede consultar su propio servidor (CSP connect-src self)', str_contains($page, 'id="buscar-rc"')
            && str_contains($page, 'data-url="'.$path.'/catastro"') && str_contains($page, e(__('propietarios.formulario.buscar_rc.boton')))
            && str_contains((string) $this->http('GET', $path)->headers->get('Content-Security-Policy'), "connect-src 'self'"));

        $found = $this->http('POST', $path.'/catastro', ['_token' => $token] + $sagunto);
        $json = (array) json_decode((string) $found->getContent(), true);
        $pick = collect($json['candidatos'] ?? [])->firstWhere('rc', '9342915YJ3994S0002ZR');
        $this->check('busca por la dirección del formulario: las viviendas del número con escalera, planta y puerta para elegir', $found->getStatusCode() === 200
            && ($json['estado'] ?? null) === 'ok' && count($json['candidatos'] ?? []) > 1 && ($pick['texto'] ?? null) === 'Escalera 1 · Planta 1 · Puerta 2'
            && $json['mensaje'] === __('propietarios.formulario.buscar_rc.elige'), json_encode(array_slice($json['candidatos'] ?? [], 0, 3), JSON_UNESCAPED_UNICODE));
        $en = (array) json_decode((string) $ask($sagunto, '?lang=en')->getContent(), true);
        $this->check('en inglés: mensaje y planta/puerta en inglés', ($en['mensaje'] ?? null) === trans('propietarios.formulario.buscar_rc.elige', [], 'en')
            && collect($en['candidatos'] ?? [])->firstWhere('rc', '9342915YJ3994S0002ZR')['texto'] === 'Staircase 1 · Floor 1 · Door 2');

        // From the owner's browser (the VPS's IP cut off by Catastro, 12/12/2026): the server asks for each call it lacks, the
        // page fetches it from Catastro (simulated here) and asks again. The server's own Catastro URL is never called.
        $server = (string) config('valoraciones.catastro.url');
        config(['valoraciones.catastro.url' => 'https://ovc.catastro.meh.es/sin-acceso-desde-el-servidor']);   // nothing of it cached either
        $answers = [];
        $asked = [];
        $before = Http::recorded()->count();
        for ($round = 0; $round < 10; $round++) {
            $step = (array) json_decode((string) $this->http('POST', $path.'/catastro', ['_token' => $token, 'modo' => 'navegador', 'respuestas' => json_encode($answers ?: new \stdClass())] + $sagunto)->getContent(), true);
            if (($step['estado'] ?? null) !== 'necesita') {
                break;
            }
            $asked[] = $step['url'];
            $answers[$step['clave']] = Http::get($step['url'])->body();   // what the page's fetch() does
        }
        $forged = (array) json_decode((string) $this->http('POST', $path.'/catastro', ['_token' => $token, 'modo' => 'navegador',
            'respuestas' => json_encode(array_fill_keys(array_keys($answers), 'no es json'))] + $sagunto)->getContent(), true);
        $serverCalls = Http::recorded()->slice($before)->filter(fn (array $p): bool => str_contains($p[0]->url(), 'sin-acceso-desde-el-servidor'))->count();
        config(['valoraciones.catastro.url' => $server]);
        $this->check('«Buscar mi referencia» desde el navegador: el servidor pide cada consulta, la página la hace al Catastro y salen las mismas viviendas; el servidor no llama al Catastro',
            ($step['estado'] ?? null) === 'ok' && collect($step['candidatos'] ?? [])->firstWhere('rc', '9342915YJ3994S0002ZR')['texto'] === 'Escalera 1 · Planta 1 · Puerta 2'
            && $asked !== [] && collect($asked)->every(fn (string $u): bool => str_starts_with($u, 'https://ovc.catastro.meh.es/OVCServWeb/OVCWcfCallejero/')) && $serverCalls === 0
            && str_contains((string) $this->http('GET', $path)->headers->get('Content-Security-Policy'), "connect-src 'self' https://ovc.catastro.meh.es;")
            && str_contains($page, "data.append('modo', 'navegador')") && str_contains($page, '.catch(function () { return ask(fields()); })'),
            json_encode(['rondas' => count($asked), 'servidor' => $serverCalls, 'estado' => $step['estado'] ?? null, 'pidió' => array_map(fn ($u) => basename((string) parse_url($u, PHP_URL_PATH)), $asked)], JSON_UNESCAPED_UNICODE));
        $this->check('desde el navegador, una respuesta que no es del Catastro: «no disponible», sin romper nada', ($forged['mensaje'] ?? null) === __('propietarios.formulario.buscar_rc.no_disponible'), json_encode($forged, JSON_UNESCAPED_UNICODE));

        $say = fn ($r): ?string => json_decode((string) $r->getContent(), true)['mensaje'] ?? null;
        $this->check('sin número: «no la encontramos», con el enlace manual como salida', $say($ask(['direccion' => 'Calle Castellón', 'municipio' => 'Sagunto', 'cp' => '46520'])) === __('propietarios.formulario.buscar_rc.no_encontrada'));
        $this->check('el Catastro no responde: lo dice claro', $say($ask(['direccion' => 'Calle Inventada 5', 'municipio' => 'Sagunto', 'cp' => '46520'])) === __('propietarios.formulario.buscar_rc.no_disponible'));
        $missing = $ask(['direccion' => 'Calle Castellón 2', 'municipio' => '', 'cp' => '46520']);
        $this->check('sin municipio: pide la dirección completa sin consultar', $missing->getStatusCode() === 422 && $say($missing) === __('propietarios.formulario.buscar_rc.falta_direccion'));
        $noToken = $this->http('POST', $path.'/catastro', $sagunto);
        $this->check('sin el token del formulario o con un enlace que no existe: no consulta nada', $noToken->getStatusCode() === 419
            && $this->http('POST', '/alta/NOEXISTE99/catastro', ['_token' => $token] + $sagunto)->getStatusCode() === 404);
        $ip = ['REMOTE_ADDR' => '198.51.100.'.random_int(1, 250)];
        $codes = array_map(fn () => $this->http('POST', $path.'/catastro', [], $ip)->getStatusCode(), range(1, 7));
        $this->check('límite propio: 6 búsquedas por minuto desde la misma IP', array_slice($codes, 0, 6) === array_fill(0, 6, 419) && $codes[6] === 429, implode(',', $codes));
    }

    private function fails(\Closure $run): bool
    {
        try {
            $run();
        } catch (SigningFailed) {
            return true;
        }

        return false;
    }

    /**
     * Texts of the public page left in Spanish in $locale: every string of the page's groups that shows in Spanish in the
     * page because the locale has no translation of its own.
     *
     * @return list<string>
     */
    private function untranslated(string $html, string $locale): array
    {
        $groups = ['formulario', 'fields', 'sections', 'legal_forms', 'board_types', 'capacities', 'person_types', 'rent_modes', 'rent_mode_help', 'cadastral_reference_help'];
        $left = [];
        foreach ($groups as $group) {
            $es = trans('propietarios.'.$group, [], 'es');
            foreach (is_array($es) ? Arr::dot($es) : ['' => $es] as $key => $text) {
                $full = 'propietarios.'.$group.($key === '' ? '' : '.'.$key);
                if (! is_string($text) || str_starts_with($key, 'evidencia.') || mb_strlen($text) < 4 || str_contains($text, ':') || ! str_contains($html, e($text))) {
                    continue;   // not on this page (or a template with placeholders)
                }
                if (! Lang::has($full, $locale, false)) {
                    $left[] = $locale.':'.$full;
                }
            }
        }

        return $left;
    }

    /** A minimal Word document with one paragraph (for a courtesy translation in the test). */
    private function docx(string $text): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'docx');
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>');
        $zip->addFromString('word/document.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            .'<w:body><w:p><w:r><w:t xml:space="preserve">'.htmlspecialchars($text, ENT_XML1).'</w:t></w:r></w:p></w:body></w:document>');
        $zip->close();
        $bytes = (string) file_get_contents($path);
        unlink($path);

        return $bytes;
    }

    /** A fictitious active company owner contract form (keys of the «persona jurídica» v0.1 model); $joint: second owner signer. */
    private function companyTemplate(int $version, bool $joint): FormTemplate
    {
        $keys = ['propietario_razon_social', 'propietario_forma_juridica', 'propietario_documento', 'propietario_domicilio_social', 'propietario_datos_registrales',
            'representante_nombre_completo', 'representante_tipo_documento', 'representante_documento', 'representante_cargo', 'representante_titulo',
            'representante2_nombre_completo', 'representante2_tipo_documento', 'representante2_documento', 'representante2_cargo', 'inmueble_direccion',
            'renta_fija', 'renta_negociable', 'renta_mensual', 'renta_minima', 'renta_maxima'];
        $template = new FormTemplate();
        $template->forceFill([
            'key' => OwnerIntakes::TEMPLATE_KEY.'-juridica-prueba', 'version' => $version, 'name' => 'PRUEBA · Contrato de propietario (empresa) ficticio', 'status' => 'activo',
            'signature_level' => 'simple', 'source' => 'panel', 'fictitious' => true,
            'body' => 'DOCUMENTO FICTICIO
{{propietario_razon_social}}, {{propietario_forma_juridica}} con CIF {{propietario_documento}}, domicilio social en {{propietario_domicilio_social}}'
                .'{{#propietario_datos_registrales}} e inscrita en el {{propietario_datos_registrales}}{{/propietario_datos_registrales}}. Representada por {{representante_nombre_completo}}'
                .' ({{representante_tipo_documento}} {{representante_documento}}), {{representante_cargo}}, según {{representante_titulo}}'
                .'{{#representante2_nombre_completo}} y por {{representante2_nombre_completo}} ({{representante2_tipo_documento}} {{representante2_documento}}), {{representante2_cargo}}{{/representante2_nombre_completo}}.'
                .'
{{Firma propietario;type=signature;role=Propietario}} '.($joint ? '{{Firma propietario 2;type=signature;role=PROPIETARIO_2}} ' : '').'{{Firma CLARTO;type=signature;role=CLARTO}}',
            'roles' => array_values(array_filter([['key' => 'propietario', 'label' => 'Representante', 'docuseal_role' => 'Propietario', 'from' => 'owner'],
                $joint ? ['key' => 'propietario_2', 'label' => 'Segundo representante', 'docuseal_role' => 'PROPIETARIO_2', 'from' => 'owner_2'] : null,
                ['key' => 'clarto', 'label' => 'CLARTO', 'docuseal_role' => 'CLARTO', 'from' => 'staff']])),
            'fields' => collect($keys)->map(fn (string $k): array => ['key' => $k, 'label' => $k, 'source' => '',
                'required' => in_array($k, ['propietario_razon_social', 'propietario_documento', 'representante_nombre_completo'], true), 'role' => 'propietario'])->values()->all(),
        ])->save();

        return $template;
    }

    /**
     * A fictitious active owner contract form (panel text) with the keys of the v0.4 model, all without a source:
     * they read Signing's «contrato» group by their own name.
     */
    private function template(string $key = OwnerIntakes::TEMPLATE_KEY.'-prueba'): FormTemplate
    {
        $keys = ['propietario_nombre', 'propietario_apellido1', 'propietario_apellido2', 'propietario_tipo_documento', 'propietario_documento', 'propietario_direccion',
            'propietario_cp', 'propietario_municipio', 'propietario_provincia', 'propietario_pais', 'propietario_email', 'propietario_telefono', 'inmueble_tipo',
            'inmueble_direccion', 'inmueble_cp', 'inmueble_municipio', 'inmueble_provincia', 'referencia_catastral', 'gastos_incluidos', 'renta_fija',
            'renta_negociable', 'renta_mensual', 'renta_minima', 'renta_maxima', 'clarto_razon_social', 'fecha_firma'];
        $template = new FormTemplate();
        $template->forceFill([
            'key' => $key, 'version' => 1, 'name' => 'PRUEBA · Contrato de propietario ficticio', 'status' => 'activo',
            'signature_level' => 'simple', 'source' => 'panel', 'fictitious' => true,
            'body' => "DOCUMENTO FICTICIO\n{{propietario_nombre}} {{propietario_apellido1}} {{propietario_apellido2}} ({{propietario_tipo_documento}} {{propietario_documento}}), {{propietario_pais}}. "
                .'{{inmueble_tipo}} en {{inmueble_direccion}}, {{inmueble_provincia}}, RC {{referencia_catastral}}.'
                .'{{#renta_fija}}Renta {{renta_mensual}} €.{{/renta_fija}}{{#renta_negociable}}Renta entre {{renta_minima}} y {{renta_maxima}} €.{{/renta_negociable}} Gastos: {{gastos_incluidos}}.'
                ."\n{{Firma propietario;type=signature;role=Propietario}} {{Firma CLARTO;type=signature;role=CLARTO}}",
            'roles' => [['key' => 'propietario', 'label' => 'Propietario/a', 'docuseal_role' => 'Propietario', 'from' => 'owner'],
                ['key' => 'clarto', 'label' => 'CLARTO', 'docuseal_role' => 'CLARTO', 'from' => 'staff']],
            'fields' => collect($keys)->map(fn (string $k): array => ['key' => $k, 'label' => $k, 'source' => '',
                'required' => in_array($k, ['propietario_nombre', 'propietario_documento', 'inmueble_direccion'], true), 'role' => 'propietario'])->values()->all(),
        ])->save();

        return $template;
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  array<string, string>  $server
     */
    private function http(string $method, string $path, array $params = [], array $server = []): Response
    {
        $request = Request::create($path, $method, $params, [], [], $server + ['REMOTE_ADDR' => '203.0.113.'.random_int(1, 250), 'HTTP_USER_AGENT' => 'Prueba CLARTO',
            'HTTP_ACCEPT_LANGUAGE' => 'es-ES,es;q=0.9', 'HTTP_HOST' => 'panel.prueba', 'HTTPS' => 'on']);   // Request::create() would say «en-us»

        $locale = app()->getLocale();
        try {
            return app(Kernel::class)->handle($request);
        } finally {
            app()->setLocale($locale);   // the page sets its own language; the checks read Spanish
        }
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
