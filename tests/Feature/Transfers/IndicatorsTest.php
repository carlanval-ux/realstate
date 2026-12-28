<?php

declare(strict_types=1);

use App\Filament\Transfers\TransferResource\Pages\ListTransfers;
use App\Intelligence\IntelligenceAccess;
use App\Models\User;
use App\Transfers\Charges;
use App\Transfers\Indicators;
use App\Transfers\Models\Quote;
use App\Transfers\Models\Tariff;
use App\Transfers\Models\Transfer;
use App\Transfers\People;
use App\Transfers\Quotes;
use App\Transfers\Transfers;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\RealEstate\Parties\Models\Party;
use Livewire\Livewire;
use Tests\Support\TransferTariff;

require_once __DIR__.'/../Intelligence/StudyHelpers.php';

/** How the transfers go. Invented figures: A at 30,000 is 3,509.00 with VAT and its first milestone, 701.80. */
beforeEach(function () {
    $this->at = fn (string $when) => Carbon::setTestNow(Carbon::parse($when, 'Europe/Madrid')->utc());
    ($this->at)('2027-03-10 11:00');
    $this->team = Team::factory()->create(['user_id' => User::factory()->create()->id]);
    $this->member = fn (string $role, string $name): User => b4Role(User::factory()->create(['current_team_id' => $this->team->id, 'locale' => 'es', 'name' => $name]), $this->team, $role);
    $this->sales = ($this->member)('staff', 'Comercial Uno');
    $this->colleague = ($this->member)('staff', 'Comercial Dos');
    $this->manager = ($this->member)(IntelligenceAccess::MANAGER, 'Responsable');
    Tariff::query()->create(['team_id' => $this->team->id, 'valores' => TransferTariff::values()])->approve(($this->member)('admin', 'Administración'), Carbon::parse('2026-01-01'));
    $this->file = fn (User $who, string $state = 'negociacion'): Transfer => Transfers::save($this->team->id, $who, ['nombre' => 'Bar Ficticio', 'estado' => $state]);
    $this->issue = fn (Transfer $transfer, User $who): Quote => Quotes::issue(Quotes::save($this->team->id, $who, [
        'transfer_id' => $transfer->id, 'entrada' => ['modalidad' => 'A', 'precio' => '30000', 'reparto' => ['tipo' => 'vendedor']],
        'negocio' => ['nombre' => 'Bar Ficticio'], 'clientes' => ['vendedor' => ['nombre' => 'Vendedora Ficticia'], 'comprador' => ['nombre' => 'Comprador Ficticio']],
    ]), $who);
    $this->accept = fn (Quote $quote): Quote => Quotes::accept($quote->payers->firstWhere('total_cents', '>', 0), $this->manager);
    $this->of = fn (User $who, string $period = 'todo'): array => Indicators::of($this->team->id, $who, $period);
    $this->as = function (User $user): void {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->team);
    };
    app()->setLocale('es');
});

it('counts the versions of a quote as one, in the period of the first, and its acceptance', function () {
    ($this->at)('2026-12-31 23:30');
    ($this->issue)(($this->file)($this->sales), $this->sales);                                  // last year, in Madrid
    ($this->at)('2027-02-10 11:00');
    $accepted = ($this->accept)(($this->issue)(($this->file)($this->sales), $this->sales));
    Quotes::issue(Quotes::revise($accepted, $this->manager, 'Motivo inventado'), $this->manager);   // another version of it, still to be answered
    ($this->at)('2027-03-10 11:00');
    Quotes::reject(($this->issue)(($this->file)($this->colleague), $this->colleague), $this->manager, 'Motivo inventado');
    ($this->issue)(($this->file)($this->colleague), $this->colleague);

    $results = fn (User $who, string $period): array => array_slice(($this->of)($who, $period)['periodo'], 0, 5);
    expect($results($this->manager, 'todo'))->toBe(['generados' => 4, 'aceptados' => 1, 'sin_respuesta' => 2, 'rechazados' => 1, 'aceptacion' => 25])
        ->and($results($this->manager, 'anio'))->toBe(['generados' => 3, 'aceptados' => 1, 'sin_respuesta' => 1, 'rechazados' => 1, 'aceptacion' => 33])
        ->and($results($this->manager, 'trimestre')['generados'])->toBe(3)->and($results($this->manager, 'mes')['generados'])->toBe(2)
        ->and($results($this->sales, 'mes'))->toBe(['generados' => 0, 'aceptados' => 0, 'sin_respuesta' => 0, 'rechazados' => 0, 'aceptacion' => null]);
});

it('says how long they took to close, from when they were last closed', function () {
    ($this->at)('2027-01-01 09:00');
    [$one, $two, $open] = [($this->file)($this->sales), ($this->file)($this->colleague), ($this->file)($this->sales, 'disponible')];
    ($this->at)('2027-01-11 09:00');
    Transfers::save($this->team->id, $this->sales, ['estado' => 'cerrado'], $one);
    ($this->at)('2027-01-21 09:00');
    Transfers::save($this->team->id, $this->colleague, ['estado' => 'cerrado'], $two);
    ($this->at)('2027-03-10 11:00');
    $now = ($this->of)($this->manager, 'anio');
    expect($now['periodo']['cerrados'])->toBe(2)->and($now['periodo']['dias'])->toBe(15)->and($now['estados'])->toBe(['preparacion' => 0, 'disponible' => 1, 'negociacion' => 0, 'cerrado' => 2, 'descartado' => 0])
        ->and(array_map(fn (array $one): array => [$one['nombre'], $one['en_curso'], $one['cerrados'], $one['dias'], $one['aceptacion']], $now['personas']))
        ->toBe([['Comercial Uno', 1, 1, 10, null], ['Comercial Dos', 0, 1, 20, null]])
        ->and(($this->of)($this->manager, 'mes')['periodo'])->toMatchArray(['cerrados' => 0, 'dias' => null]);
    // Opened again, it is no longer closed.
    Transfers::save($this->team->id, $this->sales, ['estado' => 'negociacion'], $one);
    expect(($this->of)($this->manager)['periodo']['cerrados'])->toBe(1);
});

it('adds up the accounts as they are, and shows each person only what they may see', function () {
    [$one, $two] = [($this->file)($this->sales), ($this->file)($this->colleague)];
    ($this->accept)(($this->issue)($one, $this->sales));
    ($this->accept)(($this->issue)($two, $this->colleague));
    ($this->issue)(($this->file)($this->colleague), $this->colleague);   // not accepted: nothing agreed
    Charges::reach($one, $this->manager, Charges::summary($one, $this->manager)['pasos'][0]['marca'], '2027-03-10');
    $books = Charges::summary($one, $this->manager);
    Charges::collect($one, $this->manager, array_key_first($books['lineas']), '100', '2027-03-10', null, $books['marca']);
    expect(($this->of)($this->manager)['dinero'])->toBe(['acordado' => 701800, 'marcado' => 70180, 'facturado' => 0, 'cobrado' => 10000, 'pendiente' => 60180, 'devolver' => 0]);

    $mine = ($this->of)($this->sales);
    expect($mine['dinero'])->toBeNull()->and($mine['personas'])->toBeNull()->and($mine['estados']['negociacion'])->toBe(1)->and($mine['periodo']['generados'])->toBe(1);

    $other = Team::factory()->create(['user_id' => User::factory()->create()->id]);
    $foreigner = b4Role(User::factory()->create(['current_team_id' => $other->id]), $other, 'admin');
    expect(TransferTariff::refusal(fn () => ($this->of)(($this->member)(IntelligenceAccess::ANALYST, 'Analista'))))->toBe('sin_permiso')->and(TransferTariff::refusal(fn () => ($this->of)($foreigner)))->toBe('sin_permiso')
        ->and(Indicators::of($other->id, $foreigner, 'todo'))->toMatchArray(['personas' => [], 'dinero' => array_fill_keys(Charges::SUMS, 0)]);
});

it('is opened from the list, with the period to choose, and says when there is nothing', function () {
    ($this->as)($this->sales);
    Livewire::test(ListTransfers::class)->mountAction('indicadores')->assertMountedActionModalSee(__('traspasos_indicadores.sin_datos'))
        ->assertMountedActionModalDontSee([__('traspasos_indicadores.dinero'), __('traspasos_indicadores.personas'), '0 %']);
    ($this->at)('2027-02-10 11:00');
    ($this->accept)(($this->issue)(($this->file)($this->sales), $this->sales));
    ($this->at)('2027-03-10 11:00');
    ($this->as)($this->manager);
    Livewire::test(ListTransfers::class)->mountAction('indicadores')->assertMountedActionModalSee(['100 %', '3.509,00', 'Comercial Uno'])
        ->fillForm(['periodo' => 'mes'])->assertMountedActionModalSee([__('traspasos_indicadores.sin_datos'), '3.509,00'])->assertMountedActionModalDontSee('100 %');
});

it('has at hand those available and those with buyers', function () {
    ($this->as)($this->sales);
    [$available, $wanted, $closed] = [($this->file)($this->sales, 'disponible'), ($this->file)($this->sales), ($this->file)($this->sales, 'cerrado')];
    $party = Party::query()->create(['team_id' => $this->team->id, 'created_by' => $this->manager->id, 'name' => 'Ana Ficticia', 'type' => 'buyer']);
    foreach ([[$available, 'vendedor'], [$wanted, 'interesado'], [$closed, 'comprador']] as [$transfer, $role]) {
        People::save($transfer, $this->sales, ['party_id' => $party->id, 'rol' => $role]);
    }
    Livewire::test(ListTransfers::class)->assertCanSeeTableRecords([$available, $wanted, $closed])
        ->set('activeTab', 'disponibles')->assertCanSeeTableRecords([$available])->assertCanNotSeeTableRecords([$wanted, $closed])
        ->set('activeTab', 'interesados')->assertCanSeeTableRecords([$wanted])->assertCanNotSeeTableRecords([$available, $closed]);
});
