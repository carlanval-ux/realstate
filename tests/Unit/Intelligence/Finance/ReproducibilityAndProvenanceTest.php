<?php

use App\Intelligence\Analytics\Finance\Money;
use App\Intelligence\Analytics\Finance\OutputMetric;
use App\Intelligence\Analytics\Finance\Provenance;
use App\Intelligence\Analytics\Finance\Rate;
use App\Intelligence\Analytics\Finance\Residential\MaxPurchasePrice;
use App\Intelligence\Analytics\Finance\Residential\ResidentialMethodology;
use App\Intelligence\Analytics\Finance\Residential\Scenario;
use App\Intelligence\Analytics\Finance\Residential\ScenarioAnalysis;
use App\Intelligence\Analytics\Finance\Residential\Sensitivity;
use App\Intelligence\Analytics\Finance\Residential\Variable;
use App\Intelligence\Analytics\Finance\Traced;
use Tests\Unit\Intelligence\Finance\Support\FinanceFixtures;

it('gives exactly the same result for the same input, every time', function () {
    $first = (new ResidentialMethodology())->analyze(FinanceFixtures::secondHand());
    $again = (new ResidentialMethodology())->analyze(FinanceFixtures::secondHand());
    $json = json_encode($first->toArray(), JSON_THROW_ON_ERROR);

    expect(json_encode($again->toArray(), JSON_THROW_ON_ERROR))->toBe($json)
        ->and($again->fingerprint())->toBe($first->fingerprint())
        ->and($first->fingerprint())->toMatch('/^[0-9a-f]{64}$/');

    for ($i = 0; $i < 5; $i++) {
        expect(json_encode((new ResidentialMethodology())->analyze(FinanceFixtures::secondHand())->toArray(), JSON_THROW_ON_ERROR))->toBe($json);
    }
});

it('reproduces scenarios, sensitivity tables and the maximum price as well', function () {
    $input = FinanceFixtures::secondHand();
    $run = fn (): string => json_encode([
        ScenarioAnalysis::run($input)->toArray(),
        (new Sensitivity())->twoWay($input, Variable::MonthlyRent, ['-0.1', '0', '0.1'], Variable::PurchasePrice, ['-0.1', '0', '0.1'], OutputMetric::Irr),
        (new MaxPurchasePrice())->solve($input, OutputMetric::Irr, '0.06')->toArray(),
    ], JSON_THROW_ON_ERROR);

    expect($run())->toBe($run());
});

it('changes the fingerprint when an input or its provenance changes', function () {
    $base = (new ResidentialMethodology())->analyze(FinanceFixtures::secondHand());
    $otherRent = (new ResidentialMethodology())->analyze(FinanceFixtures::secondHand(['monthlyRent' => Money::euros('901')]));
    $verifiedRent = (new ResidentialMethodology())->analyze(FinanceFixtures::secondHand([
        'monthlyRent' => Traced::verified(Money::euros('900'), 'Contrato de arrendamiento firmado', '2026-11-30'),
    ]));

    expect($otherRent->fingerprint())->not->toBe($base->fingerprint())
        ->and($verifiedRent->fingerprint())->not->toBe($base->fingerprint())
        ->and($verifiedRent->npv->equals($base->npv))->toBeTrue();
});

it('carries every input with its provenance into the result', function () {
    $input = FinanceFixtures::secondHand([
        'purchasePrice' => Traced::verified(Money::euros('150000'), 'Contrato de arras', '2026-12-10'),
        'monthlyRent' => Traced::estimate(Money::euros('900'), 'Comparables de alquiler CLARTO', '2026-12-15'),
    ]);
    $array = (new ResidentialMethodology())->analyze($input)->toArray();

    expect($array['entradas']['precio_compra'])->toMatchArray(['valor' => '150000.00', 'procedencia' => 'dato_verificado', 'fuente' => 'Contrato de arras', 'fecha' => '2026-12-10'])
        ->and($array['entradas']['renta_mensual'])->toMatchArray(['procedencia' => 'estimacion_sistema', 'fuente' => 'Comparables de alquiler CLARTO'])
        ->and($array['entradas']['vacancia'])->toMatchArray(['valor' => '0.05', 'procedencia' => 'hipotesis_usuario'])
        ->and($array['entradas'])->toHaveCount(24)
        ->and($array['compra']['impuestos'][0]['tipo']['procedencia'])->toBe('dato_verificado');
});

it('labels each metric with the weakest provenance among the inputs it depends on', function () {
    $input = FinanceFixtures::secondHand([
        'purchasePrice' => Traced::verified(Money::euros('150000'), 'Contrato de arras'),
        'monthlyRent' => Traced::estimate(Money::euros('900'), 'Comparables'),
    ]);
    $result = (new ResidentialMethodology())->analyze($input);
    $metrics = $result->toArray()['metricas'];

    // La rentabilidad bruta solo depende del precio (verificado) y la renta (estimada).
    expect($metrics['rentabilidad_bruta']['procedencia'])->toBe('estimacion_sistema')
        ->and($metrics['rentabilidad_bruta']['entradas'])->toBe(['precio_compra', 'renta_mensual'])
        // La TIR depende también de hipótesis del usuario (vacancia, reventa…).
        ->and($metrics['tir']['procedencia'])->toBe('hipotesis_usuario')
        ->and($metrics['tir']['entradas'])->toContain('precio_reventa')->not->toContain('tasa_descuento')
        ->and($metrics['van']['entradas'])->toContain('tasa_descuento')
        ->and($metrics['rentabilidad_neta']['entradas'])->toContain('impuestos')->not->toContain('tipo_interes');
});

it('only calls a metric verified when every input behind it is verified', function () {
    $verified = fn ($value): Traced => Traced::verified($value, 'Escritura y contrato de alquiler', '2026-12-01');
    $input = FinanceFixtures::secondHand([
        'purchasePrice' => $verified(Money::euros('150000')),
        'monthlyRent' => $verified(Money::euros('900')),
    ]);
    $result = (new ResidentialMethodology())->analyze($input);

    expect($result->provenanceOf('rentabilidad_bruta'))->toBe(Provenance::Verified)
        ->and($result->provenanceOf('rentabilidad_neta'))->toBe(Provenance::UserAssumption);
});

it('marks the values a scenario changes as the scenario\'s own estimate and keeps the original in the note', function () {
    $analysis = ScenarioAnalysis::run(FinanceFixtures::secondHand());
    $rent = $analysis->for(Scenario::Pessimistic)->input->monthlyRent;

    expect($rent->value->toString())->toBe('810.00')
        ->and($rent->provenance)->toBe(Provenance::SystemEstimate)
        ->and($rent->source)->toContain('Escenario Pesimista')->toContain('Convención de escenarios de CLARTO v1')
        ->and($rent->note)->toBe('Original: 900.00 (Hipótesis del usuario).')
        ->and($analysis->for(Scenario::Base)->input->monthlyRent->provenance)->toBe(Provenance::UserAssumption);

    expect(Rate::fraction('0.1')->toString())->toBe('0.1');
});
