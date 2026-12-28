<?php

declare(strict_types=1);

use App\Documents\RecordDocument;
use App\Filament\Documents\RecordFiles;
use App\Filament\Transfers\TransferResource;
use App\Filament\Transfers\TransferResource\Pages\EditTransfer;
use App\Filament\Transfers\TransferResource\RelationManagers\RequestsRelationManager;
use App\Intelligence\IntelligenceAccess;
use App\Models\User;
use App\Modules\ClartoModules;
use App\Transfers\Models\DocumentRequest;
use App\Transfers\Models\Transfer;
use App\Transfers\Requests;
use App\Transfers\TransferAccess;
use App\Transfers\Transfers;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\RealEstate\Parties\Models\Party;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\TransferTariff;

require_once __DIR__.'/../Intelligence/StudyHelpers.php';

/** The documents of a transfer: the list, how each one stands, their files and who may see them. Invented people and files. */
beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2027-03-10 11:00', 'Europe/Madrid')->utc());
    Storage::fake(RecordDocument::DISK);
    config(['livewire.temporary_file_upload.cleanup' => false]);   // the clock is months ahead of the files: it would delete them as old
    $this->team = Team::factory()->create(['user_id' => User::factory()->create()->id]);
    $this->other = Team::factory()->create(['user_id' => User::factory()->create()->id]);
    $this->member = fn (string $role, ?Team $team = null): User => b4Role(User::factory()->create(['current_team_id' => ($team ?? $this->team)->id, 'locale' => 'es']), $team ?? $this->team, $role);
    $this->sales = ($this->member)('staff');
    $this->colleague = ($this->member)('staff');
    $this->manager = ($this->member)(IntelligenceAccess::MANAGER);
    $this->foreigner = ($this->member)('admin', $this->other);
    $this->transfer = Transfers::save($this->team->id, $this->sales, ['nombre' => 'Bar Ficticio']);

    $this->party = fn (string $name): Party => Party::query()->create(['team_id' => $this->team->id, 'created_by' => $this->manager->id, 'name' => $name, 'type' => 'vendor']);
    /** A file where the form leaves them, by default a good one. */
    $this->left = function (string $name = 'papel.pdf', string $bytes = "%PDF-1.4\n%%EOF\n"): array {
        $path = RecordDocument::folder($this->team->id).'/'.bin2hex(random_bytes(8)).'.pdf';
        Storage::disk(RecordDocument::DISK)->put($path, $bytes);

        return [$path => $name];
    };
    $this->receive = function (string $key, string $name = 'papel.pdf', ?string $expires = null, ?User $by = null): RecordDocument {
        Requests::receive($this->transfer, $by ?? $this->sales, $key, ($this->left)($name), $expires);

        return RecordDocument::query()->latest('id')->first();
    };
    $this->request = fn (string $key): DocumentRequest => $this->transfer->requests()->where('clave', $key)->sole();
    $this->refusal = fn (Closure $do): ?string => TransferTariff::refusal($do);
    $this->as = function (User $user): void {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->team);
    };
    $this->tab = fn (): Testable => Livewire::test(RequestsRelationManager::class, ['ownerRecord' => $this->transfer->fresh(), 'pageClass' => EditTransfer::class]);
    /** Chooses files in the field of an action, as the browser does, and sends it. */
    $this->upload = fn (Testable $page, TestAction $action, array $data, string $field, mixed $files): Testable => $page->mountAction($action)->fillForm($data)->set('mountedActions.0.data.'.$field, $files)->callMountedAction();
    $this->pdf = fn (string $name): UploadedFile => UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n%%EOF\n");
    $this->download = fn (User $user, RecordDocument $file): int => $this->actingAs($user)->get($file->downloadUrl())->getStatusCode();
    app()->setLocale('es');
    ($this->as)($this->sales);
});

afterEach(fn () => Carbon::setTestNow());

it('prepares the usual list once, however many times it is pressed, and says what is missing', function () {
    $total = array_sum(array_map(fn (array $group): int => count($group['documentos']), __('traspasos_documentacion.lista')));
    ($this->receive)('contrato_alquiler');   // one was already there: it is not made again nor loses what it had
    ($this->tab)()->callAction(TestAction::make('preparar')->table())->assertNotified(__('traspasos_documentacion.hecho.lista'))
        ->callAction(TestAction::make('preparar')->table())->assertNotified(__('traspasos_documentacion.hecho.lista_completa'))
        ->assertSee([__('traspasos_documentacion.lista.licencias.nombre').': 4', __('traspasos_documentacion.lista.local.nombre').': 1', __('traspasos_documentacion.resumen.reservada')])
        ->assertDontSee(__('traspasos_documentacion.lista.contabilidad.nombre').': 4');

    expect($this->transfer->requests()->count())->toBe($total)->and(($this->request)('contrato_alquiler')->estado)->toBe('recibido')
        ->and(Requests::prepare($this->transfer, $this->manager))->toBe(0)
        ->and(array_count_values(array_column($this->transfer->fresh()->historial, 'que'))['lista_preparada'])->toBe(1)
        ->and(Requests::missing($this->transfer, $this->sales))->toEqualCanonicalizing(['bienes' => 3, 'local' => 1, 'licencias' => 4]);
});

it('adds one by hand, of whoever takes part and in the categories they may see', function () {
    $person = $this->transfer->people()->create(['party_id' => ($this->party)('Vendedora Ficticia')->id, 'rol' => 'vendedor']);
    $stranger = Transfers::save($this->team->id, $this->sales, ['nombre' => 'Otro'])->people()->create(['party_id' => ($this->party)('Ajena Ficticia')->id, 'rol' => 'vendedor']);
    $row = ['nombre' => 'Contrato del rótulo', 'categoria' => 'local', 'parte' => 'comprador'];
    ($this->tab)()->callAction(TestAction::make('anadir')->table(), [...$row, 'categoria' => 'personal'])->assertHasFormErrors(['categoria']);
    ($this->tab)()->callAction(TestAction::make('anadir')->table(), [...$row, 'person_id' => $stranger->id])->assertHasFormErrors(['person_id']);
    ($this->tab)()->callAction(TestAction::make('anadir')->table(), [...$row, 'person_id' => $person->id])->assertHasNoFormErrors()->assertSee(['Contrato del rótulo', 'Vendedora Ficticia']);

    expect($this->transfer->requests()->sole()->only(['nombre', 'categoria', 'parte', 'person_id', 'clave', 'estado']))
        ->toBe(['nombre' => 'Contrato del rótulo', 'categoria' => 'local', 'parte' => 'comprador', 'person_id' => $person->id, 'clave' => null, 'estado' => 'pendiente'])
        ->and(($this->refusal)(fn () => Requests::add($this->transfer, $this->sales, [...$row, 'categoria' => 'personal'])))->toBe('ficha_dato_no_valido')
        ->and(($this->refusal)(fn () => Requests::add($this->transfer, $this->sales, [...$row, 'person_id' => $stranger->id])))->toBe('datos_no_validos')
        ->and(($this->refusal)(fn () => Requests::add($this->transfer, $this->sales, [...$row, 'nombre' => ' '])))->toBe('traspasos_documentacion.motivos.sin_nombre')
        ->and(($this->refusal)(fn () => Requests::add($this->transfer, $this->colleague, $row)))->toBe('sin_permiso');
});

it('goes from asked for to validated, and only whoever reviews says whether it is good', function () {
    Requests::prepare($this->transfer, $this->sales);
    $request = ($this->request)('contrato_alquiler');
    $state = fn (): string => $request->refresh()->state();
    ($this->tab)()->callAction(TestAction::make('solicitado')->table($request))->assertNotified();
    expect($state())->toBe('solicitado')->and($request->pedido_el->toDateString())->toBe('2027-03-10');

    ($this->upload)(($this->tab)(), TestAction::make('subir')->table($request), ['caduca_el' => '2027-12-31'], 'archivos', [($this->pdf)('contrato.pdf'), UploadedFile::fake()->image('recibo.jpg')])
        ->assertHasNoFormErrors()->assertNotified(__('traspasos_documentacion.hecho.recibido'))->assertSee(['contrato.pdf', 'recibo.jpg'])
        ->assertActionHidden(TestAction::make('en_revision')->table($request))->assertActionHidden(TestAction::make('validado')->table($request))->assertActionHidden(TestAction::make('no_aplicable')->table($request));
    expect($state())->toBe('recibido')->and($request->files->map->only(['transfer_id', 'party_id', 'property_id', 'category', 'created_by', 'original_name'])->all())->toBe([
        ['transfer_id' => $this->transfer->id, 'party_id' => null, 'property_id' => null, 'category' => 'local', 'created_by' => $this->sales->id, 'original_name' => 'contrato.pdf'],
        ['transfer_id' => $this->transfer->id, 'party_id' => null, 'property_id' => null, 'category' => 'local', 'created_by' => $this->sales->id, 'original_name' => 'recibo.jpg'],
    ]);
    foreach (['en_revision', 'validado', 'incompleto', 'no_aplicable'] as $step) {
        expect(($this->refusal)(fn () => Requests::move($request, $this->sales, $step, 'Motivo')))->toBe('sin_permiso');
    }

    ($this->as)($this->manager);
    ($this->tab)()->callAction(TestAction::make('en_revision')->table($request));
    expect($state())->toBe('en_revision');
    ($this->tab)()->callAction(TestAction::make('incompleto')->table($request))->assertHasFormErrors(['motivo'])->setActionData(['motivo' => 'Falta el anexo'])->callMountedAction()->assertHasNoFormErrors()->assertSee('Falta el anexo');
    expect($state())->toBe('incompleto')->and($request->only(['nota', 'revisado_por']))->toBe(['nota' => 'Falta el anexo', 'revisado_por' => $this->manager->id])
        ->and(($this->refusal)(fn () => Requests::move($request, $this->manager, 'validado')))->toBe('traspasos_documentacion.motivos.ha_cambiado');
    // What comes later has to be looked at again.
    ($this->receive)('contrato_alquiler', 'anexo.pdf');
    expect($state())->toBe('recibido')->and($request->only(['nota', 'revisado_por']))->toBe(['nota' => null, 'revisado_por' => null])->and($request->caduca_el->toDateString())->toBe('2027-12-31');
    ($this->tab)()->mountAction(TestAction::make('validado')->table($request))->assertActionDataSet(['caduca_el' => '2027-12-31'])->callMountedAction()->assertHasNoFormErrors();
    expect($state())->toBe('validado')->and($request->revisado_por)->toBe($this->manager->id);

    $other = ($this->request)('bienes_terceros');
    ($this->tab)()->callAction(TestAction::make('no_aplicable')->table($other));
    expect($other->refresh()->estado)->toBe('no_aplicable')->and(Requests::missing($this->transfer, $this->manager)['bienes'])->toBe(2);
    ($this->tab)()->callAction(TestAction::make('pendiente')->table($other));
    expect($other->refresh()->estado)->toBe('pendiente');
    ($this->as)($this->sales);
    Livewire::test(EditTransfer::class, ['record' => $this->transfer->getRouteKey()])->mountAction('historial')->assertMountedActionModalSee([__('traspasos_documentacion.historial.documento_incompleto'), 'Falta el anexo', $request->nombre]);
});

it('expires by itself the day after its last one, and is then missing again', function () {
    Requests::prepare($this->transfer, $this->sales);
    ($this->receive)('licencia_actividad', expires: '2027-03-20');
    $request = ($this->request)('licencia_actividad');
    Requests::move($request, $this->manager, 'validado', expires: '2027-03-20');
    $missing = fn (): int => Requests::missing($this->transfer, $this->sales)['licencias'];

    Carbon::setTestNow(Carbon::parse('2027-03-20 23:30', 'Europe/Madrid')->utc());
    expect($request->refresh()->state())->toBe('validado')->and($missing())->toBe(3);
    Carbon::setTestNow(Carbon::parse('2027-03-21 00:30', 'Europe/Madrid')->utc());
    expect($request->state())->toBe('caducado')->and($request->estado)->toBe('validado')->and($missing())->toBe(4)
        ->and(($this->refusal)(fn () => Requests::move($request, $this->manager, 'validado', expires: '2027-03-20')))->toBe('traspasos_documentacion.motivos.caducado');
    ($this->tab)()->assertSee(__('traspasos_documentacion.estados.caducado'));
    // A new one does not carry the date of the old one.
    ($this->receive)('licencia_actividad');
    expect($request->refresh()->only(['estado', 'caduca_el']))->toBe(['estado' => 'recibido', 'caduca_el' => null]);
});

it('tells whoever may not see what is reserved only that there is some, and still takes it from them', function () {
    Requests::prepare($this->transfer, $this->sales);
    ($this->receive)('balance', 'cuentas-secretas.pdf', by: $this->manager);
    $reserved = ($this->request)('balance');
    Requests::move($reserved, $this->manager, 'incompleto', 'Motivo reservado');
    $hidden = ['cuentas-secretas', 'Motivo reservado'];

    ($this->tab)()->assertCanNotSeeTableRecords([$reserved])->assertCanSeeTableRecords([($this->request)('existencias')])->assertDontSee([...$hidden, __('traspasos_documentacion.lista.contabilidad.nombre')])
        ->assertSee(__('traspasos_documentacion.resumen.reservada'));
    ($this->upload)(($this->tab)(), TestAction::make('reservada')->table(), ['clave' => 'contrato_alquiler'], 'archivos', [($this->pdf)('x.pdf')])->assertHasFormErrors(['clave']);
    ($this->upload)(($this->tab)(), TestAction::make('reservada')->table(), ['clave' => 'balance'], 'archivos', [($this->pdf)('balance-nuevo.pdf')])
        ->assertHasNoFormErrors()->assertNotified(__('traspasos_documentacion.hecho.recibido'))->assertDontSee('balance-nuevo');

    $file = RecordDocument::query()->where('original_name', 'balance-nuevo.pdf')->sole();
    expect($reserved->refresh()->estado)->toBe('recibido')->and($file->only(['transfer_request_id', 'category', 'created_by']))->toBe(['transfer_request_id' => $reserved->id, 'category' => 'contabilidad', 'created_by' => $this->sales->id])
        ->and(($this->refusal)(fn () => Requests::move($reserved, $this->sales, 'solicitado')))->toBe('sin_permiso')
        ->and(($this->download)($this->sales, $file))->toBe(404)->and(($this->download)($this->manager, $file))->toBe(200)
        ->and(json_encode($this->transfer->fresh()->historial))->not->toContain('secretas')->not->toContain('Motivo reservado')->not->toContain('contabilidad')->toContain('documento_reservado');
    ($this->as)($this->sales);
    expect($this->get(TransferResource::getUrl('edit', ['record' => $this->transfer]))->assertOk()->getContent())->not->toContain('secretas')->not->toContain('Motivo reservado');
    // An action called by hand on a reserved one does not find it.
    expect(fn () => ($this->tab)()->callAction(TestAction::make('subir')->table($reserved)))->toThrow(Exception::class);

    ($this->as)($this->manager);
    ($this->tab)()->assertCanSeeTableRecords([$reserved])->assertSee(['cuentas-secretas.pdf', 'balance-nuevo.pdf'])->assertSeeHtml($file->downloadUrl())->assertDontSee([$file->path, basename($file->path), __('traspasos_documentacion.resumen.reservada')])->assertActionHidden(TestAction::make('reservada')->table());
});

it('needs FINANCE as well as REVIEW for what is reserved', function () {
    $reviewer = ($this->member)('staff');
    $role = DB::table('model_has_roles')->where('model_id', $reviewer->id)->value('role_id');
    IntelligenceAccess::grant($role, DB::table('permissions')->whereIn('name', [TransferAccess::REVIEW, TransferAccess::ADJUST])->pluck('id')->all());
    $file = ($this->receive)('balance');

    expect(($this->refusal)(fn () => Requests::move(($this->request)('balance'), $reviewer, 'validado')))->toBe('sin_permiso')->and(($this->download)($reviewer, $file))->toBe(404);
    ($this->receive)('existencias');
    Requests::move(($this->request)('existencias'), $reviewer, 'validado');
    expect(($this->request)('existencias')->estado)->toBe('validado');
});

it('serves a file by its address only to whoever sees that transfer', function () {
    $file = ($this->receive)('contrato_alquiler', 'contrato.pdf');
    $open = fn (User $user): int => ($this->download)($user, $file);
    expect([$open($this->sales), $open($this->manager), $open($this->colleague), $open($this->foreigner), $open(($this->member)('analista'))])->toBe([200, 200, 404, 404, 404]);
    $this->actingAs($this->sales)->get($file->downloadUrl())->assertHeader('X-Content-Type-Options', 'nosniff')->assertDownload('contrato.pdf');
    auth()->logout();
    expect($this->get($file->downloadUrl())->getStatusCode())->not->toBe(200);

    // Whoever stops carrying it stops opening it.
    Transfers::save($this->team->id, $this->manager, ['user_id' => $this->colleague->id], $this->transfer);
    expect([$open($this->sales), $open($this->colleague)])->toBe([404, 200]);
    // One whose request is of another transfer, or is not there, is nobody's.
    $file->forceFill(['transfer_request_id' => null])->save();
    expect($open($this->manager))->toBe(404);
    $file->forceFill(['transfer_request_id' => ($this->request)('contrato_alquiler')->id, 'transfer_id' => null])->save();
    expect($open($this->manager))->toBe(404);
});

it('never lists a file of a transfer with those of a client or a property, which go on as they were', function () {
    ($this->as)($this->manager);
    $party = ($this->party)('Vendedora Ficticia');
    $property = b4Property($this->team, $this->manager);
    Transfers::save($this->team->id, $this->manager, ['property_id' => $property->id], $this->transfer);
    $this->transfer->people()->create(['party_id' => $party->id, 'rol' => 'vendedor']);
    $file = ($this->receive)('contrato_alquiler');
    $file->forceFill(['party_id' => $party->id, 'property_id' => $property->id])->save();   // not even one badly written

    foreach (['party' => $party, 'property' => $property] as $owner => $record) {
        $list = Livewire::test(RecordFiles::class, ['owner' => $owner, 'ownerId' => $record->id])->assertOk();
        ($this->upload)($list, TestAction::make('upload')->table(), ['category' => 'contrato'], 'file', ($this->pdf)('normal.pdf'))->assertHasNoFormErrors()->assertNotified(__('documentos.uploaded'));
        $own = RecordDocument::query()->latest('id')->first();
        $list->assertCanSeeTableRecords([$own])->assertCanNotSeeTableRecords([$file]);
        expect($own->only([$owner.'_id', 'category', 'title', 'original_name', 'mime', 'transfer_id']))->toBe([$owner.'_id' => $record->id, 'category' => 'contrato', 'title' => 'normal', 'original_name' => 'normal.pdf', 'mime' => 'application/pdf', 'transfer_id' => null])
            // Any member of the company opens it, whether or not they carry the transfer.
            ->and(($this->download)($this->colleague, $own))->toBe(200)->and(($this->download)($this->foreigner, $own))->toBe(404);
        ($this->as)($this->manager);
    }
    expect(RecordDocument::query()->visibleTo($this->manager)->pluck('id'))->not->toContain($file->id);
});

it('shows the list and takes no files with the documents module off', function () {
    Requests::prepare($this->transfer, $this->sales);
    $file = ($this->receive)('contrato_alquiler');
    ClartoModules::disable(ClartoModules::DOCUMENTOS);
    $request = ($this->request)('contrato_alquiler');
    ($this->tab)()->assertCanSeeTableRecords([$request])->assertSee(__('traspasos_documentacion.resumen.apagado'))
        ->assertActionHidden(TestAction::make('subir')->table($request))->assertActionHidden(TestAction::make('reservada')->table());
    $left = ($this->left)();
    expect(($this->refusal)(fn () => Requests::receive($this->transfer, $this->sales, 'balance', $left)))->toBe('traspasos_documentacion.motivos.modulo_apagado')
        ->and(Storage::disk(RecordDocument::DISK)->exists(key($left)))->toBeFalse()->and(($this->download)($this->sales, $file))->toBe(200);
    ClartoModules::disable(TransferAccess::MODULE);
    expect(($this->download)($this->manager, $file))->toBe(404);
});

it('keeps all the files or none, and never touches one that the form has not left', function () {
    $disk = Storage::disk(RecordDocument::DISK);
    $files = [...($this->left)('bueno.pdf'), ...($this->left)('malo.pdf', "MZ\x90\x00 no es un PDF")];
    expect(($this->refusal)(fn () => Requests::receive($this->transfer, $this->sales, 'contrato_alquiler', $files)))->toBe('traspasos_documentacion.motivos.archivo_no_valido')
        ->and($disk->allFiles())->toBe([])->and(RecordDocument::query()->count())->toBe(0)->and($this->transfer->requests()->count())->toBe(0);

    $secret = ($this->receive)('balance', by: $this->manager);
    $disk->put('firma/1/firmado.pdf', "%PDF-1.4\n%%EOF\n");
    foreach ([$secret->path, 'firma/1/firmado.pdf', RecordDocument::folder($this->team->id).'/../../firma/1/firmado.pdf'] as $path) {
        expect(($this->refusal)(fn () => Requests::receive($this->transfer, $this->sales, 'contrato_alquiler', [$path => 'x.pdf'])))->toBe('datos_no_validos');
    }
    ($this->tab)()->callAction(TestAction::make('reservada')->table(), ['clave' => 'iva', 'archivos' => [$secret->path]])->assertHasFormErrors(['archivos']);
    expect($disk->exists($secret->path))->toBeTrue()->and($disk->exists('firma/1/firmado.pdf'))->toBeTrue()->and(RecordDocument::query()->count())->toBe(1);
});

it('deletes for good a file that came by mistake, and waits for the document again when it was the last', function () {
    $disk = Storage::disk(RecordDocument::DISK);
    Requests::prepare($this->transfer, $this->sales);
    $request = ($this->request)('contrato_alquiler');
    Requests::move($request, $this->sales, 'solicitado');
    [$wrong, $good] = [($this->receive)('contrato_alquiler', 'dni-ajeno.pdf'), ($this->receive)('contrato_alquiler', 'contrato.pdf')];
    Requests::move($request, $this->manager, 'validado', expires: '2027-12-31');
    $remove = TestAction::make('quitar')->table($request);
    ($this->tab)()->assertActionHidden($remove);
    expect(($this->refusal)(fn () => Requests::remove($request, $this->sales, $wrong->id, 'Motivo')))->toBe('sin_permiso');

    ($this->as)($this->manager);
    ($this->tab)()->callAction($remove, ['archivo' => $wrong->id])->assertHasFormErrors(['motivo']);
    ($this->tab)()->mountAction($remove)->assertMountedActionModalSee(__('traspasos_documentacion.ayudas.quitar'))->fillForm(['archivo' => $wrong->id, 'motivo' => 'Era de otra persona'])->callMountedAction()
        ->assertHasNoFormErrors()->assertNotified(__('traspasos_documentacion.hecho.quitado'))->assertDontSee('dni-ajeno');
    expect($disk->exists($wrong->path))->toBeFalse()->and($wrong->fresh())->toBeNull()->and($disk->exists($good->path))->toBeTrue()->and($request->refresh()->estado)->toBe('validado')
        ->and(collect($this->transfer->fresh()->historial)->last())->toMatchArray(['que' => 'documento_quitado', 'datos' => ['nota' => $request->nombre, 'motivo' => 'Era de otra persona']])
        ->and(json_encode($this->transfer->fresh()->historial))->not->toContain('dni-ajeno');

    // If the row does not go in the end, neither does the file.
    try {
        DB::transaction(function () use ($request, $good): void {
            Requests::remove($request, $this->manager, $good->id, 'Motivo');
            throw new RuntimeException('no');
        });
    } catch (RuntimeException) {
    }
    expect($disk->exists($good->path))->toBeTrue()->and($good->fresh())->not->toBeNull()->and($request->refresh()->estado)->toBe('validado');

    Requests::remove($request, $this->manager, $good->id, 'También estaba mal');
    expect($disk->allFiles())->toBe([])->and($request->refresh()->only(['estado', 'nota', 'caduca_el', 'revisado_por', 'revisado_at']))
        ->toBe(['estado' => 'solicitado', 'nota' => 'También estaba mal', 'caduca_el' => null, 'revisado_por' => null, 'revisado_at' => null]);
    // One that was never asked for is pending, and one that does not apply stays so.
    Requests::remove(($this->request)('existencias'), $this->manager, ($this->receive)('existencias')->id, 'Motivo');
    $file = ($this->receive)('bienes_terceros');
    Requests::move(($this->request)('bienes_terceros'), $this->manager, 'no_aplicable');
    Requests::remove(($this->request)('bienes_terceros'), $this->manager, $file->id, 'Motivo');
    expect(($this->request)('existencias')->estado)->toBe('pendiente')->and(($this->request)('bienes_terceros')->estado)->toBe('no_aplicable');
});

it('deletes only a file of that very request, and a reserved one only with FINANCE and without saying which', function () {
    $file = ($this->receive)('contrato_alquiler');
    $request = ($this->request)('contrato_alquiler');
    $ofAnother = ($this->receive)('existencias');
    $elsewhere = function (Team $team, User $by): RecordDocument {
        $transfer = Transfers::save($team->id, $by, ['nombre' => 'Otro']);
        $path = RecordDocument::folder($team->id).'/'.bin2hex(random_bytes(8)).'.pdf';
        Storage::disk(RecordDocument::DISK)->put($path, "%PDF-1.4\n%%EOF\n");
        Requests::receive($transfer, $by, 'contrato_alquiler', [$path => 'ajeno.pdf']);

        return $transfer->documents()->sole();
    };
    $normal = RecordDocument::keep(key(($this->left)()), 'normal.pdf', ['team_id' => $this->team->id, 'party_id' => ($this->party)('Cliente Ficticio')->id, 'category' => 'contrato']);
    $not = [$ofAnother, $elsewhere($this->team, $this->sales), $elsewhere($this->other, $this->foreigner), $normal];
    ($this->as)($this->manager);
    foreach ($not as $one) {
        expect(($this->refusal)(fn () => Requests::remove($request, $this->manager, $one->id, 'Motivo')))->toBe('datos_no_validos');
        ($this->tab)()->callAction(TestAction::make('quitar')->table($request), ['archivo' => $one->id, 'motivo' => 'Motivo'])->assertHasFormErrors(['archivo']);
        expect($one->fresh())->not->toBeNull()->and(Storage::disk(RecordDocument::DISK)->exists($one->path))->toBeTrue();
    }
    foreach ([$this->colleague, $this->foreigner] as $user) {
        expect(($this->refusal)(fn () => Requests::remove($request, $user, $file->id, 'Motivo')))->toBe('sin_permiso');
    }

    $reviewer = ($this->member)('revisor');
    $role = DB::table('model_has_roles')->where('model_id', $reviewer->id)->value('role_id');
    IntelligenceAccess::grant($role, DB::table('permissions')->whereIn('name', [TransferAccess::CALCULATE, TransferAccess::REVIEW, TransferAccess::ADJUST])->pluck('id')->all());
    $secret = ($this->receive)('balance', 'cuentas-secretas.pdf');
    $reserved = ($this->request)('balance');
    expect(($this->refusal)(fn () => Requests::remove($reserved, $reviewer, $secret->id, 'Motivo reservado')))->toBe('sin_permiso')->and($secret->fresh())->not->toBeNull();
    Requests::remove($request, $reviewer, $file->id, 'Motivo');
    Requests::remove($reserved, $this->manager, $secret->id, 'Motivo reservado');
    $history = $this->transfer->fresh()->historial;
    expect($secret->fresh())->toBeNull()->and($reserved->refresh()->only(['estado', 'nota']))->toBe(['estado' => 'pendiente', 'nota' => 'Motivo reservado'])
        ->and(collect($history)->last())->toMatchArray(['que' => 'documento_reservado', 'datos' => []])->and(json_encode($history))->not->toContain('secretas')->not->toContain('Motivo reservado');
});

it('lets nobody else write in it', function () {
    Requests::prepare($this->transfer, $this->sales);
    foreach ([$this->colleague, $this->foreigner] as $user) {
        $left = ($this->left)();
        expect(($this->refusal)(fn () => Requests::prepare($this->transfer, $user)))->toBe('sin_permiso')
            ->and(($this->refusal)(fn () => Requests::move(($this->request)('existencias'), $user, 'solicitado')))->toBe('sin_permiso')
            ->and(($this->refusal)(fn () => Requests::receive($this->transfer, $user, 'existencias', $left)))->toBe('sin_permiso')
            ->and(Storage::disk(RecordDocument::DISK)->exists(key($left)))->toBeFalse();
    }
    // Nor the request of another transfer through one's own.
    $own = Transfers::save($this->team->id, $this->colleague, ['nombre' => 'Suyo']);
    expect(($this->refusal)(fn () => Requests::receive($own, $this->colleague, ($this->request)('existencias'), ($this->left)())))->toBe('datos_no_validos')
        ->and(Transfer::query()->findOrFail($own->id)->requests()->count())->toBe(0);
});

it('has the same words in Spanish, English and Turkish, and one for everything', function () {
    $keys = fn (string $locale): array => array_keys(Arr::dot(require lang_path($locale.'/traspasos_documentacion.php')));
    expect($keys('en'))->toBe($keys('es'))->and($keys('tr'))->toBe($keys('es'))
        ->and(array_keys(__('traspasos_documentacion.estados')))->toBe([...DocumentRequest::STATES, 'caducado'])->and(array_keys(__('traspasos_documentacion.partes')))->toBe(DocumentRequest::SIDES)
        ->and(array_diff(DocumentRequest::RESERVED, array_keys(__('traspasos_documentacion.lista'))))->toBe([]);
    foreach (array_keys(Requests::STEPS) as $step) {
        expect(__('traspasos_documentacion.acciones'))->toHaveKey($step)->and(__('traspasos_documentacion.historial'))->toHaveKey('documento_'.$step);
    }
});
