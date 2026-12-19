<?php

declare(strict_types=1);

namespace App\Intelligence\Analytics\Finance\Tax;

use App\Intelligence\Analytics\Finance\Money;

/**
 * Reglas de los impuestos de compra de una comunidad autónoma (o tipos que fija
 * el usuario). Cada comunidad tendrá su clase; hoy existe la Comunitat Valenciana.
 */
interface AcquisitionTaxPolicy
{
    /** Identificador estable de las reglas y su versión, para la huella del análisis. */
    public function key(): string;

    /**
     * @param  Money  $price  Precio de compra (sin IVA).
     * @param  Money|null  $referenceValue  Valor de referencia del Catastro, si se conoce.
     * @param  bool  $habitualResidence  El comprador la destina a su vivienda habitual.
     */
    public function assess(Money $price, ?Money $referenceValue, TransactionType $type, bool $habitualResidence): TaxAssessment;
}
