<?php

declare(strict_types=1);

use App\Filament\Transfers\TransferResource\Pages\EditTransfer;
use App\Filament\Transfers\TransferResource\RelationManagers\ReviewRelationManager;
use App\Intelligence\IntelligenceAccess;
use App\Models\User;
use App\Signing\DocxPdf;
use App\Signing\FormTemplate;
use App\Transfers\Documents;
use App\Transfers\Models\Finding;
use App\Transfers\Models\Person;
use App\Transfers\Models\Quote;
use App\Transfers\Models\Report;
use App\Transfers\Models\Review;
use App\Transfers\Models\Tariff;
use App\Transfers\Models\Transfer;
use App\Transfers\Models\TransferSignature;
use App\Transfers\People;
use App\Transfers\PrivateSetup;
use App\Transfers\Quotes;
use App\Transfers\Reviews;
use App\Transfers\TransferAccess;
use App\Transfers\Transfers;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\RealEstate\Parties\Models\Party;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\TransferDocx;
use Tests\Support\TransferTariff;

require_once __DIR__.'/../Intelligence/StudyHelpers.php';

/** Invented figures and people. The service is for the seller; the review, at 1,111.00 + 21 % = 1,344.31, for the buyer. */
beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2027-03-10 11:00', 'Europe/Madrid')->utc());
    Http::preventStrayRequests();
    Storage::fake(config('firma.disk'));
    app()->setLocale('es');
    $this->soffice = (string) tempnam(sys_get_temp_dir(), 'soffice');
    file_put_contents($this->soffice, "#!/bin/sh\nprintf '%%PDF-1.4 fake' > documento.pdf\n");
    chmod($this->soffice, 0755);
    config(['clarto.documentacion.soffice' => $this->soffice]);

    $this->team = Team::factory()->create(['user_id' => User::factory()->create()->id]);
    $this->other = Team::factory()->create(['user_id' => User::factory()->create()->id]);
    $this->member = fn (string $role, ?Team $team = null): User => b4Role(User::factory()->create(['current_team_id' => ($team ?? $this->team)->id, 'locale' => 'es']), $team ?? $this->team, $role);
    $this->sales = ($this->member)('staff');
    $this->manager = ($this->member)(IntelligenceAccess::MANAGER);
    $this->admin = ($this->member)('admin');
    Tariff::query()->create(['team_id' => $this->team->id, 'valores' => TransferTariff::values()])->approve($this->admin, Carbon::parse('2027-01-01'));

    $this->accept = function (Quote $quote): Quote {
        $quote = Quotes::lacksConflictCheck($quote) ? Quotes::checkConflict($quote, $this->manager, true, 'Nota inventada') : $quote;
        $quote = Quotes::issue($quote, $this->manager);
        foreach ($quote->payers->where('total_cents', '>', 0) as $payer) {
            $quote = Quotes::accept($payer, $this->manager);
        }

        return $quote->fresh();
    };
    $this->scope = ['nivel' => 'focalizada', 'contrata' => 'comprador', 'areas' => ['fiscal', 'laboral'], 'plazo_dias' => '9', 'ejercicios' => 'Tres ejercicios inventados'];
    $this->quote = fn (Transfer $transfer, array $entrada = []): Quote => ($this->accept)(Quotes::save($this->team->id, $this->manager, [
        'transfer_id' => $transfer->id, 'entrada' => ['modalidad' => 'A', 'precio' => '30000', 'reparto' => ['tipo' => 'vendedor'], 'revision' => $this->scope, ...$entrada],
        'negocio' => ['nombre' => 'Bar Ficticio', 'titular' => 'Titular Reservado'], 'clientes' => ['vendedor' => ['nombre' => 'Vendedora Ficticia', 'nif' => '00000000A'], 'comprador' => ['nombre' => 'Comprador Ficticio', 'nif' => '00000000B']],
    ]));
    $this->file = function (array $entrada = []): Transfer {
        $transfer = Transfers::save($this->team->id, $this->sales, ['nombre' => 'Bar Ficticio']);
        ($this->quote)($transfer, $entrada);

        return $transfer->fresh();
    };
    $this->open = fn (Transfer $transfer, array $datos = []): Review => Reviews::open($transfer, $this->manager, ['quote_id' => $transfer->quotes()->where('estado', 'aceptado')->latest('id')->value('id'), ...$datos])->fresh();
    $this->find = fn (Review $review, array $datos = []): Finding => Reviews::saveFinding($review, $this->manager, ['categoria' => 'fiscal', 'descripcion' => 'Hallazgo inventado', 'riesgo' => 'alto', ...$datos])->fresh();
    $this->install = function (string $status = 'activo', ?array $texts = null): void {
        PrivateSetup::load($this->team->id, json_encode(['plantillas' => array_map(fn (string $tipo): array => ['clave' => 'traspaso-'.$tipo, 'nombre' => $tipo,
            'docx' => base64_encode(TransferDocx::make([...($texts ?? ['{{#aviso_borrador}}{{aviso_borrador}}{{/aviso_borrador}} {{cliente_nombre}}']), '<!--'.uniqid().'-->']))], Documents::TYPES)]), $this->admin);
        FormTemplate::query()->where('key', 'like', 'traspaso-%')->update(['status' => $status]);
    };
    /** With all it takes to hand over any paper. */
    $this->ready = function (): Review {
        ($this->install)();
        $review = ($this->open)(($this->file)());
        ($this->find)($review);

        return Reviews::conclude($review, $this->manager, 'Conclusión inventada')->fresh();
    };
    /** Whoever carries the transfer, with the review but without what the business earns. */
    $this->reviewer = function (): User {
        IntelligenceAccess::grant(DB::table('roles')->where('team_id', $this->team->id)->where('name', 'staff')->value('id'), [DB::table('permissions')->where('name', TransferAccess::DILIGENCE)->value('id')]);

        return $this->sales->fresh();
    };
    $this->refusal = fn (Closure $do): ?string => ($reason = TransferTariff::refusal($do)) === null ? null : str_replace('traspasos_revision.motivos.', '', $reason);
    $this->history = fn (Review $review): array => array_values(array_filter($review->transfer()->first()->historial, fn (array $line): bool => str_starts_with($line['que'], 'revision_')));
    $this->tab = fn (Transfer $transfer): Testable => Livewire::test(ReviewRelationManager::class, ['ownerRecord' => $transfer, 'pageClass' => EditTransfer::class]);
    $this->as = function (User $user): void {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->team);
    };
    ($this->as)($this->manager);
});

afterEach(function () {
    Carbon::setTestNow();
    @unlink($this->soffice);
});

it('is opened once from an accepted quote that has it, for whoever contracts it', function () {
    $transfer = ($this->file)();
    $quote = $transfer->quotes()->sole();
    $stale = Transfer::query()->findOrFail($transfer->id);
    $review = ($this->open)($transfer, ['encargado_id' => $this->admin->id, 'plazo_el' => '2027-03-19']);
    expect($review->only(['quote_id', 'para', 'estado', 'encargado_id', 'user_id']))->toBe(['quote_id' => $quote->id, 'para' => 'comprador', 'estado' => 'en_curso', 'encargado_id' => $this->admin->id, 'user_id' => $this->manager->id])
        ->and($review->plazo_el->toDateString())->toBe('2027-03-19')
        // The other click.
        ->and(($this->refusal)(fn () => ($this->open)($stale)))->toBe('no_se_puede_abrir')->and(Review::query()->count())->toBe(1);

    // Called off, another one; and what cannot be is refused.
    Reviews::cancel($review, $this->manager, 'Motivo inventado');
    foreach ([['encargado_id' => ($this->member)('admin', $this->other)->id], ['encargado_id' => 'x']] as $wrong) {
        expect(($this->refusal)(fn () => ($this->open)($transfer, $wrong)))->toBe('responsable_no_valido');
    }
    expect(($this->refusal)(fn () => ($this->open)($transfer, ['plazo_el' => '2027-02-31'])))->toBe('fecha_no_valida');
    ($this->open)($transfer);
    expect(Review::query()->pluck('estado')->all())->toBe(['cancelada', 'en_curso']);

    // Without a review, not accepted, or of another transfer.
    $plain = ($this->file)(['revision' => null]);
    $draft = Quotes::duplicate($quote, $this->manager);
    foreach ([$plain->quotes()->sole()->id, $draft->id, $quote->id, null, 'x'] as $id) {
        expect(($this->refusal)(fn () => Reviews::open($plain, $this->manager, ['quote_id' => $id])))->toBe('no_se_puede_abrir');
    }
});

it('goes on with the next version of its quote, whose scope it takes, and stops when it no longer has it for the same party', function () {
    ($this->install)();
    $transfer = ($this->file)();
    $review = ($this->open)($transfer);
    ($this->find)($review);
    $change = function (Quote $quote, ?array $scope): Quote {
        $next = Quotes::revise($quote, $this->manager, 'Motivo inventado');

        return ($this->accept)(Quotes::save($this->team->id, $this->manager, ['entrada' => [...$next->entrada, 'revision' => $scope]], $next));
    };
    $second = $change($transfer->quotes()->sole(), [...$this->scope, 'areas' => ['licencias']]);
    expect(Reviews::quote($review)->is($second))->toBeTrue()->and(Reviews::openable($transfer, $this->manager))->toHaveCount(0)
        ->and(Documents::forReview('informe-revision', $review))->toMatchArray(['revision_areas' => 'Licencias', 'area_licencias' => 'Sí', 'area_fiscal' => null, 'referencia' => $second->referencia]);

    $third = $change($second, [...$this->scope, 'contrata' => 'vendedor']);
    expect($third->estado)->toBe('aceptado')->and(Reviews::quote($review))->toBeNull()
        ->and(($this->refusal)(fn () => Reviews::preview($review, $this->manager, 'informe-revision')))->toBe('contrato_cambiado');
    ($this->tab)($transfer)->assertSee(__('traspasos_revision.motivos.contrato_cambiado'));
    Reviews::cancel($review, $this->manager, 'Motivo inventado');
    expect(($this->open)($transfer)->para)->toBe('vendedor');
})->skipOnWindows();

it('stops when somebody else contracts it, and once handed over lets another one be opened for them', function () {
    ($this->install)();
    $review = ($this->ready)();
    $transfer = $review->transfer;
    Reviews::deliver($review, $this->manager, 'informe-revision');
    expect(Reviews::openable($transfer, $this->manager))->toHaveCount(0);
    $next = Quotes::revise($transfer->quotes()->sole(), $this->manager, 'Motivo inventado');
    ($this->accept)(Quotes::save($this->team->id, $this->manager, ['entrada' => $next->entrada, 'clientes' => [...$next->clientes ?? [], 'vendedor' => ['nombre' => 'Vendedora Ficticia', 'nif' => '00000000A'], 'comprador' => ['nombre' => 'Otra Compradora', 'nif' => '00000000C']]], $next));
    expect(Reviews::quote($review->fresh()))->toBeNull()->and(Reviews::openedFor($review->fresh())->cliente['nombre'])->toBe('Comprador Ficticio');
    ($this->tab)($transfer)->assertSee([__('traspasos_revision.motivos.contrato_cambiado_entregado'), 'Comprador Ficticio']);
    $second = ($this->open)($transfer);
    expect(Reviews::client($second)->cliente['nombre'])->toBe('Otra Compradora')->and($review->fresh()->estado)->toBe('informe_entregado');
})->skipOnWindows();

it('asks whether there is a conflict of interest also when the service and the review go in two quotes', function () {
    $transfer = ($this->file)(['revision' => null]);
    $alone = Quotes::save($this->team->id, $this->manager, ['transfer_id' => $transfer->id, 'entrada' => ['modalidad' => null, 'precio' => null, 'revision' => $this->scope], 'negocio' => ['nombre' => 'Bar Ficticio'], 'clientes' => ['comprador' => ['nombre' => 'Comprador Ficticio']]]);
    expect(($this->refusal)(fn () => Quotes::issue($alone, $this->manager)))->toBe('falta_conflicto');
    Quotes::checkConflict($alone, $this->manager, false, 'Nota inventada');
    expect(($this->refusal)(fn () => Quotes::issue($alone, $this->manager)))->toBe('hay_conflicto');

    // Accepted each on its own and put together afterwards, it is asked when the review is opened.
    $loose = ($this->accept)(Quotes::save($this->team->id, $this->manager, ['entrada' => ['modalidad' => null, 'precio' => null, 'revision' => $this->scope], 'negocio' => ['nombre' => 'Bar Ficticio'], 'clientes' => ['comprador' => ['nombre' => 'Comprador Ficticio']]]));
    Quotes::attach($loose, $transfer, $this->manager);
    $open = fn (array $datos): Review => Reviews::open($transfer, $this->manager, ['quote_id' => $loose->id, ...$datos]);
    expect(($this->refusal)(fn () => $open([])))->toBe('falta_conflicto')->and(($this->refusal)(fn () => $open(['sin_conflicto' => '0', 'nota' => 'Nota inventada'])))->toBe('hay_conflicto')
        ->and(($this->refusal)(fn () => $open(['sin_conflicto' => '1'])))->toBe('falta_nota')->and(Review::query()->count())->toBe(0);
    ($this->tab)($transfer)->mountAction(TestAction::make('abrir')->table())->callMountedAction()->assertHasFormErrors(['sin_conflicto', 'nota'])
        ->fillForm(['sin_conflicto' => 1, 'nota' => 'Comprobado de mentira'])->callMountedAction()->assertHasNoFormErrors()->assertNotified(__('traspasos_revision.hecho.abrir'));
    expect($loose->fresh()->conflicto)->toMatchArray(['sin_conflicto' => true, 'nota' => 'Comprobado de mentira'])->and(Review::query()->sole()->quote_id)->toBe($loose->id);
});

it('calls off and reopens only what was on screen', function () {
    $review = ($this->ready)();
    $seen = Reviews::mark($review);
    Reviews::conclude($review, $this->admin, 'Otra conclusión');
    expect(($this->refusal)(fn () => Reviews::cancel($review, $this->manager, 'Motivo inventado', $seen)))->toBe('ha_cambiado');
    Reviews::deliver($review, $this->manager, 'informe-revision');
    expect(($this->refusal)(fn () => Reviews::reopen($review, $this->manager, 'Motivo inventado', $seen)))->toBe('ha_cambiado')->and($review->fresh()->estado)->toBe('informe_entregado');

    // Somebody opens another one meanwhile: what is done here is still done to this one.
    $transfer = $review->transfer;
    $tab = ($this->tab)($transfer)->assertSet('revision', $review->id);
    Reviews::cancel(Reviews::reopen($review, $this->manager, 'Motivo inventado'), $this->manager, 'Motivo inventado');
    $second = ($this->open)($transfer);
    $tab->call('$refresh')->assertSet('revision', $review->id)->assertActionHidden(TestAction::make('cancelar')->table());
    expect($second->fresh()->estado)->toBe('en_curso');
})->skipOnWindows();

it('marks a preview as such, notices a new document and says so when nothing was found', function () {
    ($this->install)('activo', ['{{#aviso_borrador}}{{aviso_borrador}}{{/aviso_borrador}} {{sin_hallazgos}}{{#hay_hallazgos}}HAY{{/hay_hallazgos}} {{cliente_nombre}}']);
    $transfer = ($this->file)();
    $review = Reviews::conclude(($this->open)($transfer), $this->manager, 'Conclusión inventada');
    $text = fn (bool $preview): string => DocxPdf::text(Documents::docx('informe-revision', $review, $this->manager, $preview)['docx']);
    expect($text(true))->toContain(__('traspasos_documentos.aviso_previa'), __('traspasos_documentos.hallazgo.ninguno'))->not->toContain('HAY')->and($text(false))->not->toContain(__('traspasos_documentos.aviso_previa'));

    $seal = Reviews::seal($review);
    $buyers = array_map(function (string $name) use ($transfer): Person {
        $party = Party::query()->create(['team_id' => $this->team->id, 'created_by' => $this->manager->id, 'name' => $name, 'type' => 'buyer']);

        return People::save($transfer, $this->manager, ['party_id' => $party->id, 'rol' => 'comprador']);
    }, ['Comprador Ficticio', 'Interesada Ajena']);
    $transfer->requests()->create(['nombre' => 'Aval de Interesada Ajena', 'categoria' => 'local', 'parte' => 'comprador', 'person_id' => $buyers[1]->id]);
    expect(($this->refusal)(fn () => Reviews::deliver($review, $this->manager, 'informe-revision', $seal)))->toBe('ha_cambiado')
        // Another one interested is nobody's business.
        ->and(($this->refusal)(fn () => Documents::forReview('nota-carencias', $review->fresh(), $this->manager)))->toBe('nota_vacia');
    $transfer->quotes()->sole()->payers()->where('rol', 'comprador')->update(['party_id' => $buyers[0]->party_id]);
    $transfer->requests()->create(['nombre' => 'Aval propio', 'categoria' => 'local', 'parte' => 'comprador', 'person_id' => $buyers[0]->id]);
    expect(Documents::forReview('nota-carencias', $review->fresh(), $this->manager))->toMatchArray(['documentos_pendientes' => '•  Aval propio', 'hay_hallazgos' => null]);
})->skipOnWindows();

it('keeps findings encrypted, checked and changed only as they were seen', function () {
    $transfer = ($this->file)();
    $request = $transfer->requests()->create(['nombre' => 'Contrato inventado', 'categoria' => 'local', 'parte' => 'vendedor']);
    $foreign = ($this->file)()->requests()->create(['nombre' => 'Ajeno', 'categoria' => 'local', 'parte' => 'vendedor']);
    $review = ($this->open)($transfer);
    $finding = ($this->find)($review, ['evidencia' => 'Prueba inventada', 'impacto' => '1234.5', 'request_id' => (string) $request->id, 'responsable_id' => $this->sales->id, 'limite_el' => '2027-04-01', 'recomendacion' => 'Consejo inventado']);
    expect($finding->only(['descripcion', 'impacto_cents', 'request_id', 'responsable_id', 'estado']))->toBe(['descripcion' => 'Hallazgo inventado', 'impacto_cents' => 123450, 'request_id' => $request->id, 'responsable_id' => $this->sales->id, 'estado' => 'abierto'])
        ->and(json_encode(DB::table('clarto_transfer_findings')->sole()))->not->toContain('inventad');

    foreach ([['categoria' => null, 'sin_categoria'], ['descripcion' => ' ', 'sin_descripcion'], ['impacto' => '-1', 'importe_no_valido'], ['impacto' => '1.234', 'importe_no_valido'], ['limite_el' => 'ayer', 'fecha_no_valida'], ['request_id' => $foreign->id, 'datos_no_validos'],
        ['responsable_id' => ($this->member)('staff', $this->other)->id, 'responsable_no_valido'], ['riesgo' => 'otro', 'ficha_dato_no_valido'], ['estado' => 'descartado', 'ficha_dato_no_valido'], ['descripcion' => str_repeat('a', 5001), 'texto_largo']] as $case) {
        expect(($this->refusal)(fn () => ($this->find)($review, array_slice($case, 0, 1))))->toBe($case[0]);
    }
    expect(Finding::query()->count())->toBe(1);

    // Only what is given changes, and never over what somebody else has just saved.
    $seen = Reviews::mark($finding);
    Reviews::saveFinding($review, $this->manager, ['riesgo' => 'critico'], $finding, $seen);
    expect($finding->fresh()->only(['riesgo', 'descripcion', 'impacto_cents', 'request_id']))->toBe(['riesgo' => 'critico', 'descripcion' => 'Hallazgo inventado', 'impacto_cents' => 123450, 'request_id' => $request->id])
        ->and($finding->fresh()->limite_el->toDateString())->toBe('2027-04-01')
        ->and(($this->refusal)(fn () => Reviews::saveFinding($review, $this->admin, ['riesgo' => 'bajo'], $finding, $seen)))->toBe('ha_cambiado')
        ->and(($this->refusal)(fn () => Reviews::dismiss($finding, $this->admin, 'Motivo', $seen)))->toBe('ha_cambiado');
    // One of another review is not found in this one.
    $elsewhere = ($this->find)(($this->open)(($this->file)()));
    expect(($this->refusal)(fn () => Reviews::saveFinding($review, $this->manager, ['riesgo' => 'bajo'], $elsewhere)))->toBe('sin_permiso');
});

it('dismisses with a reason instead of deleting, and adds up only what stands', function () {
    $review = ($this->open)(($this->file)());
    expect(Reviews::summary($review, $this->manager))->toBe(['riesgos' => ['critico' => 0, 'alto' => 0, 'moderado' => 0, 'bajo' => 0, 'sin_verificar' => 0], 'impacto' => null]);
    ($this->find)($review, ['impacto' => '100.01']);
    ($this->find)($review, ['impacto' => '0.02', 'riesgo' => 'critico', 'estado' => 'resuelto']);
    ($this->find)($review, ['riesgo' => null]);
    $wrong = ($this->find)($review, ['impacto' => '500']);
    expect(($this->refusal)(fn () => Reviews::dismiss($wrong, $this->manager, ' ')))->toBe('falta_motivo');
    Reviews::dismiss($wrong, $this->manager, 'Motivo inventado');
    expect($wrong->fresh()->only(['estado', 'motivo']))->toBe(['estado' => 'descartado', 'motivo' => 'Motivo inventado'])
        ->and(($this->refusal)(fn () => Reviews::saveFinding($review, $this->manager, ['riesgo' => 'bajo'], $wrong)))->toBe('ya_descartado')
        ->and(Reviews::summary($review, $this->manager))->toBe(['riesgos' => ['critico' => 1, 'alto' => 1, 'moderado' => 0, 'bajo' => 0, 'sin_verificar' => 1], 'impacto' => 10001]);
});

it('shows a paper from a draft with its notice, but hands over only with an active template', function () {
    ($this->install)('borrador');
    $review = ($this->open)(($this->file)());
    ($this->find)($review);
    $made = Reviews::preview($review, $this->manager, 'nota-carencias');
    expect($made)->toMatchArray(['borrador' => true, 'pdf' => '%PDF-1.4 fake'])->and($made['nombre'])->toStartWith('vista-previa-TR-2027-')
        ->and(DocxPdf::text(Documents::docx('nota-carencias', $review)['docx']))->toContain(__('traspasos_documentos.aviso_borrador'))
        ->and(($this->refusal)(fn () => Reviews::deliver($review, $this->manager, 'nota-carencias')))->toBe('plantilla_borrador')
        ->and(($this->refusal)(fn () => Reviews::deliver($review, $this->manager, 'informe-revision')))->toBe('sin_conclusiones')
        ->and(($this->refusal)(fn () => Reviews::deliver($review, $this->manager, 'presupuesto')))->toBe('datos_no_validos')
        ->and($review->fresh()->estado)->toBe('en_curso')->and(Report::query()->count())->toBe(0)->and(Storage::disk(config('firma.disk'))->allFiles('traspasos'))->toBe([]);
})->skipOnWindows();

it('keeps what is handed over, never makes it again and tells when it is not the same file', function () {
    $review = ($this->ready)();
    $seal = Reviews::seal($review);
    $note = Reviews::deliver($review, $this->manager, 'nota-carencias', $seal);
    expect($review->fresh()->estado)->toBe('nota_entregada')->and($note->only(['tipo', 'version', 'sha256', 'user_id']))->toBe(['tipo' => 'nota-carencias', 'version' => 1, 'sha256' => hash('sha256', '%PDF-1.4 fake'), 'user_id' => $this->manager->id])
        ->and($note->entregado_el->toDateString())->toBe('2027-03-10')
        // The other click, with what was on screen.
        ->and(($this->refusal)(fn () => Reviews::deliver($review, $this->manager, 'nota-carencias', $seal)))->toBe('ha_cambiado')->and(Report::query()->count())->toBe(1);

    $report = Reviews::deliver($review, $this->manager, 'informe-revision');
    expect($review->fresh()->estado)->toBe('informe_entregado');
    $finding = $review->findings()->sole();
    foreach ([fn () => ($this->find)($review), fn () => Reviews::saveFinding($review, $this->manager, ['riesgo' => 'bajo'], $finding), fn () => Reviews::dismiss($finding, $this->manager, 'Motivo'), fn () => Reviews::conclude($review, $this->manager, 'Otra'),
        fn () => Reviews::cancel($review, $this->manager, 'Motivo'), fn () => Reviews::preview($review, $this->manager, 'informe-revision'), fn () => Reviews::deliver($review, $this->manager, 'informe-revision')] as $do) {
        expect(($this->refusal)($do))->toBe('no_en_ese_estado');
    }

    // The program that makes the PDF is no longer needed: it is the file that was kept.
    config(['clarto.documentacion.soffice' => 'no-such-program']);
    expect(Reviews::download($report, $this->manager))->toBe(['nombre' => $review->transfer->referencia.'-informe-revision-v1.pdf', 'pdf' => '%PDF-1.4 fake']);
    config(['clarto.documentacion.soffice' => $this->soffice]);

    expect(($this->refusal)(fn () => Reviews::reopen($review, $this->manager, '')))->toBe('falta_motivo');
    Reviews::reopen($review, $this->manager, 'Motivo inventado');
    expect($review->fresh()->estado)->toBe('nota_entregada')->and(($this->refusal)(fn () => Reviews::reopen($review, $this->manager, 'Otra vez')))->toBe('no_en_ese_estado')
        ->and(Documents::forReview('informe-revision', $review->fresh())['informe_version'])->toBe('2');
    Reviews::deliver($review, $this->manager, 'informe-revision');
    expect(Report::query()->where('tipo', 'informe-revision')->pluck('version')->all())->toBe([1, 2])->and(Reviews::download($report, $this->manager)['pdf'])->toBe('%PDF-1.4 fake');

    Storage::disk(config('firma.disk'))->put($report->path, '%PDF-1.4 otro');
    expect(($this->refusal)(fn () => Reviews::download($report, $this->manager)))->toBe('archivo_alterado');
    Storage::disk(config('firma.disk'))->delete($report->path);
    expect(($this->refusal)(fn () => Reviews::download($report, $this->manager)))->toBe('archivo_alterado');
})->skipOnWindows();

it('hands nothing over if something changes while the PDF is being made', function () {
    $review = ($this->ready)();
    $once = true;
    FormTemplate::retrieved(function () use ($review, &$once): void {
        if ($once) {
            $once = false;
            ($this->find)($review, ['riesgo' => 'critico']);
        }
    });
    expect(($this->refusal)(fn () => Reviews::deliver($review, $this->manager, 'informe-revision')))->toBe('ha_cambiado')
        ->and($once)->toBeFalse()->and($review->fresh()->estado)->toBe('en_curso')->and(Report::query()->count())->toBe(0)->and(Storage::disk(config('firma.disk'))->allFiles('traspasos'))->toBe([]);
})->skipOnWindows();

it('says in the papers what was found, and neither its price nor who the other party is', function () {
    $transfer = ($this->file)();
    $review = ($this->open)($transfer);
    $prepared = fn (string $name, string $side, array $more = []) => $transfer->requests()->create(['nombre' => $name, 'categoria' => 'local', 'parte' => $side, ...$more]);
    $prepared('Contrato de alquiler', 'vendedor', ['clave' => 'contrato_alquiler']);
    $prepared('Carta de Vendedora Ficticia', 'vendedor');
    $prepared('Aval inventado', 'comprador');
    $prepared('Nota interna', 'interno');
    $prepared('Ya entregado', 'comprador', ['estado' => 'recibido']);
    ($this->find)($review, ['riesgo' => 'critico', 'descripcion' => "Deuda {{total}}\nsin declarar.", 'impacto' => '1500.25', 'recomendacion' => 'Pedir :importe por escrito', 'evidencia' => 'Prueba interna', 'responsable_id' => $this->sales->id]);
    ($this->find)($review, ['riesgo' => 'critico', 'categoria' => 'laboral', 'descripcion' => 'Ya arreglado', 'estado' => 'resuelto']);
    Reviews::dismiss(($this->find)($review, ['descripcion' => 'Hallazgo descartado', 'impacto' => '9']), $this->manager, 'Motivo inventado');
    $review = Reviews::conclude($review, $this->manager, "Primera\n\nSegunda");

    $note = Documents::forReview('nota-carencias', $review, $this->manager);
    $report = Documents::forReview('informe-revision', $review, $this->manager);
    expect(array_keys($note))->toBe(array_keys($report))
        ->and($report)->toMatchArray(['cliente_nombre' => 'Comprador Ficticio', 'cliente_parte' => 'Comprador', 'negocio_nombre' => 'Bar Ficticio', 'negocio_titular' => null, 'fecha' => '10/03/2027', 'informe_version' => '1',
            'revision' => 'Revisión focalizada', 'revision_areas' => 'Fiscal, Laboral', 'revision_plazo' => '9', 'revision_profesionales' => null, 'documentos_pendientes' => null, 'impacto_total' => '1.500,25 €', 'conclusiones' => "Primera\u{2028}Segunda",
            'hallazgos_critico' => "•  Fiscal: Deuda {total}\u{2028}sin declarar.\u{2028}Impacto estimado: 1.500,25 €\u{2028}Recomendación: Pedir :importe por escrito\u{2028}•  Laboral: Ya arreglado\u{2028}Ya está resuelto",
            'hallazgos_alto' => null, 'hallazgos_moderado' => null, 'hallazgos_bajo' => null, 'hallazgos_sin_verificar' => null])
        ->and($note)->toMatchArray(['conclusiones' => null, 'documentos_pendientes' => "•  Contrato de alquiler\u{2028}•  Otro documento (Local)\u{2028}•  Aval inventado", 'hallazgos_critico' => $report['hallazgos_critico']]);

    // Whatever leaks, leaks in a template that prints it all.
    ($this->install)('activo', array_map(fn (string $key): string => $key.'={{'.$key.'}}¶', array_keys($report)));
    foreach (Documents::REVIEW as $tipo) {
        $paper = Documents::docx($tipo, $review, $this->manager);
        foreach (['Vendedora', '00000000A', 'Titular Reservado', '1.111,00', '1.344,31', '233,31', 'Hito inventado', 'Prueba interna', 'descartado', 'interna', $this->sales->name] as $secret) {
            expect(DocxPdf::text($paper['docx']).$paper['nombre'])->not->toContain($secret);
        }
    }
    // Asked for a price, it is refused instead of leaving a blank.
    ($this->install)('activo', ['{{cliente_nombre}} {{revision_total}}']);
    expect(($this->refusal)(fn () => Documents::docx('informe-revision', $review)))->toBe('plantilla_rota');
});

it('does not hand over an empty note, nor names reserved documents to whoever may not know of them', function () {
    ($this->install)();
    $transfer = ($this->file)();
    $review = ($this->open)($transfer);
    expect(($this->refusal)(fn () => Reviews::deliver($review, $this->manager, 'nota-carencias')))->toBe('nota_vacia');
    $reserved = $transfer->requests()->create(['nombre' => 'Balance inventado', 'categoria' => 'contabilidad', 'parte' => 'comprador']);
    $finding = ($this->find)($review, ['request_id' => $reserved->id]);
    $note = Reviews::deliver($review, $this->manager, 'nota-carencias');
    expect(Documents::forReview('nota-carencias', $review, $this->manager)['documentos_pendientes'])->toBe('•  Balance inventado');

    $reviewer = ($this->reviewer)();
    foreach ([fn () => Reviews::preview($review, $reviewer, 'nota-carencias'), fn () => Reviews::deliver($review, $reviewer, 'nota-carencias'), fn () => Reviews::download($note, $reviewer), fn () => Documents::docx('nota-carencias', $review)] as $do) {
        expect(($this->refusal)($do))->toBe('reservada');
    }
    expect(($this->refusal)(fn () => Reviews::preview($review, $reviewer, 'informe-revision')))->toBeNull();
    // They keep the one there was, which they do not see, and cannot choose another.
    Reviews::saveFinding($review, $reviewer, ['request_id' => $reserved->id, 'riesgo' => 'bajo'], $finding);
    expect($finding->fresh()->only(['request_id', 'riesgo']))->toBe(['request_id' => $reserved->id, 'riesgo' => 'bajo'])
        ->and(($this->refusal)(fn () => Reviews::saveFinding($review, $reviewer, ['categoria' => 'fiscal', 'descripcion' => 'Otro', 'request_id' => $reserved->id])))->toBe('datos_no_validos');
    ($this->as)($reviewer);
    ($this->tab)($transfer)->assertOk()->assertSee(__('traspasos_revision.documento_reservado'))->assertDontSee('Balance inventado')
        ->mountAction(TestAction::make('editar')->table($finding))->assertSchemaStateSet(['request_id' => $reserved->id])->assertDontSee('Balance inventado')
        ->fillForm(['riesgo' => 'moderado'])->callMountedAction()->assertHasNoFormErrors();
    expect($finding->fresh()->only(['request_id', 'riesgo']))->toBe(['request_id' => $reserved->id, 'riesgo' => 'moderado']);
})->skipOnWindows();

it('is never something to sign, nor counts for accepting the quote', function () {
    ($this->install)();
    $review = ($this->ready)();
    $quote = Reviews::quote($review);
    expect(array_keys(Reviews::PAPERS))->toBe(Documents::REVIEW)->and(array_diff(Documents::REVIEW, Documents::UNSIGNED))->toBe([]);
    foreach ($quote->payers as $payer) {
        expect(array_intersect(Documents::REVIEW, [...Documents::available($quote, $payer), ...Documents::signable($quote, $payer)]))->toBe([]);
        foreach (Documents::REVIEW as $tipo) {
            expect(($this->refusal)(fn () => Documents::forSigning($tipo, $payer)))->toBe('traspasos_firma.motivos.no_se_firma')
                ->and(($this->refusal)(fn () => Documents::docx($tipo, $payer)))->toBe('documento_no_disponible');
        }
    }
    expect(array_intersect(Documents::REVIEW, Documents::PERSONAL))->toBe([])->and(($this->refusal)(fn () => Documents::docx('presupuesto', $review)))->toBe('documento_no_disponible');
    Reviews::deliver($review, $this->manager, 'informe-revision');
    expect(TransferSignature::query()->count())->toBe(0);
})->skipOnWindows();

it('is only for whoever has the permission, in their company, and tells the others nothing in the history', function () {
    $review = ($this->ready)();
    $transfer = $review->transfer;
    $finding = $review->findings()->sole();
    $report = Reviews::deliver($review, $this->manager, 'nota-carencias');
    $spare = ($this->file)();
    foreach ([$this->sales, ($this->member)(IntelligenceAccess::ANALYST), ($this->member)('admin', $this->other)] as $user) {
        foreach ([fn () => Reviews::open($spare, $user, ['quote_id' => $spare->quotes()->sole()->id]), fn () => Reviews::openable($spare, $user), fn () => Reviews::saveFinding($review, $user, ['categoria' => 'fiscal', 'descripcion' => 'x']),
            fn () => Reviews::saveFinding($review, $user, ['riesgo' => 'bajo'], $finding), fn () => Reviews::dismiss($finding, $user, 'Motivo'), fn () => Reviews::conclude($review, $user, 'x'), fn () => Reviews::preview($review, $user, 'nota-carencias'),
            fn () => Reviews::deliver($review, $user, 'informe-revision'), fn () => Reviews::download($report, $user), fn () => Reviews::cancel($review, $user, 'Motivo'), fn () => Reviews::reopen($review, $user, 'Motivo'), fn () => Reviews::summary($review, $user)] as $do) {
            expect(($this->refusal)($do))->toBe('sin_permiso');
        }
    }
    Reviews::deliver($review, $this->manager, 'informe-revision');
    Reviews::reopen($review, $this->manager, 'Motivo secreto');
    Reviews::cancel($review, $this->manager, 'Motivo secreto');
    $lines = ($this->history)($review);
    expect(array_column($lines, 'que'))->toBe(['revision_abierta', 'revision_nota_entregada', 'revision_informe_entregado', 'revision_reabierta', 'revision_cancelada'])->and(array_filter(array_column($lines, 'datos')))->toBe([]);

    ($this->as)($this->sales);
    ($this->tab)($transfer)->assertForbidden();
    expect(ReviewRelationManager::canViewForRecord($transfer, EditTransfer::class))->toBeFalse();
    Livewire::test(EditTransfer::class, ['record' => $transfer->getRouteKey()])->assertDontSee(__('traspasos_ficha.pestanas.reviews'))->mountAction('historial')
        ->assertMountedActionModalSee(array_values(__('traspasos_revision.historial')))->assertMountedActionModalDontSee(['secreto', 'inventado']);
    // Of the reviews somebody may see, only those of the transfers they carry.
    $reviewer = ($this->reviewer)();
    $colleague = ($this->member)('staff');
    expect(($this->refusal)(fn () => Reviews::summary($review, $reviewer)))->toBeNull()->and(($this->refusal)(fn () => Reviews::summary($review, $colleague)))->toBe('sin_permiso');
})->skipOnWindows();

it('does all of it from the tab', function () {
    ($this->install)();
    $empty = ($this->file)(['revision' => null]);
    ($this->tab)($empty)->assertOk()->assertSee(__('traspasos_revision.vacio.sin_presupuesto'))->assertActionHidden(TestAction::make('abrir')->table())->assertActionHidden(TestAction::make('anadir')->table());

    $transfer = ($this->file)();
    $tab = ($this->tab)($transfer)->assertSee(__('traspasos_revision.vacio.sin_abrir'))->mountAction(TestAction::make('abrir')->table())
        ->assertSchemaStateSet(['quote_id' => $transfer->quotes()->sole()->id, 'plazo_el' => '2027-03-19'])->fillForm(['encargado_id' => $this->admin->id])->callMountedAction()->assertHasNoFormErrors()
        ->assertSee([__('traspasos_revision.vacio.sin_hallazgos'), 'Tres ejercicios inventados', '19/03/2027'])->assertActionHidden(TestAction::make('abrir')->table());
    $tab->mountAction(TestAction::make('anadir')->table())->fillForm(['categoria' => 'fiscal', 'descripcion' => 'Leve inventado', 'riesgo' => 'bajo', 'impacto' => 'mil'])->callMountedAction()->assertHasFormErrors(['impacto'])
        ->fillForm(['impacto' => '1.234,5'])->callMountedAction()->assertHasNoFormErrors()->assertNotified(__('traspasos_revision.hecho.guardar'));
    $review = Review::query()->sole();
    $low = $review->findings()->sole();
    $high = ($this->find)($review, ['riesgo' => 'critico']);
    $gone = Reviews::dismiss(($this->find)($review, ['riesgo' => 'critico']), $this->manager, 'Motivo inventado');
    expect($low->impacto_cents)->toBe(123450);
    ($this->tab)($transfer)->assertCanSeeTableRecords([$high, $low, $gone], inOrder: true)->assertSee([__('traspasos_revision.riesgos.critico'), "1.234,50\u{A0}€", 'Motivo inventado'])
        ->assertActionHidden(TestAction::make('editar')->table($gone))->assertActionVisible(TestAction::make('ver')->table($gone))
        ->mountAction(TestAction::make('editar')->table($low))->assertSchemaStateSet(['impacto' => '1.234,50', 'riesgo' => 'bajo'])->fillForm(['estado' => 'resuelto'])->callMountedAction()->assertHasNoFormErrors()
        ->callAction(TestAction::make('descartar')->table($high), ['motivo' => 'Motivo inventado'])->assertHasNoFormErrors()
        ->callAction(TestAction::make('conclusiones')->table(), ['conclusiones' => 'Conclusión inventada'])->assertHasNoFormErrors()
        ->callAction(TestAction::make('previsualizar')->table(), ['tipo' => 'informe-revision'])->assertFileDownloaded()
        ->callAction(TestAction::make('nota-carencias')->table())->assertNotified(__('traspasos_revision.hecho.entregar'))
        ->callAction(TestAction::make('informe-revision')->table())->assertNotified(__('traspasos_revision.hecho.entregar'));
    expect($low->fresh()->estado)->toBe('resuelto')->and($high->fresh()->estado)->toBe('descartado')->and($review->fresh()->estado)->toBe('informe_entregado');
    $report = Report::query()->where('tipo', 'informe-revision')->sole();
    $tab = ($this->tab)($transfer)->assertSee(['Conclusión inventada', __('traspasos_revision.cabecera.entregas')])->call('descargar', $report->id)->assertFileDownloaded($transfer->referencia.'-informe-revision-v1.pdf', '%PDF-1.4 fake');
    foreach (['anadir', 'conclusiones', 'previsualizar', 'nota-carencias', 'informe-revision', 'cancelar'] as $name) {
        $tab->assertActionHidden(TestAction::make($name)->table());
    }
    $tab->assertActionHidden(TestAction::make('editar')->table($low))->callAction(TestAction::make('reabrir')->table(), ['motivo' => 'Motivo inventado'])->assertHasNoFormErrors()
        ->callAction(TestAction::make('cancelar')->table(), ['motivo' => 'Motivo inventado'])->assertHasNoFormErrors()->callAction(TestAction::make('abrir')->table())->assertHasNoFormErrors();
    $second = Review::query()->latest('id')->first();
    // The latest one, unless another is chosen; one of another transfer never.
    $tab->assertSet('revision', $second->id)->assertCanNotSeeTableRecords([$low])->set('revision', $review->id)->assertCanSeeTableRecords([$low]);
    $foreign = ($this->open)(($this->file)());
    $other = ($this->find)($foreign, ['descripcion' => 'Hallazgo ajeno']);
    ($this->tab)($transfer)->set('revision', $foreign->id)->assertDontSee('Hallazgo ajeno')->assertCanNotSeeTableRecords([$other]);
})->skipOnWindows();

it('does not write over a finding somebody else has changed, and shuts when the permission is taken away', function () {
    $transfer = ($this->file)();
    $review = ($this->open)($transfer);
    $finding = ($this->find)($review);
    $tab = ($this->tab)($transfer)->mountAction(TestAction::make('editar')->table($finding))->fillForm(['descripcion' => 'Escrito encima']);
    Reviews::saveFinding($review, $this->admin, ['riesgo' => 'critico'], $finding);
    $tab->callMountedAction()->assertNotified(__('traspasos_revision.motivos.ha_cambiado'));
    expect($finding->fresh()->descripcion)->toBe('Hallazgo inventado');

    DB::table('role_has_permissions')->where('permission_id', DB::table('permissions')->where('name', TransferAccess::DILIGENCE)->value('id'))->delete();
    $tab->call('$refresh')->assertForbidden();
});

it('says the same in Spanish, English and Turkish', function () {
    $texts = fn (string $locale): array => array_keys(Arr::dot(require lang_path($locale.'/traspasos_revision.php')));
    expect($texts('en'))->toBe($texts('es'))->and($texts('tr'))->toBe($texts('es'))
        ->and(array_keys(__('traspasos_revision.estados')))->toBe(Review::STATES)->and(array_keys(__('traspasos_revision.riesgos')))->toBe(Finding::RISKS)->and(array_keys(__('traspasos_revision.situaciones')))->toBe(Finding::STATES);
});
