<?php

declare(strict_types=1);

namespace App\Console\Commands\Intelligence;

use App\Valuations\InHouseEstimator;
use App\Valuations\Municipalities;
use App\Valuations\Provinces;
use App\Valuations\Xls;
use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * MIVAU appraised value of free housing, straight from the ministry's statistical bulletin (cdn.transportes.gob.es,
 * Excel 97-2003; reuse authorised, Ley 37/2007), #220, every quarter published:
 *
 *  - 35103500: municipalities over 25.000 inhabitants, one sheet per quarter since 2005 (total, up to 5 years old and
 *    older, with the number of appraisals);
 *  - 35101000 and 35103000: value and number of appraisals per province, every quarter since 1995.
 *
 * Municipality names go to INE codes with the spelling the free valuation already matched (precios.json, read only), then
 * with any official spelling inside the province; a name that matches nothing is listed and skipped. The free valuation's
 * own snapshot (clarto:valoraciones-datos) is not touched.
 */
final class ImportMivau extends OfficialImport
{
    public const BASE = 'https://cdn.transportes.gob.es/estadistica/BoletinOnline2/';

    public const MUNICIPALITIES = '35103500';

    public const PROVINCE_VALUES = '35101000';

    public const PROVINCE_COUNTS = '35103000';

    /** indicator => [column text in the header, «total» for the plain value] */
    private const AGES = ['valor_tasado' => 'total', 'valor_tasado_hasta_5_anos' => 'hasta cinco', 'valor_tasado_mas_5_anos' => 'con más de cinco'];

    private const METHOD = 'MIVAU, valor tasado medio de vivienda libre (tabla %s)%s.';

    protected $signature = 'clarto:inteligencia-mivau';

    protected $description = 'Importa del MIVAU el valor tasado por municipio (> 25.000 hab.) y provincia, todos los trimestres publicados';

    /** @var list<string> */
    private array $unmatched = [];

    /** @var array<string, string|null> name|province => INE code, within one run */
    private array $resolved = [];

    protected function sourceKey(): string
    {
        return 'mivau';
    }

    protected function import(): string
    {
        $this->unmatched = $this->resolved = [];
        $towns = $this->municipalities(Xls::read($this->fetch(self::BASE.self::MUNICIPALITIES.'.xls', 300)));
        $values = $this->quarters(Xls::read($this->fetch(self::BASE.self::PROVINCE_VALUES.'.xls')));
        $counts = $this->quarters(Xls::read($this->fetch(self::BASE.self::PROVINCE_COUNTS.'.xls')));
        $last = max(array_keys($values) ?: ['']);
        if (count($values[$last] ?? []) < 50) {
            throw new RuntimeException('MIVAU provincias: '.count($values[$last] ?? []).' provincias en el último trimestre; se esperaban 50 (formato cambiado).');
        }
        $provinces = [];
        foreach ($values as $period => $byProvince) {
            foreach ($byProvince as $code => $value) {
                $provinces[] = ['valor_tasado', 'provincia', $code, $period, $value, '€/m²', isset($counts[$period][$code]) ? (int) $counts[$period][$code] : null, sprintf(self::METHOD, self::PROVINCE_VALUES, '')];
            }
        }
        $this->store([...$towns, ...$provinces], CarbonImmutable::today());
        foreach (array_slice($this->unmatched, 0, 20) as $name) {
            $this->warn("Sin código INE: {$name}");
        }

        return sprintf('MIVAU: valor tasado municipal hasta %s (%d municipios) y provincial hasta %s; %s%s.', max(array_column($towns, 3)), count(array_unique(array_column($towns, 2))),
            $last, $this->countsText(), $this->unmatched === [] ? '' : '; '.count($this->unmatched).' nombres sin código INE');
    }

    /**
     * @param  array<string, array<int, array<int, mixed>>>  $sheets
     * @return list<array{0: string, 1: string, 2: string, 3: string, 4: float, 5: string, 6: int|null, 7: string}>
     */
    private function municipalities(array $sheets): array
    {
        $quarters = array_filter(array_keys($sheets), fn (string $n): bool => (bool) preg_match('/^T[1-4]A\d{4}$/', $n));
        if ($quarters === []) {
            throw new RuntimeException(self::MUNICIPALITIES.': sin hojas trimestrales «T1A2026» (formato cambiado).');
        }
        $known = $this->knownNames();
        $out = [];
        $matchedLast = 0;
        $latest = max(array_map(fn (string $n): string => substr($n, 3).$n[1], $quarters));
        foreach ($quarters as $sheet) {
            $rows = $sheets[$sheet];
            $period = substr($sheet, 3).'-Q'.$sheet[1];
            $header = collect($rows)->search(fn (array $cells): bool => in_array('Municipio', array_map(fn ($v): string => trim((string) $v), $cells), true));
            if ($header === false) {
                throw new RuntimeException(self::MUNICIPALITIES." {$sheet}: sin cabecera «Municipio» (formato cambiado).");
            }
            $labels = array_map(fn ($v): string => trim((string) $v), $rows[$header]);
            $provinceCol = array_search('Provincia', $labels, true);
            $townCol = array_search('Municipio', $labels, true);
            $columns = [];
            foreach (self::AGES as $indicator => $text) {
                $found = array_keys(array_filter(($rows[$header + 1] ?? []), fn ($v): bool => str_contains(mb_strtolower((string) $v), $text)));
                if (count($found) >= 2) {
                    $columns[$indicator] = [$found[0], $found[1]];   // value, number of appraisals
                }
            }
            if (! isset($columns['valor_tasado'])) {
                throw new RuntimeException(self::MUNICIPALITIES." {$sheet}: sin columnas «Total» (formato cambiado).");
            }
            $label = null;
            foreach ($rows as $r => $cells) {
                $name = trim((string) ($cells[$townCol] ?? ''));
                $label = trim((string) ($cells[$provinceCol] ?? '')) ?: $label;
                if ($r <= $header + 2 || $name === '' || ! is_numeric($cells[$columns['valor_tasado'][0]] ?? null)) {
                    continue;
                }
                $ine = $this->ine($name, (string) $label, $known);
                if ($ine === null) {
                    continue;
                }
                $matchedLast += substr($sheet, 3).$sheet[1] === $latest ? 1 : 0;
                foreach ($columns as $indicator => [$value, $count]) {
                    if (is_numeric($cells[$value] ?? null)) {
                        $out[] = [$indicator, 'municipio', $ine, $period, (float) $cells[$value], '€/m²', is_numeric($cells[$count] ?? null) ? (int) $cells[$count] : null,
                            sprintf(self::METHOD, self::MUNICIPALITIES, $indicator === 'valor_tasado' ? '' : ($indicator === 'valor_tasado_hasta_5_anos' ? ', hasta 5 años de antigüedad' : ', más de 5 años de antigüedad'))];
                    }
                }
            }
        }
        if ($matchedLast < 50) {
            throw new RuntimeException(self::MUNICIPALITIES.": solo {$matchedLast} municipios con código INE en el último trimestre; se esperaban 50 o más (formato cambiado).");
        }

        return $out;
    }

    /**
     * Province tables (35101000 / 35103000): sheets of four years, a column per quarter («Año 2026» over «1º», «2º»…).
     *
     * @param  array<string, array<int, array<int, mixed>>>  $sheets
     * @return array<string, array<string, float>> period (2026-Q1) => province code => value
     */
    private function quarters(array $sheets): array
    {
        $out = [];
        foreach ($sheets as $rows) {
            $years = $periods = [];
            foreach ($rows as $cells) {
                foreach ($cells as $c => $v) {
                    if (is_string($v) && preg_match('/A[ñn]o (\d{4})/u', $v, $m)) {
                        $years[$c] = (int) $m[1];
                    } elseif (is_string($v) && preg_match('/^\s*([1-4])º\s*$/u', $v, $m)) {
                        $periods[$c] = (int) $m[1];
                    }
                }
            }
            ksort($years);
            foreach ($periods as $c => $quarter) {
                $year = null;
                foreach ($years as $yc => $y) {
                    $year = $yc <= $c ? $y : $year;
                }
                $periods[$c] = $year === null ? null : "{$year}-Q{$quarter}";
            }
            foreach ($rows as $cells) {
                $label = trim((string) ($cells[1] ?? ''));
                $code = Provinces::code(preg_match('/^(.*?)\s*\((.*?)\s*\)$/u', $label, $m) ? trim($m[2].' '.$m[1]) : $label);
                if ($code === null) {
                    continue;
                }
                foreach ($periods as $c => $period) {
                    if ($period !== null && is_numeric($cells[$c] ?? null)) {
                        $out[$period][$code] = (float) $cells[$c];
                    }
                }
            }
        }
        if ($out === []) {
            throw new RuntimeException('Tabla provincial del MIVAU sin trimestres (formato cambiado).');
        }
        ksort($out);

        return $out;
    }

    /** @return array<string, string> placeKey of the MIVAU spelling the free valuation matched => INE code */
    private function knownNames(): array
    {
        $out = [];
        foreach ((array) (InHouseEstimator::data()['ambitos'] ?? []) as $ine => $area) {
            foreach ((array) ($area['series'] ?? []) as $series) {
                if (($series['fuente'] ?? null) === 'mivau_tasado' && filled($series['nombre_fuente'] ?? null)) {
                    $out[InHouseEstimator::placeKey((string) $series['nombre_fuente'])] = (string) $ine;
                }
            }
        }

        return $out;
    }

    /** @param array<string, string> $known */
    private function ine(string $name, string $province, array $known): ?string
    {
        $id = "{$name}|{$province}";
        if (! array_key_exists($id, $this->resolved)) {
            $this->resolved[$id] = $this->lookup($name, $province, $known);
        }

        return $this->resolved[$id];
    }

    /** @param array<string, string> $known */
    private function lookup(string $name, string $province, array $known): ?string
    {
        $key = InHouseEstimator::placeKey($name);
        $code = Provinces::code(preg_match('/^(.*?)\s*\((.*?)\s*\)$/u', $province, $m) ? trim($m[2].' '.$m[1]) : $province);
        // The sheet writes the province on its capital's row, not on the group's first row («Almuñecar» comes before
        // «Granada»), so the province is a check, not the truth: a name unique in Spain needs no province, a repeated one
        // («Oliva, La» in Las Palmas, «Oliva» in València) must match it.
        $inProvince = fn (?string $ine): ?string => $ine !== null && ($code === null || str_starts_with($ine, $code)) ? $ine : null;
        $hits = fn (?string $code): array => array_map(fn (int|string $c): string => str_pad((string) $c, 5, '0', STR_PAD_LEFT), array_keys(array_filter(Municipalities::ine(),
            fn (string $official, int|string $c): bool => ($code === null || str_starts_with(str_pad((string) $c, 5, '0', STR_PAD_LEFT), $code))
                && in_array($key, array_map(InHouseEstimator::placeKey(...), [$official, ...explode('/', $official)]), true), ARRAY_FILTER_USE_BOTH)));
        $ine = $inProvince($known[$key] ?? null) ?? $inProvince(InHouseEstimator::municipalityCode(null, $name, $code));
        if ($ine === null) {
            $local = $code === null ? [] : $hits($code);
            $national = $hits(null);
            $ine = match (true) {
                count($local) === 1 => $local[0],
                count($national) === 1 => $national[0],
                $national === [] => $known[$key] ?? null,   // a name written its own way («Almazora/Almassora»), known from the snapshot
                default => null,
            };
        }
        if ($ine === null && ! in_array("{$name} ({$province})", $this->unmatched, true)) {
            $this->unmatched[] = "{$name} ({$province})";
        }

        return $ine;
    }
}
