<?php

use App\Filament\Owners\Pages\CreateOwner;
use App\Filament\Owners\Pages\EditOwner;
use App\Filament\Owners\Pages\ViewOwner;
use App\Filament\Resources\FormTemplateResource\Pages\EditFormTemplate;
use App\Models\User;
use App\Owners\OwnerProfile;
use App\Signing\DocxPdf;
use App\Signing\DocxText;
use App\Signing\FormTemplate;
use App\Signing\Signing;
use App\Signing\SigningFailed;
use App\Signing\TemplateEditor;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\RealEstate\Parties\Models\Party;
use Livewire\Livewire;
use Tests\Support\TransferDocx;

beforeEach(function () {
    app()->setLocale('es');
    Storage::fake(config('firma.disk'));
    $this->team = Team::factory()->create(['user_id' => User::factory()->create()->id]);
    $this->admin = User::factory()->create();
    $role = DB::table('roles')->where('team_id', $this->team->id)->where('name', 'super_admin')->value('id')
        ?? DB::table('roles')->insertGetId(['team_id' => $this->team->id, 'name' => 'super_admin', 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('model_has_roles')->insertOrIgnore(['role_id' => $role, 'model_type' => $this->admin->getMorphClass(), 'model_id' => $this->admin->id, 'team_id' => $this->team->id]);
    $this->team->users()->syncWithoutDetaching([$this->admin->id => ['role' => 'editor']]);
    $this->admin->forceFill(['current_team_id' => $this->team->id])->save();
    $this->actingAs($this->admin->fresh());
    setPermissionsTeamId($this->team->id);
    Filament::setCurrentPanel('admin');
    Filament::setTenant($this->team, isQuiet: true);

    // An invented owner with those co-owners.
    $this->owner = function (array $coOwners = [], array $more = []): Party {
        $party = Party::query()->create(['team_id' => $this->team->id, 'created_by' => $this->admin->id, 'type' => 'vendor', 'name' => 'Ana Ficticia Uno', 'email' => 'ana@example.com', 'phone' => '+34600000001']);
        OwnerProfile::query()->create(['party_id' => $party->id, 'team_id' => $this->team->id, 'person_type' => 'fisica', 'source' => 'panel', 'first_name' => 'Ana', 'last_name' => 'Ficticia', 'second_last_name' => 'Uno',
            'tax_id_type' => 'nif', 'tax_id' => '33333333P', 'co_owners' => $coOwners, ...$more]);

        return $party;
    };
    $this->template = function (array $texts, array $more = []): FormTemplate {
        Storage::disk(config('firma.disk'))->put('firma/plantillas/ficticia.docx', TransferDocx::make($texts));
        $template = new FormTemplate();
        $template->forceFill(['key' => 'contrato-ficticio', 'version' => 1, 'name' => 'Contrato ficticio', 'status' => 'activo', 'signature_level' => 'simple', 'source' => 'docx', 'pdf_path' => 'firma/plantillas/ficticia.docx',
            'roles' => [['key' => 'propietario', 'label' => 'Titular', 'docuseal_role' => 'PROPIETARIO', 'from' => 'owner'], ['key' => 'propietario_2', 'label' => 'Titular 2', 'docuseal_role' => 'PROPIETARIO_2', 'from' => 'other', 'optional' => true]],
            'fields' => [['key' => 'propietario_nombre_completo', 'label' => 'Nombre', 'source' => '', 'required' => true]], ...$more])->save();

        return $template;
    };
});

const HOLDER = ['name' => 'Berta Ficticia Dos', 'tax_id' => '44444444A', 'email' => 'Berta@Example.com', 'phone' => '600000002', 'type' => 'usufructuario', 'share' => 50];

it('creates an owner with as many holders as needed, each with its kind and share', function () {
    Livewire::test(CreateOwner::class)->assertOk()->assertSee('Añadir titular')->assertSee('Titulares');

    $party = ($this->owner)([HOLDER, [...HOLDER, 'name' => 'Carla Ficticia', 'tax_id' => 'x1234567l', 'type' => 'inventado', 'share' => null], ['name' => ' ']], ['holder_type' => 'usufructuario', 'ownership_pct' => 50]);
    $profile = OwnerProfile::query()->where('party_id', $party->id)->sole();
    expect($profile->coOwners())->toHaveCount(2)
        ->and($profile->coOwners()['propietario_2'])->toMatchArray(['name' => 'Berta Ficticia Dos', 'tax_id' => '44444444A', 'email' => 'berta@example.com', 'type' => 'usufructuario', 'share' => 50.0])
        ->and($profile->coOwners()['propietario_3'])->toMatchArray(['tax_id' => 'X1234567L', 'type' => 'propietario', 'share' => null])
        ->and(DB::table('clarto_owner_profiles')->where('id', $profile->id)->value('co_owners'))->not->toContain('Berta');
    Livewire::test(ViewOwner::class, ['record' => $party->id])->assertOk()->assertSee('Berta Ficticia Dos')->assertSee('Usufructuario')->assertSee('50 %');
    $profile->update(['person_type' => 'juridica']);
    expect($profile->refresh()->co_owners)->toBeNull();
});

it('checks the holders in the form: nobody twice and no more than the whole of it', function () {
    $party = ($this->owner)([HOLDER]);
    $form = fn () => Livewire::test(EditOwner::class, ['record' => $party->id]);
    $path = 'data.clartoOwnerProfile';
    $page = $form();
    $rows = data_get($page->get('data'), 'clartoOwnerProfile.co_owners') ?? data_get($page->get('data'), 'co_owners');
    $path = data_get($page->get('data'), 'clartoOwnerProfile.co_owners') === null ? 'data' : $path;
    expect($rows)->toHaveCount(1);
    $id = array_key_first($rows);

    $page->set($path.'.ownership_pct', 60)->set($path.'.holder_type', 'usufructuario')->call('save');
    expect(collect($page->errors()->all())->implode(' '))->toContain('100');
    $page = $form();
    $id = array_key_first(data_get($page->get('data'), Str::after($path.'.co_owners', 'data.')));
    $page->set($path.'.co_owners.'.$id.'.tax_id', '33333333P')->call('save');
    expect(collect($page->errors()->all())->implode(' '))->toContain(__('propietarios.titulares.repetido'));
    $page = $form();
    $id = array_key_first(data_get($page->get('data'), Str::after($path.'.co_owners', 'data.')));
    $page->set($path.'.co_owners.'.$id.'.share', 40)->set($path.'.ownership_pct', 60)->call('save')->assertHasNoErrors();
    $profile = OwnerProfile::query()->where('party_id', $party->id)->sole();
    expect($profile->ownership_pct)->toBe(60.0)->and($profile->coOwners()['propietario_2']['share'])->toEqual(40)->and($profile->coOwners()['propietario_2']['tax_id'])->toBe('44444444A');
});

it('makes another holder the principal one without inheriting their consent', function () {
    $party = ($this->owner)([HOLDER], ['ownership_pct' => 50, 'marketing_consent_at' => now(), 'marketing_consent_channel' => 'web', 'iban' => null]);
    $profile = OwnerProfile::query()->where('party_id', $party->id)->sole();
    $profile->makePrincipal($profile->co_owners[0]['key'], ['first_name' => 'Berta', 'last_name' => 'Ficticia', 'second_last_name' => 'Dos']);
    $profile->refresh();
    expect($party->refresh()->only(['name', 'email']))->toBe(['name' => 'Berta Ficticia Dos', 'email' => 'berta@example.com'])
        ->and($profile->only(['tax_id', 'holder_type', 'ownership_pct', 'marketing_consent_at']))->toBe(['tax_id' => '44444444A', 'holder_type' => 'usufructuario', 'ownership_pct' => 50.0, 'marketing_consent_at' => null])
        ->and($profile->coOwners()['propietario_2'])->toMatchArray(['name' => 'Ana Ficticia Uno', 'tax_id' => '33333333P', 'email' => 'ana@example.com', 'type' => 'propietario', 'share' => 50.0]);
    expect(fn () => $profile->makePrincipal('no-existe', ['first_name' => 'X', 'last_name' => 'Y']))->toThrow(DomainException::class);
});

it('takes every holder to the contract, with a place to sign, and says nothing when there is only one', function () {
    $texts = ['{{propietario_nombre_completo}}{{#propietario_titularidad}}, {{propietario_titularidad}}{{/propietario_titularidad}}', '{{#propietario_2_nombre}}Y {{propietario_2_nombre}}, {{propietario_2_documento}}, {{propietario_2_titularidad}}{{/propietario_2_nombre}}',
        '{{Firma;type=signature;role=PROPIETARIO}}', '{{#propietario_2_nombre}}{{Firma 2;type=signature;role=PROPIETARIO_2}}{{/propietario_2_nombre}}'];
    $template = ($this->template)($texts);
    $said = function (Party $party) use ($template): string {
        $values = Signing::prefill($template, Signing::context($party, null, null))['values'];

        return DocxPdf::text(DocxPdf::fill((string) Storage::disk(config('firma.disk'))->get($template->pdf_path), $values, [], []));
    };
    $two = ($this->owner)([HOLDER], ['ownership_pct' => 50]);
    expect($said($two))->toBe('Ana Ficticia Uno, propietario/a del 50 %Y Berta Ficticia Dos, 44444444A, usufructuario/a del 50 %{{Firma;type=signature;role=PROPIETARIO}}{{Firma 2;type=signature;role=PROPIETARIO_2}}')
        ->and(collect(Signing::defaultSigners($template, Signing::context($two, null, null), null))->pluck('email', 'role')->all())->toMatchArray(['propietario' => 'ana@example.com', 'propietario_2' => 'berta@example.com']);
    OwnerProfile::query()->where('party_id', $two->id)->sole()->update(['co_owners' => [], 'ownership_pct' => null]);
    expect($said($two))->toBe('Ana Ficticia Uno{{Firma;type=signature;role=PROPIETARIO}}');
});

it('reads and writes the words of a Word document without touching the rest', function () {
    $run = fn (string $text, string $format = ''): string => '<w:r><w:rPr>'.$format.'<w:sz w:val="20"/></w:rPr><w:t xml:space="preserve">'.$text.'</w:t></w:r>';
    $docx = TransferDocx::make([], ['word/document.xml' => '<?xml version="1.0" encoding="UTF-8"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'
        .'<w:p><w:pPr><w:pStyle w:val="Heading1"/></w:pPr>'.$run('Título').'</w:p>'
        .'<w:p><w:pPr><w:jc w:val="both"/></w:pPr>'.$run('1.1 Una ').$run('parte', '<w:b/>').$run(' &amp; {{dato}}.').'</w:p>'
        .'<w:tbl><w:tr><w:tc><w:p>'.$run('Celda').'</w:p></w:tc></w:tr></w:tbl><w:p>'.$run('Final').'</w:p><w:p><w:r><w:drawing/></w:r>'.$run('Con dibujo').'</w:p></w:body></w:document>']);
    $read = DocxText::read($docx)['paragraphs'];
    expect(array_column($read, 'text'))->toBe(['Título', '1.1 Una **parte** & {{dato}}.', 'Celda', 'Final'])->and($read[0]['heading'])->toBeTrue();

    $new = DocxText::write($docx, [1 => "1.1 Una **parte nueva** & {{dato}}.\n\nOtro <párrafo>", 2 => '', 3 => 'Final']);
    expect(array_column(DocxText::read($new)['paragraphs'], 'text'))->toBe(['Título', '1.1 Una **parte nueva** & {{dato}}.', 'Otro <párrafo>', 'Final']);
    $xml = TransferDocx::read($new);
    expect(substr_count($xml, '<w:jc w:val="both"/>'))->toBe(2)->and($xml)->toContain('<w:drawing/>')->toMatch('#<w:tc><w:p\s*/></w:tc>#')
        ->and(substr_count($xml, '<w:sz w:val="20"/>'))->toBe(substr_count($xml, '<w:r>') - 1)   // all but the drawing keep their size
        ->and(DocxText::html($new))->toContain('<h4>Título</h4>')->toContain('<strong>parte nueva</strong>')->toContain('Otro &lt;párrafo&gt;');
});

it('marks a draft on every page and leaves nowhere to sign', function () {
    $header = '<w:hdr xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:p><w:r><w:t>Cabecera</w:t></w:r></w:p></w:hdr>';
    $with = DocxPdf::draft(TransferDocx::make(['Texto', '{{Firma;type=signature;role=PROPIETARIO}}'], ['word/header1.xml' => $header]), 'BORRADOR');
    expect(TransferDocx::read($with, 'word/header1.xml'))->toContain('BORRADOR')->and(DocxPdf::text($with))->toBe('Texto');
    expect(DocxPdf::text(DocxPdf::draft(TransferDocx::make(['Texto']), 'BORRADOR')))->toBe('BORRADORTexto');
});

it('changes the text of a template in a new version, and only turns it on when asked', function () {
    $template = ($this->template)(['Contrato de {{propietario_nombre_completo}}', 'Condición aprobada', '{{Firma;type=signature;role=PROPIETARIO}}']);
    $sha = TemplateEditor::read($template, 'es')['sha'];
    $text = fn (FormTemplate $of): string => DocxPdf::text((string) Storage::disk(config('firma.disk'))->get($of->pdf_path));
    foreach ([[1 => 'Condición aprobada'], [2 => 'Sin firma'], [1 => 'Con {{inventado}}'], [1 => 'Con {{#propietario_nombre_completo}} abierto'], [1 => 'Con {{propietario_nombre_completo'],
        [1 => '{{#propietario_nombre_completo}}'], [1 => '{{/propietario_nombre_completo}}'], [1 => 'suelto }} aquí']] as $wrong) {
        expect(fn () => TemplateEditor::save($template, 'es', $sha, $wrong))->toThrow(SigningFailed::class);
    }
    expect(fn () => TemplateEditor::save($template, 'es', 'otro', [1 => 'Cambio']))->toThrow(SigningFailed::class)->and(FormTemplate::query()->where('key', 'contrato-ficticio')->count())->toBe(1);

    Livewire::test(EditFormTemplate::class, ['record' => $template->id])->assertOk()
        ->mountAction('text_es')->assertActionDataSet(fn (array $data): bool => $data['parrafo'][1] === 'Condición aprobada')
        ->set('mountedActions.0.data.parrafo.1', 'Condición **cambiada**')->callMountedAction()->assertHasNoActionErrors();
    $new = FormTemplate::query()->where('key', 'contrato-ficticio')->where('version', 2)->sole();
    expect($new->status)->toBe('borrador')->and($text($new))->toContain('Condición cambiada')->and($text($template->refresh()))->toContain('Condición aprobada')->and($template->status)->toBe('activo');

    // A draft is changed where it is; and once turned on, the other one is withdrawn.
    expect(TemplateEditor::save($new, 'es', TemplateEditor::read($new, 'es')['sha'], [1 => 'Otra vez'])->is($new))->toBeTrue()->and($text($new->refresh()))->toContain('Otra vez');
    Livewire::test(EditFormTemplate::class, ['record' => $new->id])->callAction('activate');
    expect($new->refresh()->status)->toBe('activo')->and($template->refresh()->status)->toBe('retirado');
});
