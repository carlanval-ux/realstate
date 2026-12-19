<?php

declare(strict_types=1);

namespace App\Intelligence\Data\Models;

/**
 * Daily purge of what is past conservar_hasta (§4): a provider's data may only be kept as long as its licence allows.
 * Studies keep their items; an item whose listing or transaction is purged keeps its decision without the data.
 */
final class Retention
{
    /** @return array<string, int> rows deleted per table */
    public static function purgeExpired(): array
    {
        $deleted = [];
        foreach ([ListingEvent::class, Transaction::class, Indicator::class, Listing::class] as $model) {
            $deleted[(new $model())->getTable()] = $model::query()->expired()->delete();
        }

        return $deleted;
    }
}
