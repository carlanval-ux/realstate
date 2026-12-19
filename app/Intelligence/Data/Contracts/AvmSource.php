<?php

declare(strict_types=1);

namespace App\Intelligence\Data\Contracts;

interface AvmSource extends DataProvider
{
    /**
     * Value and interval of the subject property described by the query (kind avm, provenance estimado).
     *
     * @return list<Observation>
     *
     * @throws \Throwable when the provider fails (the registry logs it, retries and goes on with the other sources)
     */
    public function valuation(MarketQuery $query, ProviderMode $mode): array;
}
