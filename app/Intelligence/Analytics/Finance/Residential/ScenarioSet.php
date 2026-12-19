<?php

declare(strict_types=1);

namespace App\Intelligence\Analytics\Finance\Residential;

use App\Intelligence\Analytics\Finance\InvalidFinanceInput;
use App\Intelligence\Analytics\Finance\Provenance;

/**
 * Cómo se mueven las entradas en los escenarios pesimista y optimista. El base
 * es la entrada tal cual.
 */
final readonly class ScenarioSet
{
    public const string STANDARD_SOURCE = 'Convención de escenarios de CLARTO v1 (no es un dato de mercado; ajústala en cada estudio)';

    /**
     * @param  array<string, string>  $pessimistic  Clave de {@see Variable} => variación.
     * @param  array<string, string>  $optimistic
     */
    public function __construct(
        public array $pessimistic,
        public array $optimistic,
        public Provenance $provenance,
        public string $source,
    ) {
        foreach ([...array_keys($pessimistic), ...array_keys($optimistic)] as $key) {
            if (Variable::tryFrom((string) $key) === null) {
                throw new InvalidFinanceInput("«{$key}» no es una variable de escenario.");
            }
        }
    }

    /**
     * Convención por defecto, marcada como estimación del sistema. Pesimista: renta
     * −10 %, vacancia +5 puntos, reforma +20 %, reventa −10 %, interés +1 punto.
     * Optimista: renta +5 %, vacancia −2 puntos, reforma −5 %, reventa +5 %, interés −0,5 puntos.
     */
    public static function standard(): self
    {
        return new self(
            pessimistic: [
                Variable::MonthlyRent->value => '-0.10',
                Variable::VacancyRate->value => '0.05',
                Variable::RenovationCost->value => '0.20',
                Variable::ResalePrice->value => '-0.10',
                Variable::InterestRate->value => '0.01',
            ],
            optimistic: [
                Variable::MonthlyRent->value => '0.05',
                Variable::VacancyRate->value => '-0.02',
                Variable::RenovationCost->value => '-0.05',
                Variable::ResalePrice->value => '0.05',
                Variable::InterestRate->value => '-0.005',
            ],
            provenance: Provenance::SystemEstimate,
            source: self::STANDARD_SOURCE,
        );
    }

    public function apply(ResidentialInput $input, Scenario $scenario): ResidentialInput
    {
        $changes = match ($scenario) {
            Scenario::Base => [],
            Scenario::Pessimistic => $this->pessimistic,
            Scenario::Optimistic => $this->optimistic,
        };

        foreach ($changes as $key => $delta) {
            $input = Variable::from((string) $key)->apply($input, $delta, $this->provenance, "Escenario {$scenario->label()}: {$this->source}");
        }

        return $input;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'pesimista' => $this->pessimistic,
            'optimista' => $this->optimistic,
            'procedencia' => $this->provenance->value,
            'fuente' => $this->source,
        ];
    }
}
