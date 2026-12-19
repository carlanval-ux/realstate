<?php

declare(strict_types=1);

namespace App\Intelligence\Data\Contracts;

interface MarketIndicatorSource extends DataProvider
{
    /**
     * Area indicators per period (kind indicator).
     *
     * @return list<Observation>
     *
     * @throws \Throwable when the provider fails (the registry logs it, retries and goes on with the other sources)
     */
    public function indicators(MarketQuery $query, ProviderMode $mode): array;
}
