<?php

declare(strict_types=1);

use App\Filament\Transfers\Figures;
use App\Filament\Transfers\QuoteResource;
use App\Filament\Transfers\QuoteResource\Pages\CreateQuote;
use App\Filament\Transfers\QuoteResource\Pages\EditQuote;
use App\Filament\Transfers\QuoteResource\Pages\ListQuotes;
use App\Filament\Transfers\TariffForm;
use App\Filament\Transfers\TariffResource;
use App\Filament\Transfers\TariffResource\Pages\EditTariff;
use App\Filament\Transfers\TariffResource\Pages\ListTariffs;
use App\Intelligence\IntelligenceAccess;
use App\Models\User;
use App\Transfers\Models\Quote;
use App\Transfers\Models\Tariff;
use App\Transfers\Quotes;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Liberu\Foundation\Organizations\Models\Team;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\SharedQuote;
use Tests\Support\TransferTariff;

require_once __DIR__.'/../Intelligence/StudyHelpers.php';

/** The screens of «Traspasos», with invented figures only: A at 80,000 is 6,400 plus VAT, 7,744. */
beforeEach(function () {
    $this->team = Team::factory()->create(['user_id' => User::factory()->create()->id]);
    $this->other = Team::factory()->create(['user_id' => User::factory()->create()->id]);
    $this->member = fn (string $role, ?Team $team = null): User => b4Role(User::factory()->create(['current_team_id' => ($team ?? $this->team)->id, 'locale' => 'es']), $team ?? $this->team, $role);
    $this->sales = ($this->member)('staff');
    $this->manager = ($this->member)(IntelligenceAccess::MANAGER);
    $this->admin = ($this->member)('admin');
    $this->tariff = Tariff::query()->create(['team_id' => $this->team->id, 'valores' => TransferTariff::values()]);
    $this->tariff->approve($this->admin, now());

    /** A saved simulation of the seller alone, ready to be issued. */
    $this->saved = fn (?User $by = null, array $entrada = []): Quote => Quotes::save($this->team->id, $by ?? $this->sales, [
        'titulo' => 'Escenario ficticio', 'entrada' => ['modalidad' => 'A', 'precio' => '80000', 'reparto' => ['tipo' => 'vendedor'], ...$entrada],
        'negocio' => ['nombre' => 'Bar Ficticio'], 'clientes' => ['vendedor' => ['nombre' => 'Persona Ficticia'], 'comprador' => ['nombre' => 'Compradora Ficticia']],
    ]);
    $this->open = fn (Quote $quote): Testable => Livewire::test(EditQuote::class, ['record' => $quote->getRouteKey()]);
    $this->as = function (User $user): void {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->team);
    };
    app()->setLocale('es');
    ($this->as)($this->sales);
});

it('gives the total with two fields and no client, and says who pays', function () {
    $page = Livewire::test(CreateQuote::class)->assertSee(__('traspasos.resumen.escribe_precio'))
        ->set('data.modalidad', 'A')->set('data.precio', '80.000')
        ->assertSee('7.744,00')->assertDontSee(__('traspasos.resumen.escribe_precio'))
        ->assertSee(__('traspasos.ayudas.paga_vendedor'))->assertFormFieldIsHidden('reparto_tipo');
    // In B, one side or the other; never shared.
    $page->set('data.modalidad', 'B')->assertDontSee(__('traspasos.ayudas.paga_vendedor'))->assertFormFieldIsVisible('reparto_tipo')
        ->assertSee(__('traspasos.repartos.comprador'))->assertDontSee(__('traspasos.repartos.mitades'))->set('data.reparto_tipo', 'comprador');
    $page->set('data.modalidad', 'A')->assertFormSet(['reparto_tipo' => 'vendedor']);
    expect(Quote::query()->count())->toBe(0);

    $page->set('data.modalidad', 'B')->fillForm(['reparto_tipo' => 'comprador', 'clientes' => ['comprador' => ['nombre' => 'Compradora Ficticia']]])->call('create')->assertHasNoFormErrors();
    expect(Quote::query()->sole()->payers->sole()->only(['clave', 'servicio_cents', 'cliente.nombre']))->toMatchArray(['clave' => 'comprador', 'servicio_cents' => 77777]);
});

it('shares the version of a quote that was already shared, without changing its total', function () {
    $quote = Quotes::revise(SharedQuote::make(Quotes::issue(($this->saved)(), $this->sales)), $this->sales, 'Motivo inventado');
    $page = ($this->open)($quote)->assertFormSet(['reparto_tipo' => 'mitades'])->assertSee('7.744,00')->assertSee('3.872,00');

    // One by one: it starts by halves and says what is missing, with the total always there.
    $page->set('data.reparto_tipo', 'porcentajes')->assertSee(__('traspasos.reparto.cuadra'));
    [$first, $second] = array_keys($page->get('data.pagadores'));
    expect($page->get("data.pagadores.{$first}.valor"))->toBe('50');
    $page->set("data.pagadores.{$first}.valor", '30,5')->assertSee(__('traspasos.reparto.falta', ['valor' => '19,5 %']))->assertSee('7.744,00')
        ->set("data.pagadores.{$second}.valor", '69,5')->assertSee(__('traspasos.reparto.cuadra'));

    // The same shares said in euros of the base, and back.
    $page->set('data.reparto_tipo', 'importes');
    expect($page->get('data.pagadores'))->toHaveCount(2)
        ->and(array_column($page->get('data.pagadores'), 'valor'))->toBe(['1.952', '4.448']);
    [$first] = array_keys($page->get('data.pagadores'));
    $page->assertSee(__('traspasos.reparto.cuadra'))->set("data.pagadores.{$first}.valor", '2.000')->assertSee(__('traspasos.reparto.sobra', ['valor' => Figures::euros(4800)]))->assertSee('7.744,00');
});

it('says what is wrong in the summary instead of failing', function () {
    Livewire::test(CreateQuote::class)
        ->set('data.precio', '80.000,555')->assertDontSee('7.744,00')->assertSee('80000.555')
        ->set('data.precio', '-5')->assertSee('«-5»')
        ->call('create')->assertHasFormErrors(['precio'])
        // The review alone needs no price of the business; with no level chosen, it asks for it.
        ->set('data.modalidad', 'C')->assertSee(__('traspasos.resumen.elige_nivel'))
        ->set('data.revision.nivel', 'focalizada')->assertSee('1.344,31');
    expect(Quote::query()->count())->toBe(0);
});

it('saves, issues and accepts from the screen', function () {
    Livewire::test(CreateQuote::class)
        ->fillForm(['modalidad' => 'A', 'precio' => '10.000', 'negocio' => ['nombre' => 'Bar Ficticio'], 'clientes' => ['vendedor' => ['nombre' => 'Persona Ficticia']]])
        ->call('create')->assertHasNoFormErrors()->assertRedirect();
    $quote = Quote::query()->sole();
    expect($quote->total_cents)->toBe(133100)->and($quote->user_id)->toBe($this->sales->id)
        ->and($quote->payers->map(fn ($payer): array => [$payer->clave, $payer->cliente['nombre'], $payer->total_cents])->all())->toBe([['vendedor', 'Persona Ficticia', 133100]]);

    // What is on the screen when it is issued is what is issued, also when it was not saved before.
    ($this->open)($quote)->assertFormSet(['precio' => '10.000', 'reparto_tipo' => 'vendedor'])->fillForm(['precio' => '80.000'])->callAction('emitir')->assertHasNoFormErrors()->assertRedirect();
    $quote->refresh();
    expect($quote->estado)->toBe('emitido')->and($quote->total_cents)->toBe(774400);

    // Locked: neither the form nor a forged call changes it.
    ($this->open)($quote)->assertSee('7.744,00')->assertActionHidden('emitir')->set('data.precio', '1.000')->call('save');
    expect($quote->fresh()->total_cents)->toBe(774400);

    [$seller, $buyer] = SharedQuote::make($quote)->payers->all();
    ($this->open)($quote)->callAction('aceptar', ['nota' => 'Por correo'], ['pagador' => $seller->id])->assertNotified();
    expect($quote->fresh()->estado)->toBe('emitido')->and($seller->fresh()->aceptacion_nota)->toBe('Por correo');
    ($this->open)($quote)->callAction('aceptar', [], ['pagador' => $buyer->id]);
    expect($quote->fresh()->estado)->toBe('aceptado');
    ($this->open)($quote)->mountAction('historial')->assertMountedActionModalSee(__('traspasos.historial.aceptado'));
});

it('completes the details of a client once issued without touching the price', function () {
    $quote = Quotes::issue(($this->saved)(), $this->sales);
    $payer = $quote->payers->sole();
    ($this->open)($quote)->callAction('datos', ['nif' => '00000000T', 'direccion' => 'Calle Inventada, 1'], ['pagador' => $payer->id])->assertHasNoFormErrors();

    expect($payer->fresh()->cliente)->toMatchArray(['nombre' => 'Persona Ficticia', 'nif' => '00000000T', 'direccion' => 'Calle Inventada, 1'])
        ->and($payer->fresh()->total_cents)->toBe(774400);
    // A paper that is not of this payer does not exist for them.
    ($this->open)($quote)->call('documento', 'encargo-comprador', $payer->id)->assertNotFound();
});

it('shares an issued quote again: another quote, the same price', function () {
    $quote = Quotes::issue(($this->saved)(), $this->sales);
    ($this->open)($quote)->assertActionHidden('reparto');
    $quote = SharedQuote::make($quote, ['tipo' => 'porcentajes', 'pagadores' => [['clave' => 'vendedor', 'rol' => 'vendedor', 'valor' => '100'], ['clave' => 'p2', 'rol' => 'comprador', 'valor' => '0']]], ['vendedor' => 'Persona Ficticia']);
    ($this->open)($quote)->callAction('reparto', ['reparto_tipo' => 'mitades', 'clientes' => ['comprador' => ['nombre' => 'Compradora Ficticia']], 'motivo' => 'Acuerdo entre las partes'])->assertHasNoFormErrors();

    $new = $quote->replacements()->sole();
    expect($quote->fresh()->estado)->toBe('sustituido')->and($new->estado)->toBe('emitido')->and($new->total_cents)->toBe(774400)
        ->and($new->payers->pluck('total_cents', 'clave')->all())->toBe(['vendedor' => 387200, 'comprador' => 387200])
        ->and($new->payers->pluck('cliente.nombre')->all())->toBe(['Persona Ficticia', 'Compradora Ficticia']);
});

it('asks for the approval of a discount and lets a manager give it', function () {
    $quote = ($this->saved)(entrada: ['ajustes' => [['sobre' => 'servicio', 'signo' => 'descuento', 'tipo' => 'porcentaje', 'valor' => '10', 'concepto' => 'Cliente inventado']]]);
    ($this->open)($quote)->assertSee(__('traspasos.resumen.pide_aprobacion'))->assertActionHidden('resolver')->callAction('emitir');
    expect($quote->fresh()->estado)->toBe('simulacion');
    ($this->open)($quote)->callAction('pedir', ['nota' => 'Hace falta']);
    expect($quote->fresh()->aprobacion['estado'])->toBe('pendiente');

    ($this->as)($this->manager);
    ($this->open)($quote)->callAction('resolver', ['si' => 1]);
    expect($quote->fresh()->aprobacion['estado'])->toBe('aprobada');

    ($this->as)($this->sales);
    ($this->open)($quote)->callAction('emitir');
    expect($quote->fresh()->estado)->toBe('emitido')->and($quote->fresh()->total_cents)->toBe(696960);
});

it('asks for the check of conflicts when the review goes with the transfer', function () {
    $quote = ($this->saved)(entrada: ['modalidad' => 'B', 'revision' => ['nivel' => 'focalizada', 'contrata' => 'comprador']]);
    ($this->open)($quote)->assertSee(__('traspasos.situacion.conflicto_falta'))->callAction('conflicto', ['sin_conflicto' => 1, 'nota' => 'Comprobado con las dos partes']);
    expect($quote->fresh()->conflicto['sin_conflicto'])->toBeTrue();
    ($this->open)($quote)->assertSee(__('traspasos.situacion.conflicto_no'))->callAction('emitir');
    expect($quote->fresh()->estado)->toBe('emitido');
});

it('duplicates and compares two to four', function () {
    $quote = ($this->saved)();
    Livewire::test(ListQuotes::class)->assertCanSeeTableRecords([$quote])->callAction(TestAction::make('duplicar')->table($quote));
    $copy = Quote::query()->whereKeyNot($quote->id)->sole();
    expect($copy->estado)->toBe('simulacion')->and($copy->total_cents)->toBe(774400);

    Livewire::test(ListQuotes::class)->selectTableRecords([$quote->id, $copy->id])->mountAction(TestAction::make('comparar')->table()->bulk())
        ->assertMountedActionModalSee([$quote->referencia, $copy->referencia, '7.744,00']);
    Livewire::test(ListQuotes::class)->selectTableRecords([$quote->id])->mountAction(TestAction::make('comparar')->table()->bulk())
        ->assertMountedActionModalSee(__('traspasos.comparar.cuantos', ['min' => 2, 'max' => 4]));
});

it('never sends the fee schedule nor the formula to whoever may not see them', function () {
    $quote = ($this->saved)(entrada: ['suplementos' => ['idioma']]);
    $sent = fn (Testable $page): string => html_entity_decode($page->html());
    $pages = fn (): array => [$sent(($this->open)($quote)), $sent(Livewire::test(CreateQuote::class)->fillForm(['precio' => '80.000'])->call('$refresh')), $sent(Livewire::test(ListQuotes::class))];

    foreach ($pages() as $html) {
        expect($html)->not->toContain('"formula"')->not->toContain('"valores"')->not->toContain('"resultado"')->not->toContain('2.200,00')->not->toContain('"2200"')->not->toContain('"90000"')
            ->not->toContain('777.77')->not->toContain('777,77')->not->toContain(__('traspasos.resumen.tramo', ['n' => 4]))->not->toContain('(7,5 %)');
    }
    foreach ([ListTariffs::class => [], EditTariff::class => ['record' => $this->tariff->id]] as $page => $parameters) {
        Livewire::test($page, $parameters)->assertForbidden();
    }

    ($this->as)($this->manager);
    ($this->open)($quote)->assertSee(__('traspasos.resumen.tramo', ['n' => 4]))->assertSee('2.200,00');
    // Read, but not changed: that is only of the administration.
    Livewire::test(EditTariff::class, ['record' => $this->tariff->id])->assertOk()->assertActionHidden('nuevaVersion');
    $draft = $this->tariff->newVersion($this->admin);
    Livewire::test(EditTariff::class, ['record' => $draft->id])->assertActionHidden('aprobar')->call('save')->assertForbidden();
});

it('keeps each one out of the quotes of others', function () {
    $quote = ($this->saved)();
    $url = QuoteResource::getUrl('edit', ['record' => $quote]);
    $colleague = ($this->member)('staff');

    ($this->as)($colleague);
    Livewire::test(ListQuotes::class)->assertCanNotSeeTableRecords([$quote]);
    $this->get($url)->assertNotFound();
    ($this->as)($this->manager);
    Livewire::test(ListQuotes::class)->assertCanSeeTableRecords([$quote]);
    $this->actingAs(($this->member)('admin', $this->other));
    expect($this->get($url)->status())->toBeIn([403, 404]);

    // A payer of another quote is nobody here, and whoever loses the permission stops there and then.
    ($this->as)($this->sales);
    $mine = Quotes::issue(($this->saved)(), $this->sales);
    $page = ($this->open)($mine);
    DB::table('model_has_roles')->where('model_id', $this->sales->id)->delete();
    $page->call('documento', 'presupuesto', $mine->payers->sole()->id)->assertForbidden();
});

it('makes, corrects and approves a version of the fee schedule from the screen', function () {
    ($this->as)($this->admin);
    Livewire::test(ListTariffs::class)->assertCanSeeTableRecords([$this->tariff])->callAction('nuevaVersion')->assertRedirect();
    $draft = Tariff::query()->where('estado', 'borrador')->sole();
    expect($draft->anterior_id)->toBe($this->tariff->id);

    // Opening it and saving it as it is changes nothing.
    $page = Livewire::test(EditTariff::class, ['record' => $draft->id])->call('save')->assertHasNoFormErrors();
    expect($draft->fresh()->valores)->toEqual(TransferTariff::values());

    $first = array_key_first($page->get('data.B.tramos'));
    $page->set("data.B.tramos.{$first}.desde", '1.234,5')->callAction('aprobar', ['desde' => now('Europe/Madrid')->toDateString()])->assertHasNoFormErrors();
    $draft->refresh();
    expect($draft->estado)->toBe('aprobada')->and($draft->aprobado_por)->toBe($this->admin->id)->and($draft->valores['B']['tramos'][0]['desde'])->toBe('1234.5')
        ->and(Tariff::current($this->team->id)?->id)->toBe($draft->id)
        ->and(array_column(TariffForm::differences($this->tariff, $draft), 'ahora'))->toBe(['1234.5']);

    Livewire::test(ListTariffs::class)->mountAction(TestAction::make('diferencias')->table($draft))->assertMountedActionModalSee('1234.5');
    Livewire::test(EditTariff::class, ['record' => $draft->id])->assertActionHidden('aprobar')->call('save')->assertForbidden();
    expect(TariffResource::state($draft))->toBe('vigente')->and(TariffResource::state($this->tariff->fresh()))->toBe('anterior');
});

it('saves a draft with mistakes, says them and does not approve it', function () {
    ($this->as)($this->admin);
    $draft = $this->tariff->newVersion($this->admin);
    $page = Livewire::test(EditTariff::class, ['record' => $draft->id]);
    $last = array_key_last($page->get('data.A.tramos'));
    $page->set("data.A.tramos.{$last}.hasta", '1')->call('save')->assertHasNoFormErrors()->assertSee(__('traspasos.tarifa.problemas'));
    Livewire::test(EditTariff::class, ['record' => $draft->id])->callAction('aprobar', ['desde' => now()->toDateString()])->assertNotified();
    expect($draft->fresh()->estado)->toBe('borrador');
});

it('tells what to do when there is no approved fee schedule', function () {
    $this->tariff->update(['estado' => 'retirada']);
    Livewire::test(ListQuotes::class)->assertSee(__('traspasos.vacio.tarifa_comercial'));
    Livewire::test(CreateQuote::class)->assertSee(__('traspasos.vacio.tarifa_comercial'))->assertDontSee(TariffResource::getUrl());
    ($this->as)($this->admin);
    Livewire::test(CreateQuote::class)->assertSee(__('traspasos.vacio.tarifa_admin'))->assertSee(TariffResource::getUrl());
});

it('reads the figures as they are written in Spain, and guesses none', function (string $typed, ?string $amount, ?string $percent) {
    expect([Figures::amount($typed), Figures::percent($typed)])->toBe([$amount, $percent]);
})->with([
    ['80.000', '80000', '80.000'],
    ['0.500', '0.500', '0.500'],
    ['1.234,56 €', '1234.56', '1.234.56'],
    ['80000.5', '80000.5', '80000.5'],
    ['80 000', '80000', '80000'],
    ['0,5', '0.5', '0.5'],
    ['80,000', '80.000', '80.000'],
    ['1.23,4', '1.23,4', '1.23.4'],
    ['-5', '-5', '-5'],
    [' ', null, null],
]);

it('has every text in the three languages', function () {
    $keys = fn (string $locale): array => array_keys(Arr::dot(require lang_path($locale.'/traspasos.php')));
    expect($keys('en'))->toBe($keys('es'))->and($keys('tr'))->toBe($keys('es'));
});

it('does not answer for, nor write over, what somebody else has changed since it was opened', function () {
    $discount = fn (string $percent): array => ['ajustes' => [['sobre' => 'servicio', 'signo' => 'descuento', 'tipo' => 'porcentaje', 'valor' => $percent, 'concepto' => 'Motivo ficticio']]];
    $quote = ($this->saved)(entrada: $discount('10'));
    ($this->open)($quote)->callAction('pedir', ['nota' => 'Nota ficticia'])->assertHasNoFormErrors();
    expect($this->manager->notifications()->count())->toBe(1)->and($this->sales->notifications()->count())->toBe(0);

    ($this->as)($this->manager);
    $page = ($this->open)($quote);
    $quote->refresh();
    Quotes::save($this->team->id, $this->sales, ['entrada' => [...$quote->entrada, ...$discount('50')]], $quote);
    Quotes::requestApproval($quote, $this->sales);

    $page->mountAction('resolver')->assertNotified(__('traspasos_motivos.ha_cambiado'));
    expect($quote->fresh()->aprobacion['estado'])->toBe('pendiente')->and($quote->fresh()->entrada['ajustes'][0]['valor'])->toBe('50');

    ($this->open)($quote)->callAction('resolver', ['si' => true])->assertHasNoFormErrors();
    expect($quote->fresh()->aprobacion['estado'])->toBe('aprobada')->and($this->sales->notifications()->count())->toBe(1);
});

it('lets go of a supplement its fees no longer have, and says so', function () {
    $quote = ($this->saved)(entrada: ['suplementos' => ['urgencia', 'idioma']]);
    $next = $this->tariff->newVersion($this->admin);
    $next->update(['valores' => [...$next->valores, 'suplementos' => [$next->valores['suplementos'][0]]]]);
    $next->approve($this->admin, now());

    ($this->open)($quote)->assertFormSet(['suplementos' => ['urgencia']])->assertSee(__('traspasos.resumen.suplemento_retirado'))->call('save')->assertHasNoFormErrors();
    expect($quote->fresh()->entrada['suplementos'])->toBe(['urgencia']);
    ($this->open)($quote)->assertDontSee(__('traspasos.resumen.suplemento_retirado'));
});
