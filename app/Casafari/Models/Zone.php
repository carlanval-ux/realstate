<?php

declare(strict_types=1);

namespace App\Casafari\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A place whose private sellers are looked for, every day or on request.
 *
 * @property int $team_id
 * @property int $location_id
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
        return ['diaria' => 'boolean', 'dias_atras' => 'integer', 'buscado_hasta' => 'date', 'buscado_en' => 'datetime'];
    }
}
