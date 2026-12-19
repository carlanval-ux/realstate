<?php

declare(strict_types=1);

namespace App\Intelligence\Analytics\Finance;

/**
 * De dónde sale cada entrada del análisis (encargo §6; documento maestro §3.1).
 *
 * Una cifra calculada hereda la procedencia menos firme de las entradas de las
 * que depende: basta una hipótesis del usuario para que el resultado sea una
 * hipótesis, y solo es «dato verificado» si todas sus entradas lo son.
 */
enum Provenance: string
{
    case UserAssumption = 'hipotesis_usuario';
    case SystemEstimate = 'estimacion_sistema';
    case Verified = 'dato_verificado';

    public function label(): string
    {
        return match ($this) {
            self::UserAssumption => 'Hipótesis del usuario',
            self::SystemEstimate => 'Estimación del sistema',
            self::Verified => 'Dato verificado',
        };
    }

    /** Firmeza: cuanto más alta, más sólida. */
    public function strength(): int
    {
        return match ($this) {
            self::UserAssumption => 1,
            self::SystemEstimate => 2,
            self::Verified => 3,
        };
    }

    /** La menos firme de una lista; sin entradas, no hay nada que verificar y se devuelve «verificado». */
    public static function weakest(self ...$provenances): self
    {
        $weakest = self::Verified;

        foreach ($provenances as $provenance) {
            if ($provenance->strength() < $weakest->strength()) {
                $weakest = $provenance;
            }
        }

        return $weakest;
    }
}
