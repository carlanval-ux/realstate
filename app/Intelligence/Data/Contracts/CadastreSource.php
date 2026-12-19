<?php

declare(strict_types=1);

namespace App\Intelligence\Data\Contracts;

interface CadastreSource extends DataProvider
{
    /**
     * Cadastral data of the query's cadastral reference or address (kind cadastre, provenance oficial).
     *
     * @return list<Observation>
     *
     * @throws \Throwable when the provider fails (the registry logs it, retries and goes on with the other sources)
     */
    public function cadastre(MarketQuery $query, ProviderMode $mode): array;
}
