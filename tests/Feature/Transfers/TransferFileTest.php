<?php

declare(strict_types=1);

use App\Filament\Transfers\Figures;
use App\Filament\Transfers\QuoteResource;
use App\Filament\Transfers\QuoteResource\Pages\CreateQuote;
use App\Filament\Transfers\QuoteResource\Pages\EditQuote;
use App\Filament\Transfers\TransferResource;
use App\Filament\Transfers\TransferResource\Pages\CreateTransfer;
use App\Filament\Transfers\TransferResource\Pages\EditTransfer;
use App\Filament\Transfers\TransferResource\Pages\ListTransfers;
use App\Filament\Transfers\TransferResource\RelationManagers\ChargesRelationManager;
use App\Filament\Transfers\TransferResource\RelationManagers\QuotesRelationManager;
use App\Filament\Transfers\TransferResource\RelationManagers\ReviewRelationManager;
use App\Intelligence\IntelligenceAccess;
use App\Models\User;
use App\Transfers\Models\DocumentRequest;
use App\Transfers\Models\Payer;
use App\Transfers\Models\Person;
use App\Transfers\Models\Quote;
use App\Transfers\Models\Tariff;
use App\Transfers\Models\Transfer;
use App\Transfers\Quotes;
use App\Transfers\Repricing;
use App\Transfers\TransferAccess;
use App\Transfers\Transfers;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\RealEstate\Parties\Models\Party;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\SharedQuote;
use Tests\Support\TransferTariff;

require_once __DIR__.'/../Intelligence/StudyHelpers.php';

/** The file of a transfer. Invented figures and people: A at 30,000 is 2,900; at 50,000, 4,300; at 60,000, 5,000 (all of its fourth bracket). */
beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2027-03-10 11:00', 'Europe/Madrid')->utc());
    $this->team = Team::factory()->create(['user_id' => User::factory()->create()->id]);
    $this->other = Team::factory()->create(['user_id' => User::factory()->create()->id]);
    $this->member = fn (string $role, ?Team $team = null): User => b4Role(User::factory()->create(['current_team_id' => ($team ?? $this->team)->id, 'locale' => 'es']), $team ?? $this->team, $role);
    $this->sales = ($this->member)('staff');
    $this->colleague = ($this->member)('staff');
    $this->manager = ($this->member)(IntelligenceAccess::MANAGER);
    $this->admin = ($this->member)('admin');
    $this->foreigner = ($this->member)('admin', $this->other);
    $this->tariff = Tariff::query()->create(['team_id' => $this->team->id, 'valores' => TransferTariff::values()]);
    $this->tariff->approve($this->admin, Carbon::parse('2027-01-01'));

    $this->file = fn (array $datos = [], ?User $by = null): Transfer => Transfers::save($this->team->id, $by ?? $this->sales, ['nombre' => 'Bar Ficticio', ...$datos]);
    $this->party = fn (string $name, ?Team $team = null): Party => Party::query()->create(['team_id' => ($team ?? $this->team)->id, 'created_by' => $this->admin->id, 'name' => $name, 'type' => 'vendor']);
    $this->quote = fn (Transfer $transfer, array $entrada = [], ?User $by = null): Quote => Quotes::save($this->team->id, $by ?? $this->sales, [
        'transfer_id' => $transfer->id, 'entrada' => ['modalidad' => 'A', 'precio' => '30000', 'reparto' => ['tipo' => 'vendedor'], ...$entrada],
        'negocio' => ['nombre' => 'Bar Ficticio'], 'clientes' => ['vendedor' => ['nombre' => 'Vendedora Ficticia'], 'comprador' => ['nombre' => 'Comprador Ficticio']],
    ]);
    /** Issued when the fees could still be shared. */
    $this->shared = fn (Transfer $transfer, array $split = ['tipo' => 'mitades']): Quote => SharedQuote::make(Quotes::issue(($this->quote)($transfer), $this->sales), $split);
    $this->accept = function (Quote $quote): Quote {
        $quote = $quote->estado === 'simulacion' ? Quotes::issue($quote, $this->sales) : $quote;
        foreach ($quote->payers->where('total_cents', '>', 0) as $payer) {
            $quote = Quotes::accept($payer, $this->sales);
        }

        return $quote->fresh();
    };
    $this->price = fn (Transfer $transfer, array $prices): Transfer => Transfers::save($this->team->id, $this->sales, ['precios' => $prices], $transfer);
    $this->refusal = fn (Closure $do): ?string => TransferTariff::refusal($do);
    $this->open = fn (Transfer $transfer): Testable => Livewire::test(EditTransfer::class, ['record' => $transfer->getRouteKey()]);
    $this->as = function (User $user): void {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->team);
    };
    app()->setLocale('es');
    ($this->as)($this->sales);
});

afterEach(fn () => Carbon::setTestNow());

it('creates a file with its name alone, with a reference of its own series, and opens it', function () {
    ($this->quote)(($this->file)());   // TN-…1 and TR-…1: they do not share their count
    Livewire::test(CreateTransfer::class)->call('create')->assertHasFormErrors(['nombre'])
        ->fillForm(['nombre' => 'Cafetería Ficticia', 'actividad' => 'Hostelería', 'precios' => ['solicitado' => '30.000,50']])->call('create')->assertHasNoFormErrors()->assertRedirect();

    $transfer = Transfer::query()->latest('id')->first();
    expect($transfer->only(['nombre', 'referencia', 'estado', 'user_id', 'team_id', 'precios']))
        ->toBe(['nombre' => 'Cafetería Ficticia', 'referencia' => 'TN-2027-00002', 'estado' => 'preparacion', 'user_id' => $this->sales->id, 'team_id' => $this->team->id, 'precios' => ['solicitado' => '30000.50']])
        ->and(Quote::query()->sole()->referencia)->toBe('TR-2027-00001');
    ($this->open)($transfer)->assertFormSet(['nombre' => 'Cafetería Ficticia', 'precios.solicitado' => '30.000,50'])->assertOk();
});

it('changes the file from the screen, with losses where there may be some, and says what is badly written', function () {
    ($this->as)($this->manager);
    $transfer = ($this->file)();
    ($this->open)($transfer)
        ->fillForm(['economia' => ['beneficio' => ['valor' => '-1.234,5', 'grado' => 'documentado'], 'facturacion' => ['valor' => '-3']]])->call('save')->assertHasFormErrors(['economia.facturacion.valor'])
        ->fillForm(['estado' => 'disponible', 'economia' => ['facturacion' => ['valor' => null]], 'local' => ['tenencia' => 'alquiler', 'renta' => '900', 'fin_contrato' => '2030-01-31'], 'laboral' => ['trabajadores' => '3']])
        ->call('save')->assertHasNoFormErrors()->assertNotified();

    $transfer->refresh();
    expect($transfer->estado)->toBe('disponible')->and($transfer->economia)->toBe(['beneficio' => ['valor' => '-1234.5', 'grado' => 'documentado']])
        ->and($transfer->local)->toEqual(['tenencia' => 'alquiler', 'fin_contrato' => '2030-01-31', 'renta' => '900'])->and($transfer->laboral)->toBe(['trabajadores' => '3'])
        ->and((string) DB::table('clarto_transfers')->value('economia'))->not->toContain('1234')
        ->and($transfer->historial[1]['datos'])->toMatchArray(['cambios' => ['estado', 'local', 'economia', 'laboral'], 'estado' => 'disponible']);
    ($this->open)($transfer)->assertFormSet(['economia.beneficio.valor' => '-1.234,5'])->mountAction('historial')
        ->assertMountedActionModalSee([__('traspasos_ficha.historial.guardado'), __('traspasos_ficha.estados.disponible'), __('traspasos_ficha.campos.economia')]);
});

it('never sends what is restricted to whoever may not see it, and does not lose it when they save', function () {
    $transfer = ($this->file)();
    Transfers::save($this->team->id, $this->manager, ['economia' => ['facturacion' => ['valor' => '987654', 'grado' => 'verificado']], 'laboral' => ['convenio' => 'Convenio reservado'], 'precios' => ['recomendado' => '50000']], $transfer);
    $url = TransferResource::getUrl('edit', ['record' => $transfer]);

    $html = $this->get($url)->assertOk()->getContent();
    expect($html)->not->toContain('987654')->not->toContain('987.654')->not->toContain('Convenio reservado')->not->toContain(__('traspasos_ficha.bloques.economia'))
        ->toContain('50.000');   // the recommended price is told to the client
    $page = ($this->open)($transfer);
    expect(array_filter(Arr::dot(Arr::only($page->get('data'), ['economia', 'laboral', 'historial'])), fn (mixed $value): bool => $value !== null))->toBe([]);
    $page->fillForm(['actividad' => 'Hostelería'])
        // Put in by hand, it is neither taken nor does it empty what there was.
        ->set('data.economia', ['facturacion' => ['valor' => '1']])->set('data.user_id', $this->colleague->id)->call('save')->assertHasNoFormErrors();
    expect($transfer->fresh())->actividad->toBe('Hostelería')->economia->toBe(['facturacion' => ['valor' => '987654', 'grado' => 'verificado']])->laboral->toBe(['convenio' => 'Convenio reservado'])->user_id->toBe($this->sales->id);

    ($this->as)($this->manager);
    expect($this->get($url)->assertOk()->getContent())->toContain('987.654')->toContain('Convenio reservado');
});

it('lets only who adjusts change who carries it, and only to somebody of the team', function () {
    $transfer = ($this->file)();
    ($this->as)($this->manager);
    ($this->open)($transfer)->set('data.user_id', $this->foreigner->id)->call('save')->assertHasFormErrors(['user_id']);
    ($this->open)($transfer)->fillForm(['user_id' => $this->colleague->id])->call('save')->assertHasNoFormErrors();
    expect($transfer->fresh()->user_id)->toBe($this->colleague->id)
        ->and(($this->refusal)(fn () => Transfers::save($this->team->id, $this->manager, ['user_id' => $this->foreigner->id], $transfer->fresh())))->toBe('responsable_no_valido');
    // And whoever does not carry it any more no longer opens it.
    ($this->as)($this->sales);
    $this->get(TransferResource::getUrl('edit', ['record' => $transfer]))->assertNotFound();
});

it('takes only a property of the company', function () {
    $ours = b4Property($this->team, $this->admin, ['title' => 'Local Ficticio']);
    $theirs = b4Property($this->other, $this->foreigner, ['title' => 'Local Ajeno']);
    $transfer = ($this->file)();
    $page = ($this->open)($transfer);
    $select = $page->instance()->form->getFlatFields()['property_id'];
    expect(array_keys($select->getSearchResults('Local')))->toBe([$ours->id]);

    $page->set('data.property_id', $theirs->id)->call('save')->assertHasFormErrors(['property_id']);
    expect(($this->refusal)(fn () => Transfers::save($this->team->id, $this->sales, ['property_id' => $theirs->id], $transfer->fresh())))->toBe('inmueble_no_valido');
    ($this->open)($transfer)->fillForm(['property_id' => $ours->id])->call('save')->assertHasNoFormErrors();
    expect($transfer->fresh()->property_id)->toBe($ours->id);
});

it('does not write over what somebody else has changed since it was opened', function () {
    $transfer = ($this->file)();
    $page = ($this->open)($transfer);
    Transfers::save($this->team->id, $this->manager, ['nombre' => 'Bar Cambiado'], $transfer->fresh());
    $page->fillForm(['nombre' => 'Bar Antiguo'])->call('save')->assertNotified(__('traspasos_motivos.ficha_ha_cambiado'));
    expect($transfer->fresh()->nombre)->toBe('Bar Cambiado');
    // Two in a row from the same screen are of the same person.
    ($this->open)($transfer)->fillForm(['nombre' => 'Uno'])->call('save')->fillForm(['nombre' => 'Dos'])->call('save')->assertHasNoFormErrors();
    expect($transfer->fresh()->nombre)->toBe('Dos');
});

it('shows each one their transfers, filtered by state, and nothing of another company', function () {
    [$own, $theirs] = [($this->file)(['estado' => 'disponible']), ($this->file)([], $this->colleague)];
    $foreign = Transfers::save($this->other->id, $this->foreigner, ['nombre' => 'Ajeno']);
    Livewire::test(ListTransfers::class)->assertCanSeeTableRecords([$own])->assertCanNotSeeTableRecords([$theirs, $foreign])
        ->filterTable('estado', 'negociacion')->assertCanNotSeeTableRecords([$own])->filterTable('estado', 'disponible')->assertCanSeeTableRecords([$own]);
    foreach ([$theirs, $foreign] as $one) {
        $this->get(TransferResource::getUrl('edit', ['record' => $one]))->assertNotFound();
        expect(($this->refusal)(fn () => Transfers::save($this->team->id, $this->sales, ['nombre' => 'X'], $one)))->toBe('sin_permiso');
    }
    ($this->as)($this->manager);
    Livewire::test(ListTransfers::class)->assertCanSeeTableRecords([$own, $theirs])->assertCanNotSeeTableRecords([$foreign]);
    expect(TransferAccess::limit(Transfer::query(), $this->manager, $this->other->id)->count())->toBe(0);
});

it('starts a quote from the file, and it stays with it in whatever comes out of it', function () {
    [$seller, $agent, $buyer] = [($this->party)('Vendedora Ficticia'), ($this->party)('Gestora Ficticia'), ($this->party)('Comprador Ficticio')];
    $transfer = ($this->file)(['actividad' => 'Hostelería', 'razon_social' => 'Ficticia SL', 'precios' => ['solicitado' => '30000', 'negociado' => '1', 'recomendado' => '50000']]);
    $represented = $transfer->people()->create(['party_id' => $seller->id, 'rol' => 'vendedor']);
    $transfer->people()->create(['party_id' => $agent->id, 'rol' => 'representante', 'representa_id' => $represented->id]);
    $transfer->people()->create(['party_id' => $buyer->id, 'rol' => 'comprador']);

    Livewire::withQueryParams(['traspaso' => $transfer->id])->test(CreateQuote::class)->assertSee($transfer->referencia)
        ->assertFormSet(['precio' => '50.000', 'origen_precio' => 'recomendado', 'negocio.nombre' => 'Bar Ficticio', 'negocio.titular' => 'Ficticia SL',
            'clientes.vendedor.party_id' => $seller->id, 'clientes.vendedor.representante' => 'Gestora Ficticia', 'clientes.comprador.nombre' => 'Comprador Ficticio'])
        ->call('create')->assertHasNoFormErrors();
    $quote = $transfer->quotes()->sole();
    expect($quote->total_cents)->toBe(520300)->and($quote->entrada['origen_precio'])->toBe('recomendado')->and($quote->payers->pluck('party_id')->all())->toBe([$seller->id]);

    expect(Quotes::duplicate($quote, $this->sales)->transfer_id)->toBe($transfer->id);
    $issued = SharedQuote::make(Quotes::issue($quote, $this->sales));
    expect(Quotes::revise($issued, $this->sales, 'Motivo inventado')->transfer_id)->toBe($transfer->id)
        ->and(Quotes::resplit($issued, $this->sales, ['tipo' => 'vendedor'], [], 'Motivo inventado')->transfer_id)->toBe($transfer->id);
    // The quote leads to its file.
    Livewire::test(EditQuote::class, ['record' => $quote->getRouteKey()])->assertSee($transfer->referencia)->assertActionHidden('ficha');
});

it('does not start a quote from the file of somebody else', function (string $whose) {
    $transfer = $whose === 'colleague' ? ($this->file)([], $this->colleague) : Transfers::save($this->other->id, $this->foreigner, ['nombre' => 'Ajeno']);
    expect(($this->refusal)(fn () => ($this->quote)($transfer)))->toBe('sin_permiso')
        ->and($this->get(QuoteResource::getUrl('create', ['traspaso' => $transfer->id]))->status())->toBe(404);
})->with(['colleague', 'another company']);

it('makes the file of a quote with what it knows, once', function () {
    $seller = ($this->party)('Vendedora Ficticia');
    $quote = Quotes::save($this->team->id, $this->sales, ['entrada' => ['modalidad' => 'A', 'precio' => '30000'],
        'negocio' => ['nombre' => 'Bar Ficticio', 'titular' => 'Ficticia SL', 'municipio' => 'Sagunto', 'local' => 'cesion'], 'clientes' => ['vendedor' => ['party_id' => $seller->id, 'nombre' => 'Vendedora Ficticia']]]);
    Livewire::test(EditQuote::class, ['record' => $quote->getRouteKey()])->callAction('ficha')->assertHasNoFormErrors()->assertRedirect();

    $transfer = Transfer::query()->sole();
    expect($quote->fresh()->transfer_id)->toBe($transfer->id)
        ->and($transfer->only(['nombre', 'razon_social', 'municipio', 'precios', 'local', 'user_id']))
        ->toBe(['nombre' => 'Bar Ficticio', 'razon_social' => 'Ficticia SL', 'municipio' => 'Sagunt/Sagunto', 'precios' => ['solicitado' => '30000'], 'local' => ['tenencia' => 'alquiler'], 'user_id' => $this->sales->id])
        ->and($transfer->people->map(fn (Person $person): array => $person->only(['party_id', 'rol']))->all())->toBe([['party_id' => $seller->id, 'rol' => 'vendedor']])
        ->and(($this->refusal)(fn () => Transfers::fromQuote($quote->fresh(), $this->sales)))->toBe('ya_vinculado')
        ->and(Transfer::query()->count())->toBe(1);
});

it('lists the quotes of the transfer that person may open, and links one that was already made', function () {
    $transfer = ($this->file)([], $this->sales);
    $own = ($this->quote)($transfer);
    $managers = ($this->quote)($transfer, [], $this->manager);
    $managers->forceFill(['user_id' => $this->manager->id])->save();   // one the manager carries, linked to it
    $loose = Quotes::save($this->team->id, $this->sales, ['titulo' => 'Suelto', 'entrada' => ['modalidad' => 'A', 'precio' => '30000', 'reparto' => ['tipo' => 'vendedor']]]);
    $theirs = Quotes::save($this->team->id, $this->colleague, ['entrada' => ['modalidad' => 'A', 'precio' => '30000', 'reparto' => ['tipo' => 'vendedor']]]);
    $tab = fn (): Testable => Livewire::test(QuotesRelationManager::class, ['ownerRecord' => $transfer, 'pageClass' => EditTransfer::class]);

    $tab()->assertCanSeeTableRecords([$own])->assertCanNotSeeTableRecords([$managers, $loose])->assertActionHasUrl(TestAction::make('nuevo')->table(), QuoteResource::getUrl('create', ['traspaso' => $transfer->id]));
    $tab()->callAction(TestAction::make('vincular')->table(), ['quote_id' => $theirs->id])->assertHasFormErrors(['quote_id']);
    $tab()->callAction(TestAction::make('vincular')->table(), ['quote_id' => $loose->id])->assertHasNoFormErrors()->assertNotified();
    expect($loose->fresh()->transfer_id)->toBe($transfer->id)->and($theirs->fresh()->transfer_id)->toBeNull();
});

it('leaves the quotes of a transfer with whoever carries it, also when that changes', function () {
    $transfer = ($this->file)([], $this->sales);
    $quote = ($this->quote)($transfer, [], $this->manager);
    $managers = ($this->quote)($transfer);
    $managers->forceFill(['user_id' => $this->manager->id])->save();
    expect($quote->fresh()->user_id)->toBe($this->sales->id);

    Transfers::save($this->team->id, $this->manager, ['user_id' => $this->colleague->id], $transfer->fresh());
    expect($quote->fresh()->user_id)->toBe($this->colleague->id)->and($managers->fresh()->user_id)->toBe($this->manager->id);
});

it('opens every tab to whoever sees the transfer and to nobody else', function () {
    $transfer = ($this->file)();
    $managers = [ChargesRelationManager::class, ReviewRelationManager::class];
    foreach (TransferResource::getRelations() as $tab) {
        $page = Livewire::test($tab, ['ownerRecord' => $transfer, 'pageClass' => EditTransfer::class]);
        in_array($tab, $managers, true) ? $page->assertForbidden() : $page->assertOk();
    }
    $this->get(TransferResource::getUrl('edit', ['record' => $transfer]))->assertSee([__('traspasos_ficha.pestanas.people'), __('traspasos_ficha.pestanas.requests'), __('traspasos_ficha.pestanas.signatures'), __('traspasos_ficha.pestanas.quotes'), __('traspasos_ficha.pestanas.deposits')])
        ->assertDontSee([__('traspasos_ficha.pestanas.charges'), __('traspasos_ficha.pestanas.reviews')]);
    ($this->as)($this->manager);
    foreach ($managers as $tab) {
        Livewire::test($tab, ['ownerRecord' => $transfer, 'pageClass' => EditTransfer::class])->assertOk();
    }
    ($this->as)($this->colleague);
    foreach (TransferResource::getRelations() as $tab) {
        Livewire::test($tab, ['ownerRecord' => $transfer, 'pageClass' => EditTransfer::class])->assertForbidden();
    }
});

it('follows the price from the initial one to the final one with the same fees and shares, and only when somebody says so', function () {
    $transfer = ($this->file)(['precios' => ['solicitado' => '30000']]);
    $first = ($this->accept)(($this->shared)($transfer));
    // From today the same bracket costs more: what was accepted goes on with its own.
    $next = $this->tariff->newVersion($this->admin);
    $values = $next->valores;
    $values['A']['tramos'][3]['porcentaje'] = '9';
    $next->update(['valores' => $values]);
    $next->approve($this->admin, Carbon::parse('2027-03-10'));

    // Writing prices changes no quote; the one being negotiated does not even offer to.
    ($this->price)($transfer, ['negociado' => '45000']);
    expect(Repricing::proposal($transfer, $this->sales))->toBeNull();
    ($this->price)($transfer, ['recomendado' => '50000']);
    expect(Quote::query()->count())->toBe(1)->and($first->fresh()->only(['estado', 'total_cents']))->toBe(['estado' => 'aceptado', 'total_cents' => 350900]);
    expect(Repricing::proposal($transfer, $this->sales))->toMatchArray(['estado' => 'posible', 'origen' => 'recomendado', 'actual' => ['sin_iva' => 290000, 'con_iva' => 350900], 'nuevo' => ['sin_iva' => 430000, 'con_iva' => 520300], 'contratado' => null]);

    ($this->open)($transfer)->assertSee([__('traspasos_ficha.recalculo.titulo.recomendado'), Figures::euros(430000), '+'.Figures::euros(140000), '+'.Figures::euros(169400), __('traspasos.resumen.venta_iva'), Figures::euros(3290000)])
        ->callAction('recalcular')->assertNotified()->assertRedirect();
    $second = $first->replacements()->sole();
    expect($second->only(['estado', 'total_cents', 'tariff_id', 'transfer_id']))->toBe(['estado' => 'simulacion', 'total_cents' => 520300, 'tariff_id' => $this->tariff->id, 'transfer_id' => $transfer->id])
        ->and($second->entrada['origen_precio'])->toBe('recomendado')->and($second->payers->pluck('servicio_cents')->all())->toBe([215000, 215000])
        ->and($second->closed())->toBeFalse()
        // Until it is accepted the previous one stands, with its amounts; and asking again gives the same version.
        ->and($first->fresh()->only(['estado', 'total_cents', 'tariff_id']))->toBe(['estado' => 'aceptado', 'total_cents' => 350900, 'tariff_id' => $this->tariff->id])
        ->and(Repricing::apply($transfer->fresh(), $this->sales)->is($second))->toBeTrue()
        ->and(Repricing::proposal($transfer->fresh(), $this->sales)['estado'])->toBe('hecho');
    $second = ($this->accept)($second);
    expect($first->fresh()->estado)->toBe('sustituido')->and(Repricing::proposal($transfer->fresh(), $this->sales))->toBeNull();

    // The final one, equal to what is accepted, offers nothing; another one, its own version, already closed.
    ($this->price)($transfer, ['definitivo' => '50000.00']);
    expect(Repricing::proposal($transfer, $this->sales))->toBeNull()->and(($this->refusal)(fn () => Repricing::apply($transfer, $this->sales)))->toBe('recalculo_no_posible');
    ($this->price)($transfer, ['definitivo' => '60000']);
    $third = ($this->accept)(Repricing::apply($transfer, $this->sales));
    expect($third->only(['estado', 'total_cents', 'tariff_id']))->toBe(['estado' => 'aceptado', 'total_cents' => 605000, 'tariff_id' => $this->tariff->id])
        ->and($third->entrada['reparto']['tipo'])->toBe('mitades')->and($third->closed())->toBeTrue()->and($second->fresh()->estado)->toBe('sustituido');
    // It falls through and another buyer comes at another price: the final price is the one there is now.
    ($this->price)($transfer, ['definitivo' => '50000']);
    $fourth = ($this->accept)(Repricing::apply($transfer, $this->sales));
    expect($fourth->total_cents)->toBe(520300)->and($fourth->closed())->toBeTrue()->and(Repricing::proposal($transfer->fresh(), $this->sales))->toBeNull();
});

it('replaces an offer made on a price that is no longer the one written', function () {
    $transfer = ($this->file)(['precios' => ['solicitado' => '30000']]);
    ($this->accept)(($this->quote)($transfer));
    ($this->price)($transfer, ['recomendado' => '50000']);
    $offer = Quotes::issue(Repricing::apply($transfer, $this->sales), $this->sales);
    expect(Repricing::proposal($transfer->fresh(), $this->sales)['estado'])->toBe('hecho');

    ($this->price)($transfer, ['recomendado' => '30000']);
    $right = Repricing::apply($transfer, $this->sales);
    expect($right->replaces_id)->toBe($offer->id)->and($right->total_cents)->toBe(350900);

    // Made by hand on that amount, it still says it is the initial one: it does not count as done.
    $transfer = ($this->file)(['precios' => ['solicitado' => '30000']]);
    $quote = ($this->accept)(($this->quote)($transfer));
    $byHand = Quotes::revise($quote, $this->sales, 'Motivo inventado');
    Quotes::save($this->team->id, $this->sales, ['entrada' => [...$byHand->entrada, 'precio' => '50000']], $byHand);
    ($this->price)($transfer, ['definitivo' => '50000']);
    expect(Repricing::proposal($transfer, $this->sales)['estado'])->toBe('posible')
        ->and(Repricing::apply($transfer, $this->sales)->entrada['origen_precio'])->toBe('definitivo');
});

it('compares to the cent with the papers when there is also a review', function () {
    $transfer = ($this->file)(['precios' => ['solicitado' => '30050']]);
    $quote = ($this->quote)($transfer, ['precio' => '30050', 'revision' => ['nivel' => 'multidisciplinar', 'contrata' => 'vendedor']], $this->manager);
    ($this->price)($transfer, ['recomendado' => '30070']);
    $proposal = Repricing::proposal($transfer, $this->manager);
    expect($proposal['actual']['con_iva'])->toBe($quote->payers->sum(fn (Payer $payer): int => $payer->serviceTotal()));
    $done = Repricing::apply($transfer, $this->manager);
    expect($proposal['nuevo']['con_iva'])->toBe($done->payers->sum(fn (Payer $payer): int => $payer->serviceTotal()));
});

it('links every version of a quote, and what is made in a transfer is of whoever carries it', function () {
    $quote = ($this->accept)(Quotes::save($this->team->id, $this->sales, ['entrada' => ['modalidad' => 'A', 'precio' => '30000'], 'negocio' => ['nombre' => 'Bar Ficticio'], 'clientes' => ['vendedor' => ['nombre' => 'Vendedora Ficticia']]]));
    $version = Quotes::revise($quote, $this->sales, 'Motivo inventado');
    $transfer = ($this->file)();
    Quotes::attach($quote->fresh(), $transfer, $this->sales);
    expect($quote->fresh()->transfer_id)->toBe($transfer->id)->and($version->fresh()->transfer_id)->toBe($transfer->id)
        ->and(($this->accept)($version->fresh())->estado)->toBe('aceptado')
        ->and(Repricing::current($transfer, $this->sales)->is($version))->toBeTrue()
        ->and(Quotes::duplicate($version->fresh(), $this->manager)->user_id)->toBe($this->sales->id);
});

it('changes the price in a simulation, and replaces an offer nobody has accepted yet', function () {
    $transfer = ($this->file)(['precios' => ['solicitado' => '30000', 'recomendado' => '50000']]);
    $quote = ($this->quote)($transfer);
    // From the quote itself as well.
    Livewire::test(EditQuote::class, ['record' => $quote->getRouteKey()])->assertSee(__('traspasos_ficha.recalculo.titulo.recomendado'))->callAction('recalcular')->assertNotified();
    expect(Quote::query()->sole()->total_cents)->toBe(520300)->and($quote->fresh()->entrada['origen_precio'])->toBe('recomendado');

    Quotes::issue($quote->fresh(), $this->sales);
    ($this->price)($transfer, ['definitivo' => '60000']);
    $new = Repricing::apply($transfer, $this->sales);
    expect($new->replaces_id)->toBe($quote->id)->and($new->estado)->toBe('simulacion')->and($quote->fresh()->only(['estado', 'total_cents']))->toBe(['estado' => 'emitido', 'total_cents' => 520300]);
    Quotes::issue($new, $this->sales);
    expect($quote->fresh()->estado)->toBe('sustituido');
});

it('shows both figures and offers nothing when the price falls in another bracket than the one contracted', function () {
    $transfer = ($this->file)();
    $quote = ($this->accept)(($this->quote)($transfer));
    ($this->price)($transfer, ['definitivo' => '100000']);

    expect(Repricing::proposal($transfer, $this->sales))->toMatchArray(['estado' => 'tramo', 'contratado' => ['sin_iva' => 780000, 'con_iva' => 943800], 'nuevo' => ['sin_iva' => 740000, 'con_iva' => 895400]])
        ->and(($this->refusal)(fn () => Repricing::apply($transfer, $this->sales)))->toBe('recalculo_no_posible');
    ($this->open)($transfer)->assertSee([Figures::euros(780000), Figures::euros(740000), __('traspasos_ficha.recalculo.tramo')])->assertActionHidden('recalcular');
    expect(Quote::query()->count())->toBe(1);
    // Below the limit of the contracted bracket there is no excess to charge.
    ($this->price)($transfer, ['definitivo' => '10000']);
    expect(Repricing::proposal($transfer, $this->sales))->toMatchArray(['contratado' => ['sin_iva' => 220000, 'con_iva' => 266200], 'nuevo' => ['sin_iva' => 110000, 'con_iva' => 133100]]);
    // Whoever may do it still has the usual change.
    expect(Quotes::revise($quote, $this->sales, 'Motivo inventado')->estado)->toBe('simulacion');
});

it('leaves a closed price alone and says why', function (array $entrada) {
    $transfer = ($this->file)();
    $quote = Quotes::issue(($this->quote)($transfer, $entrada, $this->manager), $this->manager);
    ($this->price)($transfer, ['recomendado' => '50000']);
    ($this->as)($this->manager);

    expect(Repricing::proposal($transfer, $this->manager)['estado'])->toBe('cerrado')->and(($this->refusal)(fn () => Repricing::apply($transfer, $this->manager)))->toBe('recalculo_no_posible')
        ->and($quote->replacements()->count())->toBe(0);
    ($this->open)($transfer)->assertSee(__('traspasos_ficha.recalculo.cerrado'))->assertActionHidden('recalcular');
})->with([
    'adjusted' => [['ajustes' => [['sobre' => 'servicio', 'signo' => 'descuento', 'tipo' => 'importe', 'valor' => '10', 'concepto' => 'Motivo inventado']]]],
    'with a supplement' => [['suplementos' => ['urgencia']]],
    'both, that cancel each other out' => [['suplementos' => ['urgencia'], 'ajustes' => [['sobre' => 'servicio', 'signo' => 'descuento', 'tipo' => 'importe', 'valor' => '33.33', 'concepto' => 'Motivo inventado']]]],
    'without a formula' => [['modalidad' => 'B']],
]);

it('says that shares in euros have to be shared again', function () {
    $transfer = ($this->file)();
    $shares = ['tipo' => 'importes', 'pagadores' => [['clave' => 'p1', 'rol' => 'vendedor', 'valor' => '900'], ['clave' => 'p2', 'rol' => 'comprador', 'valor' => '2000']]];
    ($this->shared)($transfer, $shares);
    ($this->price)($transfer, ['recomendado' => '50000']);
    expect(Repricing::proposal($transfer, $this->sales))->toMatchArray(['estado' => 'no', 'nuevo' => ['sin_iva' => 430000, 'con_iva' => 520300], 'aviso' => __('traspasos_motivos.recalculo_importes')]);
});

it('does not let anybody recalculate a quote they may not see', function () {
    $transfer = ($this->file)(['precios' => ['recomendado' => '50000']]);
    $quote = ($this->quote)($transfer, [], $this->manager);
    $quote->forceFill(['user_id' => $this->manager->id])->save();

    expect(Repricing::proposal($transfer, $this->sales))->toBeNull()->and(Repricing::current($transfer, $this->sales))->toBeNull()
        ->and(($this->refusal)(fn () => Repricing::apply($transfer->fresh(), $this->sales)))->toBe('recalculo_no_posible')
        ->and(($this->refusal)(fn () => Repricing::apply($transfer->fresh(), $this->colleague)))->toBe('sin_permiso')
        ->and(($this->refusal)(fn () => Repricing::apply($transfer->fresh(), $this->foreigner)))->toBe('sin_permiso');
    ($this->open)($transfer)->assertActionHidden('recalcular')->assertDontSee($quote->referencia);
    expect(Repricing::proposal($transfer, $this->manager)['estado'])->toBe('posible');
});

it('takes a document of the list once in each transfer, and as many written by hand as there are', function () {
    $transfer = ($this->file)();
    $row = ['parte' => 'vendedor', 'categoria' => 'local', 'nombre' => 'Documento'];
    $transfer->requests()->create($row);
    $transfer->requests()->create($row);
    $transfer->requests()->create([...$row, 'clave' => 'contrato_alquiler', 'caduca_el' => '2027-03-09']);
    expect($transfer->requests->map(fn (DocumentRequest $one): string => $one->state())->all())->toBe(['pendiente', 'pendiente', 'caducado'])
        ->and(fn () => $transfer->requests()->create([...$row, 'clave' => 'contrato_alquiler']))->toThrow(UniqueConstraintViolationException::class);
});

it('says the same in Spanish, English and Turkish, and has a word for everything', function () {
    foreach (['traspasos_ficha', 'traspasos', 'traspasos_motivos'] as $file) {
        $keys = fn (string $locale): array => array_keys(Arr::dot(require lang_path($locale.'/'.$file.'.php')));
        expect($keys('en'))->toBe($keys('es'))->and($keys('tr'))->toBe($keys('es'));
    }
    $fields = __('traspasos_ficha.campos');
    foreach ([Transfer::PRICES, Transfer::PREMISES, Transfer::ECONOMY, Transfer::STAFF] as $group) {
        expect(array_diff_key($group, $fields))->toBe([]);
    }
    expect(array_keys(__('traspasos_ficha.estados')))->toBe(Transfer::STATES)->and(array_keys(__('traspasos_ficha.procedencias')))->toBe(Transfer::SOURCES)
        ->and(array_keys(__('traspasos_ficha.grados')))->toBe(Transfer::GRADES)->and(array_keys(__('traspasos_ficha.tenencia')))->toBe(Transfer::PREMISES['tenencia']);
});
