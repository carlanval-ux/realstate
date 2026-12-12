<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Filament\Owners\Pages\ViewOwner;
use App\Filament\Resources\FormTemplateResource;
use App\Models\PropertyTerms;
use App\Models\User;
use App\Owners\OwnerProfile;
use App\Signing\DocxPdf;
use App\Signing\FormTemplate;
use App\Signing\Signing;
use Filament\Facades\Filament;
use Filament\Schemas\Components\Actions;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\RealEstate\Instructions\Models\Instruction;
use Liberu\RealEstate\Parties\Application\CreateParty;
use Liberu\RealEstate\Properties\Models\City;
use Liberu\RealEstate\Properties\Models\Property;
use Liberu\RealEstate\PropertiesFilament\Resources\PropertyResource\Pages\EditProperty;
use Livewire\Livewire;
use Throwable;
use ZipArchive;

/**
 * Owner contract data: the owner's full address, «Añadir inmueble» from the owner file (property + cadastral
 * reference + rent + mandate), the rent selector (fixed / negotiable) in the property form, and the keys the owner
 * contract's Word template reads. A fictitious owner, user and property in a rolled-back transaction: nothing is
 * kept, nothing is sent.
 *
 *   php artisan clarto:propietario-renta-prueba
 */
final class TestOwnerRent extends Command
{
    protected $signature = 'clarto:propietario-renta-prueba';

    protected $description = 'Test the owner contract data: address, add property, cadastral reference, rent and sale mandate (nothing is kept)';

    /** Parts of the owner contract model (v0.3) that read these keys, as the Word template carries them. */
    /** The sale mandate's variable parts, as in CLARTO_Contrato_encargo_venta_persona_fisica_v0.2. */
    private const SALE_CLAUSE = '{{#venta_exclusiva}}En exclusiva. {{/venta_exclusiva}}{{#venta_sin_exclusiva}}Sin exclusividad. {{/venta_sin_exclusiva}}'
        .'Precio {{precio_venta}} €, comisión {{venta_comision_pct}} % ({{venta_comision_importe}} €), {{venta_duracion_meses}} meses, '
        .'{{#venta_prorroga_automatica}}prórroga automática.{{/venta_prorroga_automatica}}{{#venta_prorroga_escrita}}prórroga solo por escrito.{{/venta_prorroga_escrita}}';

    private const CLAUSE = 'Domicilio: {{propietario_domicilio}}. Inmueble: {{direccion_inmueble}}, referencia catastral {{referencia_catastral}}. '
        .'{{#renta_fija}}La renta solicitada será de {{renta_mensual}} € mensuales.{{/renta_fija}}'
        .'{{#renta_negociable}}La PROPIEDAD autoriza a CLARTO a negociar la renta entre un mínimo de {{renta_minima}} € y un máximo de {{renta_maxima}} € mensuales.{{/renta_negociable}}';

    /** Template field => data source, as the form will be set up in «Formularios». */
    private const FIELDS = ['propietario_domicilio' => 'propietario.domicilio', 'direccion_inmueble' => 'inmueble.domicilio', 'referencia_catastral' => 'inmueble.referencia_catastral',
        'renta_fija' => 'inmueble.renta_fija', 'renta_negociable' => 'inmueble.renta_negociable', 'renta_mensual' => 'inmueble.renta_mensual',
        'renta_minima' => 'inmueble.renta_minima', 'renta_maxima' => 'inmueble.renta_maxima'];

    /** Real-format references (control letters checked by hand against the Catastro algorithm). */
    private const RC = '9872023VH5797S0001WX';

    private const RC2 = '2749704YJ0624N0001DI';

    private int $pass = 0;

    private int $fail = 0;

    public function handle(): int
    {
        $this->check('tabla clarto_property_terms con catastro, renta y acuerdo de venta', Schema::hasColumns('clarto_property_terms', ['property_id', 'cadastral_reference', 'rent_mode', 'rent_fixed', 'rent_min', 'rent_max',
            'sale_mandate', 'sale_months', 'sale_renewal', 'sale_commission_pct', 'sale_price']));
        $this->check('las rutas nuevas se ofrecen en los formularios de firma', array_diff(array_values(self::FIELDS) + ['x' => 'propietario.domicilio_fiscal', 'y' => 'propietario.domicilio_postal'], FormTemplateResource::SOURCES) === []);
        $this->check('referencia catastral: 20 caracteres con sus letras de control', PropertyTerms::isValidCadastral(self::RC) && PropertyTerms::isValidCadastral(self::RC2)
            && PropertyTerms::isValidCadastral('9872023 vh5797s 0001 wx') && ! PropertyTerms::isValidCadastral('9872023VH5797S0001WY')
            && ! PropertyTerms::isValidCadastral('9872023VH5797S0001W') && ! PropertyTerms::isValidCadastral('9872023VH5797S0001WX1'));

        DB::beginTransaction();
        try {
            $this->scenarios();
        } catch (Throwable $e) {
            $this->check('sin errores inesperados', false, $e::class.': '.$e->getMessage().' @ '.basename($e->getFile()).':'.$e->getLine());
        } finally {
            DB::rollBack();
        }

        $this->line(sprintf('RESULT: %d passed, %d failed (fictitious owner, user and property; database rolled back)', $this->pass, $this->fail));

        return $this->fail === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function scenarios(): void
    {
        $team = Team::query()->oldest()->firstOrFail();
        $user = $this->superAdmin($team);
        $owner = app(CreateParty::class)->handle($team->getKey(), (int) $user->getKey(), ['type' => 'vendor', 'name' => 'Rosa Ficticia Renta', 'email' => null, 'phone' => null]);
        OwnerProfile::for($owner)->fill(['first_name' => 'Rosa', 'last_name' => 'Ficticia', 'fiscal_address' => 'Calle Ficticia 7, 3.º', 'fiscal_postal_code' => '46500',
            'fiscal_city' => 'Sagunto', 'fiscal_province' => 'Valencia/València', 'fiscal_country' => 'ES', 'postal_same_as_fiscal' => true])->save();
        $profile = OwnerProfile::query()->where('party_id', $owner->getKey())->firstOrFail();

        // ── 1. The owner's full address ───────────────────────────────────────────────────────────────────────
        $ctx = Signing::context($owner->fresh(), null, null);
        $this->check('propietario.domicilio: calle, CP, población y provincia (no solo la calle)', data_get($ctx, 'propietario.domicilio') === 'Calle Ficticia 7, 3.º, 46500 Sagunto, Valencia/València'
            && data_get($ctx, 'propietario.domicilio_fiscal') === data_get($ctx, 'propietario.domicilio'), (string) data_get($ctx, 'propietario.domicilio'));
        $profile->fill(['postal_same_as_fiscal' => false, 'postal_address' => 'Apartado 12', 'postal_postal_code' => '28001', 'postal_city' => 'Madrid', 'postal_province' => 'Madrid', 'postal_country' => 'ES'])->save();
        $ctx = Signing::context($owner->fresh(), null, null);
        $this->check('con dirección postal distinta: domicilio = la postal; domicilio_fiscal sigue siendo la fiscal', data_get($ctx, 'propietario.domicilio') === 'Apartado 12, 28001 Madrid, Madrid'
            && str_starts_with((string) data_get($ctx, 'propietario.domicilio_fiscal'), 'Calle Ficticia 7') && data_get($ctx, 'propietario.domicilio_postal') === 'Apartado 12, 28001 Madrid, Madrid');
        $profile->fill(['postal_same_as_fiscal' => true])->save();

        // ── 2. «Añadir inmueble» from the owner file ──────────────────────────────────────────────────────────
        Auth::guard('web')->setUser($user);
        setPermissionsTeamId($team->getKey());
        Filament::setCurrentPanel('admin');
        Filament::setTenant($team, isQuiet: true);
        $page = Livewire::test(ViewOwner::class, ['record' => $owner->getKey()]);
        $this->check('la pestaña Inmuebles tiene «Añadir inmueble»', str_contains((string) $page->html(), e(__('propietarios.add_property'))));
        $key = $page->instance()->getSchema('infolist')?->getComponent(fn (mixed $c): bool => $c instanceof Actions && $c->getKey(isAbsolute: false) === 'owner_property_actions')?->getKey();
        $add = function (array $data) use ($owner, $key) {
            $p = Livewire::test(ViewOwner::class, ['record' => $owner->getKey()])->call('mountAction', 'add_property', [], ['schemaComponent' => $key]);
            foreach ($data as $field => $value) {
                $p->set('mountedActions.0.data.'.$field, $value);
            }

            return $p->call('callMountedAction');
        };
        $base = ['property_type' => 'apartment', 'deal_type' => 'rent', 'address' => 'Calle Ficticia Renta 5, 2.º B', 'postal_code' => '46500', 'city_ine' => '46220'];
        $count = fn (): int => OwnerProfile::propertyIds($owner)->count();
        $before = $count();

        $p = $add($base + ['cadastral_reference' => '9872023VH5797S0001WY', 'rent_mode' => 'fija', 'rent_fixed' => 800]);
        $this->check('referencia catastral con letras de control erróneas: no se crea nada', $p->errors()->has('mountedActions.0.data.cadastral_reference') && $count() === $before,
            json_encode($p->errors()->toArray(), JSON_UNESCAPED_UNICODE));
        $p = $add($base + ['cadastral_reference' => self::RC, 'rent_mode' => 'negociable', 'rent_min' => 900, 'rent_max' => 800]);
        $this->check('renta mínima mayor que la máxima: no se crea nada y lo explica', in_array(__('propietarios.validation.rent_range'), $p->errors()->get('mountedActions.0.data.rent_min'), true) && $count() === $before,
            json_encode($p->errors()->toArray(), JSON_UNESCAPED_UNICODE));
        $p = $add($base + ['cadastral_reference' => '9872023 vh5797s 0001 wx', 'rent_mode' => 'negociable', 'rent_min' => 1100, 'rent_max' => 1250.5]);
        $property = Property::query()->whereIn('id', OwnerProfile::propertyIds($owner))->latest('id')->first();
        $instruction = $property ? Instruction::query()->where('property_id', $property->getKey())->where('party_id', $owner->getKey())->first() : null;
        $this->check('alta correcta: inmueble en alquiler + encargo que lo une al propietario', $p->errors()->isEmpty() && $count() === $before + 1 && $property?->address === 'Calle Ficticia Renta 5, 2.º B'
            && ($property->deal_type?->value ?? $property->deal_type) === 'rent' && $property->city?->ine_code === '46220' && $instruction !== null
            && str_contains((string) $instruction->subject, $property->reference()), json_encode($p->errors()->toArray(), JSON_UNESCAPED_UNICODE));
        $terms = $property?->clartoTerms()->first();
        $this->check('catastro normalizado y horquilla 1.100–1.250,50 € guardados con el inmueble', $terms?->cadastral_reference === self::RC && $terms->rent_mode === 'negociable'
            && (float) $terms->rent_min === 1100.0 && (float) $terms->rent_max === 1250.5 && $terms->rent_fixed === null);

        $html = (string) Livewire::test(ViewOwner::class, ['record' => $owner->getKey()])->html();
        $sign = e(\App\Filament\Pages\SendForSignature::getUrl(['propietario' => $owner->getKey(), 'inmueble' => $property?->getKey()]));
        $this->check('la ficha lista el inmueble con su renta, acceso a editarlo y «Preparar documento para firma» con propietario e inmueble',
            str_contains($html, e('Negociable: 1.100 € – 1.250,50 €')) && str_contains($html, $sign) && str_contains($html, e(\Liberu\RealEstate\PropertiesFilament\Resources\PropertyResource::getUrl('edit', ['record' => $property]))));

        // ── 3. The rent selector in the property form ─────────────────────────────────────────────────────────
        $form = fn () => Livewire::test(EditProperty::class, ['record' => $property->getKey()]);
        $f = $form();
        $this->check('el inmueble enseña catastro y renta en su ficha', str_contains((string) $f->html(), e(__('propietarios.sections.mandate_terms')))
            && $f->get('data.clartoTerms.cadastral_reference') === self::RC && $f->get('data.clartoTerms.rent_mode') === 'negociable');
        $propertyHtml = (string) $f->html();
        $this->check('«Preparar documento para firma» del inmueble abre con su propietario', str_contains($propertyHtml, 'inmueble='.$property->getKey().'&amp;propietario='.$owner->getKey()));
        $f->set('data.clartoTerms.rent_min', 1300)->call('save');
        $this->check('ficha del inmueble: mínimo mayor que el máximo, no se guarda', $f->errors()->has('data.clartoTerms.rent_min') && (float) $property->clartoTerms()->first()->rent_min === 1100.0);
        $f = $form()->set('data.clartoTerms.rent_mode', 'fija')->set('data.clartoTerms.rent_fixed', 850)->set('data.clartoTerms.cadastral_reference', self::RC2)->call('save');
        $terms = $property->clartoTerms()->first();
        $this->check('ficha del inmueble: pasar a precio fijo 850 € borra la horquilla', $f->errors()->isEmpty() && $terms->rent_mode === 'fija' && (float) $terms->rent_fixed === 850.0
            && $terms->rent_min === null && $terms->rent_max === null && $terms->cadastral_reference === self::RC2, json_encode($f->errors()->toArray(), JSON_UNESCAPED_UNICODE));

        // ── 4. Signing keys and the Word template's blocks ────────────────────────────────────────────────────
        $template = new FormTemplate(['fields' => collect(self::FIELDS)->map(fn (string $source, string $key): array => ['key' => $key, 'label' => $key, 'source' => $source, 'required' => false])->values()->all()]);
        $values = Signing::prefill($template, Signing::context($owner->fresh(), $property->fresh(), null))['values'];
        $this->check('firma (precio fijo): domicilio, dirección completa del inmueble, catastro y renta mensual', $values['propietario_domicilio'] === 'Calle Ficticia 7, 3.º, 46500 Sagunto, Valencia/València'
            && str_starts_with((string) $values['direccion_inmueble'], 'Calle Ficticia Renta 5, 2.º B, 46500') && $values['referencia_catastral'] === self::RC2
            && $values['renta_fija'] === __('propietarios.rent_modes.fija') && $values['renta_mensual'] === '850' && $values['renta_negociable'] === null && $values['renta_minima'] === null,
            json_encode($values, JSON_UNESCAPED_UNICODE));
        $text = DocxPdf::text(DocxPdf::fill($this->docx(self::CLAUSE), $values, [], []));
        $this->check('Word (precio fijo): solo el párrafo de la renta fija y sin huecos', str_contains($text, 'La renta solicitada será de 850 € mensuales.') && ! str_contains($text, 'negociar')
            && str_contains($text, 'referencia catastral '.self::RC2) && ! str_contains($text, '{{'), $text);

        // Signing from the property alone: the owner comes from its mandate.
        $form()->set('data.clartoTerms.rent_mode', 'negociable')->set('data.clartoTerms.rent_min', 700)->set('data.clartoTerms.rent_max', 750)->call('save');
        $values = Signing::prefill($template, Signing::context(null, $property->fresh(), null))['values'];
        $text = DocxPdf::text(DocxPdf::fill($this->docx(self::CLAUSE), $values, [], []));
        $this->check('Word (negociable, desde el inmueble): el propietario sale de su encargo y solo queda la horquilla', $values['propietario_domicilio'] !== null
            && str_contains($text, 'entre un mínimo de 700 € y un máximo de 750 €') && ! str_contains($text, 'renta solicitada') && ! str_contains($text, '{{'), $text);
        $this->check('el contexto de firma nunca lleva el IBAN', ! array_key_exists('iban', (array) data_get(Signing::context($owner->fresh(), null, null), 'propietario.perfil')));

        // ── 5. «Configuración acuerdo de venta»: a property for sale and its mandate terms ─────────────────────
        $p = $add(['property_type' => 'house', 'deal_type' => 'sale', 'address' => 'Calle Ficticia Venta 9', 'postal_code' => '46500', 'city_ine' => '46220',
            'cadastral_reference' => self::RC, 'sale_mandate' => 'exclusiva', 'sale_months' => 6, 'sale_renewal' => 'automatica', 'sale_price' => 185000, 'sale_commission_pct' => 4]);
        $forSale = Property::query()->whereIn('id', OwnerProfile::propertyIds($owner))->where('address', 'Calle Ficticia Venta 9')->first();
        $terms = $forSale?->clartoTerms()->first();
        $this->check('alta en venta: el inmueble, su encargo de venta y el acuerdo (exclusiva, 6 meses, prórroga automática, 185.000 €, 4 %)', $p->errors()->isEmpty() && $forSale !== null
            && ($forSale->deal_type?->value ?? $forSale->deal_type) === 'sale' && $terms?->sale_mandate === 'exclusiva' && $terms->sale_months === 6 && $terms->sale_renewal === 'automatica'
            && (float) $terms->sale_price === 185000.0 && (float) $terms->sale_commission_pct === 4.0 && $terms->rent_mode === null && $terms->saleCommission() === '7400.00'
            && str_contains((string) Instruction::query()->where('property_id', $forSale->getKey())->value('subject'), __('propietarios.mandate_subject_sale', ['reference' => $forSale->reference()])),
            json_encode($p->errors()->toArray(), JSON_UNESCAPED_UNICODE));
        $p = $add(['property_type' => 'house', 'deal_type' => 'sale', 'address' => 'Calle Ficticia Venta 11', 'sale_commission_pct' => 150]);
        $this->check('comisión de más del 100 %: no se crea nada', $p->errors()->has('mountedActions.0.data.sale_commission_pct')
            && ! Property::query()->where('address', 'Calle Ficticia Venta 11')->exists());
        $html = (string) Livewire::test(ViewOwner::class, ['record' => $owner->getKey()])->html();
        $this->check('la ficha lista el inmueble en venta con precio, % (importe) y exclusiva', str_contains($html, e('Venta: 185.000 € · 4 % (7.400 €) · Exclusiva')));
        $f = Livewire::test(EditProperty::class, ['record' => $forSale->getKey()]);
        $saleHtml = (string) $f->html();
        $this->check('el inmueble en venta enseña «Configuración acuerdo de venta» con el importe calculado, y no la renta', str_contains($saleHtml, e(__('propietarios.sale_settings')))
            && str_contains($saleHtml, '7.400,00 €') && ! str_contains($saleHtml, e(__('propietarios.fields.rent_mode'))) && $f->get('data.clartoTerms.sale_price') == 185000);
        $f->set('data.clartoTerms.sale_mandate', 'sin_exclusiva')->set('data.clartoTerms.sale_renewal', 'escrita')->set('data.clartoTerms.sale_price', 200000)
            ->set('data.clartoTerms.sale_commission_pct', 3.5)->call('save');
        $terms = $forSale->clartoTerms()->first();
        $this->check('ficha del inmueble: pasar a sin exclusiva, prórroga escrita, 200.000 € y 3,5 % se guarda', $f->errors()->isEmpty() && $terms->sale_mandate === 'sin_exclusiva'
            && $terms->sale_renewal === 'escrita' && (float) $terms->sale_price === 200000.0 && $terms->saleCommission() === '7000.00', json_encode($f->errors()->toArray(), JSON_UNESCAPED_UNICODE));

        $sale = new FormTemplate(['fields' => collect(PropertyTerms::SALE_KEYS)->map(fn (string $k): array => ['key' => $k, 'label' => $k, 'required' => false])->all()]);
        $values = Signing::prefill($sale, Signing::context($owner->fresh(), $forSale->fresh(), null))['values'];
        $text = DocxPdf::text(DocxPdf::fill($this->docx(self::SALE_CLAUSE), $values, [], []));
        $this->check('firma (venta): las claves del contrato salen del acuerdo y el Word deja solo los bloques que aplican', $values['precio_venta'] === '200.000'
            && $values['venta_comision_pct'] === '3,50' && $values['venta_comision_importe'] === '7.000' && $values['venta_duracion_meses'] === '6' && $values['venta_exclusiva'] === null
            && str_contains($text, 'Sin exclusividad. Precio 200.000 €, comisión 3,50 % (7.000 €), 6 meses, prórroga solo por escrito.')
            && ! str_contains($text, 'En exclusiva') && ! str_contains($text, 'automática') && ! str_contains($text, '{{'), $text);
    }

    /** A fictitious super admin of the team (signing and owner screens are for administrators). */
    private function superAdmin(Team $team): User
    {
        $user = User::withoutEvents(fn () => User::query()->forceCreate(['name' => 'Prueba Renta', 'email' => 'prueba-renta-'.bin2hex(random_bytes(5)).'@example.com',
            'password' => bcrypt(bin2hex(random_bytes(16))), 'locale' => 'es', 'email_verified_at' => now(), 'current_team_id' => $team->getKey()]));
        DB::table('team_user')->insert(['team_id' => $team->getKey(), 'user_id' => $user->getKey(), 'role' => 'editor', 'created_at' => now(), 'updated_at' => now()]);
        $role = (string) config('filament-shield.super_admin.name', 'super_admin');
        $roleId = DB::table('roles')->where(['team_id' => $team->getKey(), 'name' => $role, 'guard_name' => 'web'])->value('id')
            ?? DB::table('roles')->insertGetId(['team_id' => $team->getKey(), 'name' => $role, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('model_has_roles')->insert(['role_id' => $roleId, 'model_type' => $user->getMorphClass(), 'model_id' => $user->getKey(), 'team_id' => $team->getKey()]);

        return $user;
    }

    /** A minimal Word document with one paragraph. */
    private function docx(string $text): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'renta-docx-');
        $zip = new ZipArchive;
        $zip->open($tmp, ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
        $zip->addFromString('word/document.xml', '<?xml version="1.0" encoding="UTF-8"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            .'<w:body><w:p><w:r><w:t xml:space="preserve">'.htmlspecialchars($text, ENT_XML1).'</w:t></w:r></w:p></w:body></w:document>');
        $zip->close();
        $docx = (string) file_get_contents($tmp);
        @unlink($tmp);

        return $docx;
    }

    private function check(string $label, bool $ok, string $detail = ''): void
    {
        $ok ? $this->pass++ : $this->fail++;
        $this->line(($ok ? 'PASS  ' : 'FAIL  ').$label.(! $ok && $detail !== '' ? '  ['.$detail.']' : ''));
    }
}
