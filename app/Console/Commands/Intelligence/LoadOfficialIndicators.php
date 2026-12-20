<?php

declare(strict_types=1);

namespace App\Console\Commands\Intelligence;

use App\Intelligence\Data\Contracts\Provenance;
use App\Intelligence\Data\Models\Indicator;
use App\Intelligence\Data\Models\Source;
use App\Intelligence\IntelligenceAccess;
use App\Modules\ClartoModules;
use App\Valuations\InHouseEstimator;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * «Inteligencia inmobiliaria» (#185): copies the official series of the valuations' price snapshot
 * (resources/valoraciones/precios.json, refreshed by clarto:valoraciones-datos) into clarto_ii_indicators, with period,
 * scope, sample and licence, so studies can chart their evolution. The snapshot is read through InHouseEstimator::data()
 * and never changed: the free valuation keeps using it as it is.
 *
 *  - MIVAU valor tasado per municipality (all, up to 5 years old, older), with the number of appraisals;
 *  - MIVAU and Registradores per province;
 *  - INE IPV per autonomous community (ambito «ccaa»), every quarter of the snapshot.
 *
 * Idempotent: one row per source, indicator, scope, code and period; a new quarter adds rows, the old ones stay. A row
 * a direct importer (#220: clarto:inteligencia-mivau, -ine, -registradores) obtained after the snapshot is left as it is.
 * Notariado and Fotocasa are not copied: their licences do not allow storing them (Notariado is only read, by hand).
 */
final class LoadOfficialIndicators extends Command
{
    protected $signature = 'clarto:inteligencia-oficiales';

    protected $description = 'Carga en Inteligencia inmobiliaria las series oficiales de la instantánea de precios (MIVAU, INE IPV, Registradores)';

    /** MIVAU per municipality: indicator => [value key, sample key] (antigüedad). */
    private const MIVAU_AGES = [
        'valor_tasado' => ['eur_m2', 'muestras'],
        'valor_tasado_hasta_5_anos' => ['hasta_5_anos', 'muestras_hasta_5_anos'],
        'valor_tasado_mas_5_anos' => ['mas_5_anos', 'muestras_mas_5_anos'],
    ];

    /** @var array<string, int> rows per source: nuevas, actualizadas, sin cambios */
    private array $counts = ['nuevas' => 0, 'actualizadas' => 0, 'sin_cambios' => 0];

    /** @var array<string, int|null> source key => id */
    private array $sources = [];

    public function handle(): int
    {
        ClartoModules::ensureEnabled(IntelligenceAccess::MODULE);
        $this->counts = ['nuevas' => 0, 'actualizadas' => 0, 'sin_cambios' => 0];   // the command object is reused within one process
        $data = InHouseEstimator::data();
        $catalog = (array) ($data['fuentes'] ?? []);
        $obtained = CarbonImmutable::parse((string) ($data['datos']['consulta'] ?? $data['version']))->startOfDay();
        $licence = fn (string $key): ?string => $catalog[$key]['licencia'] ?? null;
        $method = fn (string $key): ?string => isset($catalog[$key]['nombre']) ? mb_strimwidth((string) $catalog[$key]['nombre'], 0, 255) : null;

        foreach ((array) ($data['ambitos'] ?? []) as $ine => $area) {
            foreach ((array) ($area['series'] ?? []) as $series) {
                if (($series['fuente'] ?? null) !== 'mivau_tasado') {
                    continue;
                }
                foreach (self::MIVAU_AGES as $indicator => [$value, $sample]) {
                    if (is_numeric($series[$value] ?? null)) {
                        $this->put('mivau', $indicator, 'municipio', (string) $ine, (string) $series['periodo'], (float) $series[$value], $series[$sample] ?? null, '€/m²', $method('mivau_tasado'), $licence('mivau_tasado'), $obtained);
                    }
                }
            }
        }
        foreach ((array) ($data['provincias'] ?? []) as $code => $province) {
            if (is_numeric($province['mivau']['eur_m2'] ?? null)) {
                $this->put('mivau', 'valor_tasado', 'provincia', (string) $code, (string) $province['mivau']['periodo'], (float) $province['mivau']['eur_m2'], $province['mivau']['muestras'] ?? null, '€/m²', $method('mivau_tasado_provincias'), $licence('mivau_tasado_provincias'), $obtained);
            }
            if (is_numeric($province['registradores']['eur_m2'] ?? null)) {
                $this->put('registradores', 'precio_compraventa', 'provincia', (string) $code, (string) $province['registradores']['periodo'], (float) $province['registradores']['eur_m2'], $province['registradores']['operaciones'] ?? null, '€/m²', $method('registradores_odbl'), $licence('registradores_odbl'), $obtained);
            }
        }
        foreach ((array) ($data['ipv'] ?? []) as $ccaa => $series) {
            foreach ((array) ($series['indices'] ?? []) as $period => $index) {
                $this->put('ine', 'ipv', 'ccaa', (string) $ccaa, (string) $period, (float) $index, null, 'índice (2015 = 100)', trim(($method('ine_ipv') ?? 'INE IPV').' · serie '.($series['serie'] ?? '')), $licence('ine_ipv'), $obtained);
            }
        }

        $this->info(sprintf('Series oficiales de la instantánea %s: %d nuevas, %d actualizadas, %d sin cambios.',
            $data['version'] ?? '¿?', $this->counts['nuevas'], $this->counts['actualizadas'], $this->counts['sin_cambios']));

        return self::SUCCESS;
    }

    /** «2026T2» → «2026-Q2» (the period format of clarto_ii_indicators); anything else as it is. */
    public static function period(string $period): string
    {
        return preg_match('/^(\d{4})T([1-4])$/', $period, $m) ? "{$m[1]}-Q{$m[2]}" : $period;
    }

    private function put(string $source, string $indicator, string $scope, string $code, string $period, float $value, mixed $sample, string $unit, ?string $method, ?string $licence, CarbonImmutable $obtained): void
    {
        $row = Indicator::query()->firstOrNew([
            'team_id' => null, 'source_id' => $this->sources[$source] ??= Source::key($source)?->id, 'indicador' => $indicator, 'ambito' => $scope, 'ambito_codigo' => $code, 'periodo' => self::period($period),
        ]);
        if ($row->exists && $row->obtenido_en !== null && CarbonImmutable::parse($row->obtenido_en)->greaterThan($obtained)) {
            $this->counts['sin_cambios']++;

            return;
        }
        $row->fill([
            'valor' => round($value, 4), 'unidad' => $unit, 'muestra' => is_numeric($sample) ? (int) $sample : null, 'metodologia' => $method,
            'procedencia' => Provenance::Oficial, 'licencia' => $licence, 'simulado' => false, 'conservar_hasta' => null,
        ]);
        $key = ! $row->exists ? 'nuevas' : ($row->isDirty() ? 'actualizadas' : 'sin_cambios');
        if ($key !== 'sin_cambios') {
            $row->obtenido_en = $obtained;
            $row->save();
        }
        $this->counts[$key]++;
    }
}
