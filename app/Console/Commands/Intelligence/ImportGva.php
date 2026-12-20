<?php

declare(strict_types=1);

namespace App\Console\Commands\Intelligence;

use App\Intelligence\Data\Models\Indicator;
use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * Generalitat Valenciana open data (dadesobertes.gva.es, CKAN API, CC BY 4.0), #220:
 *
 *  - Registro de Fianzas de Arrendamientos Urbanos, one dataset per year («viv-reg-fia-AAAA», monthly update): one row
 *    per deposit (municipality, postcode, amount). The legal deposit for a dwelling is one month's rent (LAU art. 36.1),
 *    so per municipality and postcode and year it gives the number of new contracts and the mean and median deposit,
 *    which is the monthly rent of the contracts signed that year. Deposits under 100 € or over 10.000 € are left out
 *    (not a month of a dwelling's rent). The current year is partial until it ends.
 *  - Registro de Turismo, tourist dwellings («tur-gestur-vt», daily): stock of registered dwellings and their places per
 *    municipality and postcode, one row per month (the month of the run), so the series shows how it changes.
 *
 * First run (or --desde): every yearly deposit dataset from that year; afterwards the current and the previous year,
 * which may still be revised. Personal data in the files (names, addresses) are not stored: only the aggregates.
 */
final class ImportGva extends OfficialImport
{
    public const API = 'https://dadesobertes.gva.es/api/3/action/package_show?id=';

    public const DEPOSITS = 'viv-reg-fia-';

    public const TOURIST = 'tur-gestur-vt';

    public const FIRST_YEAR = 2020;

    private const DEPOSIT_RANGE = [100.0, 10000.0];

    protected $signature = 'clarto:inteligencia-gva {--desde= : Primer año de fianzas a cargar (por omisión, todos la primera vez y luego los dos últimos)}';

    protected $description = 'Importa de los datos abiertos de la GVA las fianzas de alquiler (rentas por municipio y CP) y las viviendas turísticas';

    protected function sourceKey(): string
    {
        return 'gva';
    }

    protected function import(): string
    {
        $today = CarbonImmutable::today();
        $loaded = Indicator::query()->whereNull('team_id')->where('source_id', $this->source->id)->where('indicador', 'fianzas_depositadas')->exists();
        $from = (int) ($this->option('desde') ?: ($loaded ? $today->year - 1 : self::FIRST_YEAR));

        $rows = [];
        $years = [];
        for ($year = $from; $year <= $today->year; $year++) {
            $csv = $this->resource(self::DEPOSITS.$year, $year === $today->year || $year === $today->year - 1);
            if ($csv === null) {
                continue;
            }
            array_push($rows, ...$this->deposits($csv, (string) $year, $year === $today->year));
            $years[] = $year;
        }
        if ($years === []) {
            throw new RuntimeException('No se ha encontrado ningún conjunto de fianzas «'.self::DEPOSITS."AAAA» desde {$from}.");
        }
        $tourist = $this->tourist((string) $this->resource(self::TOURIST, true), $today->format('Y-m'));
        $this->store([...$rows, ...$tourist], $today);

        return sprintf('GVA: fianzas %s y viviendas turísticas a %s; %s.', implode(', ', $years), $today->format('m/Y'), $this->countsText());
    }

    /**
     * Reads the CSV of a dataset (CKAN package_show → its CSV resource). A dataset that does not exist yet (next year's)
     * is null unless $required.
     */
    private function resource(string $dataset, bool $required): ?string
    {
        try {
            $package = $this->fetchJson(self::API.$dataset, 60);
        } catch (RuntimeException $e) {
            if ($required) {
                throw $e;
            }

            return null;
        }
        $csv = collect((array) ($package['result']['resources'] ?? []))->first(fn (array $r): bool => strtoupper((string) ($r['format'] ?? '')) === 'CSV');
        if ($csv === null || ! filled($csv['url'] ?? null)) {
            throw new RuntimeException("El conjunto «{$dataset}» ya no publica un CSV (formato cambiado).");
        }

        return $this->fetch((string) $csv['url'], 600);
    }

    /**
     * @return list<array{0: string, 1: string, 2: string, 3: string, 4: float, 5: string, 6: int|null, 7: string}>
     */
    private function deposits(string $csv, string $year, bool $partial): array
    {
        $groups = [];
        $read = 0;
        foreach (self::csv($csv, ['cod_provincia', 'cod_municipio', 'cp', 'importe_fianza']) as $r) {
            $read++;
            $amount = (float) str_replace(',', '.', (string) $r['importe_fianza']);
            $province = str_pad(trim((string) $r['cod_provincia']), 2, '0', STR_PAD_LEFT);
            $town = $province.str_pad(trim((string) $r['cod_municipio']), 3, '0', STR_PAD_LEFT);
            $cp = trim((string) $r['cp']);
            if (! preg_match('/^\d{5}$/', $town)) {
                continue;
            }
            $ok = $amount >= self::DEPOSIT_RANGE[0] && $amount <= self::DEPOSIT_RANGE[1];
            $groups['municipio'][$town][] = $ok ? $amount : null;
            if (preg_match('/^\d{5}$/', $cp) && str_starts_with($cp, $province)) {
                $groups['cp'][$cp][] = $ok ? $amount : null;
            }
        }
        if ($read < 100 || count($groups['municipio'] ?? []) < 20) {
            throw new RuntimeException("Fianzas {$year}: {$read} filas en ".count($groups['municipio'] ?? []).' municipios; el fichero no tiene el formato esperado.');
        }

        $method = 'GVA, Registro de Fianzas de Arrendamientos Urbanos (vivienda, régimen general), año '.$year.($partial ? ' en curso (parcial)' : '');
        $rent = ' La fianza de una vivienda es una mensualidad (LAU art. 36.1): equivale a la renta mensual. Sin fianzas < 100 € ni > 10.000 €.';
        $out = [];
        foreach ($groups as $scope => $codes) {
            foreach ($codes as $code => $amounts) {
                $out[] = ['fianzas_depositadas', $scope, (string) $code, $year, (float) count($amounts), 'contratos', count($amounts), $method.': contratos de alquiler con fianza depositada.'];
                $valid = array_values(array_filter($amounts, fn (?float $a): bool => $a !== null));
                if (count($valid) < self::MIN_SAMPLE) {
                    continue;
                }
                sort($valid);
                $out[] = ['renta_mediana_fianzas', $scope, (string) $code, $year, round(self::median($valid), 2), '€/mes', count($valid), $method.': mediana de la fianza.'.$rent];
                $out[] = ['renta_media_fianzas', $scope, (string) $code, $year, round(array_sum($valid) / count($valid), 2), '€/mes', count($valid), $method.': media de la fianza.'.$rent];
            }
        }

        return $out;
    }

    /**
     * @return list<array{0: string, 1: string, 2: string, 3: string, 4: float, 5: string, 6: int|null, 7: string}>
     */
    private function tourist(string $csv, string $month): array
    {
        $count = $places = [];
        $read = 0;
        foreach (self::csv($csv, ['cod_provincia', 'cod_municipio', 'cp', 'plazas_totales']) as $r) {
            $province = str_pad(trim((string) $r['cod_provincia']), 2, '0', STR_PAD_LEFT);
            $town = $province.str_pad(trim((string) $r['cod_municipio']), 3, '0', STR_PAD_LEFT);
            if (! preg_match('/^\d{5}$/', $town)) {
                continue;
            }
            $read++;
            $cp = trim((string) $r['cp']);
            $scopes = ['municipio' => $town] + (preg_match('/^\d{5}$/', $cp) && str_starts_with($cp, $province) ? ['cp' => $cp] : []);
            foreach ($scopes as $scope => $code) {
                $count[$scope][$code] = ($count[$scope][$code] ?? 0) + 1;
                $places[$scope][$code] = ($places[$scope][$code] ?? 0) + (int) $r['plazas_totales'];
            }
        }
        if ($read < 100) {
            throw new RuntimeException("Viviendas turísticas: solo {$read} filas; el fichero no tiene el formato esperado.");
        }
        $method = "GVA, Registro de Turismo de la Comunitat Valenciana: viviendas de uso turístico inscritas a {$month}";
        $out = [];
        foreach ($count as $scope => $codes) {
            foreach ($codes as $code => $n) {
                $out[] = ['viviendas_turisticas', $scope, (string) $code, $month, (float) $n, 'viviendas', $n, $method.'.'];
                $out[] = ['plazas_turisticas', $scope, (string) $code, $month, (float) $places[$scope][$code], 'plazas', $n, $method.': plazas totales.'];
            }
        }

        return $out;
    }

    /**
     * Rows of a «;» CSV with a header (UTF-8 or Windows-1252), as name => value; the named columns must be there.
     *
     * @param  list<string>  $required
     * @return \Generator<int, array<string, string>>
     */
    private static function csv(string $csv, array $required): \Generator
    {
        $csv = (string) preg_replace('/^\xEF\xBB\xBF/', '', $csv);
        if (! mb_check_encoding($csv, 'UTF-8')) {
            $csv = (string) mb_convert_encoding($csv, 'UTF-8', 'Windows-1252');
        }
        $stream = fopen('php://temp', 'r+b') ?: throw new RuntimeException('Sin memoria temporal para leer el CSV.');
        fwrite($stream, $csv);
        rewind($stream);
        $head = array_map(fn (?string $h): string => strtolower(trim((string) $h)), fgetcsv($stream, null, ';', '"', '') ?: []);
        if (($missing = array_diff($required, $head)) !== []) {
            throw new RuntimeException('Faltan columnas en el CSV: '.implode(', ', $missing).' (formato cambiado).');
        }
        $width = count($head);
        while (($cells = fgetcsv($stream, null, ';', '"', '')) !== false) {
            if ($cells === [null]) {
                continue;
            }
            yield array_combine($head, array_slice(array_pad(array_map('strval', $cells), $width, ''), 0, $width));
        }
        fclose($stream);
    }
}
