<?php

declare(strict_types=1);

namespace App\Intelligence\Data\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;

/** A comparable or observation used in a study: included or not, why, similarity and adjustments. Team = the study's. */
final class StudyItem extends Model
{
    protected $table = 'clarto_ii_study_items';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        self::saving(function (self $item): void {
            if ($item->listing_id === null && $item->transaction_id === null && ! $item->exists) {
                throw new InvalidArgumentException(__('inteligencia.errores.item_sin_dato'));
            }
            $item->team_id = $item->study?->team_id ?? $item->team_id;
        });
    }

    protected function casts(): array
    {
        return ['incluido' => 'boolean', 'puntuacion' => 'float', 'ajustes' => 'array'];
    }

    /** @return BelongsTo<Study, $this> */
    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    /** @return BelongsTo<Listing, $this> */
    public function listing(): BelongsTo
    {
        return $this->belongsTo(Listing::class);
    }

    /** @return BelongsTo<Transaction, $this> */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }
}
