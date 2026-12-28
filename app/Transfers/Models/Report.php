<?php

declare(strict_types=1);

namespace App\Transfers\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A paper of the independent review as it was handed over. It is never made again.
 *
 * @property int $review_id
 * @property string $tipo one of App\Transfers\Documents::TYPES
 * @property int $version
 * @property string $path in the private disk
 * @property string $sha256
 * @property Carbon $entregado_el
 * @property ?int $user_id
 */
final class Report extends Model
{
    protected $table = 'clarto_transfer_reports';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['review_id' => 'integer', 'version' => 'integer', 'entregado_el' => 'date'];
    }

    /** @return BelongsTo<Review, $this> */
    public function review(): BelongsTo
    {
        return $this->belongsTo(Review::class);
    }
}
