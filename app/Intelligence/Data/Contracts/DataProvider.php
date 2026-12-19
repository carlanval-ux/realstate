<?php

declare(strict_types=1);

namespace App\Intelligence\Data\Contracts;

/**
 * A data provider adapter (docs/clarto/inteligencia-inmobiliaria.md §4). One class per provider
 * (app/Intelligence/Data/Providers/…), implementing only the capability interfaces it has: ListingSource,
 * ClosedTransactionSource, MarketIndicatorSource, AvmSource, CadastreSource. Registered in ProviderRegistry, which
 * decides the order, the mode, the limits and the retries: an adapter only answers or throws.
 *
 * Every Observation it returns carries its provenance; in ProviderMode::Simulado they must be marked simulado.
 */
interface DataProvider
{
    /** Same key as clarto_ii_sources.clave and config('inteligencia.<key>'): lystos, idealista, casafari, catastro… */
    public function key(): string;

    /** A paid provider: its queries count against the monthly limit and the registry never falls silently to another. */
    public function isPaid(): bool;

    /** Estimated cost in euros of one query of a capability (0 for free sources). */
    public function cost(string $capability): float;

    /** «Probar conexión» in «Proveedores de servicios»: read-only, one line saying what answered. */
    public function ping(ProviderMode $mode): string;
}
