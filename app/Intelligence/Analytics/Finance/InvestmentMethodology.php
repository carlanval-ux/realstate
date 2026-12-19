<?php

declare(strict_types=1);

namespace App\Intelligence\Analytics\Finance;

/**
 * Metodología de análisis de inversión de una tipología de activo.
 *
 * Contrato: determinista (misma entrada → mismo resultado, sin reloj, azar, red
 * ni base de datos), versionada (la versión entra en la huella del resultado) y
 * con la procedencia de cada entrada hasta el resultado.
 */
interface InvestmentMethodology
{
    public function assetType(): AssetType;

    /** Versión semántica; cambia cuando cambia cualquier cifra que produce. */
    public function version(): string;

    public function analyze(InvestmentInput $input): InvestmentResult;
}
