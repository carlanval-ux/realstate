<?php

declare(strict_types=1);

namespace App\Intelligence\Data\Models;

use App\Intelligence\Data\Models\Concerns\HasProvenance;
use App\Intelligence\Data\Models\Concerns\HasSurfaces;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use InvalidArgumentException;

/**
 * A unique (deduplicated) market listing with normalised attributes and location (clarto_ii_listings). Its states are
 * activo, retirado and reaparecido: there is no «vendido», because a withdrawn listing is not a sale (§3); a sale is a
 * Transaction with its own evidence.
 */
final class Listing extends Model
{
    use HasProvenance;
    use HasSurfaces;

    public const STATES = ['activo', 'retirado', 'reaparecido'];

    protected $table = 'clarto_ii_listings';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        self::saving(function (self $listing): void {
            if (! in_array($listing->estado ?? 'activo', self::STATES, true)) {
                throw new InvalidArgumentException(__('inteligencia.errores.retirado_no_es_venta'));
            }
        });
    }

    protected function casts(): array
    {
        return ['precio' => 'decimal:2', 'atributos' => 'array', 'ascensor' => 'boolean', 'publicado_en' => 'date', 'retirado_en' => 'date'];
    }

    /** @return HasMany<ListingEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(ListingEvent::class)->orderBy('fecha');
    }
}
