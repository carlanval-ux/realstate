<?php

declare(strict_types=1);

namespace App\Intelligence\Analytics\Finance;

use InvalidArgumentException;

/** Entrada que el motor no acepta. El mensaje se puede enseñar tal cual al equipo. */
final class InvalidFinanceInput extends InvalidArgumentException {}
