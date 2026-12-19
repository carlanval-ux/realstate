<?php

use App\Intelligence\Analytics\Finance\InvalidFinanceInput;
use App\Intelligence\Analytics\Finance\Money;
use App\Intelligence\Analytics\Finance\Provenance;
use App\Intelligence\Analytics\Finance\Rate;
use App\Intelligence\Analytics\Finance\Tax\ComunitatValencianaTaxes;
use App\Intelligence\Analytics\Finance\Tax\CustomTaxRates;
use App\Intelligence\Analytics\Finance\Tax\TaxLine;
use App\Intelligence\Analytics\Finance\Tax\TransactionType;
use App\Intelligence\Analytics\Finance\Traced;

function financeTaxLines(ComunitatValencianaTaxes|CustomTaxRates $policy, string $price, ?string $reference, TransactionType $type, bool $habitual = false): array
{
    $assessment = $policy->assess(Money::euros($price), $reference === null ? null : Money::euros($reference), $type, $habitual);

    return array_map(fn (TaxLine $line): array => [$line->key, $line->base->toString(), $line->rate->value->toString(), $line->amount->toString()], $assessment->lines);
}

it('charges the Valencian ITP of 9 % on second-hand homes', function () {
    expect(financeTaxLines(new ComunitatValencianaTaxes(), '150000', null, TransactionType::SecondHand))
        ->toBe([['itp', '150000.00', '0.09', '13500.00']]);
});

it('uses the cadastral reference value as the base when it is higher than the price', function () {
    expect(financeTaxLines(new ComunitatValencianaTaxes(), '150000', '160000', TransactionType::SecondHand))
        ->toBe([['itp', '160000.00', '0.09', '14400.00']])
        ->and(financeTaxLines(new ComunitatValencianaTaxes(), '150000', '120000', TransactionType::SecondHand))
        ->toBe([['itp', '150000.00', '0.09', '13500.00']]);
});

it('applies 11 % to the whole value only above one million euros', function () {
    expect(financeTaxLines(new ComunitatValencianaTaxes(), '1000000', null, TransactionType::SecondHand))
        ->toBe([['itp', '1000000.00', '0.09', '90000.00']])
        ->and(financeTaxLines(new ComunitatValencianaTaxes(), '1000000.01', null, TransactionType::SecondHand))
        ->toBe([['itp', '1000000.01', '0.11', '110000.00']])
        ->and(financeTaxLines(new ComunitatValencianaTaxes(), '1200000', null, TransactionType::SecondHand))
        ->toBe([['itp', '1200000.00', '0.11', '132000.00']]);
});

it('charges VAT and stamp duty on new builds, with the reduced rates where they apply', function () {
    expect(financeTaxLines(new ComunitatValencianaTaxes(), '200000', null, TransactionType::NewBuild))
        ->toBe([['iva', '200000.00', '0.1', '20000.00'], ['ajd', '200000.00', '0.014', '2800.00']])
        ->and(financeTaxLines(new ComunitatValencianaTaxes(), '200000', null, TransactionType::NewBuild, habitual: true))
        ->toBe([['iva', '200000.00', '0.1', '20000.00'], ['ajd', '200000.00', '0.001', '200.00']])
        ->and(financeTaxLines(new ComunitatValencianaTaxes(protectedSpecialRegime: true), '200000', '210000', TransactionType::NewBuild))
        ->toBe([['iva', '200000.00', '0.04', '8000.00'], ['ajd', '210000.00', '0.014', '2940.00']]);
});

it('marks every official rate as verified data with its legal source and check date', function () {
    $assessment = (new ComunitatValencianaTaxes())->assess(Money::euros('200000'), null, TransactionType::NewBuild, false);

    foreach ($assessment->lines as $line) {
        expect($line->rate->provenance)->toBe(Provenance::Verified)
            ->and($line->rate->asOf)->toBe('2026-12-19');
    }

    expect($assessment->lines[0]->rate->source)->toContain('Ley 37/1992')->toContain('91.Uno.1.7º')
        ->and($assessment->lines[1]->rate->source)->toContain('Ley 13/1997')->toContain('Ley 5/2025')
        ->and($assessment->provenance())->toBe(Provenance::Verified)
        ->and($assessment->total()->toString())->toBe('22800.00');

    $secondHand = (new ComunitatValencianaTaxes())->assess(Money::euros('1'), null, TransactionType::SecondHand, false);

    expect($secondHand->lines[0]->rate->source)->toContain('art. 13.Uno')
        ->and(implode(' ', $secondHand->warnings))->toContain('tipos reducidos')->toContain('valor de referencia');
});

it('refuses deeds signed before the rates came into force', function () {
    expect(fn () => new ComunitatValencianaTaxes('2026-05-31'))->toThrow(InvalidFinanceInput::class, '01/06/2026')
        ->and(fn () => new ComunitatValencianaTaxes('31/05/2026'))->toThrow(InvalidFinanceInput::class);

    expect((new ComunitatValencianaTaxes('2026-06-01'))->key())->toBe('cv-2026-06-01');
});

it('accepts hand-entered rates as user hypotheses', function () {
    $custom = new CustomTaxRates([
        ['key' => 'itp', 'label' => 'ITP reducido (menor de 35 años)', 'rate' => Traced::user(Rate::percent('6'), 'Comprador de 30 años')],
        ['key' => 'iva', 'label' => 'IVA', 'rate' => Traced::user(Rate::percent('10')), 'on_reference_value' => false],
    ]);
    $assessment = $custom->assess(Money::euros('150000'), Money::euros('160000'), TransactionType::SecondHand, false);

    expect(financeTaxLines($custom, '150000', '160000', TransactionType::SecondHand))
        ->toBe([['itp', '160000.00', '0.06', '9600.00'], ['iva', '150000.00', '0.1', '15000.00']])
        ->and($assessment->provenance())->toBe(Provenance::UserAssumption)
        ->and($custom->key())->toBe('personalizado:itp=0.06,iva=0.1@precio')
        ->and(fn () => new CustomTaxRates([['key' => 'x', 'label' => 'X', 'rate' => Traced::user(Rate::percent('120'))]]))
        ->toThrow(InvalidFinanceInput::class);
});
