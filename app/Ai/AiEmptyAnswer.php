<?php

declare(strict_types=1);

namespace App\Ai;

/** The model answered with nothing (free reasoning models sometimes do): the paid fallback may still answer. */
final class AiEmptyAnswer extends AiUnavailable {}
