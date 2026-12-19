<?php

declare(strict_types=1);

namespace App\Intelligence\Analytics\Finance;

interface InvestmentResult
{
    /** Valor de una métrica comparable entre tipologías (null si no aplica o no existe). */
    public function metric(OutputMetric $metric): Money|Rate|null;

    /** Huella SHA-256 de la entrada y la versión de la metodología: misma huella, mismo resultado. */
    public function fingerprint(): string;

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array;
}
