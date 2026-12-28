<?php

declare(strict_types=1);

use App\Filament\Transfers\Figures;
use App\Filament\Transfers\TransferResource\Pages\EditTransfer;
use App\Filament\Transfers\TransferResource\RelationManagers\DepositsRelationManager;
use App\Intelligence\Analytics\Finance\Money;
use App\Intelligence\IntelligenceAccess;
use App\Models\User;
use App\Signing\SignatureRequest;
use App\Transfers\Deposits;
use App\Transfers\Models\Deposit;
use App\Transfers\Models\Quote;
use App\Transfers\Models\Tariff;
use App\Transfers\Models\Transfer;
use App\Transfers\Quotes;
use App\Transfers\TransferException;
use App\Transfers\Transfers;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Liberu\Foundation\Organizations\Models\Team;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\TransferTariff;

require_once __DIR__.'/../Intelligence/StudyHelpers.php';

/** Invented figures. The usual one, A at 30,000: 2,900.00 + 21 % = 3,509.00, whose fixed part is 2,200.00 + 462.00 = 2,662.00. */
beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2027-03-10 11:00', 'Europe/Madrid')->utc());
    $this->team = Team::factory()->create(['user_id' => User::factory()->create()->id]);
    $this->other = Team::factory()->create(['user_id' => User::factory()->create()->id]);
    $this->member = fn (string $role, ?Team $team = null): User => b4Role(User::factory()->create(['current_team_id' => ($team ?? $this->team)->id, 'locale' => 'es']), $team ?? $this->team, $role);
    $this->sales = ($this->member)('staff');
    $this->manager = ($this->member)(IntelligenceAccess::MANAGER);
    $this->admin = ($this->member)('admin');
    $this->tariff = Tariff::query()->create(['team_id' => $this->team->id, 'valores' => TransferTariff::values()]);
    $this->tariff->approve($this->admin, Carbon::parse('2027-01-01'));

    $this->accept = function (Quote $quote): Quote {
        $quote = $quote->resultado['revision'] === null ? $quote : Quotes::checkConflict($quote, $this->manager, true, 'Nota inventada');
        $quote = Quotes::issue($quote, $this->manager);
        foreach ($quote->payers->where('total_cents', '>', 0) as $payer) {
            $quote = Quotes::accept($payer, $this->manager);
        }

        return $quote->fresh();
    };
    $this->quote = fn (Transfer $transfer, array $entrada = []): Quote => ($this->accept)(Quotes::save($this->team->id, $this->manager, [
        'transfer_id' => $transfer->id, 'entrada' => ['modalidad' => 'A', 'precio' => '30000', 'reparto' => ['tipo' => 'vendedor'], ...$entrada],
        'negocio' => ['nombre' => 'Bar Ficticio'], 'clientes' => ['vendedor' => ['nombre' => 'Vendedora Ficticia'], 'comprador' => ['nombre' => 'Comprador Ficticio']],
    ]));
    /** On offer, carried by the salesperson and with its quote accepted today. */
    $this->file = function (array $entrada = []): Transfer {
        $transfer = Transfers::save($this->team->id, $this->sales, ['nombre' => 'Bar Ficticio', 'estado' => 'negociacion']);
        ($this->quote)($transfer, $entrada);

        return $transfer->fresh();
    };
    $this->collect = fn (Transfer $transfer, string $amount = '3509', string $date = '2027-03-10'): Deposit => Deposits::collect($transfer, $this->manager, $amount, $date);
    $this->settle = fn (Transfer $transfer, string $outcome, string $date = '2027-03-10'): Deposit => Deposits::settle($transfer, $this->manager, $outcome, $date, 'Motivo inventado')->fresh();
    $this->refusal = fn (Closure $do): ?string => ($reason = TransferTariff::refusal($do)) === null ? null : str_replace('traspasos_arras.motivos.', '', $reason);
    $this->sums = fn (Deposit $deposit): array => array_values($deposit->only(['cobrado_cents', 'fijo_cents', 'fijo_iva_cents', 'devolucion_cents', 'pendiente_cents']));
    $this->tab = fn (Transfer $transfer): Testable => Livewire::test(DepositsRelationManager::class, ['ownerRecord' => $transfer, 'pageClass' => EditTransfer::class]);
    $this->as = function (User $user): void {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->team);
    };
    app()->setLocale('es');
    ($this->as)($this->manager);
});

afterEach(fn () => Carbon::setTestNow());

it('works out to the cent what is kept, given back and still owed, and leaves the transfer where it belongs', function (?string $collected, string $outcome, array $sums, string $state, array $entrada = []) {
    $transfer = ($this->file)($entrada);
    $collected === null || ($this->collect)($transfer, $collected);
    $seen = Deposits::preview($transfer, $outcome, '2027-03-10');
    $deposit = ($this->settle)($transfer, $outcome);

    expect(($this->sums)($deposit))->toBe($sums)->and([$seen['cobrado'], $seen['fijo'], $seen['fijo_iva'], $seen['devolucion'], $seen['pendiente']])->toBe($sums)
        ->and($deposit->only(['desenlace', 'motivo', 'quote_id', 'cierre_quote_id']))->toBe(['desenlace' => $outcome, 'motivo' => 'Motivo inventado', 'quote_id' => $transfer->quotes()->sole()->id, 'cierre_quote_id' => $transfer->quotes()->sole()->id])
        ->and($transfer->fresh()->estado)->toBe($state)
        ->and(Arr::last($transfer->fresh()->historial))->toMatchArray(['que' => 'arras_'.$outcome, 'nombre' => $this->manager->name]);
})->with([
    'back on offer: all of it back' => ['3509', 'republicado', [350900, null, null, 350900, 0], 'disponible'],
    'not wanted: the fixed fee' => ['3509', 'retirado', [350900, 220000, 46200, 84700, 0], 'descartado'],
    'not wanted, with less collected than the fixed fee' => ['1000.01', 'retirado', [100001, 220000, 46200, 0, 166199], 'descartado'],
    'sold by the seller, with a deposit' => ['3509', 'venta_propia', [350900, 220000, 46200, 84700, 0], 'cerrado'],
    'sold by the seller, without one' => [null, 'venta_propia', [null, 220000, 46200, 0, 266200], 'cerrado'],
    'broken' => [null, 'incumplimiento', [null, 220000, 46200, 0, 266200], 'descartado'],
    'ended early' => [null, 'terminacion', [null, 220000, 46200, 0, 266200], 'descartado'],
    'a bracket with a minimum' => ['1331', 'retirado', [133100, 25000, 5250, 102850, 0], 'descartado', ['precio' => '10000']],
    'a closed price below the fixed fee, with its VAT rounded' => ['80.65', 'retirado', [8065, 6665, 1400, 0, 0], 'descartado',
        ['precio' => '1000', 'ajustes' => [['sobre' => 'servicio', 'signo' => 'descuento', 'tipo' => 'importe', 'valor' => '33.35', 'concepto' => 'Motivo inventado']]]],
]);

it('leaves the independent review, which is charged apart, out of every amount', function (array $entrada, int $total, int $due, array $kept) {
    $transfer = ($this->file)($entrada);
    expect($transfer->quotes()->sole()->total_cents)->toBe($total)->and(($this->refusal)(fn () => Deposits::collect($transfer, $this->manager, Money::fromCents($due + 1)->toString(), '2027-03-10')))->toBe('importe_mayor');
    ($this->tab)($transfer)->assertSee(__('traspasos_arras.avisos.revision'))->mountAction(TestAction::make('cobrar')->table())->assertSchemaStateSet(['importe' => Figures::shown(Money::fromCents($due)->toString())])
        ->callMountedAction()->assertHasNoFormErrors();
    expect(($this->sums)(($this->settle)($transfer, 'republicado')))->toBe([$due, null, null, $due, 0]);
    ($this->collect)($transfer, Money::fromCents($due)->toString());
    expect(($this->sums)(($this->settle)($transfer, 'retirado')))->toBe([$due, ...$kept]);
})->with([
    'contracted by the seller' => [['revision' => ['nivel' => 'focalizada', 'contrata' => 'vendedor']], 485331, 350900, [220000, 46200, 84700, 0]],
    'contracted by the buyer' => [['revision' => ['nivel' => 'focalizada', 'contrata' => 'comprador']], 485331, 350900, [220000, 46200, 84700, 0]],
    // 21 % of 66.65 is 14.00, but next to the review its papers say 13.99.
    'with a cent of its VAT in the review' => [['precio' => '1000', 'revision' => ['nivel' => 'multidisciplinar', 'contrata' => 'vendedor'],
        'ajustes' => [['sobre' => 'servicio', 'signo' => 'descuento', 'tipo' => 'importe', 'valor' => '33.35', 'concepto' => 'Motivo inventado']]], 276953, 8064, [6665, 1399, 0, 0]],
]);

it('collects once, never more than the quote nor on a day that cannot be', function () {
    $transfer = ($this->file)();
    foreach (['0', '3509.01', '-5', '1.234', 'mil'] as $amount) {
        expect(($this->refusal)(fn () => ($this->collect)($transfer, $amount)))->toBe($amount === '3509.01' ? 'importe_mayor' : 'importe_no_valido');
    }
    foreach (['2027-03-11' => 'fecha_futura', '2027-03-09' => 'antes_del_presupuesto', '2027-02-31' => 'fecha_no_valida', 'ayer' => 'fecha_no_valida'] as $date => $reason) {
        expect(($this->refusal)(fn () => ($this->collect)($transfer, '100', $date)))->toBe($reason);
    }
    $stale = Transfer::query()->findOrFail($transfer->id);
    ($this->collect)($transfer);
    expect(($this->refusal)(fn () => ($this->collect)($stale)))->toBe('ya_cobrado')->and(Deposit::query()->count())->toBe(1);

    // It falls through and there is another buyer: another deposit, with the first one in the list.
    ($this->settle)($transfer, 'republicado');
    expect(($this->refusal)(fn () => ($this->settle)($stale, 'republicado')))->toBe('sin_cobro');
    ($this->collect)($transfer, '2000');
    expect(Deposit::query()->whereNull('desenlace')->sole()->cobrado_cents)->toBe(200000)->and(Deposit::query()->count())->toBe(2);
});

it('charges the fixed fee once in each engagement and never next to the full fees', function () {
    $transfer = ($this->file)();
    $stale = Transfer::query()->findOrFail($transfer->id);
    $first = $transfer->quotes()->sole();
    ($this->settle)($transfer, 'incumplimiento');
    expect(($this->refusal)(fn () => ($this->settle)($stale, 'incumplimiento')))->toBe('fijo_ya')->and(($this->refusal)(fn () => ($this->collect)($transfer)))->toBe('fijo_ya');

    // A later version is the same engagement; a new quote is another one.
    $version = ($this->accept)(Quotes::revise($first, $this->manager, 'Motivo inventado'));
    expect(($this->refusal)(fn () => ($this->settle)($transfer, 'terminacion')))->toBe('fijo_ya');
    ($this->accept)(Quotes::duplicate($version, $this->manager));
    ($this->collect)($transfer);
    expect(Deposit::query()->count())->toBe(2);

    // Closed with us, the full fees are owed.
    Transfers::save($this->team->id, $this->manager, ['estado' => 'cerrado'], $transfer);
    expect(($this->refusal)(fn () => ($this->settle)($transfer, 'venta_propia')))->toBe('cerrado');
});

it('counts the exclusivity from the signature or, without one, from the acceptance', function () {
    $transfer = ($this->file)();
    $quote = $transfer->quotes()->sole();
    expect(Arr::only(Deposits::situation($transfer), ['desde', 'hasta']))->toBe(['desde' => '2027-03-10', 'hasta' => '2027-09-10']);

    Carbon::setTestNow(Carbon::parse('2027-09-12 11:00', 'Europe/Madrid')->utc());
    foreach (['2027-09-11', '2027-03-09'] as $date) {
        expect(($this->refusal)(fn () => ($this->settle)($transfer, 'venta_propia', $date)))->toBe('fuera_de_plazo');
    }
    expect(Deposits::preview($transfer, 'venta_propia', '2027-09-10')['pendiente'])->toBe(266200)->and(Deposits::preview($transfer, 'venta_propia', '2027-03-10')['pendiente'])->toBe(266200);
    ($this->tab)($transfer)->assertSee(__('traspasos_arras.avisos.exclusiva_terminada', ['fecha' => '10/09/2027']));

    // A new version of the quote does not start it again, and a signature on the last day of a month ends on the last of another.
    ($this->accept)(Quotes::revise($quote, $this->manager, 'Motivo inventado'));
    expect(Deposits::situation($transfer)['hasta'])->toBe('2027-09-10');
    $request = fn (string $status, ?string $at): int => SignatureRequest::query()->create(['team_id' => $this->team->id, 'title' => 'Documento inventado', 'driver' => 'simulado', 'status' => $status, 'completed_at' => $at])->id;
    $transfer->signatures()->create(['quote_id' => $quote->id, 'tipo' => 'encargo-vendedor', 'signature_request_id' => $request('enviada', null)]);
    $transfer->signatures()->create(['quote_id' => $quote->id, 'tipo' => 'encargo-vendedor', 'signature_request_id' => $request('completada', '2027-08-31 10:00:00')]);
    expect(Arr::only(Deposits::situation($transfer), ['desde', 'hasta']))->toBe(['desde' => '2027-08-31', 'hasta' => '2028-02-29']);
});

it('keeps what was collected when another version is accepted, shows the difference and ends with the one that counts', function () {
    $transfer = ($this->file)();
    $first = $transfer->quotes()->sole();
    ($this->collect)($transfer);
    $mark = Deposits::situation($transfer)['marca'];
    $version = Quotes::revise($first, $this->manager, 'Motivo inventado');
    $version = ($this->accept)(Quotes::save($this->team->id, $this->manager, ['entrada' => [...$version->entrada, 'precio' => '50000']], $version));

    expect($version->total_cents)->toBe(520300)->and(Deposit::query()->sole()->only(['quote_id', 'cobrado_cents']))->toBe(['quote_id' => $first->id, 'cobrado_cents' => 350900])
        // What was on screen no longer is what would be written.
        ->and(($this->refusal)(fn () => Deposits::settle($transfer, $this->manager, 'retirado', '2027-03-10', 'Motivo inventado', $mark)))->toBe('ha_cambiado');
    ($this->tab)($transfer)->assertSee(__('traspasos_arras.avisos.cambio', ['antes' => Figures::euros(350900), 'ahora' => Figures::euros(520300), 'diferencia' => '+'.Figures::euros(169400), 'cobrado' => Figures::euros(350900)]));
    expect(($this->settle)($transfer, 'retirado')->only(['quote_id', 'cierre_quote_id', 'cobrado_cents', 'devolucion_cents']))->toBe(['quote_id' => $first->id, 'cierre_quote_id' => $version->id, 'cobrado_cents' => 350900, 'devolucion_cents' => 84700]);
});

it('says why when there is no fixed fee or no quote to go by', function () {
    $next = $this->tariff->newVersion($this->admin);
    $values = $next->valores;
    $values['A']['tramos'][2]['minimo'] = null;
    $next->update(['valores' => $values]);
    $next->approve($this->admin, Carbon::parse('2027-03-10'));
    $transfer = ($this->file)(['precio' => '10000']);
    ($this->collect)($transfer, '1331');
    expect(($this->refusal)(fn () => ($this->settle)($transfer, 'retirado')))->toBe('sin_fijo')->and(($this->settle)($transfer, 'republicado')->devolucion_cents)->toBe(133100);

    $managed = ($this->file)(['modalidad' => 'B']);
    expect(($this->refusal)(fn () => ($this->collect)($managed)))->toBe('sin_presupuesto')->and(($this->refusal)(fn () => ($this->settle)($managed, 'incumplimiento')))->toBe('sin_presupuesto');
    ($this->tab)($managed)->assertSee(__('traspasos_arras.motivos.sin_presupuesto'))->assertActionHidden(TestAction::make('cobrar')->table())->assertActionHidden(TestAction::make('terminar')->table());
});

it('writes down once when it was given back or collected, and changes nothing else', function () {
    $transfer = ($this->file)();
    $open = ($this->collect)($transfer);
    expect(($this->refusal)(fn () => Deposits::complete($open, $this->manager, '2027-03-10')))->toBe('nada_pendiente');
    $deposit = ($this->settle)($transfer, 'retirado');
    expect(($this->refusal)(fn () => Deposits::complete($deposit, $this->manager, '2027-03-09')))->toBe('antes_del_final');
    $done = Deposits::complete($deposit, $this->manager, '2027-03-10');
    expect($done->devuelto_el->toDateString())->toBe('2027-03-10')->and($done->pendiente_cobrado_el)->toBeNull()->and(($this->refusal)(fn () => Deposits::complete($deposit, $this->manager, '2027-03-10')))->toBe('nada_pendiente');

    $owed = ($this->settle)(($this->file)(), 'terminacion');
    expect(Deposits::complete($owed, $this->manager, '2027-03-10')->pendiente_cobrado_el->toDateString())->toBe('2027-03-10');
    foreach ([['cobrado_cents' => 1], ['fijo_cents' => 1], ['devuelto_el' => null], ['desenlace' => null]] as $change) {
        expect(fn () => $deposit->fresh()->update($change))->toThrow(TransferException::class);
    }
    expect(fn () => $deposit->fresh()->delete())->toThrow(TransferException::class);
});

it('annuls what was wrong with its reason, puts the state back and lets it be written again', function () {
    $transfer = ($this->file)();
    ($this->collect)($transfer);
    $wrong = ($this->settle)($transfer, 'venta_propia');
    expect(($this->refusal)(fn () => Deposits::annul($wrong, $this->manager, ' ')))->toBe('falta_motivo');
    Deposits::annul($wrong, $this->manager, 'Motivo inventado');

    expect($transfer->fresh()->estado)->toBe('negociacion')->and($wrong->fresh()->only(['anulado_motivo', 'cobrado_cents']))->toBe(['anulado_motivo' => 'Motivo inventado', 'cobrado_cents' => 350900])
        ->and(Arr::last($transfer->fresh()->historial)['que'])->toBe('arras_anuladas')
        ->and(($this->refusal)(fn () => Deposits::annul($wrong, $this->manager, 'Otra vez')))->toBe('ya_anulado')
        ->and(($this->refusal)(fn () => Deposits::complete($wrong, $this->manager, '2027-03-10')))->toBe('nada_pendiente');
    ($this->collect)($transfer);
    ($this->settle)($transfer, 'republicado');
    // A state somebody has chosen since is left alone.
    Transfers::save($this->team->id, $this->manager, ['estado' => 'preparacion'], $transfer);
    Deposits::annul(Deposit::query()->whereNull('anulado_at')->sole(), $this->manager, 'Motivo inventado');
    expect($transfer->fresh()->estado)->toBe('preparacion');
});

it('is written only by who adjusts, in their company, and seen by whoever sees the transfer', function () {
    $transfer = ($this->file)();
    $deposit = ($this->collect)($transfer);
    foreach ([$this->sales, ($this->member)('admin', $this->other)] as $user) {
        foreach ([fn () => Deposits::collect($transfer, $user, '100', '2027-03-10'), fn () => Deposits::settle($transfer, $user, 'retirado', '2027-03-10', 'Motivo'), fn () => Deposits::complete($deposit, $user, '2027-03-10'),
            fn () => Deposits::annul($deposit, $user, 'Motivo')] as $do) {
            expect(($this->refusal)($do))->toBe('sin_permiso');
        }
    }
    expect(Deposit::query()->sole()->desenlace)->toBeNull();

    ($this->as)($this->sales);
    ($this->tab)($transfer)->assertOk()->assertCanSeeTableRecords([$deposit])->assertSee([Figures::euros(350900), __('traspasos_arras.avisos.solo_registro'), __('traspasos_arras.avisos.iva'), __('traspasos_arras.avisos.exclusiva', ['fecha' => '10/09/2027'])])
        ->assertActionHidden(TestAction::make('cobrar')->table())->assertActionHidden(TestAction::make('terminar')->table())->assertActionHidden(TestAction::make('anular')->table($deposit));
    ($this->as)(($this->member)('staff'));
    ($this->tab)($transfer)->assertForbidden();
});

it('does all of it from the tab, showing the amounts before anything is written', function () {
    $transfer = ($this->file)();
    ($this->tab)($transfer)->mountAction(TestAction::make('cobrar')->table())->assertSchemaStateSet(['importe' => '3.509,00', 'fecha' => '2027-03-10'])
        ->fillForm(['importe' => 'mil'])->callMountedAction()->assertHasFormErrors(['importe'])
        ->fillForm(['importe' => '3.509,00'])->callMountedAction()->assertHasNoFormErrors()->assertNotified(__('traspasos_arras.hecho.cobrar'));
    $deposit = Deposit::query()->sole();
    expect($deposit->cobrado_cents)->toBe(350900);

    $tab = ($this->tab)($transfer)->assertActionHidden(TestAction::make('cobrar')->table())->mountAction(TestAction::make('terminar')->table())
        ->fillForm(['desenlace' => 'retirado', 'motivo' => 'Motivo inventado'])->assertMountedActionModalSee([Figures::euros(220000), Figures::euros(46200), Figures::euros(84700), __('traspasos_arras.ayudas.estado', ['estado' => 'Descartado'])]);
    expect($deposit->fresh()->desenlace)->toBeNull();
    $tab->callMountedAction()->assertHasFormErrors(['seguro']);
    $tab->fillForm(['seguro' => true])->callMountedAction()->assertHasNoFormErrors()->assertRedirect();
    expect($deposit->fresh()->only(['desenlace', 'fijo_cents', 'devolucion_cents']))->toBe(['desenlace' => 'retirado', 'fijo_cents' => 220000, 'devolucion_cents' => 84700]);

    ($this->tab)($transfer)->assertSee([Figures::euros(266200), __('traspasos_arras.motivos.fijo_ya')])->assertActionHidden(TestAction::make('terminar')->table())
        ->callAction(TestAction::make('saldar')->table($deposit), ['fecha' => '2027-03-10'])->assertHasNoFormErrors();
    expect($deposit->fresh()->devuelto_el)->not->toBeNull();
    ($this->tab)($transfer)->assertActionHidden(TestAction::make('saldar')->table($deposit))->callAction(TestAction::make('anular')->table($deposit), ['motivo' => 'Motivo inventado'])->assertHasNoFormErrors()->assertRedirect();
    expect($deposit->fresh()->anulado_at)->not->toBeNull()->and($transfer->fresh()->estado)->toBe('negociacion');
    Livewire::test(EditTransfer::class, ['record' => $transfer->getRouteKey()])->mountAction('historial')->assertMountedActionModalSee(__('traspasos_arras.historial.arras_anuladas'));
});

it('offers without a deposit only what may happen without one, and says why a day is out', function () {
    $transfer = ($this->file)();
    ($this->tab)($transfer)->mountAction(TestAction::make('terminar')->table())->assertMountedActionModalDontSee(__('traspasos_arras.desenlaces.retirado'))->assertMountedActionModalSee(__('traspasos_arras.desenlaces.terminacion'))
        ->fillForm(['desenlace' => 'venta_propia', 'fecha' => '2027-03-09'])->assertMountedActionModalSee(__('traspasos_arras.motivos.fuera_de_plazo', ['desde' => '10/03/2027', 'hasta' => '10/09/2027']));
});

it('says the same in Spanish, English and Turkish, and its table comes and goes', function () {
    $texts = fn (string $locale): array => Arr::dot(require lang_path($locale.'/traspasos_arras.php'));
    expect(array_keys($texts('en')))->toBe(array_keys($texts('es')))->and(array_keys($texts('tr')))->toBe(array_keys($texts('es')));
    foreach (['desenlaces', 'desenlaces_ayuda'] as $group) {
        expect(array_keys(__('traspasos_arras.'.$group)))->toBe(array_keys(Deposits::OUTCOMES));
    }
    $migration = require database_path('migrations/2027_02_25_000003_create_clarto_transfer_deposits_table.php');
    // What is billed points at it, so it goes first and comes back last.
    $later = require database_path('migrations/2027_02_26_000001_create_clarto_transfer_review_and_charge_tables.php');
    $later->down();
    $migration->down();
    expect(Schema::hasTable('clarto_transfer_deposits'))->toBeFalse()->and(Schema::hasTable('clarto_transfer_charges'))->toBeFalse();
    $migration->up();
    $later->up();
    expect(Schema::hasTable('clarto_transfer_deposits'))->toBeTrue()->and(Schema::hasTable('clarto_transfer_charges'))->toBeTrue();
});
