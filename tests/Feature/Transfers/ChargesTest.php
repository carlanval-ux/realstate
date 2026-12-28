<?php

declare(strict_types=1);

use App\Albaranes\Albaran;
use App\Albaranes\AlbaranLine;
use App\Filament\Transfers\Figures;
use App\Filament\Transfers\TransferResource\Pages\EditTransfer;
use App\Filament\Transfers\TransferResource\RelationManagers\ChargesRelationManager;
use App\Intelligence\Analytics\Finance\Money;
use App\Intelligence\Analytics\Finance\Rate;
use App\Intelligence\IntelligenceAccess;
use App\Models\User;
use App\Transfers\Charges;
use App\Transfers\Deposits;
use App\Transfers\Models\Charge;
use App\Transfers\Models\Payment;
use App\Transfers\Models\Quote;
use App\Transfers\Models\Tariff;
use App\Transfers\Models\Transfer;
use App\Transfers\People;
use App\Transfers\Quotes;
use App\Transfers\TransferAccess;
use App\Transfers\Transfers;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\RealEstate\Parties\Models\Party;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\SharedQuote;
use Tests\Support\TransferTariff;

require_once __DIR__.'/../Intelligence/StudyHelpers.php';

/**
 * Invented figures. The usual one, A at 30,000: 2,900.00 + 609.00 = 3,509.00, in two milestones of 20 and 80 %: 580.00 + 121.80
 * and 2,320.00 + 487.20. At 25,000 it is 2,550.00 + 535.50 = 3,085.50 and at 50,000, 4,300.00 + 903.00 = 5,203.00. The fixed
 * fee is 2,200.00 + 462.00 = 2,662.00. The review, 1,111.00 + 233.31 = 1,344.31, in two of 12.5 and 87.5 %.
 */
beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2027-03-10 11:00', 'Europe/Madrid')->utc());
    Http::preventStrayRequests();
    $this->team = Team::factory()->create(['user_id' => User::factory()->create()->id]);
    $this->other = Team::factory()->create(['user_id' => User::factory()->create()->id]);
    $this->member = fn (string $role, ?Team $team = null): User => b4Role(User::factory()->create(['current_team_id' => ($team ?? $this->team)->id, 'locale' => 'es']), $team ?? $this->team, $role);
    $this->sales = ($this->member)('staff');
    $this->manager = ($this->member)(IntelligenceAccess::MANAGER);
    $this->admin = ($this->member)('admin');
    $this->tariff = Tariff::query()->create(['team_id' => $this->team->id, 'valores' => TransferTariff::values()]);
    $this->tariff->approve($this->admin, Carbon::parse('2027-01-01'));

    $this->accept = function (Quote $quote, bool $shared = false): Quote {
        $quote = Quotes::lacksConflictCheck($quote) ? Quotes::checkConflict($quote, $this->manager, true, 'Nota inventada') : $quote;
        $quote = Quotes::issue($quote, $this->manager);
        $quote = $shared ? SharedQuote::make($quote) : $quote;
        foreach ($quote->payers->where('total_cents', '>', 0) as $payer) {
            $quote = Quotes::accept($payer, $this->manager);
        }

        return $quote->fresh();
    };
    $this->quote = fn (Transfer $transfer, array $entrada = [], bool $shared = false): Quote => ($this->accept)(Quotes::save($this->team->id, $this->manager, [
        'transfer_id' => $transfer->id, 'entrada' => ['modalidad' => 'A', 'precio' => '30000', 'reparto' => ['tipo' => 'vendedor'], ...$entrada],
        'negocio' => ['nombre' => 'Bar Ficticio'], 'clientes' => ['vendedor' => ['nombre' => 'Vendedora Ficticia'], 'comprador' => ['nombre' => 'Comprador Ficticio']],
    ]), $shared);
    $this->file = function (array $entrada = [], bool $shared = false): Transfer {
        $transfer = Transfers::save($this->team->id, $this->sales, ['nombre' => 'Bar Ficticio', 'estado' => 'negociacion']);
        ($this->quote)($transfer, $entrada, $shared);

        return $transfer->fresh();
    };
    $this->review = ['revision' => ['nivel' => 'focalizada', 'contrata' => 'vendedor']];
    /** Another version of its accepted quote, at that price. */
    $this->reprice = function (Transfer $transfer, string $price): Quote {
        $version = Quotes::revise($transfer->quotes()->where('estado', 'aceptado')->latest('id')->firstOrFail(), $this->manager, 'Motivo inventado');

        return ($this->accept)(Quotes::save($this->team->id, $this->manager, ['entrada' => [...$version->entrada, 'precio' => $price]], $version));
    };
    $this->summary = fn (Transfer $transfer): array => Charges::summary($transfer, $this->manager);
    /** The accounts of that concept and payer, one for each engagement, the oldest first. */
    $this->lines = fn (Transfer $transfer, string $account = 'servicio|vendedor'): array => array_filter(($this->summary)($transfer)['lineas'], fn (string $key): bool => str_starts_with($key, $account.'|'), ARRAY_FILTER_USE_KEY);
    /** What they add up to, in the order of Charges::SUMS. */
    $this->sums = fn (Transfer $transfer, string $account = 'servicio|vendedor'): array => array_map(fn (string $sum): int => array_sum(array_column(($this->lines)($transfer, $account), $sum)), Charges::SUMS);
    /** The latest of them. */
    $this->account = fn (Transfer $transfer, string $account = 'servicio|vendedor'): string => array_key_last(($this->lines)($transfer, $account)) ?? $account.'|0';
    $this->steps = fn (Transfer $transfer): array => array_map(fn (array $step): array => [$step['concepto'], $step['rol'], $step['orden'], $step['base'], $step['iva']], ($this->summary)($transfer)['pasos']);
    /** Marks the first thing there is to mark of that. */
    $this->reach = fn (Transfer $transfer, string $concept = 'servicio', string $role = 'vendedor', string $date = '2027-03-10'): Charge => Charges::reach($transfer, $this->manager,
        array_find(($this->summary)($transfer)['pasos'], fn (array $step): bool => [$step['concepto'], $step['rol']] === [$concept, $role])['marca'], $date);
    $this->collect = fn (Transfer $transfer, string $amount, string $concept = 'servicio', string $role = 'vendedor'): Payment => Charges::collect($transfer, $this->manager, ($this->account)($transfer, $concept.'|'.$role), $amount, '2027-03-10', null, ($this->summary)($transfer)['marca']);
    $this->refund = fn (Transfer $transfer, string $amount, string $concept = 'servicio', string $role = 'vendedor'): Payment => Charges::refund($transfer, $this->manager, ($this->account)($transfer, $concept.'|'.$role), $amount, '2027-03-10', null, ($this->summary)($transfer)['marca']);
    $this->party = fn (string $name, ?Team $team = null): Party => Party::query()->create(['team_id' => ($team ?? $this->team)->id, 'created_by' => $this->manager->id, 'name' => $name, 'type' => 'vendor', 'email' => 'ficticia@example.test']);
    $this->takesPart = function (Transfer $transfer, string $role = 'vendedor', string $name = 'Vendedora Ficticia'): Party {
        $party = ($this->party)($name);
        People::save($transfer, $this->manager, ['party_id' => $party->id, 'rol' => $role]);

        return $party;
    };
    $this->refusal = fn (Closure $do): ?string => ($reason = TransferTariff::refusal($do)) === null ? null : str_replace(['traspasos_cobros.motivos.', 'traspasos_arras.motivos.'], '', $reason);
    $this->warned = fn (Transfer $transfer, string $key): bool => array_any(($this->summary)($transfer)['avisos'], fn (string $said): bool => str_starts_with($said, strtok(__('traspasos_cobros.avisos.'.$key), ':')));
    $this->tab = fn (Transfer $transfer): Testable => Livewire::test(ChargesRelationManager::class, ['ownerRecord' => $transfer, 'pageClass' => EditTransfer::class]);
    $this->as = function (User $user): void {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->team);
    };
    app()->setLocale('es');
    ($this->as)($this->manager);
});

afterEach(fn () => Carbon::setTestNow());

it('works out the VAT as the line of an albarán does, to the cent and also where it falls in the middle', function () {
    $away = [];
    foreach (AlbaranLine::VAT_RATES as $rate) {
        foreach ([...range(1, 3000), ...range(1_000_050, 1_010_050, 50), ...range(99_999_005, 99_999_995, 5)] as $cents) {
            $line = new AlbaranLine(['amount' => Money::fromCents($cents)->toString(), 'vat_pct' => $rate]);
            if ((int) round($line->vatAmount() * 100) !== Money::fromCents($cents)->times(Rate::percent($rate))->cents) {
                $away[] = [$rate, $cents];
            }
        }
    }
    expect($away)->toBe([]);
});

it('shares an odd base in two halves that add up to it, each with the VAT of its albarán', function () {
    $next = $this->tariff->newVersion($this->admin);
    $values = $next->valores;
    $values['hitos']['A'] = [['nombre' => 'Mitad inventada 1', 'porcentaje' => '50'], ['nombre' => 'Mitad inventada 2', 'porcentaje' => '50']];
    $next->update(['valores' => $values]);
    $next->approve($this->admin, Carbon::parse('2027-03-10'));
    // 2,200 + 7 % of 10,000.15 = 2,900.01
    $transfer = ($this->file)(['precio' => '30000.15']);
    ($this->takesPart)($transfer);
    [$first, $second] = [($this->reach)($transfer), ($this->reach)($transfer)];
    expect([$first->base_cents, $second->base_cents])->toBe([145001, 145000])->and($transfer->quotes()->sole()->resultado['servicio']['base'])->toBe(290001)
        ->and(($this->summary)($transfer)['pasos'])->toBe([]);

    foreach ([$first, $second] as $charge) {
        $note = Charges::prepare($charge, $this->admin);
        $line = $note->lines()->sole();
        expect($note->only(['status', 'team_id', 'sent_at', 'last_attempt_at', 'external_id']))->toBe(['status' => Albaran::DRAFT, 'team_id' => $this->team->id, 'sent_at' => null, 'last_attempt_at' => null, 'external_id' => null])
            ->and(Money::euros($line->amount)->cents)->toBe($charge->base_cents)->and((int) round($line->vatAmount() * 100))->toBe($charge->iva_cents)
            ->and((int) round($note->totals()['total'] * 100))->toBe($charge->base_cents + $charge->iva_cents)->and($line->description)->toContain($charge->hito, $transfer->referencia);
    }
});

it('neither asks for nor gives back the cent that rounding the VAT of each part moves', function (array $entrada, string $concept, int $agreed, int $marked) {
    foreach (['paper', 'albaranes'] as $paid) {
        $transfer = ($this->file)($entrada);
        $account = $concept.'|vendedor';
        $paid === 'paper' && ($this->collect)($transfer, Money::fromCents($agreed)->toString(), $concept);
        foreach ([1, 2] as $_) {
            $charge = ($this->reach)($transfer, $concept);
            $paid === 'albaranes' && ($this->collect)($transfer, Money::fromCents($charge->base_cents + $charge->iva_cents)->toString(), $concept);
        }
        expect(($this->sums)($transfer, $account))->toBe([$agreed, $marked, 0, $paid === 'paper' ? $agreed : $marked, 0, 0]);
    }
})->with([
    // 139.50 + 29.30 and 170.51 + 35.81, for a quote of 310.01 + 65.10.
    'a cent over' => [['modalidad' => 'B', 'precio' => '10000'], 'servicio', 37511, 37512],
    // 277.78 + 58.33 and 1,944.44 + 408.33, for one of 2,222.22 + 466.67.
    'a cent under' => [['modalidad' => null, 'precio' => null, 'revision' => ['nivel' => 'multidisciplinar', 'contrata' => 'vendedor']], 'revision', 268889, 268888],
]);

it('marks the milestones in order, once each and on a day that can be', function () {
    $transfer = ($this->file)();
    expect(($this->steps)($transfer))->toBe([['servicio', 'vendedor', 1, 58000, 12180]])->and(($this->sums)($transfer))->toBe([350900, 0, 0, 0, 0, 0]);
    $mark = ($this->summary)($transfer)['pasos'][0]['marca'];
    foreach (['2027-03-11' => 'fecha_futura', '2027-03-09' => 'fecha_anterior', '2027-02-31' => 'fecha_no_valida', 'ayer' => 'fecha_no_valida'] as $date => $reason) {
        expect(($this->refusal)(fn () => Charges::reach($transfer, $this->manager, $mark, $date)))->toBe($reason);
    }
    $stale = Transfer::query()->findOrFail($transfer->id);
    $charge = Charges::reach($transfer, $this->manager, $mark, '2027-03-10');
    expect($charge->only(['concepto', 'rol', 'orden', 'hito', 'base_cents', 'iva_cents', 'deposit_id', 'user_id']))
        ->toBe(['concepto' => 'servicio', 'rol' => 'vendedor', 'orden' => 1, 'hito' => 'Hito inventado A1', 'base_cents' => 58000, 'iva_cents' => 12180, 'deposit_id' => null, 'user_id' => $this->manager->id])
        ->and(($this->refusal)(fn () => Charges::reach($stale, $this->manager, $mark, '2027-03-10')))->toBe('ha_cambiado')
        ->and(($this->refusal)(fn () => Charges::reach($stale, $this->manager, 'servicio|vendedor', '2027-03-10')))->toBe('ha_cambiado')
        ->and(Charge::query()->count())->toBe(1)->and(($this->steps)($transfer))->toBe([['servicio', 'vendedor', 2, 232000, 48720]])
        ->and(($this->sums)($transfer))->toBe([350900, 70180, 0, 0, 70180, 0]);

    // The next one is not before it.
    Carbon::setTestNow(Carbon::parse('2027-03-12 11:00', 'Europe/Madrid')->utc());
    $second = ($this->reach)($transfer, date: '2027-03-12');
    expect(($this->sums)($transfer))->toBe([350900, 350900, 0, 0, 350900, 0]);

    // From the last one back, and it may be marked again.
    expect(($this->refusal)(fn () => Charges::annul($charge, $this->manager, 'Motivo inventado')))->toBe('hay_posterior')->and(($this->refusal)(fn () => Charges::annul($second, $this->manager, ' ')))->toBe('falta_motivo');
    Charges::annul($second, $this->manager, 'Motivo inventado');
    expect(($this->refusal)(fn () => Charges::annul($second, $this->manager, 'Otra vez')))->toBe('ya_anulado')->and($second->fresh()->anulado_motivo)->toBe('Motivo inventado')
        ->and(($this->steps)($transfer))->toBe([['servicio', 'vendedor', 2, 232000, 48720]]);
    Charges::annul($charge, $this->manager, 'Motivo inventado');
    expect(($this->sums)($transfer))->toBe([350900, 0, 0, 0, 0, 0])->and(($this->reach)($transfer)->orden)->toBe(1);
});

it('makes up in the next milestone for fees that change, and at the end in one more charge or in a credit', function () {
    $transfer = ($this->file)();
    ($this->takesPart)($transfer);
    ($this->reach)($transfer);
    ($this->collect)($transfer, '701.80');
    $mark = ($this->summary)($transfer)['pasos'][0]['marca'];
    $payment = ($this->summary)($transfer)['marca'];
    ($this->reprice)($transfer, '50000');
    // What was on screen is no longer so.
    expect(($this->refusal)(fn () => Charges::reach($transfer, $this->manager, $mark, '2027-03-10')))->toBe('ha_cambiado')
        ->and(($this->refusal)(fn () => Charges::collect($transfer, $this->manager, ($this->account)($transfer), '10', '2027-03-10', null, $payment)))->toBe('ha_cambiado')
        ->and(($this->steps)($transfer))->toBe([['servicio', 'vendedor', 2, 372000, 78120]]);
    ($this->reach)($transfer);
    expect(($this->sums)($transfer))->toBe([520300, 520300, 0, 70180, 450120, 0])->and(($this->steps)($transfer))->toBe([]);

    // Down with all of it marked and collected: a credit, with no albarán, and that money back.
    ($this->collect)($transfer, '4501.20');
    ($this->reprice)($transfer, '25000');
    expect(($this->sums)($transfer))->toBe([308550, 520300, 0, 520300, 0, 211750])->and(($this->steps)($transfer))->toBe([['servicio', 'vendedor', 2, -175000, -36750]]);
    $credit = ($this->reach)($transfer);
    expect(($this->refusal)(fn () => Charges::prepare($credit, $this->admin)))->toBe('abono')->and(Albaran::query()->count())->toBe(0);
    ($this->refund)($transfer, '2117.50');
    expect(($this->sums)($transfer))->toBe([308550, 308550, 0, 308550, 0, 0]);

    // And up again.
    ($this->reprice)($transfer, '30000');
    expect(($this->reach)($transfer)->only(['orden', 'base_cents']))->toBe(['orden' => 2, 'base_cents' => 35000])
        ->and((int) Charge::query()->sum('base_cents'))->toBe(290000)->and(($this->sums)($transfer))->toBe([350900, 350900, 0, 308550, 42350, 0]);
});

it('has a negative milestone when the fees fall below what is already marked', function () {
    $transfer = ($this->file)(['precio' => '90000']);
    ($this->reach)($transfer);
    ($this->reprice)($transfer, '1000');
    // 20 % of 7,100 was 1,420, and all of it is now 100.
    expect(($this->steps)($transfer))->toBe([['servicio', 'vendedor', 2, -132000, -27720]])->and(($this->sums)($transfer))->toBe([12100, 171820, 0, 0, 12100, 0]);
    ($this->reach)($transfer);
    expect((int) Charge::query()->sum('base_cents'))->toBe(10000)->and(($this->sums)($transfer))->toBe([12100, 12100, 0, 0, 12100, 0]);
});

it('says what to give back of a deposit when the final fees are lower, until it is written down', function () {
    $transfer = ($this->file)(['origen_precio' => 'recomendado']);
    Deposits::collect($transfer, $this->manager, '3509', '2027-03-10');
    expect(($this->sums)($transfer))->toBe([350900, 0, 0, 350900, 0, 0])->and(($this->refusal)(fn () => ($this->collect)($transfer, '0.01')))->toBe('cobro_mayor');
    ($this->reprice)($transfer, '25000');
    expect(($this->sums)($transfer))->toBe([308550, 0, 0, 350900, 0, 42350])->and(($this->summary)($transfer)['total'])->toBe(array_combine(Charges::SUMS, [308550, 0, 0, 350900, 0, 42350]));

    $mark = ($this->summary)($transfer)['marca'];
    $refund = Charges::refund($transfer, $this->manager, ($this->account)($transfer), '423.50', '2027-03-10', 'Nota inventada', $mark);
    expect($refund->only(['cents', 'nota']))->toBe(['cents' => -42350, 'nota' => 'Nota inventada'])->and(($this->sums)($transfer))->toBe([308550, 0, 0, 308550, 0, 0])
        ->and(($this->refusal)(fn () => Charges::refund($transfer, $this->manager, ($this->account)($transfer), '423.50', '2027-03-10', null, $mark)))->toBe('ha_cambiado')
        ->and(($this->refusal)(fn () => ($this->refund)($transfer, '3085.51')))->toBe('devolucion_mayor')->and(Payment::query()->count())->toBe(1);
    Charges::annulPayment($refund, $this->manager, 'Motivo inventado');
    expect(($this->sums)($transfer)[5])->toBe(42350)->and(($this->refusal)(fn () => Charges::annulPayment($refund, $this->manager, 'Otra vez')))->toBe('ya_anulado');

    // It falls through: all that is still here goes back, and not what already did.
    ($this->refund)($transfer, '423.50');
    $deposit = Deposits::settle($transfer, $this->manager, 'republicado', '2027-03-10', 'Motivo inventado');
    expect(($this->sums)($transfer))->toBe([308550, 0, 0, 308550, 0, 308550])->and($deposit->devolucion_cents)->toBe(308550)->and(($this->warned)($transfer, 'arras_y_apuntes'))->toBeFalse()->and(($this->refusal)(fn () => ($this->refund)($transfer, '1')))->toBe('en_arras');
    Deposits::complete($deposit, $this->manager, '2027-03-10');
    expect(($this->sums)($transfer)[3])->toBe(0)->and(($this->summary)($transfer)['avisos'])->toBe([]);
    // The next deposit starts afresh, and what is annulled once it has ended is told.
    Deposits::collect($transfer, $this->manager, '1000', '2027-03-10');
    expect(Deposits::preview($transfer, 'republicado', '2027-03-10'))->toMatchArray(['cobrado' => 100000, 'devolucion' => 100000]);
    Deposits::settle($transfer, $this->manager, 'republicado', '2027-03-10', 'Motivo inventado');
    Charges::annulPayment(Payment::query()->whereNull('anulado_at')->firstOrFail(), $this->manager, 'Motivo inventado');
    expect(($this->warned)($transfer, 'arras_y_apuntes'))->toBeTrue();
});

it('never settles an engagement with the money of another one', function () {
    // B of the buyer, marked and collected, and then A with its deposit: only the deposit goes back.
    $transfer = ($this->file)(['modalidad' => 'B', 'reparto' => ['tipo' => 'comprador']]);
    ($this->reach)($transfer, role: 'comprador');
    ($this->reach)($transfer, role: 'comprador');
    ($this->collect)($transfer, '941.10', role: 'comprador');
    ($this->quote)($transfer);
    $deposit = Deposits::collect($transfer, $this->manager, '1000', '2027-03-10');
    expect(Deposits::preview($transfer, 'republicado', '2027-03-10'))->toMatchArray(['cobrado' => 100000, 'devolucion' => 100000]);
    Deposits::complete(Deposits::settle($transfer, $this->manager, 'republicado', '2027-03-10', 'Motivo inventado'), $this->manager, '2027-03-10');
    expect(($this->sums)($transfer))->toBe([350900, 0, 0, 0, 0, 0])->and(($this->sums)($transfer, 'servicio|comprador'))->toBe([94110, 94110, 0, 94110, 0, 0]);
    // All of its fees fit in the deposit.
    Deposits::collect($transfer, $this->manager, '3509', '2027-03-10');

    // A and then B: what the buyer pays for B does not pay the fixed fee of the seller.
    $other = ($this->file)();
    ($this->quote)($other, ['modalidad' => 'B', 'reparto' => ['tipo' => 'comprador']]);
    ($this->collect)($other, '941.10', role: 'comprador');
    expect(Deposits::settle($other, $this->manager, 'venta_propia', '2027-03-10', 'Motivo inventado')->pendiente_cents)->toBe(266200)->and(($this->sums)($other)[4])->toBe(266200);

    // Two of A: the milestone earned with the first one stays, and each one asks for its own.
    $third = ($this->file)();
    ($this->reach)($third);
    ($this->collect)($third, '701.80');
    ($this->quote)($third);
    Deposits::collect($third, $this->manager, '1000', '2027-03-10');
    expect(Deposits::settle($third, $this->manager, 'republicado', '2027-03-10', 'Motivo inventado')->devolucion_cents)->toBe(100000)
        ->and(array_map(fn (array $line): array => [$line['pendiente'], $line['devolver']], array_values(($this->lines)($third))))->toBe([[0, 0], [0, 100000]]);
    ($this->tab)($third)->assertSee($third->quotes()->orderBy('id')->pluck('referencia')->all());
});

it('does not let what one engagement owes or gave back too much eat the deposit of the next one', function () {
    $transfer = ($this->file)();
    Deposits::collect($transfer, $this->manager, '3509', '2027-03-10');
    Deposits::complete(Deposits::settle($transfer, $this->manager, 'retirado', '2027-03-10', 'Motivo inventado'), $this->manager, '2027-03-10');
    ($this->refund)($transfer, '500');
    Transfers::save($this->team->id, $this->manager, ['estado' => 'negociacion'], $transfer);
    ($this->quote)($transfer);
    Deposits::collect($transfer, $this->manager, '1000', '2027-03-10');
    expect(Deposits::preview($transfer, 'republicado', '2027-03-10')['devolucion'])->toBe(100000)->and(($this->sums)($transfer)[4])->toBe(50000);

    // The fixed fee nobody has paid is still owed in full.
    $other = ($this->file)();
    Deposits::settle($other, $this->manager, 'incumplimiento', '2027-03-10', 'Motivo inventado');
    Transfers::save($this->team->id, $this->manager, ['estado' => 'negociacion'], $other);
    ($this->quote)($other);
    Deposits::collect($other, $this->manager, '1000', '2027-03-10');
    expect(($this->sums)($other)[4])->toBe(266200);

    // A deposit part of which was given back is not annulled before that.
    $third = ($this->file)();
    $deposit = Deposits::collect($third, $this->manager, '3509', '2027-03-10');
    $refund = ($this->refund)($third, '3000');
    expect(($this->refusal)(fn () => Deposits::annul($deposit, $this->manager, 'Motivo inventado')))->toBe('devolucion_posterior')->and($deposit->fresh()->anulado_at)->toBeNull();
    Charges::annulPayment($refund, $this->manager, 'Motivo inventado');
    Deposits::annul($deposit, $this->manager, 'Motivo inventado');
    expect(($this->sums)($third))->toBe([350900, 0, 0, 0, 0, 0]);
});

it('tells of the milestones still marked when all of it goes back', function () {
    $transfer = ($this->file)();
    $charge = ($this->reach)($transfer);
    ($this->collect)($transfer, '701.80');
    // What is left is what is proposed.
    expect(Deposits::left(Deposits::situation($transfer)))->toBe(280720);
    Deposits::collect($transfer, $this->manager, '2807.20', '2027-03-10');
    expect(($this->warned)($transfer, 'republicado_con_hitos'))->toBeFalse();
    Deposits::complete(Deposits::settle($transfer, $this->manager, 'republicado', '2027-03-10', 'Motivo inventado'), $this->manager, '2027-03-10');
    expect(($this->warned)($transfer, 'republicado_con_hitos'))->toBeTrue();
    Charges::annul($charge, $this->manager, 'Motivo inventado');
    expect(($this->summary)($transfer)['avisos'])->toBe([])->and(($this->sums)($transfer))->toBe([350900, 0, 0, 0, 0, 0]);
});

it('settles an operation that ends with all that has come in, and not only its deposit', function () {
    $transfer = ($this->file)();
    $deposit = Deposits::collect($transfer, $this->manager, '1000', '2027-03-10');
    ($this->collect)($transfer, '2509');
    // It is all here: the fixed fee is kept and the rest goes back.
    expect(Deposits::preview($transfer, 'retirado', '2027-03-10'))->toMatchArray(['cobrado' => 350900, 'retenido' => 266200, 'devolucion' => 84700, 'pendiente' => 0]);
    Deposits::settle($transfer, $this->manager, 'retirado', '2027-03-10', 'Motivo inventado');
    expect(($this->sums)($transfer))->toBe([266200, 0, 0, 350900, 0, 84700]);
    Deposits::complete($deposit, $this->manager, '2027-03-10');
    expect(($this->sums)($transfer))->toBe([266200, 0, 0, 266200, 0, 0])->and(($this->summary)($transfer)['avisos'])->toBe([]);

    // With no deposit, what was collected counts as well.
    $other = ($this->file)();
    ($this->collect)($other, '1000');
    Deposits::settle($other, $this->manager, 'venta_propia', '2027-03-10', 'Motivo inventado');
    expect(($this->sums)($other))->toBe([266200, 0, 0, 100000, 166200, 0])->and(($this->refusal)(fn () => Deposits::collect($other, $this->manager, '1', '2027-03-10')))->toBe('fijo_ya');

    // And a deposit does not ask again for what has already come in.
    $third = ($this->file)();
    ($this->collect)($third, '3000');
    expect(($this->refusal)(fn () => Deposits::collect($third, $this->manager, '509.01', '2027-03-10')))->toBe('importe_mayor');
    Deposits::collect($third, $this->manager, '509', '2027-03-10');
    expect(($this->sums)($third))->toBe([350900, 0, 0, 350900, 0, 0]);
});

it('owes only the fixed fee once a deposit ends with it, less what was already marked', function () {
    $transfer = ($this->file)();
    $first = ($this->reach)($transfer);
    Deposits::collect($transfer, $this->manager, '3509', '2027-03-10');
    $deposit = Deposits::settle($transfer, $this->manager, 'retirado', '2027-03-10', 'Motivo inventado');
    expect(($this->steps)($transfer))->toBe([['fijo', 'vendedor', 1, 162000, 34020]])->and(($this->sums)($transfer))->toBe([266200, 70180, 0, 350900, 0, 84700])
        ->and(($this->refusal)(fn () => ($this->refund)($transfer, '847')))->toBe('en_arras');
    Deposits::complete($deposit, $this->manager, '2027-03-10');
    $fixed = ($this->reach)($transfer, 'fijo');
    expect($fixed->deposit_id)->toBe($deposit->id)->and(($this->sums)($transfer))->toBe([266200, 266200, 0, 266200, 0, 0])->and(($this->summary)($transfer)['pasos'])->toBe([]);

    // Annulled, the milestones are back; what was marked still counts, and it says so, until it is annulled as well.
    Deposits::annul($deposit, $this->manager, 'Motivo inventado');
    expect(($this->warned)($transfer, 'fijo_anulado'))->toBeTrue()->and(($this->sums)($transfer))->toBe([350900, 266200, 0, 0, 266200, 0])->and(($this->steps)($transfer))->toBe([['servicio', 'vendedor', 2, 70000, 14700]]);
    // Written down again just the same, nothing is left to look at.
    $again = Deposits::settle($transfer, $this->manager, 'incumplimiento', '2027-03-10', 'Motivo inventado');
    expect(($this->warned)($transfer, 'fijo_anulado'))->toBeFalse()->and(($this->steps)($transfer))->toBe([]);
    Deposits::annul($again, $this->manager, 'Motivo inventado');
    Charges::annul($fixed, $this->manager, 'Motivo inventado');
    expect(($this->summary)($transfer)['avisos'])->toBe([])->and(($this->sums)($transfer))->toBe([350900, 70180, 0, 0, 70180, 0])->and($first->fresh()->anulado_at)->toBeNull();
});

it('leaves the fixed fee that was never collected to be settled with the deposits', function () {
    $transfer = ($this->file)();
    $deposit = Deposits::settle($transfer, $this->manager, 'incumplimiento', '2027-03-10', 'Motivo inventado');
    // Owed at once, whether or not it is marked to be billed.
    expect(($this->sums)($transfer))->toBe([266200, 0, 0, 0, 266200, 0])->and(($this->refusal)(fn () => ($this->collect)($transfer, '2662')))->toBe('en_arras');
    Deposits::complete($deposit, $this->manager, '2027-03-10');
    expect(($this->sums)($transfer))->toBe([266200, 0, 0, 266200, 0, 0])->and(($this->refusal)(fn () => ($this->collect)($transfer, '1')))->toBe('cobro_mayor');

    // A new engagement is another one, next to it.
    ($this->quote)($transfer);
    expect(($this->sums)($transfer))->toBe([617100, 0, 0, 266200, 0, 0])->and(($this->steps)($transfer))->toBe([['fijo', 'vendedor', 1, 220000, 46200], ['servicio', 'vendedor', 1, 58000, 12180]]);
});

it('charges the review for the work done even if the deal falls through, and tells nobody else about it', function () {
    $transfer = ($this->file)($this->review);
    Deposits::collect($transfer, $this->manager, '3509', '2027-03-10');
    $charge = ($this->reach)($transfer, 'revision');
    ($this->takesPart)($transfer);
    expect($charge->only(['hito', 'base_cents', 'iva_cents']))->toBe(['hito' => 'Hito inventado C1', 'base_cents' => 13888, 'iva_cents' => 2916]);
    ($this->collect)($transfer, '168.04', 'revision');
    Deposits::complete(Deposits::settle($transfer, $this->manager, 'republicado', '2027-03-10', 'Motivo inventado'), $this->manager, '2027-03-10');
    ($this->reach)($transfer, 'revision');
    expect(($this->sums)($transfer, 'revision|vendedor'))->toBe([134431, 134431, 0, 16804, 117627, 0])->and(($this->sums)($transfer))->toBe([350900, 0, 0, 0, 0, 0]);
    $last = ($this->collect)($transfer, '1176.27', 'revision');
    ($this->refund)($transfer, '10', 'revision');
    expect(($this->refusal)(fn () => Charges::annulPayment($last, $this->manager, 'Motivo inventado')))->toBeNull();
    Charges::prepare($charge, $this->admin);
    Charges::annul(Charge::query()->latest('id')->first(), $this->manager, 'Motivo secreto');

    $lines = array_values(array_filter($transfer->fresh()->historial, fn (array $line): bool => str_starts_with($line['que'], 'cobro_')));
    expect(array_unique(array_column($lines, 'que')))->toHaveCount(6)->and(array_filter($lines, fn (array $line): bool => ! str_ends_with($line['que'], '_revision') || $line['datos'] !== []))->toBe([]);
    ($this->as)($this->sales);
    Livewire::test(EditTransfer::class, ['record' => $transfer->getRouteKey()])->mountAction('historial')->assertMountedActionModalSee(__('traspasos_cobros.historial.cobro_marcado_revision'))->assertMountedActionModalDontSee(['Hito inventado C1', '168,04', 'Motivo secreto']);
});

it('has nothing to bill without an accepted quote', function () {
    $transfer = Transfers::save($this->team->id, $this->sales, ['nombre' => 'Bar Ficticio']);
    $quote = Quotes::issue(Quotes::save($this->team->id, $this->manager, ['transfer_id' => $transfer->id, 'entrada' => ['modalidad' => 'A', 'precio' => '30000'], 'negocio' => ['nombre' => 'Bar Ficticio'], 'clientes' => ['vendedor' => ['nombre' => 'Vendedora Ficticia']]]), $this->manager);
    expect(Arr::only(($this->summary)($transfer), ['lineas', 'pasos', 'avisos', 'total']))->toEqual(['lineas' => [], 'pasos' => [], 'avisos' => [], 'total' => array_fill_keys(Charges::SUMS, 0)])
        ->and(($this->refusal)(fn () => ($this->collect)($transfer, '1')))->toBe('sin_cuenta')->and($quote->estado)->toBe('emitido');
    ($this->tab)($transfer)->assertSee(__('traspasos_cobros.avisos.sin_presupuesto'));
});

it('keeps two engagements apart: one service, and each review for itself', function () {
    $transfer = ($this->file)();
    $charge = ($this->reach)($transfer);
    $review = ($this->quote)($transfer, ['modalidad' => null, 'precio' => null, 'revision' => ['nivel' => 'focalizada', 'contrata' => 'comprador']]);
    expect(array_keys(($this->summary)($transfer)['lineas']))->toBe(['servicio|vendedor|'.$charge->quote_id, 'revision|comprador|'.$review->id])->and(($this->sums)($transfer))->toBe([350900, 70180, 0, 0, 70180, 0])
        ->and(($this->summary)($transfer)['total']['acordado'])->toBe(350900 + 134431)->and(($this->reach)($transfer, 'revision', 'comprador')->quote_id)->toBe($review->id);

    // Another service: the last one counts, and of the former only what was marked.
    $second = ($this->quote)($transfer, ['precio' => '50000']);
    expect(($this->sums)($transfer))->toBe([70180 + 520300, 70180, 0, 0, 70180, 0])->and(($this->warned)($transfer, 'otro_presupuesto'))->toBeTrue()->and(($this->warned)($transfer, 'encargo_anterior'))->toBeTrue()
        ->and(($this->reach)($transfer)->only(['quote_id', 'orden', 'base_cents']))->toBe(['quote_id' => $second->id, 'orden' => 1, 'base_cents' => 86000]);
    Charges::annul($charge, $this->manager, 'Motivo inventado');
    expect(($this->sums)($transfer))->toBe([520300, 104060, 0, 0, 104060, 0]);
});

it('goes by the engagement of the deposit that is open', function () {
    $transfer = ($this->file)();
    Deposits::collect($transfer, $this->manager, '1000', '2027-03-10');
    ($this->quote)($transfer, ['precio' => '50000']);
    expect(($this->sums)($transfer))->toBe([350900, 0, 0, 100000, 0, 0]);
    Deposits::settle($transfer, $this->manager, 'republicado', '2027-03-10', 'Motivo inventado');
    // That money goes back even though the new fees are higher.
    expect(($this->sums)($transfer))->toBe([520300, 0, 0, 100000, 0, 100000]);
});

it('gives back to one side what now pays the other', function () {
    $transfer = ($this->file)(['modalidad' => 'B']);
    ($this->reach)($transfer);
    ($this->collect)($transfer, '100');
    $version = Quotes::revise($transfer->quotes()->sole(), $this->manager, 'Motivo inventado');
    ($this->accept)(Quotes::save($this->team->id, $this->manager, ['entrada' => [...$version->entrada, 'reparto' => ['tipo' => 'comprador']], 'clientes' => ['comprador' => ['nombre' => 'Comprador Ficticio']]], $version));
    // 45 % of 777.77 is 350.00.
    expect(($this->steps)($transfer))->toBe([['servicio', 'comprador', 1, 35000, 7350], ['servicio', 'vendedor', 1, -35000, -7350]])
        ->and(($this->sums)($transfer))->toBe([0, 42350, 0, 10000, 0, 10000])->and(($this->sums)($transfer, 'servicio|comprador')[0])->toBe(94110);
});

it('charges each side of an old quote its part, and shares its deposit between them', function () {
    $transfer = ($this->file)([], true);
    expect(($this->steps)($transfer))->toBe([['servicio', 'vendedor', 1, 29000, 6090], ['servicio', 'comprador', 1, 29000, 6090]]);
    ($this->reach)($transfer, role: 'comprador');
    ($this->collect)($transfer, '350.90', role: 'comprador');
    expect(($this->sums)($transfer, 'servicio|comprador'))->toBe([175450, 35090, 0, 35090, 0, 0])->and(($this->sums)($transfer))->toBe([175450, 0, 0, 0, 0, 0]);
    Deposits::collect($transfer, $this->manager, '1000.01', '2027-03-10');
    expect(array_column(($this->summary)($transfer)['lineas'], 'arras'))->toBe([50001, 50000])->and(($this->warned)($transfer, 'arras_repartidas'))->toBeTrue();
    // The fixed fee is the seller's alone.
    Deposits::settle($transfer, $this->manager, 'retirado', '2027-03-10', 'Motivo inventado');
    expect(($this->sums)($transfer))->toBe([266200, 0, 0, 100001, 166199, 0])->and(($this->sums)($transfer, 'servicio|comprador'))->toBe([0, 35090, 0, 35090, 0, 35090]);
});

it('collects no more than what was agreed nor gives back more than what came in', function () {
    $transfer = ($this->file)();
    foreach (['0', '-5', '1.234', 'mil', '3509.01'] as $amount) {
        expect(($this->refusal)(fn () => ($this->collect)($transfer, $amount)))->toBe($amount === '3509.01' ? 'cobro_mayor' : 'importe_no_valido');
    }
    $mark = ($this->summary)($transfer)['marca'];
    expect(($this->refusal)(fn () => Charges::collect($transfer, $this->manager, 'revision|vendedor|0', '1', '2027-03-10', null, $mark)))->toBe('sin_cuenta')
        ->and(($this->refusal)(fn () => Charges::collect($transfer, $this->manager, ($this->account)($transfer), '1', '2027-03-11', null, $mark)))->toBe('fecha_futura')
        ->and(($this->refusal)(fn () => Charges::collect($transfer, $this->manager, ($this->account)($transfer), '1', '2027-03-09', null, $mark)))->toBe('fecha_anterior')
        ->and(($this->refusal)(fn () => ($this->refund)($transfer, '0.01')))->toBe('devolucion_mayor');

    $payment = Charges::collect($transfer, $this->manager, ($this->account)($transfer), '1000', '2027-03-10', null, $mark);
    expect(($this->refusal)(fn () => Charges::collect($transfer, $this->manager, ($this->account)($transfer), '1000', '2027-03-10', null, $mark)))->toBe('ha_cambiado')->and(Payment::query()->count())->toBe(1);
    $refund = ($this->refund)($transfer, '0.01');
    expect(($this->refusal)(fn () => Charges::annulPayment($payment, $this->manager, 'Motivo inventado')))->toBe('devolucion_posterior')->and(($this->refusal)(fn () => Charges::annulPayment($payment, $this->manager, '')))->not->toBeNull();
    Charges::annulPayment($refund, $this->manager, 'Motivo inventado');
    Charges::annulPayment($payment, $this->manager, 'Motivo inventado');
    expect(($this->sums)($transfer))->toBe([350900, 0, 0, 0, 0, 0])->and(Payment::query()->count())->toBe(2);
});

it('prepares one draft for who takes part as that payer, and another only once that one is deleted', function () {
    $transfer = ($this->file)();
    $charge = ($this->reach)($transfer);
    expect(($this->refusal)(fn () => Charges::prepare($charge, $this->manager)))->toBe('albaran_permiso')->and(($this->refusal)(fn () => Charges::prepare($charge, $this->admin)))->toBe('sin_participante');
    $party = ($this->takesPart)($transfer);
    $transfer->people()->update(['party_id' => ($this->party)('Persona de otra empresa', $this->other)->id]);
    expect(($this->refusal)(fn () => Charges::prepare($charge, $this->admin)))->toBe('sin_participante');
    $transfer->people()->update(['party_id' => $party->id]);
    ($this->takesPart)($transfer, 'vendedor', 'Otra Ficticia');
    expect(($this->refusal)(fn () => Charges::prepare($charge, $this->admin)))->toBe('varios_participantes');
    $transfer->people()->where('party_id', '!=', $party->id)->delete();
    $payer = $transfer->quotes()->sole()->payers->sole();
    $payer->update(['party_id' => ($this->party)('Quien paga')->id]);
    expect(($this->refusal)(fn () => Charges::prepare($charge, $this->admin)))->toBe('participante_distinto');
    $payer->update(['party_id' => $party->id]);

    $note = Charges::prepare($charge, $this->admin);
    expect($note->only(['party_id', 'client_name', 'client_email', 'created_by', 'total']))->toBe(['party_id' => $party->id, 'client_name' => 'Vendedora Ficticia', 'client_email' => 'ficticia@example.test', 'created_by' => $this->admin->id, 'total' => '580.00'])
        ->and(($this->refusal)(fn () => Charges::prepare($charge, $this->admin)))->toBe('albaran_ya')->and(Albaran::query()->count())->toBe(1)
        ->and(($this->refusal)(fn () => Charges::annul($charge, $this->manager, 'Motivo inventado')))->toBe('con_borrador');
    $note->delete();
    $again = Charges::prepare($charge, $this->admin);
    expect($again->id)->not->toBe($note->id)->and($charge->fresh()->albaran_id)->toBe($again->id);
    $again->delete();
    Charges::annul($charge, $this->manager, 'Motivo inventado');
    expect(($this->refusal)(fn () => Charges::prepare($charge, $this->admin)))->toBe('ya_anulado');
});

it('does not annul what has already been sent or invoiced, and reads the invoice from the albarán', function () {
    $transfer = ($this->file)();
    ($this->takesPart)($transfer);
    $charge = ($this->reach)($transfer);
    $note = Charges::prepare($charge, $this->admin);
    foreach ([Albaran::PENDING, Albaran::SENT, Albaran::ERROR, Albaran::INVOICED] as $status) {
        $note->update(['status' => $status]);
        expect(($this->refusal)(fn () => Charges::annul($charge, $this->manager, 'Motivo inventado')))->toBe('con_albaran')->and(($this->sums)($transfer)[2])->toBe($status === Albaran::INVOICED ? 70180 : 0);
    }
    $note->update(['invoice_number' => 'INVENTADA-1']);
    ($this->tab)($transfer)->assertSee([$note->number, 'INVENTADA-1'])->assertDontSee(__('traspasos_cobros.albaranes.distinto'))->assertDontSeeHtml('/albaranes/'.$note->id)
        ->callAction(TestAction::make('anular')->table($charge), ['motivo' => 'Motivo inventado'])->assertNotified(__('traspasos_cobros.motivos.con_albaran', ['numero' => $note->number]));
    expect($charge->fresh()->anulado_at)->toBeNull();
    // The fees that change afterwards are made up for in the next one.
    ($this->reprice)($transfer, '25000');
    expect(($this->steps)($transfer))->toBe([['servicio', 'vendedor', 2, 197000, 41370]]);
    $note->lines()->sole()->update(['unit_price' => '1.00']);
    ($this->as)($this->admin);
    ($this->tab)($transfer)->assertSee(__('traspasos_cobros.albaranes.distinto'))->assertSeeHtml('/albaranes/'.$note->id);
    // The same base with another VAT is not the same amount either.
    $note->lines()->sole()->update(['unit_price' => '580.00', 'vat_pct' => 0]);
    ($this->tab)($transfer)->assertSee(__('traspasos_cobros.albaranes.distinto'));
});

it('is seen and written only with its permission, in its company', function () {
    $transfer = ($this->file)();
    $charge = ($this->reach)($transfer);
    $payment = ($this->collect)($transfer, '100');
    ['marca' => $mark, 'pasos' => [['marca' => $step]]] = ($this->summary)($transfer);
    foreach ([$this->sales, ($this->member)(IntelligenceAccess::ANALYST), ($this->member)('admin', $this->other)] as $user) {
        foreach ([fn () => Charges::summary($transfer, $user), fn () => Charges::reach($transfer, $user, $step, '2027-03-10'), fn () => Charges::annul($charge, $user, 'Motivo'), fn () => Charges::prepare($charge, $user),
            fn () => Charges::collect($transfer, $user, ($this->account)($transfer), '1', '2027-03-10', null, $mark), fn () => Charges::refund($transfer, $user, ($this->account)($transfer), '1', '2027-03-10', null, $mark),
            fn () => Charges::annulPayment($payment, $user, 'Motivo')] as $do) {
            expect(($this->refusal)($do))->toBe('sin_permiso');
        }
    }
    expect(Charge::query()->whereNull('anulado_at')->count())->toBe(1)->and(Payment::query()->whereNull('anulado_at')->count())->toBe(1);

    ($this->as)($this->sales);
    expect(TransferAccess::allows($this->sales, $this->team->id, TransferAccess::CALCULATE))->toBeTrue()->and(ChargesRelationManager::canViewForRecord($transfer, EditTransfer::class))->toBeFalse();
    ($this->tab)($transfer)->assertForbidden();
    config(['modules.disabled' => ['clarto-traspasos']]);
    expect(($this->refusal)(fn () => ($this->summary)($transfer)))->toBe('sin_permiso');
});

it('does all of it from the tab, with the amounts in sight', function () {
    ($this->as)($this->admin);
    $transfer = ($this->file)($this->review);
    ($this->takesPart)($transfer);
    ['pasos' => [['marca' => $step]]] = ($this->summary)($transfer);
    ($this->tab)($transfer)->assertOk()->assertSee([Figures::euros(350900), Figures::euros(134431), Figures::euros(485331), 'Hito inventado A1', 'Hito inventado C1', __('traspasos_cobros.resumen.total'), __('traspasos_cobros.vacio.titulo')])
        ->assertDontSee(__('traspasos_cobros.avisos.albaran_administracion'))
        ->mountAction('alcanzar', ['paso' => $step])->assertMountedActionModalSee([Figures::euros(70180), Figures::euros(58000)])->callMountedAction()->assertHasNoFormErrors()->assertNotified(__('traspasos_cobros.hecho.alcanzar'));
    // The same button of a screen that was left open, and what is no button of ours.
    foreach ([$step, 'x', ['x']] as $forged) {
        ($this->tab)($transfer)->callAction('alcanzar', ['fecha' => '2027-03-10'], ['paso' => $forged])->assertNotified(__('traspasos_cobros.motivos.ha_cambiado'));
    }
    ($this->tab)($transfer)->callAction('cobrar', ['importe' => '1'], ['cuenta' => 'otra'])->assertNotified(__('traspasos_cobros.motivos.sin_cuenta'));
    $charge = Charge::query()->sole();
    ($this->tab)($transfer)->assertCanSeeTableRecords([$charge])->assertSee(__('traspasos_cobros.albaranes.ninguno'))->callAction(TestAction::make('preparar')->table($charge))->assertNotified(__('traspasos_cobros.hecho.preparar'))
        ->assertActionHidden(TestAction::make('preparar')->table($charge));
    expect($charge->fresh()->albaran->status)->toBe(Albaran::DRAFT);

    $tab = ($this->tab)($transfer)->mountAction('cobrar', ['cuenta' => ($this->account)($transfer)])->assertSchemaStateSet(['importe' => '701,80', 'fecha' => '2027-03-10'])
        ->fillForm(['importe' => 'mil'])->callMountedAction()->assertHasFormErrors(['importe'])->fillForm(['importe' => '1.701,80', 'nota' => 'Nota inventada'])->callMountedAction()->assertHasNoFormErrors()->assertNotified(__('traspasos_cobros.hecho.cobrar'));
    $payment = Payment::query()->sole();
    expect($payment->only(['concepto', 'rol', 'cents', 'nota']))->toBe(['concepto' => 'servicio', 'rol' => 'vendedor', 'cents' => 170180, 'nota' => 'Nota inventada']);
    $tab->assertSee(['Nota inventada', Figures::euros(170180)])->callAction('devolver', ['importe' => '1.000'], ['cuenta' => ($this->account)($transfer)])->assertHasNoFormErrors();
    $refund = Payment::query()->latest('id')->first();
    expect($refund->cents)->toBe(-100000);
    $tab->callAction('anularApunte', ['motivo' => 'Motivo inventado'], ['apunte' => $refund->id])->assertHasNoFormErrors()->assertNotified(__('traspasos_cobros.hecho.anularApunte'))->assertSee('Motivo inventado');
    expect($refund->fresh()->anulado_at)->not->toBeNull()->and(($this->sums)($transfer))->toBe([350900, 70180, 0, 170180, 0, 0]);

    $charge->fresh()->albaran->delete();
    ($this->tab)($transfer)->assertSee(__('traspasos_cobros.albaranes.borrado'))->callAction(TestAction::make('anular')->table($charge), ['motivo' => 'Otro motivo inventado'])->assertHasNoFormErrors()->assertSee('Otro motivo inventado');
    ($this->as)($this->manager);
    ($this->tab)($transfer)->assertSee(__('traspasos_cobros.avisos.albaran_administracion'));
    $this->get("/admin/{$this->team->id}/traspasos/operaciones/{$transfer->id}")->assertOk()->assertSee(__('traspasos_ficha.pestanas.charges'));
    ($this->as)($this->sales);
    $this->get("/admin/{$this->team->id}/traspasos/operaciones/{$transfer->id}")->assertOk()->assertDontSee(__('traspasos_ficha.pestanas.charges'));
});

it('says it when two press at the same time, and tells amounts in the history only to who may see them', function () {
    $transfer = ($this->file)();
    ($this->collect)($transfer, '701.80');
    $busy = true;
    Payment::creating(fn () => $busy ? throw new PDOException('SQLSTATE[HY000]: General error: 5 database is locked') : null);
    ($this->tab)($transfer)->callAction('cobrar', ['importe' => '1'], ['cuenta' => ($this->account)($transfer)])->assertNotified(__('traspasos_motivos.ocupado'));
    expect(Payment::query()->count())->toBe(1);

    $history = fn (): Testable => Livewire::test(EditTransfer::class, ['record' => $transfer->getRouteKey()])->mountAction('historial')->assertMountedActionModalSee(__('traspasos_cobros.historial.cobro_cobrado'));
    $history()->assertMountedActionModalSee(Figures::euros(70180));
    ($this->as)($this->sales);
    $history()->assertMountedActionModalDontSee(Figures::euros(70180));
});

it('says the same in Spanish, English and Turkish, and has words for all it writes in the history', function () {
    $texts = fn (string $locale): array => Arr::dot(require lang_path($locale.'/traspasos_cobros.php'));
    expect(array_keys($texts('en')))->toBe(array_keys($texts('es')))->and(array_keys($texts('tr')))->toBe(array_keys($texts('es')));
    foreach ($texts('es') as $key => $text) {
        preg_match_all('/:[a-z]+/', $text, $names);
        foreach (['en', 'tr'] as $locale) {
            preg_match_all('/:[a-z]+/', $texts($locale)[$key], $same);
            expect(array_diff($names[0], $same[0]))->toBe([], $locale.' '.$key);
        }
    }
    preg_match_all("/'(cobro_[a-z_]+)'/", (string) file_get_contents(app_path('Transfers/Charges.php')), $written);
    $events = array_diff(array_unique($written[1]), ['cobro_mayor']);
    expect($events)->toHaveCount(6);
    foreach ($events as $event) {
        expect(__('traspasos_cobros.historial'))->toHaveKeys([$event, $event.'_revision']);
    }
});
