<?php

declare(strict_types=1);

use App\Intelligence\IntelligenceAccess;
use App\Models\User;
use App\Transfers\Models\Payer;
use App\Transfers\Models\Quote;
use App\Transfers\Models\Tariff;
use App\Transfers\Quotes;
use App\Transfers\TransferAccess;
use App\Transfers\TransferException;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\RealEstate\Parties\Models\Party;
use Tests\Support\SharedQuote;
use Tests\Support\TransferTariff;

/* Invented figures and people. The usual quote: A at 10,000 → 1,100.00 + 21 % = 1,331.00, all of it for the seller. */

beforeEach(function () {
    app()->setLocale('es');
    Carbon::setTestNow(Carbon::parse('2027-03-10 11:00', 'Europe/Madrid')->utc());
    $this->team = Team::factory()->create(['user_id' => User::factory()->create()->id]);
    $this->other = Team::factory()->create(['user_id' => User::factory()->create()->id]);
    $this->person = function (string $role, ?Team $team = null): User {
        $team ??= $this->team;
        $user = User::factory()->create(['current_team_id' => $team->id, 'locale' => 'es']);
        $team->users()->syncWithoutDetaching([$user->id => ['role' => 'editor']]);
        $roleId = DB::table('roles')->where('team_id', $team->id)->where('name', $role)->value('id')
            ?? DB::table('roles')->insertGetId(['team_id' => $team->id, 'name' => $role, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('model_has_roles')->insert(['role_id' => $roleId, 'model_type' => $user->getMorphClass(), 'model_id' => $user->id, 'team_id' => $team->id]);

        return $user->fresh();
    };
    $this->sales = ($this->person)('staff');
    $this->manager = ($this->person)(IntelligenceAccess::MANAGER);
    $this->admin = ($this->person)('admin');
    $this->tariff = Tariff::query()->create(['team_id' => $this->team->id, 'valores' => TransferTariff::values()]);
    $this->tariff->approve($this->admin, Carbon::parse('2027-01-01'));

    /** From today, A costs 13 % where it cost 11 %: 1,300.00 + VAT = 1,573.00. */
    $this->raise = function (): Tariff {
        $next = $this->tariff->newVersion($this->admin);
        $values = $next->valores;
        $values['A']['tramos'][2]['porcentaje'] = '13';
        $next->update(['valores' => $values]);
        $next->approve($this->admin, Carbon::parse('2027-03-10'));

        return $next;
    };
    $this->entry = fn (array $more = []): array => ['modalidad' => 'A', 'precio' => '10000', 'reparto' => ['tipo' => 'vendedor'], ...$more];
    /** With all it needs to be issued. */
    $this->full = fn (array $more = []): array => [
        'titulo' => 'Escenario', 'entrada' => ($this->entry)($more), 'negocio' => ['nombre' => 'Bar Ficticio'],
        'clientes' => ['vendedor' => ['nombre' => 'Vendedora Ficticia'], 'comprador' => ['nombre' => 'Comprador Ficticio']],
    ];
    $this->saved = fn (array $more = [], ?User $by = null): Quote => Quotes::save($this->team->id, $by ?? $this->sales, ($this->full)($more));
    /** Issued when the fees could still be shared, by halves unless it is said. */
    $this->issued = function (array $more = []): Quote {
        $quote = Quotes::issue(($this->saved)([...$more, 'reparto' => ['tipo' => 'vendedor']]), $this->sales);
        $split = $more['reparto'] ?? ['tipo' => 'mitades'];

        return $split['tipo'] === 'vendedor' ? $quote : SharedQuote::make($quote, $split);
    };
    $this->accepted = function (array $more = []): Quote {
        $quote = ($this->issued)($more);
        foreach ($quote->payers->where('total_cents', '>', 0) as $payer) {
            $quote = Quotes::accept($payer, $this->sales);
        }

        return $quote;
    };
    $this->refusal = fn (Closure $do): ?string => TransferTariff::refusal($do);
    $this->payer = fn (Quote $quote, string $key): Payer => $quote->fresh()->payers->firstWhere('clave', $key);
    $this->discount = ['ajustes' => [['sobre' => 'servicio', 'signo' => 'descuento', 'tipo' => 'porcentaje', 'valor' => '10', 'concepto' => 'Motivo inventado']]];
    $this->review = ['revision' => ['nivel' => 'focalizada', 'contrata' => 'comprador']];
});

afterEach(fn () => Carbon::setTestNow());

it('saves a simulation without any client', function () {
    $quote = Quotes::save($this->team->id, $this->sales, ['entrada' => ($this->entry)()]);

    expect($quote->only(['estado', 'user_id', 'tariff_id', 'total_cents', 'titulo', 'negocio']))
        ->toBe(['estado' => 'simulacion', 'user_id' => $this->sales->id, 'tariff_id' => $this->tariff->id, 'total_cents' => 133100, 'titulo' => null, 'negocio' => null])
        ->and($quote->referencia)->toBe('TR-2027-00001')
        ->and($quote->payers->map->only(['clave', 'rol', 'servicio_cents', 'base_cents', 'iva_cents', 'total_cents', 'cliente'])->all())->toBe([
            ['clave' => 'vendedor', 'rol' => 'vendedor', 'servicio_cents' => 110000, 'base_cents' => 110000, 'iva_cents' => 23100, 'total_cents' => 133100, 'cliente' => null],
        ])
        ->and(array_column($quote->historial, 'que'))->toBe(['creado']);
});

it('calculates on the server and ignores any amount the browser sends', function () {
    $quote = Quotes::save($this->team->id, $this->sales, [
        ...($this->full)(['total' => 1, 'base' => 1, 'servicio' => ['base' => 1]]),
        'total_cents' => 1, 'resultado' => ['total' => 1], 'estado' => 'aceptado', 'user_id' => $this->admin->id, 'tariff_id' => null,
        'clientes' => ['vendedor' => ['nombre' => 'Vendedora Ficticia', 'total_cents' => 1], 'intruso' => ['nombre' => 'Nadie']],
    ]);

    expect([$quote->total_cents, $quote->estado, $quote->user_id, $quote->resultado['total']])->toBe([133100, 'simulacion', $this->sales->id, 133100])
        ->and($quote->entrada)->not->toHaveKeys(['total'])
        ->and($quote->payers->pluck('total_cents', 'clave')->all())->toBe(['vendedor' => 133100])
        ->and($quote->payers->first()->cliente)->not->toHaveKey('total_cents');
});

it('previews what would be saved, writes nothing and asks who is there', function () {
    expect(($this->refusal)(fn () => Quotes::preview($this->team->id, ($this->entry)())))->toBe('sin_permiso');

    $this->actingAs($this->sales);
    $preview = Quotes::preview($this->team->id, ($this->entry)());
    expect(Quote::query()->count())->toBe(0)
        ->and($preview)->toEqual(($this->saved)()->resultado)
        ->and(($this->refusal)(fn () => Quotes::preview($this->other->id, ($this->entry)())))->toBe('sin_permiso');
});

it('changes a simulation, its payers with it, and keeps what it is not told about', function () {
    $quote = Quotes::revise(($this->issued)(), $this->sales, 'Motivo inventado');
    $party = Party::query()->create(['team_id' => $this->team->id, 'created_by' => $this->sales->id, 'type' => 'vendor', 'name' => 'Contacto Ficticio']);
    $quote = Quotes::save($this->team->id, $this->sales, [
        'entrada' => ($this->entry)(['reparto' => ['tipo' => 'porcentajes', 'pagadores' => [['clave' => 'vendedor', 'rol' => 'vendedor', 'valor' => '60'], ['clave' => 'p2', 'rol' => 'comprador', 'valor' => '40']]]]),
        'clientes' => ['p2' => ['party_id' => (string) $party->id, 'nombre' => 'Contacto Ficticio']],
    ], $quote);

    expect($quote->payers->pluck('base_cents', 'clave')->all())->toBe(['vendedor' => 66000, 'p2' => 44000])
        ->and($quote->payers[0]->cliente['nombre'])->toBe('Vendedora Ficticia')
        ->and($quote->payers[1]->party_id)->toBe($party->id)
        ->and($quote->titulo)->toBe('Escenario')->and($quote->negocio['nombre'])->toBe('Bar Ficticio')
        ->and($quote->payers()->count())->toBe(2)
        ->and(array_column($quote->historial, 'que'))->toBe(['revisado', 'guardado']);
});

it('refuses badly formed data and contacts of another company', function () {
    $foreign = Party::query()->create(['team_id' => $this->other->id, 'created_by' => $this->sales->id, 'type' => 'vendor', 'name' => 'Ajena Ficticia']);
    $save = fn (array $more): ?string => ($this->refusal)(fn () => Quotes::save($this->team->id, $this->sales, [...($this->full)(), ...$more]));

    expect($save(['clientes' => ['vendedor' => ['party_id' => $foreign->id]]]))->toBe('cliente_no_valido')
        ->and($save(['clientes' => ['vendedor' => ['party_id' => '1 or 1=1']]]))->toBe('cliente_no_valido')
        ->and($save(['clientes' => ['vendedor' => 'x']]))->toBe('datos_no_validos')
        ->and($save(['clientes' => ['vendedor' => ['nombre' => ['x']]]]))->toBe('datos_no_validos')
        ->and($save(['negocio' => ['fecha_limite' => 'mañana']]))->toBe('fecha_no_valida')
        ->and($save(['titulo' => str_repeat('a', 161)]))->toBe('texto_largo')
        ->and($save(['entrada' => 'x']))->toBe('datos_no_validos')
        ->and($save(['entrada' => ($this->entry)(['precio' => '-1'])]))->toBe('importe_no_valido')
        ->and(Quote::query()->count())->toBe(0);
});

it('asks for the names only when it is issued, and then freezes it', function () {
    $quote = Quotes::save($this->team->id, $this->sales, ['entrada' => ($this->entry)(['reparto' => ['tipo' => 'mitades']]), 'negocio' => ['nombre' => null], 'clientes' => ['vendedor' => ['nombre' => null], 'comprador' => ['nombre' => null]]],
        Quotes::revise(($this->issued)(), $this->sales, 'Motivo inventado'));
    try {
        Quotes::issue($quote, $this->sales);
        $this->fail('It was issued without names.');
    } catch (TransferException $e) {
        expect($e->reason)->toBe('faltan_datos')->and($e->getMessage())->toContain('nombre del negocio')->toContain('vendedor (pagador 1)')->toContain('comprador (pagador 2)');
    }
    expect($quote->fresh()->estado)->toBe('simulacion');

    $quote = Quotes::issue(Quotes::save($this->team->id, $this->sales, ($this->full)(), $quote), $this->sales)->fresh();
    expect([$quote->estado, $quote->valido_hasta->toDateString(), $quote->emitido_at->equalTo(now())])->toBe(['emitido', '2027-04-09', true])
        ->and(($this->refusal)(fn () => Quotes::save($this->team->id, $this->sales, ($this->full)(), $quote)))->toBe('presupuesto_bloqueado')
        ->and(($this->refusal)(fn () => Quotes::issue($quote, $this->sales)))->toBe('presupuesto_bloqueado');
});

it('does not ask the name of who pays nothing, nor issues what is free', function () {
    $split = fn (string $value): array => ['reparto' => ['tipo' => 'porcentajes', 'pagadores' => [['clave' => 'vendedor', 'rol' => 'vendedor', 'valor' => '100'], ['clave' => 'p2', 'rol' => 'comprador', 'valor' => $value]]]];
    $quote = Quotes::issue(Quotes::save($this->team->id, $this->sales, ($this->full)($split('0')), Quotes::revise(($this->issued)(), $this->sales, 'Motivo inventado')), $this->sales);
    expect($quote->estado)->toBe('emitido')
        ->and(($this->refusal)(fn () => Quotes::accept(($this->payer)($quote, 'p2'), $this->sales)))->toBe('no_paga')
        ->and(Quotes::accept(($this->payer)($quote, 'vendedor'), $this->sales)->estado)->toBe('aceptado');

    $free = ($this->saved)(['ajustes' => [[...$this->discount['ajustes'][0], 'valor' => '100']]], $this->manager);
    expect(($this->refusal)(fn () => Quotes::issue($free, $this->manager)))->toBe('sin_importe');
});

it('keeps the price of issued and accepted quotes when the fees change, and never issues an old price unseen', function () {
    [$issued, $accepted, $simulation] = [($this->issued)(), ($this->accepted)(), ($this->saved)()];
    $next = ($this->raise)();

    foreach ([$issued, $accepted] as $quote) {
        expect($quote->fresh()->only(['total_cents', 'tariff_id']))->toBe(['total_cents' => 133100, 'tariff_id' => $this->tariff->id])->and($quote->fresh()->resultado['total'])->toBe(133100);
    }
    expect(Quotes::accept(($this->payer)($issued, 'vendedor'), $this->sales)->total_cents)->toBe(133100)
        ->and(($this->refusal)(fn () => Quotes::issue($simulation, $this->sales)))->toBe('tarifa_cambiada');

    $simulation = Quotes::save($this->team->id, $this->sales, ($this->full)(), $simulation);
    expect($simulation->only(['total_cents', 'tariff_id']))->toBe(['total_cents' => 157300, 'tariff_id' => $next->id])
        ->and(Quotes::issue($simulation, $this->sales)->estado)->toBe('emitido');
});

it('needs somebody who may give a discount before issuing it, and asks again when the quote changes', function () {
    $quote = ($this->saved)($this->discount);
    expect($quote->resultado['permisos'])->toBe([TransferAccess::DISCOUNT])
        ->and(($this->refusal)(fn () => Quotes::issue($quote, $this->sales)))->toBe('falta_aprobacion')
        ->and(($this->refusal)(fn () => Quotes::resolveApproval($quote, $this->manager, true)))->toBe('aprobacion_no_pendiente');

    Quotes::requestApproval($quote, $this->sales, 'Cliente de siempre');
    expect(($this->refusal)(fn () => Quotes::requestApproval($quote, $this->sales)))->toBe('aprobacion_ya_pedida')
        ->and(($this->refusal)(fn () => Quotes::resolveApproval($quote, $this->sales, true)))->toBe('sin_permiso');

    Quotes::resolveApproval($quote, $this->manager, true, 'De acuerdo');
    expect($quote->fresh()->aprobacion)->toMatchArray(['estado' => 'aprobada', 'pedida_por' => $this->sales->id, 'nota' => 'Cliente de siempre', 'resuelta_por' => $this->manager->id, 'respuesta' => 'De acuerdo']);

    // The same again keeps it; another price does not.
    $quote = Quotes::save($this->team->id, $this->sales, ($this->full)($this->discount), $quote);
    expect($quote->aprobacion['estado'])->toBe('aprobada');
    $quote = Quotes::save($this->team->id, $this->sales, ($this->full)([...$this->discount, 'precio' => '9000']), $quote);
    expect($quote->aprobacion)->toBeNull()
        ->and(array_column($quote->historial, 'que'))->toContain('aprobacion_anulada')
        ->and(($this->refusal)(fn () => Quotes::issue($quote, $this->sales)))->toBe('falta_aprobacion');

    Quotes::requestApproval($quote, $this->sales);
    Quotes::resolveApproval($quote, $this->manager, false);
    expect(($this->refusal)(fn () => Quotes::issue($quote, $this->sales)))->toBe('falta_aprobacion');
    Quotes::requestApproval($quote, $this->sales);
    Quotes::resolveApproval($quote, $this->manager, true);
    expect(Quotes::issue($quote, $this->sales)->estado)->toBe('emitido');
});

it('forgets an approval when the fees have moved under the same data', function () {
    $quote = ($this->saved)($this->discount);
    Quotes::requestApproval($quote, $this->sales);
    Quotes::resolveApproval($quote, $this->manager, true);
    ($this->raise)();

    expect(Quotes::save($this->team->id, $this->sales, ($this->full)($this->discount), $quote)->aprobacion)->toBeNull();
});

it('lets whoever holds the permission issue without asking, and asks nothing when there is nothing to approve', function () {
    expect(Quotes::issue(($this->saved)($this->discount, $this->manager), $this->manager)->estado)->toBe('emitido')
        ->and(($this->refusal)(fn () => Quotes::requestApproval(($this->saved)(), $this->sales)))->toBe('sin_aprobacion_necesaria');
});

it('checks the conflict of interest before offering the transfer and the review together', function () {
    $quote = ($this->saved)($this->review);
    expect(($this->refusal)(fn () => Quotes::issue($quote, $this->sales)))->toBe('falta_conflicto')
        ->and(($this->refusal)(fn () => Quotes::checkConflict($quote, $this->sales, true, ' ')))->toBe('falta_nota');

    Quotes::checkConflict($quote, $this->sales, false, 'Es cliente nuestro');
    expect(($this->refusal)(fn () => Quotes::issue($quote, $this->sales)))->toBe('hay_conflicto');

    Quotes::checkConflict($quote, $this->sales, true, 'Comprobado');
    // Another price is the same people; another buyer is not.
    $quote = Quotes::save($this->team->id, $this->sales, ($this->full)([...$this->review, 'precio' => '9000']), $quote);
    expect($quote->conflicto['sin_conflicto'])->toBeTrue();
    $quote = Quotes::save($this->team->id, $this->sales, [...($this->full)($this->review), 'clientes' => ['comprador' => ['nombre' => 'Otra Ficticia']]], $quote);
    expect($quote->conflicto)->toBeNull();

    Quotes::checkConflict($quote, $this->sales, true, 'Comprobado');
    expect(Quotes::issue($quote, $this->sales)->estado)->toBe('emitido')
        ->and(Quotes::issue(($this->saved)(['modalidad' => null, ...$this->review]), $this->sales)->estado)->toBe('emitido');   // the review alone
});

it('is accepted one by one, and without somebody’s yes nothing gets cheaper', function () {
    $quote = ($this->issued)();
    $half = Quotes::accept(($this->payer)($quote, 'vendedor'), $this->sales, 'Por teléfono')->fresh();
    $seller = ($this->payer)($quote, 'vendedor');

    expect([$half->estado, $half->total_cents, $half->payers->sum('total_cents')])->toBe(['emitido', 133100, 133100])
        ->and([$seller->aceptado_por, $seller->aceptacion_nota, $seller->aceptado_at->equalTo(now())])->toBe([$this->sales->id, 'Por teléfono', true])
        ->and(($this->payer)($quote, 'comprador')->aceptado_at)->toBeNull()
        ->and(($this->refusal)(fn () => Quotes::accept($seller, $this->sales)))->toBe('ya_aceptado');

    $quote = Quotes::accept(($this->payer)($quote, 'comprador'), $this->sales)->fresh();
    expect($quote->estado)->toBe('aceptado')->and($quote->aceptado_at)->not->toBeNull()->and($quote->total_cents)->toBe(133100)
        ->and(($this->refusal)(fn () => Quotes::accept($seller, $this->sales)))->toBe('no_emitido')
        ->and(($this->refusal)(fn () => Quotes::accept(($this->saved)()->payers[0], $this->sales)))->toBe('no_emitido');
});

it('cannot be accepted after its last day, only revised', function () {
    $quote = ($this->issued)();
    Carbon::setTestNow(Carbon::parse('2027-04-10 09:00', 'Europe/Madrid')->utc());

    expect(($this->refusal)(fn () => Quotes::accept(($this->payer)($quote, 'vendedor'), $this->sales)))->toBe('caducado')
        ->and(($this->refusal)(fn () => Quotes::resplit($quote, $this->sales, ['tipo' => 'vendedor'], [], 'Cambio')))->toBe('caducado')
        ->and($quote->fresh()->only(['estado', 'total_cents']))->toBe(['estado' => 'emitido', 'total_cents' => 133100]);

    $new = Quotes::revise($quote, $this->sales, 'Había caducado');
    expect([$new->estado, $new->replaces_id, $new->motivo_cambio])->toBe(['simulacion', $quote->id, 'Había caducado'])
        ->and(Quotes::issue($new, $this->sales)->valido_hasta->toDateString())->toBe('2027-05-10');
});

it('revises an accepted quote with its own fees, and replaces it only when the new one is accepted', function () {
    $old = ($this->accepted)();
    ($this->raise)();
    expect(($this->refusal)(fn () => Quotes::revise($old, $this->sales, ' ')))->toBe('falta_motivo');

    $new = Quotes::revise($old, $this->sales, 'Cambia el precio');
    expect($new->only(['estado', 'total_cents', 'tariff_id', 'replaces_id']))->toBe(['estado' => 'simulacion', 'total_cents' => 133100, 'tariff_id' => $this->tariff->id, 'replaces_id' => $old->id])
        ->and($new->payers->pluck('cliente.nombre')->all())->toBe(['Vendedora Ficticia', 'Comprador Ficticio']);

    // 11 % of 8,000 = 880.00 + VAT, still at the fees of that day.
    $new = Quotes::issue(Quotes::save($this->team->id, $this->sales, ($this->full)(['precio' => '8000', 'reparto' => ['tipo' => 'mitades']]), $new), $this->sales);
    Quotes::accept(($this->payer)($new, 'vendedor'), $this->sales);
    expect($new->total_cents)->toBe(106480)->and($old->fresh()->estado)->toBe('aceptado');
    Quotes::accept(($this->payer)($new, 'comprador'), $this->sales);
    expect([$old->fresh()->estado, $old->fresh()->total_cents, $new->fresh()->estado])->toBe(['sustituido', 133100, 'aceptado'])
        ->and(($this->refusal)(fn () => Quotes::revise($old, $this->sales, 'Otra vez')))->toBe('ya_sustituido');
});

it('withdraws an offer when the one that replaces it is issued, and only one can', function () {
    $old = ($this->issued)();
    ($this->raise)();
    [$first, $second] = [Quotes::revise($old, $this->sales, 'Una'), Quotes::revise($old, $this->sales, 'Otra')];
    expect($first->total_cents)->toBe(157300)->and($old->fresh()->estado)->toBe('emitido');

    Quotes::issue($first, $this->sales);
    expect($old->fresh()->estado)->toBe('sustituido')
        ->and(($this->refusal)(fn () => Quotes::accept(($this->payer)($old, 'vendedor'), $this->sales)))->toBe('ya_sustituido')
        ->and(($this->refusal)(fn () => Quotes::issue($second, $this->sales)))->toBe('ya_sustituido');
});

it('never leaves two accepted quotes for the same operation', function () {
    $old = ($this->accepted)(['reparto' => ['tipo' => 'vendedor']]);
    [$first, $second] = [Quotes::issue(Quotes::revise($old, $this->sales, 'Una'), $this->sales), Quotes::issue(Quotes::revise($old, $this->sales, 'Otra'), $this->sales)];
    Quotes::accept(($this->payer)($first, 'vendedor'), $this->sales);

    expect($old->fresh()->estado)->toBe('sustituido')
        ->and(($this->refusal)(fn () => Quotes::accept(($this->payer)($second, 'vendedor'), $this->sales)))->toBe('ya_sustituido');
});

it('shares an accepted price in another way without moving it, once the buyer turns up', function () {
    // As it was when the fees could be shared: all for the seller, with a place for a buyer nobody knew yet.
    $old = ($this->accepted)(['reparto' => ['tipo' => 'porcentajes', 'pagadores' => [['clave' => 'vendedor', 'rol' => 'vendedor', 'valor' => '100'], ['clave' => 'p2', 'rol' => 'comprador', 'valor' => '0']]]]);
    ($this->raise)();
    $buyer = ['comprador' => ['nombre' => 'Comprador Ficticio']];
    expect(($this->refusal)(fn () => Quotes::resplit($old, $this->sales, ['tipo' => 'mitades'], [], 'Hay comprador')))->toBe('faltan_datos')
        ->and(($this->refusal)(fn () => Quotes::resplit($old, $this->sales, ['tipo' => 'mitades'], $buyer, '')))->toBe('falta_motivo')
        ->and(Quote::query()->count())->toBe(1);

    $new = Quotes::resplit($old, $this->sales, ['tipo' => 'mitades'], $buyer, 'Hay comprador');
    expect($new->only(['estado', 'total_cents', 'tariff_id', 'replaces_id', 'motivo_cambio']))
        ->toBe(['estado' => 'emitido', 'total_cents' => 133100, 'tariff_id' => $this->tariff->id, 'replaces_id' => $old->id, 'motivo_cambio' => 'Hay comprador'])
        ->and($new->entrada['reparto']['tipo'])->toBe('mitades')
        ->and(collect($new->resultado)->except('pagadores')->all())->toEqual(collect($old->fresh()->resultado)->except('pagadores')->all())
        ->and($new->payers->map(fn (Payer $payer): array => [$payer->clave, $payer->cliente['nombre'], $payer->total_cents, $payer->aceptado_at])->all())
        ->toBe([['vendedor', 'Vendedora Ficticia', 66550, null], ['comprador', 'Comprador Ficticio', 66550, null]])
        ->and($old->fresh()->estado)->toBe('aceptado');

    Quotes::accept(($this->payer)($new, 'vendedor'), $this->sales);
    expect($old->fresh()->estado)->toBe('aceptado');   // the seller still owes it all until the buyer accepts their half
    Quotes::accept(($this->payer)($new, 'comprador'), $this->sales);
    expect([$old->fresh()->estado, $new->fresh()->estado])->toBe(['sustituido', 'aceptado']);
});

it('does not let a new split pass the review on to somebody else', function () {
    $quote = ($this->saved)([...$this->review, 'reparto' => ['tipo' => 'vendedor']]);
    Quotes::checkConflict($quote, $this->sales, true, 'Comprobado');
    $quote = SharedQuote::make(Quotes::issue($quote, $this->sales), ['tipo' => 'porcentajes', 'pagadores' => [['clave' => 'vendedor', 'rol' => 'vendedor', 'valor' => '100'], ['clave' => 'comprador', 'rol' => 'comprador', 'valor' => '0']]]);
    $halves = ['tipo' => 'mitades'];

    expect(($this->refusal)(fn () => Quotes::resplit($quote, $this->sales, $halves, ['comprador' => ['nombre' => 'Otra Ficticia']], 'Cambio')))->toBe('revision_cambia')
        ->and(Quotes::resplit($quote, $this->sales, $halves, [], 'Cambio')->payers->pluck('revision_cents', 'clave')->all())->toBe(['vendedor' => 0, 'comprador' => 111100])
        ->and($quote->fresh()->estado)->toBe('sustituido');
});

it('duplicates a scenario at today’s fees and for the seller alone, and leaves without a price what no longer adds up', function () {
    $halves = ($this->issued)();
    $amounts = ($this->issued)(['reparto' => ['tipo' => 'importes', 'pagadores' => [['clave' => 'vendedor', 'rol' => 'vendedor', 'valor' => '700'], ['clave' => 'comprador', 'rol' => 'comprador', 'valor' => '400']]]]);
    ($this->raise)();

    $copy = Quotes::duplicate($halves, $this->manager);
    expect($copy->only(['estado', 'titulo', 'total_cents', 'replaces_id', 'user_id']))
        ->toBe(['estado' => 'simulacion', 'titulo' => 'Copia de Escenario', 'total_cents' => 157300, 'replaces_id' => null, 'user_id' => $this->manager->id])
        ->and($copy->entrada['reparto']['tipo'])->toBe('vendedor')->and($copy->payers->pluck('cliente.nombre', 'clave')->all())->toBe(['vendedor' => 'Vendedora Ficticia'])
        ->and(Quotes::duplicate($amounts, $this->sales)->payers->pluck('total_cents', 'clave')->all())->toBe(['vendedor' => 157300]);

    $broken = Quotes::revise($amounts, $this->sales, 'Motivo inventado');
    expect($broken->only(['resultado', 'total_cents', 'tariff_id']))->toBe(['resultado' => null, 'total_cents' => 0, 'tariff_id' => null])
        ->and($broken->payers->pluck('cliente.nombre')->all())->toBe(['Vendedora Ficticia', 'Comprador Ficticio'])
        ->and(($this->refusal)(fn () => Quotes::issue($broken, $this->sales)))->toBe('sin_calcular')
        ->and(Quotes::save($this->team->id, $this->sales, ($this->full)(), $broken)->total_cents)->toBe(157300);
});

it('charges the seller all of A whatever is sent, and all of B to one side', function () {
    $payers = fn (array $more): array => ($this->saved)($more)->payers->pluck('base_cents', 'clave')->all();
    $shares = ['tipo' => 'porcentajes', 'pagadores' => [['clave' => 'p1', 'rol' => 'vendedor', 'valor' => '40'], ['clave' => 'p2', 'rol' => 'comprador', 'valor' => '60']]];
    foreach ([['tipo' => 'comprador'], ['tipo' => 'mitades'], $shares] as $split) {
        expect($payers(['reparto' => $split]))->toBe(['vendedor' => 110000]);
    }
    // Whoever orders the review still pays it, also when it was said by the key of a payer that is no longer there.
    expect($payers(['reparto' => $shares, 'revision' => ['nivel' => 'focalizada', 'contrata' => 'p2']]))->toBe(['vendedor' => 110000, 'comprador' => 111100])
        ->and($payers(['modalidad' => 'B', 'reparto' => ['tipo' => 'comprador']]))->toBe(['comprador' => 31001])
        ->and($payers(['modalidad' => 'B', 'reparto' => ['tipo' => 'mitades']]))->toBe(['vendedor' => 31001])
        ->and($payers(['modalidad' => 'B', 'reparto' => null]))->toBe(['vendedor' => 31001]);

    // Nor can it be shared afterwards.
    $issued = ($this->accepted)(['reparto' => ['tipo' => 'vendedor']]);
    expect(($this->refusal)(fn () => Quotes::resplit($issued, $this->sales, ['tipo' => 'mitades'], ['comprador' => ['nombre' => 'Comprador Ficticio']], 'Cambio')))->toBe('no_se_reparte');
    // A simulation of B for the buyer goes back to the seller when it becomes one of A.
    $quote = ($this->saved)(['modalidad' => 'B', 'reparto' => ['tipo' => 'comprador']]);
    expect(Quotes::save($this->team->id, $this->sales, ($this->full)(['reparto' => ['tipo' => 'comprador']]), $quote)->payers->pluck('clave')->all())->toBe(['vendedor']);
});

it('keeps the shares of a quote that had them in its versions, to the cent', function () {
    $thirds = ['tipo' => 'porcentajes', 'pagadores' => [
        ['clave' => 'p1', 'rol' => 'vendedor', 'valor' => '33.3333'], ['clave' => 'p2', 'rol' => 'vendedor', 'valor' => '33.3333'], ['clave' => 'p3', 'rol' => 'comprador', 'valor' => '33.3334']]];
    $old = SharedQuote::make(($this->issued)(['reparto' => ['tipo' => 'vendedor'], 'precio' => '10000.01']), $thirds, ['p1' => 'Una Ficticia', 'p2' => 'Dos Ficticio', 'p3' => 'Tres Ficticia']);
    $cents = fn (Quote $quote): array => $quote->payers->map->only(['clave', 'rol', 'servicio_cents', 'base_cents', 'iva_cents', 'total_cents'])->all();

    $new = Quotes::revise($old, $this->sales, 'Motivo inventado');
    expect($cents($new))->toBe($cents($old))->and($new->payers->sum('total_cents'))->toBe($old->total_cents)->and($new->entrada['reparto'])->toEqual($old->entrada['reparto'])
        ->and($new->payers->pluck('cliente.nombre')->all())->toBe(['Una Ficticia', 'Dos Ficticio', 'Tres Ficticia']);
    // Saved without a word about it, and in the version of the version, as well.
    $new = Quotes::issue(Quotes::save($this->team->id, $this->sales, ['entrada' => Arr::except($new->entrada, 'reparto')], $new), $this->sales);
    expect($cents($new))->toBe($cents($old))->and($cents(Quotes::revise($new, $this->sales, 'Otra vez')))->toBe($cents($old));
});

it('does not issue a simulation that was left shared until it is saved again', function () {
    $quote = SharedQuote::make(($this->saved)());
    expect(($this->refusal)(fn () => Quotes::issue($quote, $this->sales)))->toBe('reparto_antiguo')->and($quote->fresh()->estado)->toBe('simulacion');

    $quote = Quotes::save($this->team->id, $this->sales, ['entrada' => $quote->entrada], $quote);
    expect($quote->payers->pluck('total_cents', 'clave')->all())->toBe(['vendedor' => 133100])->and(Quotes::issue($quote, $this->sales)->estado)->toBe('emitido');
});

it('can be turned down, with the reason', function () {
    $quote = ($this->issued)();
    expect(($this->refusal)(fn () => Quotes::reject(($this->saved)(), $this->sales, 'No')))->toBe('no_emitido')
        ->and(($this->refusal)(fn () => Quotes::reject($quote, $this->sales, '')))->toBe('falta_motivo')
        ->and($quote->fresh()->estado)->toBe('emitido');

    Quotes::reject($quote, $this->sales, 'Se lo queda un familiar');
    $quote = $quote->fresh();
    expect($quote->estado)->toBe('rechazado')
        ->and(collect($quote->historial)->last())->toMatchArray(['que' => 'rechazado', 'user_id' => $this->sales->id, 'datos' => ['motivo' => 'Se lo queda un familiar']])
        ->and(($this->refusal)(fn () => Quotes::accept(($this->payer)($quote, 'vendedor'), $this->sales)))->toBe('no_emitido');
});

it('does nothing for whoever may not: a colleague, the analyst or another company', function () {
    $simulation = ($this->saved)();
    $issued = ($this->issued)();
    $everything = fn (User $by, int $teamId): array => array_unique([
        ($this->refusal)(fn () => Quotes::save($teamId, $by, ($this->full)(), $simulation)),
        ($this->refusal)(fn () => Quotes::issue($simulation, $by)),
        ($this->refusal)(fn () => Quotes::requestApproval($simulation, $by)),
        ($this->refusal)(fn () => Quotes::resolveApproval($simulation, $by, true)),
        ($this->refusal)(fn () => Quotes::checkConflict($simulation, $by, true, 'x')),
        ($this->refusal)(fn () => Quotes::duplicate($issued, $by)),
        ($this->refusal)(fn () => Quotes::revise($issued, $by, 'x')),
        ($this->refusal)(fn () => Quotes::resplit($issued, $by, ['tipo' => 'vendedor'], [], 'x')),
        ($this->refusal)(fn () => Quotes::accept(($this->payer)($issued, 'vendedor'), $by)),
        ($this->refusal)(fn () => Quotes::reject($issued, $by, 'x')),
    ]);
    $foreign = ($this->person)('admin', $this->other);

    expect($everything(($this->person)('staff'), $this->team->id))->toBe(['sin_permiso'])
        ->and($everything(($this->person)(IntelligenceAccess::ANALYST), $this->team->id))->toBe(['sin_permiso'])
        ->and($everything($foreign, $this->team->id))->toBe(['sin_permiso'])
        ->and($everything($foreign, $this->other->id))->toBe(['sin_permiso'])
        ->and(($this->refusal)(fn () => Quotes::save($this->team->id, ($this->person)(IntelligenceAccess::ANALYST), ($this->full)())))->toBe('sin_permiso')
        ->and($simulation->fresh()->historial)->toHaveCount(1)->and($issued->fresh()->estado)->toBe('emitido')
        ->and(Quotes::issue($simulation, $this->manager)->user_id)->toBe($this->sales->id);   // a manager may, and it is still theirs
});

it('says when the company has no fees in force', function () {
    expect(($this->refusal)(fn () => Quotes::save($this->other->id, ($this->person)('admin', $this->other), ($this->full)())))->toBe('sin_tarifa');
});

it('does nothing to a quote that has changed since it was read', function () {
    $quote = ($this->saved)($this->discount);
    Quotes::requestApproval($quote, $this->sales);
    $seen = $quote->fresh();
    $seen->read = $seen->changes();

    // Meanwhile whoever sells makes the discount bigger and asks again: the yes was for the other one.
    $quote = Quotes::save($this->team->id, $this->sales, ($this->full)(['ajustes' => [[...$this->discount['ajustes'][0], 'valor' => '50']]]), $quote);
    Quotes::requestApproval($quote, $this->sales);

    expect(($this->refusal)(fn () => Quotes::resolveApproval($seen, $this->manager, true)))->toBe('ha_cambiado')
        ->and(($this->refusal)(fn () => Quotes::save($this->team->id, $this->manager, ($this->full)(), $seen)))->toBe('ha_cambiado')
        ->and($quote->fresh()->aprobacion['estado'])->toBe('pendiente');
});

it('approves a price for those people: a missing name may be filled in, another person may not', function () {
    $quote = Quotes::save($this->team->id, $this->sales, ['entrada' => ($this->entry)($this->discount), 'clientes' => ['vendedor' => ['nombre' => 'Vendedora Ficticia']]]);
    Quotes::requestApproval($quote, $this->sales);
    Quotes::resolveApproval($quote, $this->manager, true);

    $quote = Quotes::save($this->team->id, $this->sales, ($this->full)($this->discount), $quote);
    expect($quote->aprobacion['estado'])->toBe('aprobada');
    $quote = Quotes::save($this->team->id, $this->sales, [...($this->full)($this->discount), 'negocio' => ['nombre' => 'Otro Negocio Ficticio']], $quote);
    expect($quote->aprobacion)->toBeNull();
});

it('never offers two quotes made from the same rejected one', function () {
    $quote = Quotes::reject(($this->issued)(), $this->sales, 'Caro');
    [$one, $two] = [Quotes::revise($quote, $this->sales, 'Primera'), Quotes::revise($quote, $this->sales, 'Segunda')];
    Quotes::issue($one, $this->sales);
    expect(($this->refusal)(fn () => Quotes::issue($two, $this->sales)))->toBe('ya_sustituido');

    // Unless the first one is turned down as well.
    Quotes::reject($one, $this->sales, 'Tampoco');
    expect(Quotes::issue($two, $this->sales)->estado)->toBe('emitido');
});
