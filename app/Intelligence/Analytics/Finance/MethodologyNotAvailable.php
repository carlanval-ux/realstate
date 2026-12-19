<?php

declare(strict_types=1);

namespace App\Intelligence\Analytics\Finance;

use RuntimeException;

final class MethodologyNotAvailable extends RuntimeException
{
    public static function for(AssetType $type): self
    {
        return new self("El análisis de «{$type->label()}» aún no está disponible. No se aplica el modelo de vivienda porque esta tipología necesita su propia metodología.");
    }
}
