<?php

declare(strict_types=1);

namespace App\Intelligence\Data\Contracts;

/**
 * How a provider is used, as ExternalAvm does today: off (never called), simulado (recorded answers, marked as
 * simulated in the panel and in the PDF) or http (the real API).
 */
enum ProviderMode: string
{
    case Off = 'off';

    case Simulado = 'simulado';

    case Http = 'http';

    public static function fromConfig(mixed $value): self
    {
        return self::tryFrom(strtolower(trim((string) $value))) ?? self::Off;
    }
}
