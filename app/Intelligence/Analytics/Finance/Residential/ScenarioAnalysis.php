<?php

declare(strict_types=1);

namespace App\Intelligence\Analytics\Finance\Residential;

use App\Intelligence\Analytics\Finance\OutputMetric;

/** Los tres escenarios de una misma inversión. */
final readonly class ScenarioAnalysis
{
    /**
     * @param  array<string, ResidentialResult>  $results  Clave de {@see Scenario}.
     */
    public function __construct(
        public ScenarioSet $set,
        public array $results,
    ) {}

    public static function run(ResidentialInput $input, ?ScenarioSet $set = null, ?ResidentialMethodology $methodology = null): self
    {
        $set ??= ScenarioSet::standard();
        $methodology ??= new ResidentialMethodology();
        $results = [];

        foreach (Scenario::cases() as $scenario) {
            $results[$scenario->value] = $methodology->analyze($set->apply($input, $scenario));
        }

        return new self($set, $results);
    }

    public function for(Scenario $scenario): ResidentialResult
    {
        return $this->results[$scenario->value];
    }

    /**
     * Tabla resumen: métrica => escenario => valor.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $table = [];

        foreach (OutputMetric::cases() as $metric) {
            foreach (Scenario::cases() as $scenario) {
                $table[$metric->value][$scenario->value] = $this->for($scenario)->metric($metric)?->toString();
            }
        }

        return [
            'variaciones' => $this->set->toArray(),
            'resumen' => $table,
            'huellas' => array_map(fn (ResidentialResult $result): string => $result->fingerprint(), $this->results),
        ];
    }
}
