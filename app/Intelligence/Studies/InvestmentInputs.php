<?php

declare(strict_types=1);

namespace App\Intelligence\Studies;

use App\Intelligence\Analytics\Finance\InvalidFinanceInput;
use App\Intelligence\Analytics\Finance\Money;
use App\Intelligence\Analytics\Finance\OutputMetric;
use App\Intelligence\Analytics\Finance\Provenance;
use App\Intelligence\Analytics\Finance\Rate;
use App\Intelligence\Analytics\Finance\Residential\MaxPurchasePrice;
use App\Intelligence\Analytics\Finance\Residential\ResidentialInput;
use App\Intelligence\Analytics\Finance\Residential\ResidentialMethodology;
use App\Intelligence\Analytics\Finance\Residential\ScenarioAnalysis;
use App\Intelligence\Analytics\Finance\Residential\Sensitivity;
use App\Intelligence\Analytics\Finance\Residential\Variable;
use App\Intelligence\Analytics\Finance\Tax\ComunitatValencianaTaxes;
use App\Intelligence\Analytics\Finance\Tax\TransactionType;
use App\Intelligence\Analytics\Finance\Traced;

/**
 * The investment screen's bridge to the financial engine (block 1, App\Intelligence\Analytics\Finance): the inputs as
 * the study keeps them (definicion.inversion), each with its value, provenance and source, become a ResidentialInput;
 * the engine gives the base case, the three scenarios, the sensitivity tables and the maximum price for a target. The
 * engine invents nothing and neither does this: an empty input is an error the user sees, never a default.
 *
 * definicion.inversion = [operacion_fiscal, vivienda_habitual, entradas => [clave => [valor, procedencia, fuente, fecha]],
 *                         objetivo => [metrica, valor]]. Percentages are kept as typed (3,5 = 3,5 %).
 */
final class InvestmentInputs
{
    /** Inputs that are percentages; the rest are euros except the two in YEARS. Keys: ResidentialInput::FIELDS. */
    public const RATES = ['loanToValue', 'loanInterestRate', 'loanOpeningFeeRate', 'vacancyRate', 'managementFeeRate', 'rentGrowthRate', 'costGrowthRate', 'saleCostsRate', 'discountRate'];

    public const YEARS = ['loanTermYears', 'holdingYears'];

    public const OPTIONAL = ['referenceValue'];

    /** Screen sections => inputs, in order. */
    public const SECTIONS = [
        'compra' => ['purchasePrice', 'referenceValue', 'notaryFees', 'registryFees', 'gestoriaFees', 'otherPurchaseCosts', 'renovationCost'],
        'financiacion' => ['loanToValue', 'loanInterestRate', 'loanTermYears', 'loanOpeningFeeRate'],
        'explotacion' => ['monthlyRent', 'vacancyRate', 'ibi', 'communityFees', 'insurance', 'maintenance', 'managementFeeRate', 'rentGrowthRate', 'costGrowthRate'],
        'venta' => ['holdingYears', 'resalePrice', 'saleCostsRate', 'discountRate'],
    ];

    public const PROVENANCES = ['hipotesis_usuario', 'estimacion_sistema', 'dato_verificado'];

    /** Targets offered for the maximum purchase price. */
    public const TARGETS = ['tir', 'rentabilidad_neta', 'rentabilidad_bruta', 'rentabilidad_capital_aportado', 'cash_flow_mensual', 'van'];

    private const RELATIVE_STEPS = ['-0.1', '-0.05', '0', '0.05', '0.1'];

    private const POINT_STEPS = ['-0.01', '-0.005', '0', '0.005', '0.01'];

    /** Is the financial engine (block 1) installed? Until it is, the screen says so and computes nothing. */
    public static function available(): bool
    {
        return class_exists(ResidentialInput::class);
    }

    /** Public key of an input (precio_compra…), as the engine names it in its results. */
    public static function key(string $property): string
    {
        return self::FIELDS[$property][0];
    }

    public static function label(string $property): string
    {
        return __('inteligencia_pantallas.inversion.campos.'.self::key($property));
    }

    public static function kind(string $property): string
    {
        return in_array($property, self::RATES, true) ? 'porcentaje' : (in_array($property, self::YEARS, true) ? 'anos' : 'euros');
    }

    /**
     * First inputs from the study's subject (the property file): only what the file really holds, as the user's
     * hypothesis with the file as its source. Everything else stays empty for the user to fill.
     *
     * @param  array<string, mixed>  $subject
     * @return array<string, mixed>
     */
    public static function prefill(array $subject): array
    {
        $from = __('inteligencia_pantallas.inversion.fuente_ficha');
        $entry = fn (float $value): array => ['valor' => (string) round($value, 2), 'procedencia' => 'hipotesis_usuario', 'fuente' => $from, 'fecha' => null];
        $inputs = [];
        if (is_numeric($subject['precio'] ?? null)) {
            $inputs[self::key('purchasePrice')] = $entry((float) $subject['precio']);
        }
        if (is_numeric($subject['ibi_anual'] ?? null)) {
            $inputs[self::key('ibi')] = $entry((float) $subject['ibi_anual']);
        }
        if (is_numeric($subject['comunidad_mensual'] ?? null)) {
            $inputs[self::key('communityFees')] = $entry((float) $subject['comunidad_mensual'] * 12);
        }
        if (is_numeric($subject['alquiler_mensual'] ?? null)) {
            $inputs[self::key('monthlyRent')] = $entry((float) $subject['alquiler_mensual']);
        }

        return ['operacion_fiscal' => 'segunda_mano', 'vivienda_habitual' => false, 'entradas' => $inputs, 'objetivo' => ['metrica' => 'tir', 'valor' => null]];
    }

    /**
     * The engine's input. Every missing value is named in one InvalidFinanceInput, a wrong one on its own, in words the user can read.
     *
     * @param  array<string, mixed>  $investment
     */
    public static function input(array $investment): ResidentialInput
    {
        $inputs = (array) ($investment['entradas'] ?? []);
        $traced = [];
        $missing = [];
        foreach (self::FIELDS as $property => [$key]) {
            $entry = (array) ($inputs[$key] ?? []);
            $raw = str_replace(',', '.', trim((string) ($entry['valor'] ?? '')));
            if ($raw === '') {
                if (in_array($property, self::OPTIONAL, true)) {
                    continue;
                }
                $missing[] = '«'.self::label($property).'»';

                continue;
            }
            if (! is_numeric($raw)) {
                throw new InvalidFinanceInput(__('inteligencia_pantallas.inversion.no_numero', ['campo' => self::label($property)]));
            }
            $value = match (self::kind($property)) {
                'porcentaje' => Rate::percent($raw),
                'anos' => (int) $raw,
                default => Money::euros(number_format((float) $raw, 2, '.', '')),
            };
            $provenance = Provenance::tryFrom((string) ($entry['procedencia'] ?? '')) ?? Provenance::UserAssumption;
            $source = filled($entry['fuente'] ?? null) ? (string) $entry['fuente'] : null;
            $date = filled($entry['fecha'] ?? null) ? substr((string) $entry['fecha'], 0, 10) : null;
            $traced[$property] = new Traced($value, $provenance, $source, $date);
        }
        if ($missing !== []) {
            throw new InvalidFinanceInput(__('inteligencia_pantallas.inversion.falta', ['campos' => implode(', ', $missing)]));
        }

        return new ResidentialInput(...[
            ...$traced,
            'transactionType' => TransactionType::tryFrom((string) ($investment['operacion_fiscal'] ?? '')) ?? TransactionType::SecondHand,
            'taxPolicy' => new ComunitatValencianaTaxes(),
            'habitualResidence' => (bool) ($investment['vivienda_habitual'] ?? false),
        ]);
    }

    /**
     * Base case, scenarios, sensitivity and maximum price, as stored in the study's result.
     *
     * @param  array<string, mixed>  $investment
     * @return array<string, mixed>
     */
    public static function analyze(array $investment): array
    {
        $input = self::input($investment);
        $base = (new ResidentialMethodology())->analyze($input)->toArray();
        unset($base['financiacion']['cuadro']);   // 12 rows a year: recomputed from the inputs when a document needs it
        $sensitivity = new Sensitivity();
        $metrics = [OutputMetric::Irr, OutputMetric::NetYield, OutputMetric::MonthlyCashFlow];
        $target = (array) ($investment['objetivo'] ?? []);
        $metric = OutputMetric::tryFrom((string) ($target['metrica'] ?? ''));
        $targetValue = str_replace(',', '.', trim((string) ($target['valor'] ?? '')));
        $maxPrice = null;
        if ($metric !== null && is_numeric($targetValue)) {
            $maxPrice = (new MaxPurchasePrice())->solve($input, $metric, $metric->isRatio() ? (string) ((float) $targetValue / 100) : number_format((float) $targetValue, 2, '.', ''))->toArray();
        }

        return [
            'base' => $base,
            'escenarios' => ScenarioAnalysis::run($input)->toArray(),
            'sensibilidad' => [
                $sensitivity->oneWay($input, Variable::PurchasePrice, self::RELATIVE_STEPS, $metrics),
                $sensitivity->oneWay($input, Variable::MonthlyRent, self::RELATIVE_STEPS, $metrics),
                $sensitivity->oneWay($input, Variable::InterestRate, self::POINT_STEPS, $metrics),
            ],
            'precio_maximo' => $maxPrice,
        ];
    }

    /** Same keys and order as ResidentialInput::FIELDS (kept here so the screen renders without the engine). */
    private const FIELDS = [
        'purchasePrice' => ['precio_compra'], 'referenceValue' => ['valor_referencia'], 'notaryFees' => ['notaria'], 'registryFees' => ['registro'],
        'gestoriaFees' => ['gestoria'], 'otherPurchaseCosts' => ['otros_gastos_compra'], 'renovationCost' => ['reforma'], 'loanToValue' => ['financiacion_porcentaje'],
        'loanInterestRate' => ['tipo_interes'], 'loanTermYears' => ['plazo_prestamo_anos'], 'loanOpeningFeeRate' => ['comision_apertura'], 'monthlyRent' => ['renta_mensual'],
        'vacancyRate' => ['vacancia'], 'ibi' => ['ibi'], 'communityFees' => ['comunidad'], 'insurance' => ['seguro'], 'maintenance' => ['mantenimiento'],
        'managementFeeRate' => ['gestion_alquiler'], 'rentGrowthRate' => ['crecimiento_renta'], 'costGrowthRate' => ['crecimiento_gastos'], 'holdingYears' => ['anos_tenencia'],
        'resalePrice' => ['precio_reventa'], 'saleCostsRate' => ['gastos_venta'], 'discountRate' => ['tasa_descuento'],
    ];
}
