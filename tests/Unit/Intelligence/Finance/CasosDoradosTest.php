<?php

use App\Intelligence\Analytics\Finance\Money;
use App\Intelligence\Analytics\Finance\Rate;
use App\Intelligence\Analytics\Finance\Residential\ResidentialMethodology;
use App\Intelligence\Analytics\Finance\Residential\ResidentialResult;
use App\Intelligence\Analytics\Finance\Residential\YearRow;
use Brick\Math\BigDecimal;
use Tests\Unit\Intelligence\Finance\Support\FinanceFixtures;

/*
 * Casos dorados. Las cifras esperadas no salen del motor: el caso a mano está
 * calculado en los comentarios y los otros dos los imprime la hoja de referencia
 * independiente (referencia/hoja-referencia.mjs), que usa las fórmulas de una hoja
 * de cálculo (PAGO, VNA, TIR) y REDONDEAR(x; 2) en cada importe.
 */

function financeExpectRate(?Rate $actual, string $expected, string $tolerance = '0'): void
{
    expect($actual)->not->toBeNull();
    $difference = $actual->toDecimal()->minus(BigDecimal::of($expected))->abs();

    expect($difference->isLessThanOrEqualTo($tolerance))->toBeTrue("Esperado {$expected}, obtenido {$actual->toString()}");
}

it('reproduces the hand-calculated case: cash purchase held for one year', function () {
    $result = (new ResidentialMethodology())->analyze(FinanceFixtures::cashOneYear());

    // ITP 9 % de 100.000 = 9.000; gastos = 9.000 + 600 + 400 + 300 = 10.300; inversión = 110.300.
    expect($result->taxes->total()->toString())->toBe('9000.00')
        ->and($result->purchaseCosts->toString())->toBe('10300.00')
        ->and($result->totalInvestment->toString())->toBe('110300.00')
        ->and($result->equity->toString())->toBe('110300.00')
        ->and($result->loanAmount->isZero())->toBeTrue()
        ->and($result->schedule)->toBeNull();

    // Renta 700 · 12 = 8.400; gastos 300 + 480 + 220 = 1.000; resultado 7.400.
    // Venta 110.000 − 3 % (3.300) = 106.700. Flujos: −110.300 y 7.400 + 106.700 = 114.100.
    $year = $result->years[0];
    expect($year->grossRent->toString())->toBe('8400.00')
        ->and($year->operatingCosts->toString())->toBe('1000.00')
        ->and($year->netOperatingIncome->toString())->toBe('7400.00')
        ->and($year->netSaleProceeds->toString())->toBe('106700.00')
        ->and(array_map(fn (Money $flow): string => $flow->toString(), $result->equityFlows))->toBe(['-110300.00', '114100.00']);

    // Bruta 8.400 / 100.000; neta 7.400 / 110.300 = 0,0670897552…; TIR 114.100 / 110.300 − 1 = 0,0344514959…;
    // VAN al 5 % = −110.300 + 114.100 / 1,05 = −1.633,33; mensual 7.400 / 12 = 616,67; beneficio 3.800.
    expect($result->grossYield->toString())->toBe('0.084')
        ->and($result->netYield->toString())->toBe('0.06708976')
        ->and($result->cashOnCash->toString())->toBe('0.06708976')
        ->and($result->irr->rate()->toString())->toBe('0.0344515')
        ->and($result->npv->toString())->toBe('-1633.33')
        ->and($result->monthlyCashFlow->toString())->toBe('616.67')
        ->and($result->paybackYears)->toBeNull()
        ->and($result->paybackYearsWithSale)->toBe('0.97')       // 110.300 / 114.100
        ->and($result->netProfit->toString())->toBe('3800.00');
});

it('matches the reference sheet: second-hand flat with a 70 % mortgage over ten years', function () {
    $result = (new ResidentialMethodology())->analyze(FinanceFixtures::secondHand());

    financeExpectGolden($result, [
        'impuestos' => '14400.00',
        'gastos_compra' => '16550.00',
        'inversion_total' => '176550.00',
        'prestamo' => '105000.00',
        'comision_apertura' => '0.00',
        'cuota_mensual' => '497.92',
        'intereses_totales' => '44376.79',
        'capital_aportado' => '71550.00',
        'anos' => [
            [1, '10800.00', '8149.60', '5975.04', '2174.56', '0.00'],
            [2, '11016.00', '8312.59', '5975.04', '2337.55', '0.00'],
            [3, '11236.32', '8478.84', '5975.04', '2503.80', '0.00'],
            [4, '11461.05', '8648.44', '5975.04', '2673.40', '0.00'],
            [5, '11690.27', '8821.39', '5975.04', '2846.35', '0.00'],
            [6, '11924.07', '8997.82', '5975.04', '3022.78', '0.00'],
            [7, '12162.55', '9177.76', '5975.04', '3202.72', '0.00'],
            [8, '12405.81', '9361.34', '5975.04', '3386.30', '0.00'],
            [9, '12653.92', '9548.55', '5975.04', '3573.51', '0.00'],
            [10, '12907.00', '9739.52', '5975.04', '3764.48', '102497.93'],
        ],
        'flujos' => ['-71550.00', '2174.56', '2337.55', '2503.80', '2673.40', '2846.35', '3022.78', '3202.72', '3386.30', '3573.51', '106262.41'],
        'rentabilidad_bruta' => '0.07200000',
        'rentabilidad_neta' => '0.04616029',
        'rentabilidad_capital_aportado' => '0.03039217',
        'cash_flow_mensual' => '181.21',
        'van' => '6765.73',
        'tir' => '0.07098724',
        'plazo_recuperacion' => null,
        'plazo_recuperacion_con_venta' => '9.43',
        'beneficio_neto' => '60433.38',
    ]);
});

it('matches the reference sheet: new build with an 80 % mortgage and opening fee over five years', function () {
    $result = (new ResidentialMethodology())->analyze(FinanceFixtures::newBuild());

    financeExpectGolden($result, [
        'impuestos' => '22800.00',
        'gastos_compra' => '25000.00',
        'inversion_total' => '225000.00',
        'prestamo' => '160000.00',
        'comision_apertura' => '800.00',
        'cuota_mensual' => '718.47',
        'intereses_totales' => '98650.35',
        'capital_aportado' => '65800.00',
        'anos' => [
            [1, '13200.00', '10832.00', '8621.64', '2210.36', '0.00'],
            [2, '13530.00', '11112.00', '8621.64', '2490.36', '0.00'],
            [3, '13868.25', '11399.18', '8621.64', '2777.54', '0.00'],
            [4, '14214.96', '11693.74', '8621.64', '3072.10', '0.00'],
            [5, '14570.33', '11995.85', '8621.64', '3374.21', '73609.54'],
        ],
        'flujos' => ['-65800.00', '2210.36', '2490.36', '2777.54', '3072.10', '76983.75'],
        'rentabilidad_bruta' => '0.06600000',
        'rentabilidad_neta' => '0.04814222',
        'rentabilidad_capital_aportado' => '0.03359210',
        'cash_flow_mensual' => '184.20',
        'van' => '-2059.73',
        'tir' => '0.06272721',
        'plazo_recuperacion' => null,
        'plazo_recuperacion_con_venta' => '4.72',
        'beneficio_neto' => '21734.11',
    ]);
});

/**
 * @param  array<string, mixed>  $golden
 */
function financeExpectGolden(ResidentialResult $result, array $golden): void
{
    expect($result->taxes->total()->toString())->toBe($golden['impuestos'])
        ->and($result->purchaseCosts->toString())->toBe($golden['gastos_compra'])
        ->and($result->totalInvestment->toString())->toBe($golden['inversion_total'])
        ->and($result->loanAmount->toString())->toBe($golden['prestamo'])
        ->and($result->loanOpeningFee->toString())->toBe($golden['comision_apertura'])
        ->and($result->schedule->payment->toString())->toBe($golden['cuota_mensual'])
        ->and($result->schedule->totalInterest()->toString())->toBe($golden['intereses_totales'])
        ->and($result->equity->toString())->toBe($golden['capital_aportado'])
        ->and(array_map(fn (YearRow $row): array => [
            $row->year,
            $row->grossRent->toString(),
            $row->netOperatingIncome->toString(),
            $row->debtService->toString(),
            $row->cashFlow->toString(),
            $row->netSaleProceeds->toString(),
        ], $result->years))->toBe($golden['anos'])
        ->and(array_map(fn (Money $flow): string => $flow->toString(), $result->equityFlows))->toBe($golden['flujos'])
        ->and($result->monthlyCashFlow->toString())->toBe($golden['cash_flow_mensual'])
        ->and($result->npv->toString())->toBe($golden['van'])
        ->and($result->paybackYears)->toBe($golden['plazo_recuperacion'])
        ->and($result->paybackYearsWithSale)->toBe($golden['plazo_recuperacion_con_venta'])
        ->and($result->netProfit->toString())->toBe($golden['beneficio_neto']);

    financeExpectRate($result->grossYield, $golden['rentabilidad_bruta']);
    financeExpectRate($result->netYield, $golden['rentabilidad_neta']);
    financeExpectRate($result->cashOnCash, $golden['rentabilidad_capital_aportado']);
    // La hoja calcula la TIR por Newton y el motor por bisección: coinciden en el octavo decimal.
    financeExpectRate($result->irr->rate(), $golden['tir'], '0.00000001');
}
