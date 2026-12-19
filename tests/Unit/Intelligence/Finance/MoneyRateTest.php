<?php

use App\Intelligence\Analytics\Finance\InvalidFinanceInput;
use App\Intelligence\Analytics\Finance\Money;
use App\Intelligence\Analytics\Finance\Provenance;
use App\Intelligence\Analytics\Finance\Rate;
use App\Intelligence\Analytics\Finance\Traced;

it('keeps amounts as whole cents, so 0,10 € added ten times is exactly 1 €', function () {
    $total = Money::zero();

    for ($i = 0; $i < 10; $i++) {
        $total = $total->plus(Money::euros('0.10'));
    }

    expect($total->cents)->toBe(100)
        ->and(Money::euros('0.1')->plus(Money::euros('0.2'))->toString())->toBe('0.30')
        ->and(Money::euros('150000')->toString())->toBe('150000.00')
        ->and(Money::euros(1234)->cents)->toBe(123400);
});

it('rounds products half up to the cent, away from zero', function () {
    expect(Money::fromCents(1)->times('0.5')->cents)->toBe(1)          // 0,005 € → 0,01 €
        ->and(Money::fromCents(1)->times('0.49')->cents)->toBe(0)
        ->and(Money::fromCents(-1)->times('0.5')->cents)->toBe(-1)
        ->and(Money::euros('1.15')->times(Rate::percent('50'))->toString())->toBe('0.58')   // 0,575 → 0,58
        ->and(Money::euros('150000')->times(Rate::percent('9'))->toString())->toBe('13500.00')
        ->and(Money::euros('1000')->dividedBy(3)->toString())->toBe('333.33')
        ->and(Money::euros('0.05')->dividedBy(2)->toString())->toBe('0.03');
});

it('rejects amounts with more than two decimals or that are not numbers', function () {
    expect(fn () => Money::euros('10.005'))->toThrow(InvalidFinanceInput::class, 'más de dos decimales')
        ->and(fn () => Money::euros('diez'))->toThrow(InvalidFinanceInput::class)
        ->and(fn () => Money::euros('1')->dividedBy(0))->toThrow(InvalidFinanceInput::class);

    expect(Money::euros('10.500')->toString())->toBe('10.50');
});

it('stores rates as exact decimals and formats them for people', function () {
    expect(Rate::percent('9')->toString())->toBe('0.09')
        ->and(Rate::percent('1.4')->toString())->toBe('0.014')
        ->and(Rate::fraction('0.10')->equals(Rate::percent('10')))->toBeTrue()
        ->and(Rate::percent('1.4')->toPercentLabel())->toBe('1,4 %')
        ->and(Rate::ratio(Money::euros('7400'), Money::euros('110300'))->toString())->toBe('0.06708976')
        ->and(Rate::ratio(Money::euros('1'), Money::zero()))->toBeNull()
        ->and(Rate::percent('10')->scaledBy(Rate::percent('20'))->toString())->toBe('0.12')
        ->and(fn () => Rate::percent('x'))->toThrow(InvalidFinanceInput::class);
});

it('labels each input with its provenance and requires a source for verified data', function () {
    $user = Traced::user(Money::euros('900'), 'Lo dice el propietario');
    $verified = Traced::verified(Money::euros('150000'), 'Nota simple del Registro', '2026-12-01');

    expect($user->toArray())->toMatchArray(['valor' => '900.00', 'procedencia' => 'hipotesis_usuario', 'procedencia_texto' => 'Hipótesis del usuario'])
        ->and($verified->toArray())->toMatchArray(['procedencia' => 'dato_verificado', 'fuente' => 'Nota simple del Registro', 'fecha' => '2026-12-01'])
        ->and(fn () => new Traced(Money::zero(), Provenance::Verified))->toThrow(InvalidFinanceInput::class, 'fuente')
        ->and(fn () => Traced::verified(Money::zero(), 'X', '01/12/2026'))->toThrow(InvalidFinanceInput::class, 'AAAA-MM-DD');

    expect(Provenance::weakest(Provenance::Verified, Provenance::SystemEstimate))->toBe(Provenance::SystemEstimate)
        ->and(Provenance::weakest(Provenance::Verified, Provenance::UserAssumption, Provenance::SystemEstimate))->toBe(Provenance::UserAssumption)
        ->and(Provenance::weakest(Provenance::Verified))->toBe(Provenance::Verified);
});
