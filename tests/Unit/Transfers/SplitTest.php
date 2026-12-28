<?php

declare(strict_types=1);

use App\Intelligence\Analytics\Finance\Money;
use App\Transfers\Fees\Calculator;
use App\Transfers\TransferException;
use Tests\Support\TransferTariff;

/* Who pays what. Invented figures; the reference results are worked out by hand, in cents. */

/** @param  array<string, array{string, string}>  $payers  key => [side, value] */
function transferSplit(string $type, array $payers = []): array
{
    return ['tipo' => $type, 'pagadores' => array_map(fn (string $key, array $payer): array => ['clave' => $key, 'rol' => $payer[0], 'valor' => $payer[1]], array_keys($payers), $payers)];
}

/** B, 310.01 before VAT unless said otherwise. */
function transferShared(array $split, array $more = []): array
{
    return Calculator::calculate(TransferTariff::values(), ['modalidad' => 'B', 'precio' => '10000', 'reparto' => $split, ...$more]);
}

it('splits the service in every way there is', function (string $price, array $split, array $service) {
    expect(array_column(transferShared($split, ['modalidad' => 'A', 'precio' => $price])['pagadores'], 'servicio', 'clave'))->toBe($service);
})->with([
    'seller' => ['10000', transferSplit('vendedor'), ['vendedor' => 110000]],
    'buyer' => ['10000', transferSplit('comprador'), ['comprador' => 110000]],
    'halves' => ['10000', transferSplit('mitades'), ['vendedor' => 55000, 'comprador' => 55000]],
    'percentages' => ['10000', transferSplit('porcentajes', ['p1' => ['vendedor', '60'], 'p2' => ['comprador', '40']]), ['p1' => 66000, 'p2' => 44000]],
    'amounts' => ['10000', transferSplit('importes', ['p1' => ['vendedor', '700.01'], 'p2' => ['comprador', '399.99']]), ['p1' => 70001, 'p2' => 39999]],
    'one who pays nothing' => ['10000', transferSplit('porcentajes', ['p1' => ['vendedor', '100'], 'p2' => ['comprador', '0']]), ['p1' => 110000, 'p2' => 0]],
]);

it('gives the odd cents to the largest remainders and, when they tie, to the first', function (array $split, array $service) {
    expect(array_column(transferShared($split)['pagadores'], 'servicio'))->toBe($service)->and(array_sum($service))->toBe(31001);
})->with([
    'halves' => [transferSplit('mitades'), [15501, 15500]],
    // 10,332.63 · 10,332.63 · 10,335.73
    'three' => [transferSplit('porcentajes', ['a' => ['vendedor', '33.33'], 'b' => ['vendedor', '33.33'], 'c' => ['comprador', '33.34']]), [10333, 10332, 10336]],
    // Six of 4,426.94 and one of 4,439.34
    'seven' => [transferSplit('porcentajes', [...array_fill_keys(['a', 'b', 'c', 'd', 'e', 'f'], ['vendedor', '14.28']), 'g' => ['comprador', '14.32']]), [4427, 4427, 4427, 4427, 4427, 4427, 4439]],
]);

it('shares the VAT too, so that each one’s figures and the totals agree to the cent', function () {
    // 253.00 + 21 % = 306.13
    $result = transferShared(transferSplit('mitades'), ['modalidad' => 'A', 'precio' => '2300']);

    expect($result['total'])->toBe(30613)->and($result['pagadores'])->toBe([
        ['clave' => 'vendedor', 'rol' => 'vendedor', 'porcentaje' => '50', 'servicio' => 12650, 'revision' => 0, 'base' => 12650, 'iva' => 2657, 'total' => 15307],
        ['clave' => 'comprador', 'rol' => 'comprador', 'porcentaje' => '50', 'servicio' => 12650, 'revision' => 0, 'base' => 12650, 'iva' => 2656, 'total' => 15306],
    ]);
});

it('charges the review whole to whoever orders it', function () {
    // 310.01 shared by halves + 2,222.22 for the buyer; VAT 531.77
    $result = transferShared(transferSplit('mitades'), ['revision' => ['nivel' => 'multidisciplinar', 'contrata' => 'comprador']]);

    expect([$result['base'], $result['iva'], $result['total']])->toBe([253223, 53177, 306400])->and($result['pagadores'])->toBe([
        ['clave' => 'vendedor', 'rol' => 'vendedor', 'porcentaje' => '50', 'servicio' => 15501, 'revision' => 0, 'base' => 15501, 'iva' => 3255, 'total' => 18756],
        ['clave' => 'comprador', 'rol' => 'comprador', 'porcentaje' => '50', 'servicio' => 15500, 'revision' => 222222, 'base' => 237722, 'iva' => 49922, 'total' => 287644],
    ]);
});

it('finds who orders the review by key, then by side, and adds them when they pay nothing else', function () {
    $review = fn (string $who): array => ['revision' => ['nivel' => 'focalizada', 'contrata' => $who]];
    $three = transferSplit('porcentajes', ['p1' => ['vendedor', '50'], 'p2' => ['comprador', '30'], 'p3' => ['comprador', '20']]);
    $added = transferShared(transferSplit('vendedor'), $review('comprador'));

    expect(array_column(transferShared($three, $review('p3'))['pagadores'], 'revision'))->toBe([0, 0, 111100])
        ->and(transferShared($three, $review('comprador'))['revision']['contrata'])->toBe('p2')
        ->and(TransferTariff::refusal(fn () => transferShared($three, $review('p9'))))->toBe('contrata_no_valido')
        ->and(TransferTariff::refusal(fn () => transferShared(transferSplit('vendedor'), $review('p1'))))->toBe('contrata_no_valido')
        ->and($added['revision']['contrata'])->toBe('comprador')
        ->and(array_column($added['pagadores'], 'servicio', 'clave'))->toBe(['vendedor' => 31001, 'comprador' => 0])
        ->and(array_column($added['pagadores'], 'revision', 'clave'))->toBe(['vendedor' => 0, 'comprador' => 111100]);
});

it('has a single payer when there is only a review', function () {
    $only = fn (string $who, array $split = []): array => Calculator::calculate(TransferTariff::values(), ['revision' => ['nivel' => 'focalizada', 'contrata' => $who], 'reparto' => $split]);
    $result = $only('comprador', transferSplit('mitades'));

    expect($result['servicio'])->toBeNull()->and([$result['base'], $result['iva'], $result['total']])->toBe([111100, 23331, 134431])
        ->and($result['pagadores'])->toBe([['clave' => 'comprador', 'rol' => 'comprador', 'porcentaje' => null, 'servicio' => 0, 'revision' => 111100, 'base' => 111100, 'iva' => 23331, 'total' => 134431]])
        ->and(array_column($only('p2', transferSplit('porcentajes', ['p1' => ['vendedor', '10'], 'p2' => ['comprador', '10']]))['pagadores'], 'rol', 'clave'))->toBe(['p2' => 'comprador'])
        ->and(TransferTariff::refusal(fn () => Calculator::redistribute($result, transferSplit('mitades'))))->toBe('sin_reparto');
});

it('lets the seller engage it all while there is no buyer', function () {
    expect(array_column(Calculator::calculate(TransferTariff::values(), ['modalidad' => 'A', 'precio' => '1700'])['pagadores'], 'total', 'clave'))->toBe(['vendedor' => 20570]);
});

it('refuses a split that does not add up or is badly written', function (array $split, string $reason) {
    expect(TransferTariff::refusal(fn () => transferShared($split)))->toBe($reason)
        ->and(TransferTariff::refusal(fn () => Calculator::redistribute(transferShared(transferSplit('vendedor')), $split)))->toBe($reason);
})->with([
    'just under 100' => [transferSplit('porcentajes', ['a' => ['vendedor', '33.3333'], 'b' => ['vendedor', '33.3333'], 'c' => ['comprador', '33.3333']]), 'reparto_no_suma_100'],
    'over 100' => [transferSplit('porcentajes', ['a' => ['vendedor', '60'], 'b' => ['comprador', '40.0001']]), 'reparto_no_suma_100'],
    'a cent short' => [transferSplit('importes', ['a' => ['vendedor', '310']]), 'reparto_no_suma_base'],
    'a cent over' => [transferSplit('importes', ['a' => ['vendedor', '310'], 'b' => ['comprador', '0.02']]), 'reparto_no_suma_base'],
    'negative percentage' => [transferSplit('porcentajes', ['a' => ['vendedor', '110'], 'b' => ['comprador', '-10']]), 'porcentaje_no_valido'],
    'negative amount' => [transferSplit('importes', ['a' => ['vendedor', '320.01'], 'b' => ['comprador', '-10']]), 'importe_no_valido'],
    'nobody' => [transferSplit('porcentajes'), 'pagadores_numero'],
    'eleven' => [transferSplit('porcentajes', array_fill_keys(array_map(fn (int $n): string => 'p'.$n, range(1, 11)), ['vendedor', '1'])), 'pagadores_numero'],
    'repeated' => [['tipo' => 'porcentajes', 'pagadores' => array_fill(0, 2, ['clave' => 'a', 'rol' => 'vendedor', 'valor' => '50'])], 'pagador_no_valido'],
    'no side' => [transferSplit('porcentajes', ['a' => ['notario', '100']]), 'pagador_no_valido'],
    'the key of the other side' => [transferSplit('porcentajes', ['comprador' => ['vendedor', '100']]), 'pagador_no_valido'],
    'unknown kind' => [transferSplit('tercios'), 'reparto_no_valido'],
]);

it('says how far it is from adding up', function () {
    $say = fn (array $split): string => (string) rescue(fn () => transferShared($split), fn (Throwable $e): string => $e instanceof TransferException ? $e->getMessage() : throw $e, false);

    expect($say(transferSplit('importes', ['a' => ['vendedor', '300.50']])))->toContain('310,01')->toContain('300,50')
        ->and($say(transferSplit('porcentajes', ['a' => ['vendedor', '99.5']])))->toContain('99,5');
});

it('never changes the price, whoever pays: the sums are the single total for any amount and any split', function () {
    $wrong = [];
    foreach (range(1, 12_000_000, 397_331) as $cents) {
        foreach (['21', '10', '0'] as $vat) {
            foreach ([null, ['nivel' => 'multidisciplinar', 'contrata' => 'comprador']] as $review) {
                $entry = ['modalidad' => 'A', 'precio' => Money::fromCents($cents)->toString(), 'iva' => $vat, 'revision' => $review];
                $single = Calculator::calculate(TransferTariff::values(), [...$entry, 'reparto' => transferSplit('vendedor')]);
                $third = intdiv($single['servicio']['base'], 3);
                $amounts = array_map(fn (int $c): string => Money::fromCents($c)->toString(), [$third, $third, $single['servicio']['base'] - 2 * $third]);
                foreach ([
                    transferSplit('comprador'), transferSplit('mitades'),
                    transferSplit('porcentajes', ['a' => ['vendedor', '33.33'], 'b' => ['comprador', '33.33'], 'c' => ['comprador', '33.34']]),
                    transferSplit('porcentajes', [...array_fill_keys(['a', 'b', 'c', 'd', 'e', 'f'], ['vendedor', '14.2857']), 'g' => ['comprador', '14.2858']]),
                    transferSplit('porcentajes', ['a' => ['vendedor', '0.0001'], 'b' => ['comprador', '99.9999']]),
                    transferSplit('importes', ['a' => ['vendedor', $amounts[0]], 'b' => ['comprador', $amounts[1]], 'c' => ['comprador', $amounts[2]]]),
                ] as $i => $split) {
                    $shared = Calculator::calculate(TransferTariff::values(), [...$entry, 'reparto' => $split]);
                    $sum = fn (string $key): int => array_sum(array_column($shared['pagadores'], $key));
                    $agrees = [$sum('servicio'), $sum('base'), $sum('iva'), $sum('total')] === [$single['servicio']['base'], $single['base'], $single['iva'], $single['total']]
                        && [$shared['base'], $shared['iva'], $shared['total']] === [$single['base'], $single['iva'], $single['total']]
                        && min(array_column($shared['pagadores'], 'iva')) >= 0
                        && Calculator::redistribute($single, $split) === $shared;
                    if (! $agrees) {
                        $wrong[] = "{$cents} · {$vat} % · split {$i}".($review === null ? '' : ' · review');
                    }
                }
            }
        }
    }

    expect($wrong)->toBe([]);
});

it('keeps the review with whoever ordered it when the service is shared again', function () {
    $review = fn (string $who): array => ['revision' => ['nivel' => 'focalizada', 'contrata' => $who]];
    $first = transferShared(transferSplit('porcentajes', ['p1' => ['comprador', '100']]), $review('p1'));

    // The key is now a seller's: the review follows the side, not the key.
    $second = Calculator::redistribute($first, transferSplit('porcentajes', ['p1' => ['vendedor', '50'], 'p2' => ['comprador', '50']]));
    expect($second['revision']['contrata'])->toBe('p2')
        ->and(array_column($second['pagadores'], 'revision', 'clave'))->toBe(['p1' => 0, 'p2' => 111100]);

    $third = Calculator::redistribute($second, transferSplit('vendedor'));
    expect(array_column($third['pagadores'], 'base', 'clave'))->toBe(['vendedor' => 31001, 'comprador' => 111100])
        ->and([$third['base'], $third['iva'], $third['total']])->toBe([$first['base'], $first['iva'], $first['total']]);
});
