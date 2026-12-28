<?php

declare(strict_types=1);

namespace App\Transfers\Fees;

use App\Albaranes\AlbaranLine;
use App\Intelligence\Analytics\Finance\Money;
use App\Intelligence\Analytics\Finance\Rate;

/**
 * What a fee schedule must meet before anything is calculated with it. Amounts and percentages are decimal strings:
 *
 * iva, vigencia_dias
 * A.tramos[]: hasta, fijo, porcentaje, sobre (exceso = over the previous limit | total), minimo
 * B.tramos[]: hasta, desde
 * C.niveles[]: clave, nombre, desde (null = priced by hand)
 * suplementos[]: clave, nombre, tipo (fijo | porcentaje), valor, modalidades
 * hitos.{A,B,C}[]: nombre, porcentaje · servicios.{A,B}.{vendedor,comprador}[] · servicios.C[] · exclusiones.{A,B,C}[]
 */
final class TariffRules
{
    public const MODALITIES = ['A', 'B', 'C'];

    /**
     * What is wrong with it, in words. Empty when it can be used.
     *
     * @param  array<string, mixed>  $valores
     * @return list<string>
     */
    public static function problems(array $valores): array
    {
        $problems = [];
        $say = function (string $key, array $replace = []) use (&$problems): void {
            $problems[] = (string) __('traspasos_motivos.tarifa.'.$key, $replace);
        };

        if (! in_array((string) self::scalar($valores['iva'] ?? null), array_map(strval(...), AlbaranLine::VAT_RATES), true)) {
            $say('iva');
        }
        $days = (string) self::scalar($valores['vigencia_dias'] ?? null);
        if (preg_match('/^\d{1,3}$/D', $days) !== 1 || (int) $days < 1 || (int) $days > 365) {
            $say('vigencia');
        }
        foreach (['A', 'B'] as $modality) {
            self::brackets($modality, self::rows($valores[$modality]['tramos'] ?? null), $say);
        }

        $levels = self::rows($valores['C']['niveles'] ?? null);
        if ($levels === [] || ! self::named($levels)) {
            $say('niveles');
        }
        foreach ($levels as $level) {
            if (($level['desde'] ?? null) !== null && ! self::isAmount($level['desde'])) {
                $say('nivel_importe', ['nombre' => (string) self::scalar($level['nombre'] ?? null)]);
            }
        }

        $supplements = self::rows($valores['suplementos'] ?? []);
        if (! is_array($valores['suplementos'] ?? []) || ! self::named($supplements)) {
            $say('suplementos');
        }
        foreach ($supplements as $supplement) {
            $value = $supplement['valor'] ?? null;
            $for = $supplement['modalidades'] ?? null;
            $valid = match ($supplement['tipo'] ?? null) {
                'fijo' => self::isAmount($value),
                'porcentaje' => self::isPercent($value),
                default => false,
            };
            if (! $valid || ! self::texts($for) || $for === [] || array_diff($for, self::MODALITIES) !== []) {
                $say('suplemento', ['nombre' => (string) self::scalar($supplement['nombre'] ?? null)]);
            }
        }

        foreach (self::MODALITIES as $modality) {
            $sum = Rate::zero();
            $valid = true;
            foreach (self::rows($valores['hitos'][$modality] ?? null) as $milestone) {
                $valid = $valid && filled(self::scalar($milestone['nombre'] ?? null)) && self::isPercent($milestone['porcentaje'] ?? null);
                $sum = $valid ? $sum->plus(Rate::percent($milestone['porcentaje'])) : $sum;
            }
            if (! $valid || ! $sum->equals(Rate::percent('100'))) {
                $say('hitos', ['modalidad' => $modality]);
            }
            $services = $valores['servicios'][$modality] ?? [];
            $lists = $modality === 'C' ? [$services] : [$services['vendedor'] ?? [], $services['comprador'] ?? []];
            if (! array_all([...$lists, $valores['exclusiones'][$modality] ?? []], fn (mixed $list): bool => self::texts($list))) {
                $say('servicios', ['modalidad' => $modality]);
            }
        }

        return $problems;
    }

    /** «1234» or «1234.50»: never a sign, an exponent, a thousands separator or a third decimal, and under 1,000 million. */
    public static function isAmount(mixed $value): bool
    {
        return preg_match('/^\d{1,9}(\.\d{1,2})?$/D', (string) self::scalar($value)) === 1;
    }

    /** From 0 to 100, with up to four decimals. */
    public static function isPercent(mixed $value): bool
    {
        $text = (string) self::scalar($value);

        return preg_match('/^\d{1,3}(\.\d{1,4})?$/D', $text) === 1 && ! Rate::percent($text)->isGreaterThan('1');
    }

    /**
     * Each one ends above the previous one and the last one has no end.
     *
     * @param  list<array<mixed>>  $brackets
     * @param  callable(string, array<string, string|int>): void  $say
     */
    private static function brackets(string $modality, array $brackets, callable $say): void
    {
        if ($brackets === []) {
            $say('sin_tramos', ['modalidad' => $modality]);
        }
        $previous = Money::zero();
        foreach ($brackets as $i => $bracket) {
            $where = ['modalidad' => $modality, 'tramo' => $i + 1];
            $limit = $bracket['hasta'] ?? null;
            if ($i === count($brackets) - 1) {
                if ($limit !== null) {
                    $say('ultimo_abierto', $where);
                }
            } elseif (! self::isAmount($limit) || ! Money::euros($limit)->isGreaterThan($previous)) {
                $say('limite', $where);
            } else {
                $previous = Money::euros($limit);
            }
            $amounts = $modality === 'A' ? [$bracket['fijo'] ?? null, $bracket['minimo'] ?? null] : [$bracket['desde'] ?? ''];
            if (! array_all($amounts, fn (mixed $amount): bool => $amount === null || self::isAmount($amount))) {
                $say('importe', $where);
            }
            if ($modality !== 'A') {
                continue;
            }
            $percent = $bracket['porcentaje'] ?? null;
            if ($percent === null ? ($bracket['fijo'] ?? null) === null : (! self::isPercent($percent) || ! in_array($bracket['sobre'] ?? null, ['exceso', 'total'], true))) {
                $say('porcentaje', $where);
            }
        }
    }

    /** @return list<array<mixed>> */
    private static function rows(mixed $value): array
    {
        return is_array($value) ? array_map(fn (mixed $row): array => is_array($row) ? $row : [], array_values($value)) : [];
    }

    private static function scalar(mixed $value): int|string|null
    {
        return is_int($value) || is_string($value) ? $value : null;
    }

    /** @phpstan-assert-if-true array<string> $value */
    private static function texts(mixed $value): bool
    {
        return is_array($value) && array_all($value, fn (mixed $text): bool => is_string($text));
    }

    /**
     * Every row has a name and a key of its own.
     *
     * @param  list<array<mixed>>  $rows
     */
    private static function named(array $rows): bool
    {
        $keys = [];
        foreach ($rows as $row) {
            $key = $row['clave'] ?? null;
            if (! is_string($key) || preg_match('/^[a-z][a-z0-9_-]{0,39}$/D', $key) !== 1 || in_array($key, $keys, true) || blank(self::scalar($row['nombre'] ?? null))) {
                return false;
            }
            $keys[] = $key;
        }

        return true;
    }
}
