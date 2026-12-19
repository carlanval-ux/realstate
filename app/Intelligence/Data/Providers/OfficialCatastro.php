<?php

declare(strict_types=1);

namespace App\Intelligence\Data\Providers;

use App\Intelligence\Data\Contracts\CadastreSource;
use App\Intelligence\Data\Contracts\MarketQuery;
use App\Intelligence\Data\Contracts\Observation;
use App\Intelligence\Data\Contracts\Provenance;
use App\Intelligence\Data\Contracts\ProviderMode;
use App\Valuations\Catastro;
use App\Valuations\CatastroUnavailable;
use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * Catastro as a CadastreSource (#185): App\Valuations\Catastro as it is — same OVC calls, same Cloudflare Worker
 * (CATASTRO_URL), same cache — by cadastral reference or by address and INE municipality. The cadastral surface goes
 * to superficie_catastral with origin «catastro», never to the useful surface (§3.1).
 *
 * Foral territories (Álava, Gipuzkoa, Bizkaia, Navarra) answer one observation «no_disponible», so the study can say
 * it; Catastro not answering throws, so the registry retries and reports it missing; not found answers nothing.
 */
final class OfficialCatastro implements CadastreSource
{
    public function key(): string
    {
        return 'catastro';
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
        try {
            return sprintf('Catastro responde: %d municipios en la provincia de Valencia.', count((new Catastro())->municipalities('46')));
        } catch (CatastroUnavailable $e) {
            return 'Catastro no responde: '.$e->getMessage();
        }
    }

    /** @return list<Observation> */
    public function cadastre(MarketQuery $query, ProviderMode $mode): array
    {
        $catastro = new Catastro();   // one per call: it keeps the services consulted and the date
        $answer = match (true) {
            filled($query->referenciaCatastral) => $catastro->byReference((string) $query->referenciaCatastral),
            filled($query->direccion) => $catastro->search($query->direccion, null, null, $query->municipioIne),
            default => null,
        };
        if ($answer === null) {
            return [];
        }
        $at = CarbonImmutable::parse($answer['fuente']['consultado']);
        if ($answer['estado'] === 'catastro_no_disponible') {
            throw new RuntimeException((string) ($answer['mensaje'] ?? 'Catastro no disponible'));
        }
        if (($answer['motivo'] ?? null) === 'catastro_foral') {
            return [new Observation($this->key(), Observation::CADASTRE, Provenance::Oficial, $at,
                ['estado' => 'no_disponible', 'motivo' => 'catastro_foral', 'mensaje' => $answer['mensaje'] ?? null], null, Catastro::LICENCIA)];
        }

        return array_map(fn (array $c): Observation => new Observation($this->key(), Observation::CADASTRE, Provenance::Oficial, $at, [
            'estado' => $answer['estado'],                  // ok | varias (the team picks one)
            'referencia_catastral' => $c['rc'],
            'direccion' => $c['direccion'],
            'municipio_ine' => $c['municipio_ine'],
            'codigo_postal' => $c['codigo_postal'],
            'uso' => $c['uso'],
            'planta' => $c['planta'],
            'puerta' => $c['puerta'],
            'superficie_catastral' => $c['superficie_construida_m2'],
            'superficie_catastral_origen' => 'catastro',
            'superficie_vivienda_catastro' => $c['superficie_vivienda_m2'],
            'superficie_comunes_catastro' => $c['superficie_elementos_comunes_m2'],
            'anexos' => $c['anexos'],
            'ano_construccion' => $c['ano_construccion'],
            'tipologia_catastro' => $c['tipologia'],
            'lat' => $c['coordenadas']['lat'] ?? null,
            'lng' => $c['coordenadas']['lon'] ?? null,
            'servicio' => $answer['fuente']['servicio'],
        ], $c['rc'], Catastro::LICENCIA), $answer['candidatos']);
    }
}
