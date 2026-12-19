<?php

declare(strict_types=1);

namespace App\Intelligence\Data\Contracts;

interface ClosedTransactionSource extends DataProvider
{
    /**
     * Closed sales or rentals comparable to the query (kind transaction). Never a withdrawn listing.
     *
     * @return list<Observation>
     *
     * @throws \Throwable when the provider fails (the registry logs it, retries and goes on with the other sources)
     */
    public function closedTransactions(MarketQuery $query, ProviderMode $mode): array;
}
