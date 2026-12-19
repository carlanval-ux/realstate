<?php

declare(strict_types=1);

namespace App\Intelligence\Data\Contracts;

/**
 * What ProviderRegistry::query() gives back: the observations of every source that answered, in priority order, and
 * what was missing (source and reason) so the study can say it. simulado is true if any answer was simulated.
 */
final readonly class ProviderResult
{
    /**
     * @param  list<Observation>  $observations
     * @param  list<string>  $used  keys of the sources that answered
     * @param  list<array{source: string, reason: string}>  $missing
     */
    public function __construct(
        public array $observations = [],
        public array $used = [],
        public array $missing = [],
        public bool $simulado = false,
    ) {}
}
