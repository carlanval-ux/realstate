<?php

declare(strict_types=1);

namespace App\Casafari\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A place whose private sellers are looked for, every day or on request.
 *
 * @property int $team_id
 * @property ?int $location_id CASAFARI's place; null until it is first needed
 * @property ?string $ine the municipality in the INE's list
 * @property ?Carbon $buscado_desde
 * @property ?string $operacion
 * @property ?Carbon $buscado_hasta
 * @property ?Carbon $buscado_en
 */
final class Zone extends Model
{
    protected $table = 'clarto_casafari_zones';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['diaria' => 'boolean', 'dias_atras' => 'integer', 'buscado_desde' => 'date', 'buscado_hasta' => 'date', 'buscado_en' => 'datetime'];
    }
}
