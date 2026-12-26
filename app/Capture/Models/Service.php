<?php

declare(strict_types=1);

namespace App\Capture\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * What the company offers the seller, written by the company from the panel. Only those in use are offered.
 *
 * @property string $nombre
 * @property ?float $comision per cent, to the seller
 */
final class Service extends Model
{
    protected $table = 'clarto_captacion_services';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['comision' => 'float', 'activo' => 'boolean'];
    }
}
