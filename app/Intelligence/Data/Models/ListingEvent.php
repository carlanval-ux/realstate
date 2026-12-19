<?php

declare(strict_types=1);

namespace App\Intelligence\Data\Models;

use App\Intelligence\Data\Models\Concerns\HasProvenance;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;

/** History of a listing: alta, precio, retirada, reaparicion (clarto_ii_listing_events). Same source as its listing. */
final class ListingEvent extends Model
{
    use HasProvenance;

    public const TYPES = ['alta', 'precio', 'retirada', 'reaparicion'];

    protected $table = 'clarto_ii_listing_events';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        self::saving(function (self $event): void {
            if (! in_array($event->tipo, self::TYPES, true)) {
                throw new InvalidArgumentException(__('inteligencia.errores.tipo_evento', ['tipo' => (string) $event->tipo]));
            }
            $event->team_id ??= $event->listing?->team_id;
        });
    }

    protected function casts(): array
    {
        return ['fecha' => 'date', 'precio' => 'decimal:2', 'precio_anterior' => 'decimal:2'];
    }

    /** @return BelongsTo<Listing, $this> */
    public function listing(): BelongsTo
    {
        return $this->belongsTo(Listing::class);
    }

    public function provenanceSource(): ?Source
    {
        return $this->listing?->source;
    }
}
