<?php

declare(strict_types=1);

namespace App\Capture\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * What the company offers the seller, written by the company from the panel. Only those in use are offered.
 *
 * @property string $nombre
 * @property ?float $comision per cent, to the seller
 * @property ?float $comision_max up to where it can be agreed; null when it is not negotiated
 * @property ?int $meses_min
 * @property ?int $meses_max
 * @property bool $exclusiva
 * @property string $prorroga one of PropertyTerms::SALE_RENEWALS
 * @property ?float $penalizacion per cent of the price for leaving the exclusive early; null for none
 */
final class Service extends Model
{
    protected $table = 'clarto_captacion_services';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['comision' => 'float', 'comision_max' => 'float', 'penalizacion' => 'float', 'meses_min' => 'integer', 'meses_max' => 'integer', 'exclusiva' => 'boolean', 'activo' => 'boolean'];
    }

    /** Whether whoever closes may agree on that: the company sets the limits, not the call. */
    public function allows(float $commission, int $months): bool
    {
        return $this->comision !== null && $this->meses_min !== null
            && $commission >= $this->comision && $commission <= ($this->comision_max ?? $this->comision)
            && $months >= $this->meses_min && $months <= ($this->meses_max ?? $this->meses_min);
    }
}
