<?php

declare(strict_types=1);

namespace App\Console\Commands\Intelligence;

use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * INE series through its official API (servicios.ine.es/wstempus, JSON; CC BY 4.0), #220:
 *
 *  - IPV, housing price index by autonomous community, quarterly (table 80270): general, new and second-hand housing;
 *  - IPVA, rental housing price index (base 2015), yearly: municipalities over 10.000 inhabitants (59060) and districts of
 *    provincial capitals (59061), from the tax data of rental contracts. Index only: the INE publishes no rent level.
 *
 * Codes come from the API's own metadata (tip=AM): INE municipality (5 digits), census district (7), community (2).
 */
final class ImportIne extends OfficialImport
{
    public const API = 'https://servicios.ine.es/wstempus/js/ES/DATOS_TABLA/';

    public const IPV = '80270';

    public const IPVA_MUNICIPALITIES = '59060';

    public const IPVA_DISTRICTS = '59061';

    /** IPV: «General, vivienda nueva y de segunda mano» value → indicator. */
    private const IPV_KINDS = ['General' => 'ipv', 'Vivienda nueva' => 'ipv_vivienda_nueva', 'Vivienda segunda mano' => 'ipv_segunda_mano'];

    protected $signature = 'clarto:inteligencia-ine {--periodos=200 : Últimos periodos que se piden de cada serie}';

    protected $description = 'Importa del INE el IPV por comunidad autónoma y el IPVA (alquiler) por municipio y distrito';

    protected function sourceKey(): string
    {
        return 'ine';
    }

    protected function import(): string
    {
        $last = max(1, (int) $this->option('periodos'));
        $ipv = $this->ipv($this->fetchJson(self::API.self::IPV."?nult={$last}&tip=AM"));
        $towns = $this->ipva($this->fetchJson(self::API.self::IPVA_MUNICIPALITIES."?nult={$last}&tip=AM"), 'municipio', 5);
        $districts = $this->ipva($this->fetchJson(self::API.self::IPVA_DISTRICTS."?nult={$last}&tip=AM"), 'distrito', 7);
        if (count(array_unique(array_column($ipv, 2))) < 17 || count(array_unique(array_column($towns, 2))) < 50) {
            throw new RuntimeException(sprintf('INE: %d comunidades con IPV y %d municipios con IPVA; se esperaban 17 y 50 o más (formato cambiado).',
                count(array_unique(array_column($ipv, 2))), count(array_unique(array_column($towns, 2)))));
        }
        $this->store([...$ipv, ...$towns, ...$districts], CarbonImmutable::today());

        return sprintf('INE: IPV hasta %s, IPVA de %d municipios y %d distritos hasta %s; %s.', max(array_column($ipv, 3)),
            count(array_unique(array_column($towns, 2))), count(array_unique(array_column($districts, 2))), max(array_column($towns, 3)), $this->countsText());
    }

    /**
     * @param  array<mixed>  $series
     * @return list<array{0: string, 1: string, 2: string, 3: string, 4: float, 5: string, 6: int|null, 7: string}>
     */
    private function ipv(array $series): array
    {
        $out = [];
        foreach ($series as $s) {
            $meta = self::meta($s);
            $kind = self::IPV_KINDS[$meta['General, vivienda nueva y de segunda mano']['Nombre'] ?? ''] ?? null;
            $ccaa = $meta['Comunidades y Ciudades Autónomas']['Codigo'] ?? null;
            if ($kind === null || ($meta['Índices y Tasas']['Nombre'] ?? null) !== 'Índice' || ! preg_match('/^\d{2}$/', (string) $ccaa)) {
                continue;
            }
            foreach ((array) ($s['Data'] ?? []) as $d) {
                if (is_numeric($d['Valor'] ?? null) && preg_match('/^T([1-4])$/', (string) ($d['T3_Periodo'] ?? ''), $m)) {
                    $out[] = [$kind, 'ccaa', (string) $ccaa, $d['Anyo'].'-Q'.$m[1], (float) $d['Valor'], 'índice (2015 = 100)', null,
                        'INE, Índice de Precios de Vivienda (tabla '.self::IPV.'), '.mb_strtolower(array_search($kind, self::IPV_KINDS, true)).', '.($d['T3_TipoDato'] ?? 'dato').'.'];
                }
            }
        }

        return $out;
    }

    /**
     * @param  array<mixed>  $series
     * @return list<array{0: string, 1: string, 2: string, 3: string, 4: float, 5: string, 6: int|null, 7: string}>
     */
    private function ipva(array $series, string $scope, int $digits): array
    {
        $out = [];
        foreach ($series as $s) {
            $meta = self::meta($s);
            $code = (string) ($meta[$scope === 'municipio' ? 'Municipios' : 'Distritos']['Codigo'] ?? '');
            if (($meta['Tipo de dato']['Nombre'] ?? null) !== 'Índice' || ($meta['Tamaño de la vivienda']['Nombre'] ?? 'Total') !== 'Total' || ! preg_match('/^\d{'.$digits.'}$/', $code)) {
                continue;
            }
            foreach ((array) ($s['Data'] ?? []) as $d) {
                if (is_numeric($d['Valor'] ?? null) && empty($d['Secreto']) && is_numeric($d['Anyo'] ?? null)) {
                    $out[] = ['ipva', $scope, $code, (string) $d['Anyo'], (float) $d['Valor'], 'índice (2015 = 100)', null,
                        'INE, Índice de Precios de Vivienda en Alquiler (tabla '.($scope === 'municipio' ? self::IPVA_MUNICIPALITIES : self::IPVA_DISTRICTS).'), datos tributarios de contratos de alquiler.'];
                }
            }
        }

        return $out;
    }

    /**
     * @param  array<mixed>  $series
     * @return array<string, array<string, string>> T3_Variable => {Nombre, Codigo}
     */
    private static function meta(mixed $series): array
    {
        $out = [];
        foreach ((array) ($series['MetaData'] ?? []) as $m) {
            $out[(string) ($m['T3_Variable'] ?? '')] = ['Nombre' => trim((string) ($m['Nombre'] ?? '')), 'Codigo' => trim((string) ($m['Codigo'] ?? ''))];
        }

        return $out;
    }
}
