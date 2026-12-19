<?php

declare(strict_types=1);

namespace App\Intelligence\Analytics\Finance;

/** Entrada de una metodología de inversión. Cada tipología define la suya. */
interface InvestmentInput
{
    public function assetType(): AssetType;

    /**
     * Todas las entradas con su procedencia, por clave pública.
     *
     * @return array<string, Traced>
     */
    public function tracedInputs(): array;
}
