<?php

declare(strict_types=1);

namespace App\Intelligence\Analytics\Finance\Residential;

use App\Intelligence\Analytics\Finance\InvalidFinanceInput;
use App\Intelligence\Analytics\Finance\OutputMetric;
use App\Intelligence\Analytics\Finance\Provenance;

/**
 * Tablas de sensibilidad: cómo cambian las métricas al mover una o dos entradas.
 *
 * Cada celda es un análisis completo con la entrada movida (no una aproximación
 * lineal). Las celdas que no tienen valor (TIR múltiple, capital aportado nulo…)
 * salen como null.
 */
final class Sensitivity
{
    public const string SOURCE = 'Análisis de sensibilidad';

    public const int MAX_STEPS = 21;

    public function __construct(private readonly ResidentialMethodology $methodology = new ResidentialMethodology()) {}

    /**
     * Una variable: una fila por variación, una columna por métrica.
     *
     * @param  list<string>  $deltas  Variaciones («-0.1», «0», «0.1»…).
     * @param  list<OutputMetric>  $metrics
     * @return array{variable: string, variable_texto: string, relativa: bool, filas: list<array{variacion: string, valores: array<string, ?string>}>}
     */
    public function oneWay(ResidentialInput $input, Variable $variable, array $deltas, array $metrics): array
    {
        self::checkSteps($deltas);
        $rows = [];

        foreach ($deltas as $delta) {
            $result = $this->methodology->analyze($variable->apply($input, $delta, Provenance::SystemEstimate, self::SOURCE));
            $values = [];

            foreach ($metrics as $metric) {
                $values[$metric->value] = $result->metric($metric)?->toString();
            }

            $rows[] = ['variacion' => $delta, 'valores' => $values];
        }

        return [
            'variable' => $variable->value,
            'variable_texto' => $variable->label(),
            'relativa' => $variable->isRelative(),
            'filas' => $rows,
        ];
    }

    /**
     * Dos variables: matriz filas × columnas con una métrica.
     *
     * @param  list<string>  $rowDeltas
     * @param  list<string>  $columnDeltas
     * @return array{metrica: string, filas: string, columnas: string, variaciones_filas: list<string>, variaciones_columnas: list<string>, valores: list<list<?string>>}
     */
    public function twoWay(ResidentialInput $input, Variable $rows, array $rowDeltas, Variable $columns, array $columnDeltas, OutputMetric $metric): array
    {
        if ($rows === $columns) {
            throw new InvalidFinanceInput('Elige dos variables distintas para la tabla de doble entrada.');
        }

        self::checkSteps($rowDeltas);
        self::checkSteps($columnDeltas);
        $matrix = [];

        foreach ($rowDeltas as $rowDelta) {
            $line = [];
            $rowInput = $rows->apply($input, $rowDelta, Provenance::SystemEstimate, self::SOURCE);

            foreach ($columnDeltas as $columnDelta) {
                $cellInput = $columns->apply($rowInput, $columnDelta, Provenance::SystemEstimate, self::SOURCE);
                $line[] = $this->methodology->analyze($cellInput)->metric($metric)?->toString();
            }

            $matrix[] = $line;
        }

        return [
            'metrica' => $metric->value,
            'filas' => $rows->value,
            'columnas' => $columns->value,
            'variaciones_filas' => $rowDeltas,
            'variaciones_columnas' => $columnDeltas,
            'valores' => $matrix,
        ];
    }

    /**
     * @param  list<string>  $deltas
     */
    private static function checkSteps(array $deltas): void
    {
        if ($deltas === [] || count($deltas) > self::MAX_STEPS) {
            throw new InvalidFinanceInput('Indica entre 1 y '.self::MAX_STEPS.' variaciones.');
        }
    }
}
