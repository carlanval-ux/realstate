<?php

declare(strict_types=1);

namespace App\Intelligence\Data\Contracts;

interface ListingSource extends DataProvider
{
    /**
     * Active and historical listings, deduplicated, with their price events (kind listing).
     *
     * @return list<Observation>
     *
     * @throws \Throwable when the provider fails (the registry logs it, retries and goes on with the other sources)
     */
    public function listings(MarketQuery $query, ProviderMode $mode): array;
}
