<?php

declare(strict_types=1);

namespace App\Transfers\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The deposit collected for a transfer and what became of it (block 6 of the design, which brings its table). */
final class Deposit extends Model
{
    protected $table = 'clarto_transfer_deposits';

    protected $guarded = ['id'];

    /** @return BelongsTo<Transfer, $this> */
    public function transfer(): BelongsTo
    {
        return $this->belongsTo(Transfer::class);
    }
}
