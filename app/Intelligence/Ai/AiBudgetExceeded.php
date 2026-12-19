<?php

declare(strict_types=1);

namespace App\Intelligence\Ai;

use RuntimeException;

/** The team's or the user's monthly AI cost limit is reached: the call is not sent (message in Spanish, shown as is). */
final class AiBudgetExceeded extends RuntimeException {}
