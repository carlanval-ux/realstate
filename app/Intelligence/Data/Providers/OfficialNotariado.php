<?php

declare(strict_types=1);

namespace App\Intelligence\Data\Providers;

use App\Intelligence\Data\Contracts\MarketIndicatorSource;
use App\Intelligence\Data\Contracts\MarketQuery;
use App\Intelligence\Data\Contracts\Observation;
use App\Intelligence\Data\Contracts\Provenance;
use App\Intelligence\Data\Contracts\ProviderMode;
use App\Valuations\InHouseEstimator;
use App\Valuations\NotarialPrices;
use Carbon\CarbonImmutable;

/**
 * Notariado (#185): mean sale price per m² before a notary, by postcode and municipality, exactly what the team
 * registers by hand — `clarto:notariado-importar` (clarto_notarial_prices, read through NotarialPrices::forSubject()) or,
 * when that table has nothing for the area, the series written into the price snapshot. Nothing is ever downloaded:
 * penotariado.com forbids it.
 *
 * Every observation says whether it may price anything: only with VALORACIONES_NOTARIADO_AUTORIZADO=true (uso
 * «autorizado», pone_precio true); otherwise it is an internal reference for the team (uso «referencia_interna»).
 * The Notariado licence does not allow storing: these observations are never written to clarto_ii_*.
 */
final class OfficialNotariado implements MarketIndicatorSource
{
    public function key(): string
    {
        return 'notariado';
    }

    public function isPaid(): bool
    {
        return false;
    }

    public function cost(string $capability): float
    {
        return 0.0;
    }

    public function ping(ProviderMode $mode): string
    {
        return NotarialPrices::authorized()
            ? 'Notariado autorizado por el CGN: sus precios pueden usarse en los cálculos. Solo datos registrados a mano, nunca descargas.'
            : 'Notariado sin autorización del CGN: solo referencia interna para el equipo. Solo datos registrados a mano, nunca descargas.';
    }

    /** @return list<Observation> */
    public function indicators(MarketQuery $query, ProviderMode $mode): array
    {
        $ine = $query->municipioIne !== null && preg_match('/^\d{5}$/', $query->municipioIne) ? $query->municipioIne : null;
        $postcode = $query->codigoPostal !== null && preg_match('/^\d{5}$/', $query->codigoPostal) ? $query->codigoPostal : null;
        if ($ine === null && $postcode === null) {
            return [];
        }
        $authorized = NotarialPrices::authorized();
        $licence = NotarialPrices::source()['licencia'];
        $house = in_array($query->tipologia, ['casa', 'chalet_pareado', 'chalet_adosado', 'chalet_independiente', 'casa_rural'], true);
        $common = ['indicador' => 'precio_cierre_m2', 'unidad' => '€/m²', 'uso' => $authorized ? 'autorizado' : 'referencia_interna', 'pone_precio' => $authorized];

        $rows = NotarialPrices::forSubject(['codigo_postal' => $postcode, 'municipio' => '', 'tipo' => $house ? 'casa' : 'piso'], $ine, $ine === null ? null : substr($ine, 0, 2));
        if ($rows !== []) {
            return array_map(fn (array $r): Observation => new Observation($this->key(), Observation::INDICATOR, Provenance::Oficial,
                CarbonImmutable::createFromFormat('d/m/Y', $r['importado'])->startOfDay(), [
                    ...$common, 'ambito' => $r['nivel'] === 0 ? 'cp' : 'municipio', 'ambito_nombre' => $r['ambito'], 'periodo' => $r['periodo'],
                    'valor' => $r['eur_m2'], 'muestra' => $r['muestras'], 'tipo_vivienda' => $r['tipo_vivienda'], 'registrado_desde' => $r['origen'],
                ], null, $licence), $rows);
        }

        // The series the team wrote into the snapshot (consulted by hand on penotariado.com, dated in their period).
        $data = InHouseEstimator::data();
        $area = $ine === null ? null : ($data['ambitos'][$ine] ?? null);
        $obtained = CarbonImmutable::parse((string) ($data['datos']['consulta'] ?? $data['version']))->startOfDay();
        $found = [];
        foreach ([['cp', $postcode, $area['codigos_postales'][$postcode] ?? null], ['municipio', $ine, $area]] as [$scope, $code, $place]) {
            foreach ((array) ($place['series'] ?? []) as $s) {
                if (($s['fuente'] ?? null) === 'notariado' && is_numeric($s['eur_m2'] ?? null)) {
                    $found[] = new Observation($this->key(), Observation::INDICATOR, Provenance::Oficial, $obtained, [
                        ...$common, 'ambito' => $scope, 'ambito_codigo' => $code, 'ambito_nombre' => $place['nombre'] ?? null, 'periodo' => (string) $s['periodo'],
                        'valor' => (float) $s['eur_m2'], 'muestra' => $s['muestras'] ?? null, 'tipo_vivienda' => 'todas', 'registrado_desde' => 'resources/valoraciones/precios.json',
                    ], null, $licence);
                }
            }
        }

        return $found;
    }
}
