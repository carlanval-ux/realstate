<?php

declare(strict_types=1);

namespace App\Intelligence\Data\Models;

use App\Intelligence\Data\Models\Concerns\HasProvenance;
use Illuminate\Database\Eloquent\Model;

/** An official or provider series already aggregated, per area and period (clarto_ii_indicators): MIVAU, INE IPV… */
final class Indicator extends Model
{
    use HasProvenance;

    public const SCOPES = ['municipio', 'cp', 'distrito', 'barrio', 'provincia'];

    protected $table = 'clarto_ii_indicators';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['valor' => 'float', 'muestra' => 'integer'];
    }
}
