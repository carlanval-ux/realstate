<?php

declare(strict_types=1);

namespace App\Intelligence\Data\Contracts;

/**
 * The four marks every value carries, in the panel and in the PDF (docs/clarto/inteligencia-inmobiliaria.md §3.1).
 */
enum Provenance: string
{
    /** Market data as a source publishes it (a listing, a notarial sale). */
    case Observado = 'observado';

    /** Public statistics or official registers (MIVAU, INE, Catastro). */
    case Oficial = 'oficial';

    /** Calculated by our engine from observed or official data. */
    case Estimado = 'estimado';

    /** A future scenario or a hypothesis. */
    case Proyectado = 'proyectado';

    public function label(): string
    {
        return __('inteligencia.procedencia.'.$this->value);
    }
}
