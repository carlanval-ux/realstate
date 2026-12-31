<?php

use App\Filament\Documents\ContractEditor;
use App\Filament\Owners\OwnerIntakeAction;
use App\Filament\Owners\Pages\CreateOwner;
use App\Filament\Owners\Pages\EditOwner;
use App\Filament\Owners\Pages\ViewOwner;
use App\Filament\Pages\SendForSignature;
use App\Filament\Resources\CompanyDocumentResource\Pages\ManageCompanyDocuments;
use App\Filament\Resources\FormTemplateResource;
use App\Filament\Resources\FormTemplateResource\Pages\EditFormTemplate;
use App\Filament\Resources\FormTemplateResource\Pages\ListFormTemplates;
use App\Models\User;
use App\Owners\OwnerIntake;
use App\Owners\OwnerIntakes;
use App\Owners\OwnerProfile;
use App\Signing\DocxPdf;
use App\Signing\DocxText;
use App\Signing\FormTemplate;
use App\Signing\SignatureRequest;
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

it('checks the holders in the form: nobody twice, and shares that do not add up are pointed out without holding anything up', function () {
    $party = ($this->owner)([HOLDER]);
    $form = fn () => Livewire::test(EditOwner::class, ['record' => $party->id]);
    $path = 'data.clartoOwnerProfile';
    $page = $form();
    $rows = data_get($page->get('data'), 'clartoOwnerProfile.co_owners') ?? data_get($page->get('data'), 'co_owners');
    $path = data_get($page->get('data'), 'clartoOwnerProfile.co_owners') === null ? 'data' : $path;
    expect($rows)->toHaveCount(1);
    $id = array_key_first($rows);

    $page->set($path.'.ownership_pct', 60)->set($path.'.holder_type', 'usufructuario')->call('save')->assertHasNoErrors()->assertNotified(__('propietarios.titulares.mas_de_cien', ['tipo' => 'Usufructuario', 'total' => '110']));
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
        ->mountAction('text_es')->assertMountedActionModalSee('Condición aprobada')
        ->set('mountedActions.0.data.contrato', json_encode(['sha' => $sha, 'parrafo' => [1 => 'Condición **cambiada**']]))->callMountedAction()->assertHasNoActionErrors();
    $new = FormTemplate::query()->where('key', 'contrato-ficticio')->where('version', 2)->sole();
    expect($new->status)->toBe('borrador')->and($text($new))->toContain('Condición cambiada')->and($text($template->refresh()))->toContain('Condición aprobada')->and($template->status)->toBe('activo');

    // Nothing written, nothing saved.
    Livewire::test(EditFormTemplate::class, ['record' => $new->id])->callAction('text_es')->assertNotified(__('plantillas.sin_cambios'));

    // A draft is changed where it is; and once turned on, the other one is withdrawn.
    expect(TemplateEditor::save($new, 'es', TemplateEditor::read($new, 'es')['sha'], [1 => 'Otra vez'])->is($new))->toBeTrue()->and($text($new->refresh()))->toContain('Otra vez');
    Livewire::test(EditFormTemplate::class, ['record' => $new->id])->callAction('activate');
    expect($new->refresh()->status)->toBe('activo')->and($template->refresh()->status)->toBe('retirado');
});

it('changes the text of one contract and leaves the template as it is', function () {
    $template = ($this->template)(['Contrato de {{propietario_nombre_completo}}', 'Condición aprobada', '{{#propietario_2_nombre}}Con {{propietario_2_nombre}}{{/propietario_2_nombre}}', '{{Firma;type=signature;role=PROPIETARIO}}']);
    $file = fn (): string => (string) Storage::disk(config('firma.disk'))->get($template->pdf_path);
    [$before, $sha] = [$file(), TemplateEditor::read($template, 'es')['sha']];
    $typed = fn (array $paragraphs, ?string $of = null): string => (string) json_encode(['sha' => $of ?? $sha, 'parrafo' => $paragraphs]);

    $own = TemplateEditor::own($template, $typed([1 => 'Condición **pactada**', 0 => 'Contrato de {{propietario_nombre_completo}}', 99 => 'No existe']), $this->admin->id);
    expect($own)->toMatchArray(['version' => 1, 'sha' => $sha, 'parrafo' => [1 => 'Condición **pactada**'], 'cabecera' => [], 'por' => $this->admin->id])
        ->and(TemplateEditor::typed(ContractEditor::fromOwn($own))['parrafo'])->toBe([1 => 'Condición **pactada**'])
        ->and(DocxPdf::text(TemplateEditor::tailored($template, $own)))->toContain('Condición pactada')->not->toContain('aprobada')
        ->and($file())->toBe($before)->and(FormTemplate::query()->where('key', 'contrato-ficticio')->count())->toBe(1);

    // Nothing changed, or something that is not what the editor sends, is the text of the template.
    foreach ([null, '', 'no es json', '[]', '{"sha":[],"parrafo":"x"}', $typed([]), $typed([1 => 'Condición aprobada']), $typed(['x' => 'y'])] as $nothing) {
        expect(TemplateEditor::own($template, $nothing, null))->toBeNull();
    }
    foreach ([$typed([3 => 'Sin firma']), $typed([1 => '{{inventado}}']), $typed([1 => str_repeat('a', 6001)]), $typed([1 => 'Cambio'], 'otro')] as $wrong) {
        expect(fn () => TemplateEditor::own($template, $wrong, null))->toThrow(SigningFailed::class);
    }
    // What only some contracts say goes away with its marks, that nobody sees.
    expect(TemplateEditor::own($template, $typed([2 => 'Con otra persona{{/propietario_2_nombre}}']), null)['parrafo'])->toBe([2 => 'Con otra persona'])
        ->and(TemplateEditor::own($template, $typed([2 => '{{#propietario_2_nombre}}{{/propietario_2_nombre}}']), null)['parrafo'])->toBe([2 => '']);

    // It was changed on a text that is no longer the one of the template: it says so, and loses nothing.
    Storage::disk(config('firma.disk'))->put($template->pdf_path, TransferDocx::make(['Otro contrato', '{{Firma;type=signature;role=PROPIETARIO}}']));
    expect(fn () => TemplateEditor::tailored($template, $own))->toThrow(SigningFailed::class, __('plantillas.otra_version'));
});

it('writes on a contract as long as a real one without making anybody wait', function () {
    $paragraph = '<w:p><w:r><w:rPr><w:b/><w:sz w:val="20"/></w:rPr><w:t xml:space="preserve">1. </w:t></w:r><w:r><w:rPr><w:sz w:val="20"/></w:rPr><w:t>'.str_repeat('Texto ficticio. ', 5).'</w:t></w:r></w:p>';
    $docx = TransferDocx::make([], ['word/document.xml' => '<?xml version="1.0" encoding="UTF-8"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'.str_repeat($paragraph, 300).'</w:body></w:document>']);
    $from = hrtime(true);
    $new = DocxText::write($docx, [7 => 'Otro **texto**']);
    expect((hrtime(true) - $from) / 1e9)->toBeLessThan(5.0)->and(DocxText::read($new)['paragraphs'][7]['text'])->toBe('Otro **texto**');
});

it('lets the team read and download the templates in use, and nothing else', function () {
    $template = ($this->template)(['Contrato de {{propietario_nombre_completo}}{{#plazo}} durante {{plazo}} mes{{#varios}}es{{/varios}}{{/plazo}}', '{{clarto_nombre}}{{#exclusiva}}Con exclusiva durante todo el encargo{{/exclusiva}}', '{{#propietario_2_nombre}}Y además {{propietario_2_nombre}}{{/propietario_2_nombre}}',
        '{{#propietario_3_nombre}}Y también {{propietario_3_nombre}}{{/propietario_3_nombre}}', '{{Firma;type=signature;role=PROPIETARIO}}'], ['fields' => [['key' => 'propietario_nombre_completo', 'label' => 'Nombre', 'source' => ''], ['key' => 'exclusiva', 'label' => 'Exclusiva (se pone solo)', 'source' => ''], ['key' => 'clarto_nombre', 'label' => 'CLARTO', 'source' => 'clarto.razon_social']]]);
    $draft = $template->newVersion();
    $text = DocxPdf::text(TemplateEditor::blank($template));
    expect($text)->toContain('Contrato de '.Signing::BLANK)->toContain(config('clarto.empresa.razon_social').' [Solo si: Exclusiva → Con exclusiva durante todo el encargo]')->toContain('Y además '.Signing::BLANK)
        ->not->toContain('Y también')->not->toContain('{{')->not->toContain('}}');

    $as = function (string $role): void {
        $user = User::factory()->create(['current_team_id' => $this->team->id, 'locale' => 'es']);
        $id = DB::table('roles')->where('team_id', $this->team->id)->where('name', $role)->value('id')
            ?? DB::table('roles')->insertGetId(['team_id' => $this->team->id, 'name' => $role, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('model_has_roles')->insert(['role_id' => $id, 'model_type' => $user->getMorphClass(), 'model_id' => $user->id, 'team_id' => $this->team->id]);
        $this->team->users()->syncWithoutDetaching([$user->id => ['role' => 'editor']]);
        $this->actingAs($user->fresh());
    };
    $as('admin');
    Livewire::test(ListFormTemplates::class)->assertOk()->assertSee(__('plantillas.equipo'))->assertCanSeeTableRecords([$template])->assertCanNotSeeTableRecords([$draft])
        ->assertTableActionHidden('edit', $template)->assertTableActionHidden('delete', $template)->assertTableActionHidden('word_en', $template)->callTableAction('word_es', $template)->assertFileDownloaded('contrato-ficticio-v1.docx');
    expect(FormTemplateResource::canEdit($template))->toBeFalse()->and(FormTemplateResource::canCreate())->toBeFalse()->and(FormTemplateResource::canDelete($template))->toBeFalse();
    $this->get(FormTemplateResource::getUrl('edit', ['record' => $template]))->assertForbidden();
    Livewire::test(ManageCompanyDocuments::class)->assertActionVisible('templates');

    $as('staff');
    expect(FormTemplateResource::canViewAny())->toBeFalse();
    $this->get(FormTemplateResource::getUrl())->assertForbidden();
});

it('sends the document prepared by hand with the text written for it, after seeing it', function () {
    $word = (string) tempnam(sys_get_temp_dir(), 'soffice');
    file_put_contents($word, "#!/bin/sh\nprintf '%%PDF-1.4 fake' > documento.pdf\n");
    chmod($word, 0755);
    config(['firma.driver' => 'simulado', 'clarto.documentacion.soffice' => $word]);
    $template = ($this->template)(['Contrato de {{propietario_nombre_completo}}', 'Condición aprobada', '{{Firma;type=signature;role=PROPIETARIO}}']);
    $sha = TemplateEditor::read($template, 'es')['sha'];
    $request = Signing::make()->send(['template_id' => $template->id, 'title' => 'Ficticio', 'values' => ['propietario_nombre_completo' => 'Ana Ficticia Uno'],
        'texto' => TemplateEditor::own($template, json_encode(['sha' => $sha, 'parrafo' => [1 => 'Condición pactada']]), $this->admin->id),
        'signers' => [['role' => 'propietario', 'name' => 'Ana Ficticia Uno', 'email' => 'ana@example.com']]], $this->admin->id);
    expect($request->template_snapshot['texto']['parrafo'])->toBe([1 => 'Condición pactada']);

    // «Corregir y volver a enviar» opens with it.
    $page = Livewire::withQueryParams(['copia' => $request->id])->test(SendForSignature::class)->assertOk()->assertSee('Condición pactada')->assertSee('Condición aprobada', false);
    expect(TemplateEditor::typed($page->get('data.contrato'))['parrafo'])->toBe([1 => 'Condición pactada']);
})->skipOnWindows();

it('keeps with the form of the owner the text of the rental contract they will sign', function () {
    $template = ($this->template)(['Contrato de {{propietario_nombre_completo}}', 'Condición aprobada', '{{Firma;type=signature;role=PROPIETARIO}}'], ['key' => 'contrato-propietario']);
    $party = ($this->owner)();
    $sha = TemplateEditor::read($template, 'es')['sha'];
    expect(OwnerIntakes::template()?->is($template))->toBeTrue();
    $send = fn (string $state, string $operation = 'alquiler') => OwnerIntakeAction::send($party, ['operation' => $operation, 'channel' => 'email', 'to' => 'ana@example.com', 'subject' => 'Datos', 'body' => 'Aquí: {enlace}', 'contrato' => $state], $this->admin->id);
    $send((string) json_encode(['sha' => $sha, 'parrafo' => [1 => 'Condición pactada']]));
    $intake = OwnerIntake::query()->sole();
    expect($intake->contract_text['parrafo'])->toBe([1 => 'Condición pactada']);
    // One that cannot be is not sent.
    expect($send((string) json_encode(['sha' => 'otro', 'parrafo' => [1 => 'Condición pactada']])))->toBeFalse()->and(OwnerIntake::query()->count())->toBe(1);
    $send((string) json_encode(['sha' => $sha, 'parrafo' => [1 => 'Condición pactada']]), 'venta');
    expect(OwnerIntake::query()->latest('id')->first()->contract_text)->toBeNull()->and(SignatureRequest::query()->count())->toBe(0);
});
