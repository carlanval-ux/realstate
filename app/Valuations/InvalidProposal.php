<?php

declare(strict_types=1);

namespace App\Valuations;

/** The AI answered something that is not a usable proposal (MarketValuationAgent retries once). */
final class InvalidProposal extends \RuntimeException {}
