<?php

declare(strict_types=1);

namespace App\Casafari\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One paid call to CASAFARI and the tokens it took. */
final class Call extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'clarto_casafari_calls';

    protected $guarded = ['id'];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
