<?php

declare(strict_types=1);

use App\Models\User;
use App\Transfers\Models\Payer;
use App\Transfers\Models\Quote;
use App\Transfers\Models\Tariff;
use App\Transfers\TransferException;
use Illuminate\Support\Carbon;
use Liberu\Foundation\Organizations\Models\Team;
use Tests\Support\TransferTariff;

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2027-03-10 11:00', 'Europe/Madrid')->utc());
    $this->user = User::factory()->create();
    $this->team = Team::factory()->create(['user_id' => $this->user->id]);
    $this->other = Team::factory()->create(['user_id' => User::factory()->create()->id]);
    $this->draft = fn (?Team $team = null): Tariff => Tariff::query()->create(['team_id' => ($team ?? $this->team)->id, 'valores' => TransferTariff::values(), 'creado_por' => $this->user->id]);
    $this->approved = function (string $from): Tariff {
        $tariff = ($this->draft)();
        $tariff->approve($this->user, Carbon::parse($from));

        return $tariff;
    };
    /** An issued quote with one payer; invented figures. */
    $this->issued = function (): Quote {
        $quote = Quote::query()->create(['team_id' => $this->team->id, 'user_id' => $this->user->id, 'tariff_id' => ($this->approved)('2027-01-01')->id,
            'entrada' => ['modalidad' => 'A', 'precio' => '1700'], 'resultado' => ['total' => 20570], 'negocio' => ['nombre' => 'Bar Ficticio'], 'total_cents' => 20570]);
        $quote->payers()->create(['clave' => 'vendedor', 'rol' => 'vendedor', 'porcentaje' => '100', 'servicio_cents' => 17000, 'base_cents' => 17000, 'iva_cents' => 3570, 'total_cents' => 20570]);
        $quote->update(['estado' => 'emitido', 'emitido_at' => now(), 'valido_hasta' => '2027-04-09']);

        return $quote;
    };
});

afterEach(fn () => Carbon::setTestNow());

it('uses the approved version in force that day in that company', function () {
    expect(Tariff::current($this->team->id))->toBeNull();
    ($this->draft)();
    ($this->draft)($this->other)->approve($this->user, now());
    expect(Tariff::current($this->team->id))->toBeNull();   // a draft and another company's do not count

    $first = ($this->approved)('2027-01-01');
    $next = ($this->approved)('2027-03-15');
    expect(Tariff::current($this->team->id)?->id)->toBe($first->id);

    Carbon::setTestNow(Carbon::parse('2027-03-15 00:30', 'Europe/Madrid')->utc());   // still the 14th in UTC
    expect(Tariff::current($this->team->id)?->id)->toBe($next->id);

    $sameDay = ($this->approved)('2027-03-15');
    expect(Tariff::current($this->team->id)?->id)->toBe($sameDay->id);
    $sameDay->update(['estado' => 'retirada']);
    expect(Tariff::current($this->team->id)?->id)->toBe($next->id);
});

it('makes a change a new version, and keeps the previous one with who approved it and when', function () {
    $first = ($this->approved)('2027-01-01');
    $editor = User::factory()->create();
    $second = $first->newVersion($editor);

    expect($second->only(['version', 'estado', 'anterior_id', 'creado_por', 'vigente_desde', 'aprobado_por', 'aprobado_at']))
        ->toBe(['version' => 2, 'estado' => 'borrador', 'anterior_id' => $first->id, 'creado_por' => $editor->id, 'vigente_desde' => null, 'aprobado_por' => null, 'aprobado_at' => null])
        ->and($second->valores)->toEqual($first->valores);

    $second->update(['valores' => [...$second->valores, 'vigencia_dias' => 45]]);
    $second->approve($editor, now());

    $kept = $first->fresh();
    expect($kept->valores)->toEqual(TransferTariff::values())
        ->and($kept->estado)->toBe('aprobada')
        ->and($kept->aprobado_por)->toBe($this->user->id)
        ->and($kept->aprobado_at->equalTo(now()))->toBeTrue()
        ->and($kept->vigente_desde->toDateString())->toBe('2027-01-01')
        ->and($second->fresh()->valores['vigencia_dias'])->toBe(45)
        ->and(($this->draft)($this->other)->version)->toBe(1);
});

it('never changes, deletes or approves again an approved version: it can only be withdrawn', function () {
    $tariff = ($this->approved)('2027-01-01');
    foreach ([['valores' => []], ['vigente_desde' => '2026-01-01'], ['estado' => 'borrador'], ['estado' => 'retirada', 'valores' => []]] as $change) {
        expect(fn () => $tariff->fresh()->update($change))->toThrow(TransferException::class);
    }
    expect(fn () => $tariff->fresh()->delete())->toThrow(TransferException::class)
        ->and(fn () => $tariff->fresh()->approve($this->user, now()))->toThrow(TransferException::class)
        ->and($tariff->fresh()->valores)->toEqual(TransferTariff::values());

    $tariff->fresh()->update(['estado' => 'retirada']);
    expect($tariff->fresh()->estado)->toBe('retirada')
        ->and(fn () => $tariff->fresh()->update(['estado' => 'aprobada']))->toThrow(TransferException::class)
        ->and(fn () => $tariff->fresh()->delete())->toThrow(TransferException::class)
        ->and(($this->draft)()->delete())->toBeTrue();
});

it('does not approve values that do not hold together', function () {
    $tariff = ($this->draft)();
    $values = $tariff->valores;
    $values['A']['tramos'] = [];
    $tariff->update(['valores' => $values]);

    expect(fn () => $tariff->approve($this->user, now()))->toThrow(TransferException::class)
        ->and($tariff->fresh()->estado)->toBe('borrador')->and(Tariff::current($this->team->id))->toBeNull();
});

it('freezes the price of an issued quote and what each one pays, whatever happens to the fee schedule', function () {
    $quote = ($this->issued)();
    ($this->approved)('2027-02-01');
    foreach ([['entrada' => []], ['resultado' => ['total' => 1]], ['tariff_id' => null], ['total_cents' => 1], ['negocio' => []], ['estado' => 'simulacion'], ['estado' => 'aceptado', 'total_cents' => 1]] as $change) {
        expect(fn () => $quote->fresh()->update($change))->toThrow(TransferException::class);
    }
    $payer = fn (): Payer => $quote->fresh()->payers->sole();
    foreach (['servicio_cents', 'revision_cents', 'base_cents', 'iva_cents', 'total_cents'] as $amount) {
        expect(fn () => $payer()->update([$amount => 1]))->toThrow(TransferException::class);
    }
    expect(fn () => $payer()->delete())->toThrow(TransferException::class)
        ->and(fn () => $quote->fresh()->delete())->toThrow(TransferException::class);

    // Accepting it and completing the person's details are not changes of price.
    $payer()->update(['cliente' => ['nombre' => 'Persona Ficticia'], 'aceptado_at' => now(), 'aceptado_por' => $this->user->id]);
    $quote->fresh()->update(['estado' => 'aceptado', 'aceptado_at' => now()]);
    expect($quote->fresh()->only(['estado', 'total_cents', 'resultado', 'tariff_id']))->toBe(['estado' => 'aceptado', 'total_cents' => 20570, 'resultado' => ['total' => 20570], 'tariff_id' => $quote->tariff_id])
        ->and($payer()->total_cents)->toBe(20570);
});

it('numbers the quotes of each company and year, expires them after their last day and keeps their history', function () {
    $new = fn (Team $team): Quote => Quote::query()->create(['team_id' => $team->id, 'user_id' => $this->user->id, 'entrada' => []]);
    $first = $new($this->team);
    expect([$first->referencia, $new($this->team)->referencia, $new($this->other)->referencia])->toBe(['TR-2027-00001', 'TR-2027-00002', 'TR-2027-00001']);
    $first->delete();
    expect($new($this->team)->referencia)->toBe('TR-2027-00003');   // a number is never used twice

    $quote = ($this->issued)();
    expect($quote->editable())->toBeFalse()->and($quote->expired())->toBeFalse();
    Carbon::setTestNow(Carbon::parse('2027-04-09 23:59', 'Europe/Madrid')->utc());
    expect($quote->expired())->toBeFalse();
    Carbon::setTestNow(Carbon::parse('2027-04-10 00:01', 'Europe/Madrid')->utc());
    expect($quote->expired())->toBeTrue();

    $quote->log('emitido', $this->user, ['total' => 20570]);
    $quote->log('caducado', null);
    $quote->save();
    expect(array_column($quote->fresh()->historial, 'que'))->toBe(['emitido', 'caducado'])
        ->and($quote->fresh()->historial[0])->toMatchArray(['user_id' => $this->user->id, 'nombre' => $this->user->name, 'datos' => ['total' => 20570]]);
});
