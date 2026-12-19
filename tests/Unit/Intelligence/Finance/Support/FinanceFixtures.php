<?php

declare(strict_types=1);

namespace Tests\Unit\Intelligence\Finance\Support;

use App\Intelligence\Analytics\Finance\Money;
use App\Intelligence\Analytics\Finance\Rate;
use App\Intelligence\Analytics\Finance\Residential\ResidentialInput;
use App\Intelligence\Analytics\Finance\Tax\AcquisitionTaxPolicy;
use App\Intelligence\Analytics\Finance\Tax\ComunitatValencianaTaxes;
use App\Intelligence\Analytics\Finance\Tax\TransactionType;
use App\Intelligence\Analytics\Finance\Traced;

/**
 * Entradas sintéticas de prueba (no son inmuebles reales). Coinciden con los casos
 * de tests/Unit/Intelligence/Finance/referencia/hoja-referencia.mjs.
 */
final class FinanceFixtures
{
    /** Segunda mano con préstamo del 70 % al 3 % a 25 años y valor de referencia por encima del precio. */
    public static function secondHand(array $overrides = []): ResidentialInput
    {
        return self::build([
            'purchasePrice' => Money::euros('150000'),
            'referenceValue' => Money::euros('160000'),
            'transactionType' => TransactionType::SecondHand,
            'notaryFees' => Money::euros('900'),
            'registryFees' => Money::euros('500'),
            'gestoriaFees' => Money::euros('400'),
            'otherPurchaseCosts' => Money::euros('350'),
            'renovationCost' => Money::euros('10000'),
            'loanToValue' => Rate::percent('70'),
            'loanInterestRate' => Rate::percent('3'),
            'loanTermYears' => 25,
            'loanOpeningFeeRate' => Rate::zero(),
            'monthlyRent' => Money::euros('900'),
            'vacancyRate' => Rate::percent('5'),
            'ibi' => Money::euros('350'),
            'communityFees' => Money::euros('600'),
            'insurance' => Money::euros('250'),
            'maintenance' => Money::euros('500'),
            'managementFeeRate' => Rate::percent('4'),
            'rentGrowthRate' => Rate::percent('2'),
            'costGrowthRate' => Rate::percent('2'),
            'holdingYears' => 10,
            'resalePrice' => Money::euros('180000'),
            'saleCostsRate' => Rate::percent('3'),
            'discountRate' => Rate::percent('6'),
        ], $overrides);
    }

    /** Obra nueva con préstamo del 80 % al 3,5 % a 30 años y comisión de apertura del 0,5 %. */
    public static function newBuild(array $overrides = []): ResidentialInput
    {
        return self::build([
            'purchasePrice' => Money::euros('200000'),
            'referenceValue' => null,
            'transactionType' => TransactionType::NewBuild,
            'notaryFees' => Money::euros('1100'),
            'registryFees' => Money::euros('650'),
            'gestoriaFees' => Money::euros('450'),
            'otherPurchaseCosts' => Money::zero(),
            'renovationCost' => Money::zero(),
            'loanToValue' => Rate::percent('80'),
            'loanInterestRate' => Rate::percent('3.5'),
            'loanTermYears' => 30,
            'loanOpeningFeeRate' => Rate::percent('0.5'),
            'monthlyRent' => Money::euros('1100'),
            'vacancyRate' => Rate::percent('4'),
            'ibi' => Money::euros('420'),
            'communityFees' => Money::euros('720'),
            'insurance' => Money::euros('300'),
            'maintenance' => Money::euros('400'),
            'managementFeeRate' => Rate::zero(),
            'rentGrowthRate' => Rate::percent('2.5'),
            'costGrowthRate' => Rate::percent('2'),
            'holdingYears' => 5,
            'resalePrice' => Money::euros('225000'),
            'saleCostsRate' => Rate::percent('3.5'),
            'discountRate' => Rate::percent('7'),
        ], $overrides);
    }

    /** Caso calculable a mano: sin préstamo, sin crecimiento, un año. */
    public static function cashOneYear(array $overrides = []): ResidentialInput
    {
        return self::build([
            'purchasePrice' => Money::euros('100000'),
            'referenceValue' => null,
            'transactionType' => TransactionType::SecondHand,
            'notaryFees' => Money::euros('600'),
            'registryFees' => Money::euros('400'),
            'gestoriaFees' => Money::euros('300'),
            'otherPurchaseCosts' => Money::zero(),
            'renovationCost' => Money::zero(),
            'loanToValue' => Rate::zero(),
            'loanInterestRate' => Rate::zero(),
            'loanTermYears' => 0,
            'loanOpeningFeeRate' => Rate::zero(),
            'monthlyRent' => Money::euros('700'),
            'vacancyRate' => Rate::zero(),
            'ibi' => Money::euros('300'),
            'communityFees' => Money::euros('480'),
            'insurance' => Money::euros('220'),
            'maintenance' => Money::zero(),
            'managementFeeRate' => Rate::zero(),
            'rentGrowthRate' => Rate::zero(),
            'costGrowthRate' => Rate::zero(),
            'holdingYears' => 1,
            'resalePrice' => Money::euros('110000'),
            'saleCostsRate' => Rate::percent('3'),
            'discountRate' => Rate::percent('5'),
        ], $overrides);
    }

    /**
     * Construye la entrada. Los valores sueltos se marcan como hipótesis del
     * usuario; un {@see Traced} se respeta tal cual.
     *
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $overrides
     */
    private static function build(array $values, array $overrides): ResidentialInput
    {
        $values = array_replace($values, $overrides);
        $arguments = [
            'transactionType' => $values['transactionType'],
            'taxPolicy' => $values['taxPolicy'] ?? new ComunitatValencianaTaxes(),
            'habitualResidence' => $values['habitualResidence'] ?? false,
        ];

        foreach ($values as $property => $value) {
            if (in_array($property, ['transactionType', 'taxPolicy', 'habitualResidence'], true)) {
                continue;
            }

            $arguments[$property] = $value === null || $value instanceof Traced || $value instanceof AcquisitionTaxPolicy
                ? $value
                : Traced::user($value);
        }

        return new ResidentialInput(...$arguments);
    }
}
