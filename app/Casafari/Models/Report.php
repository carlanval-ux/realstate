<?php

declare(strict_types=1);

namespace App\Casafari\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A report made with CASAFARI's data, as it was that day.
 *
 * @property string $tipo
 * @property string $titulo
 * @property array<string, mixed> $datos
 */
final class Report extends Model
{
    protected $table = 'clarto_casafari_reports';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['datos' => 'array'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
