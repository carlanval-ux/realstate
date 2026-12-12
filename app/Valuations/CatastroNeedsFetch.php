<?php

declare(strict_types=1);

namespace App\Valuations;

use RuntimeException;

/**
 * Catastro asked from the visitor's browser (Catastro::fromBrowser): this call's answer is not here yet. The page fetches
 * $url itself (Catastro's JSON services answer with CORS «*») and asks again with it under $key.
 */
final class CatastroNeedsFetch extends RuntimeException
{
    public function __construct(public readonly string $url, public readonly string $key)
    {
        parent::__construct("Catastro: falta {$key}");
    }
}
