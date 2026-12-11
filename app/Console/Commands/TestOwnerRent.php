<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Filament\Owners\Pages\EditOwner;
use App\Filament\Owners\Pages\ViewOwner;
use App\Filament\Resources\FormTemplateResource;
use App\Models\User;
use App\Owners\OwnerProfile;
use App\Signing\DocxPdf;
use App\Signing\FormTemplate;
use App\Signing\Signing;
use Filament\Facades\Filament;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\RealEstate\Parties\Application\CreateParty;
use Livewire\Livewire;
use Throwable;
use ZipArchive;

/**
 * Owner file → «Renta del alquiler»: fixed price or negotiable between a minimum and a maximum, saved from the owner
 * form as a person would, and its keys in the signing context and in a Word template's conditional blocks. A
 * fictitious owner and user in a rolled-back transaction: nothing is kept, nothing is sent.
 *
 *   php artisan clarto:propietario-renta-prueba
 */
final class TestOwnerRent extends Command
{
    protected $signature = 'clarto:propietario-renta-prueba';

    protected $description = 'Test the owner rent selector (fixed / negotiable) and its signing keys (nothing is kept)';

    /** The rent clause of the owner contract model (v0.3), as the Word template carries it. */
    private const CLAUSE = '{{#renta_fija}}La renta solicitada será de {{renta_mensual}} € mensuales.{{/renta_fija}}'
        .'{{#renta_negociable}}La PROPIEDAD autoriza a CLARTO a negociar la renta entre un mínimo de {{renta_minima}} € y un máximo de {{renta_maxima}} € mensuales.{{/renta_negociable}}';

    private int $pass = 0;

    private int $fail = 0;

    public function handle(): int
    {
        $this->check('columnas de la renta en clarto_owner_profiles', Schema::hasColumns('clarto_owner_profiles', ['rent_mode', 'rent_fixed', 'rent_min', 'rent_max']));
        $this->check('las 6 rutas de la renta se ofrecen en los formularios de firma', array_diff(['propietario.perfil.rent_mode', 'propietario.perfil.renta_fija',
            'propietario.perfil.renta_negociable', 'propietario.perfil.renta_mensual', 'propietario.perfil.renta_minima', 'propietario.perfil.renta_maxima'], FormTemplateResource::SOURCES) === []);

        DB::beginTransaction();
        try {
            $this->scenarios();
        } catch (Throwable $e) {
            $this->check('sin errores inesperados', false, $e::class.': '.$e->getMessage().' @ '.basename($e->getFile()).':'.$e->getLine());
        } finally {
            DB::rollBack();
        }

        $this->line(sprintf('RESULT: %d passed, %d failed (fictitious owner and user; database rolled back)', $this->pass, $this->fail));

        return $this->fail === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function scenarios(): void
    {
        $team = Team::query()->oldest()->firstOrFail();
        $user = $this->superAdmin($team);
        $owner = app(CreateParty::class)->handle($team->getKey(), (int) $user->getKey(), ['type' => 'vendor', 'name' => 'Rosa Ficticia Renta', 'email' => null, 'phone' => null]);
        OwnerProfile::for($owner)->fill(['first_name' => 'Rosa', 'last_name' => 'Ficticia'])->save();
        $profile = fn (): OwnerProfile => OwnerProfile::query()->where('party_id', $owner->getKey())->firstOrFail();

        // ── Model: only the amounts of the chosen mode are kept ────────────────────────────────────────────────
        $p = $profile();
        $this->check('sin modo elegido: ninguna clave de renta', array_filter($p->rentTerms()) === []);
        $p->fill(['rent_mode' => 'negociable', 'rent_fixed' => 900, 'rent_min' => 650, 'rent_max' => 750])->save();
        $this->check('negociable: se guardan mínimo y máximo, no la renta fija', $profile()->rent_fixed === null && (float) $profile()->rent_min === 650.0 && (float) $profile()->rent_max === 750.0);
        $p->fill(['rent_mode' => 'fija', 'rent_fixed' => 700])->save();
        $this->check('pasar a precio fijo borra la horquilla', (float) $profile()->rent_fixed === 700.0 && $profile()->rent_min === null && $profile()->rent_max === null);

        // ── Owner form, as a person would ──────────────────────────────────────────────────────────────────────
        Auth::guard('web')->setUser($user);
        setPermissionsTeamId($team->getKey());
        Filament::setCurrentPanel('admin');
        Filament::setTenant($team, isQuiet: true);
        $form = fn () => Livewire::test(EditOwner::class, ['record' => $owner->getKey()]);

        $html = (string) $form()->html();
        $this->check('la ficha enseña el selector con «Precio fijo» y «Negociable»', str_contains($html, e(__('propietarios.sections.rent')))
            && str_contains($html, e(__('propietarios.rent_modes.fija'))) && str_contains($html, e(__('propietarios.rent_modes.negociable'))));
        $f = $form();
        $this->check('precio fijo: solo se pide la renta mensual', $f->get('data.clartoOwnerProfile.rent_mode') === 'fija'
            && str_contains((string) $f->html(), e(__('propietarios.fields.rent_fixed'))) && ! str_contains((string) $f->html(), e(__('propietarios.fields.rent_min'))));

        $f = $form()->set('data.clartoOwnerProfile.rent_mode', 'negociable');
        $this->check('negociable: se piden mínimo y máximo, no la renta mensual', str_contains((string) $f->html(), e(__('propietarios.fields.rent_min')))
            && str_contains((string) $f->html(), e(__('propietarios.fields.rent_max'))) && ! str_contains((string) $f->html(), e(__('propietarios.fields.rent_fixed'))));
        $f->set('data.clartoOwnerProfile.rent_min', 800)->set('data.clartoOwnerProfile.rent_max', 700)->call('save');
        $this->check('mínimo mayor que el máximo: no se guarda y lo explica', $f->errors()->has('data.clartoOwnerProfile.rent_min')
            && in_array(__('propietarios.validation.rent_range'), $f->errors()->get('data.clartoOwnerProfile.rent_min'), true) && $profile()->rent_mode === 'fija',
            json_encode($f->errors()->toArray(), JSON_UNESCAPED_UNICODE));

        $f = $form()->set('data.clartoOwnerProfile.rent_mode', 'negociable')->set('data.clartoOwnerProfile.rent_max', null)->call('save');
        $this->check('negociable sin máximo: obligatorio', $f->errors()->has('data.clartoOwnerProfile.rent_max') && $profile()->rent_mode === 'fija');

        $f = $form()->set('data.clartoOwnerProfile.rent_mode', 'negociable')->set('data.clartoOwnerProfile.rent_min', 750)->set('data.clartoOwnerProfile.rent_max', 750)->call('save');
        $this->check('mínimo igual al máximo: se acepta', $f->errors()->isEmpty() && $profile()->rent_mode === 'negociable' && (float) $profile()->rent_min === 750.0,
            json_encode($f->errors()->toArray(), JSON_UNESCAPED_UNICODE));

        $f = $form()->set('data.clartoOwnerProfile.rent_mode', 'negociable')->set('data.clartoOwnerProfile.rent_min', 1100)->set('data.clartoOwnerProfile.rent_max', 1250.5)->call('save');
        $this->check('negociable 1.100–1.250,50 € guardado desde la ficha', $f->errors()->isEmpty() && (float) $profile()->rent_min === 1100.0 && (float) $profile()->rent_max === 1250.5
            && $profile()->rent_fixed === null, json_encode($f->errors()->toArray(), JSON_UNESCAPED_UNICODE));

        // ── Signing context and the Word template's blocks ─────────────────────────────────────────────────────
        $template = new FormTemplate(['fields' => array_map(fn (string $k): array => ['key' => $k, 'label' => $k, 'source' => 'propietario.perfil.'.$k, 'required' => false],
            ['renta_fija', 'renta_negociable', 'renta_mensual', 'renta_minima', 'renta_maxima'])]);
        $values = Signing::prefill($template, Signing::context($owner->fresh(), null, null))['values'];
        $this->check('firma (negociable): renta_negociable, mínimo y máximo; renta_fija y renta_mensual vacías', $values['renta_fija'] === null && $values['renta_mensual'] === null
            && $values['renta_negociable'] === __('propietarios.rent_modes.negociable') && $values['renta_minima'] === '1.100' && $values['renta_maxima'] === '1.250,50',
            json_encode($values, JSON_UNESCAPED_UNICODE));
        $text = DocxPdf::text(DocxPdf::fill($this->docx(self::CLAUSE), $values, [], []));
        $this->check('Word (negociable): solo el párrafo de la horquilla', str_contains($text, 'entre un mínimo de 1.100 € y un máximo de 1.250,50 €') && ! str_contains($text, 'renta solicitada')
            && ! str_contains($text, '{{'), $text);

        $f = $form()->set('data.clartoOwnerProfile.rent_mode', 'fija')->set('data.clartoOwnerProfile.rent_fixed', 850)->call('save');
        $values = Signing::prefill($template, Signing::context($owner->fresh(), null, null))['values'];
        $this->check('firma (precio fijo): renta_fija y renta_mensual; la horquilla vacía', $f->errors()->isEmpty() && $values['renta_fija'] === __('propietarios.rent_modes.fija')
            && $values['renta_mensual'] === '850' && $values['renta_negociable'] === null && $values['renta_minima'] === null && $values['renta_maxima'] === null,
            json_encode($values, JSON_UNESCAPED_UNICODE));
        $text = DocxPdf::text(DocxPdf::fill($this->docx(self::CLAUSE), $values, [], []));
        $this->check('Word (precio fijo): solo el párrafo de la renta fija', str_contains($text, 'La renta solicitada será de 850 € mensuales.') && ! str_contains($text, 'negociar')
            && ! str_contains($text, '{{'), $text);
        $view = (string) Livewire::test(ViewOwner::class, ['record' => $owner->getKey()])->html();
        $this->check('la vista de la ficha resume la renta («Precio fijo: 850 €»)', str_contains($view, e(__('propietarios.rent_modes.fija').': 850 €')));
        $this->check('el contexto de firma nunca lleva el IBAN', ! array_key_exists('iban', (array) data_get(Signing::context($owner->fresh(), null, null), 'propietario.perfil')));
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
