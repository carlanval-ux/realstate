<?php

declare(strict_types=1);

namespace App\Casafari\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * The adverts one morning brought and who has to call them. It keeps no personal data: that stays in the leads.
 *
 * @property int $team_id
 * @property int $nuevos
 * @property list<array{0: string, 1: string}> $zonas
 * @property ?Carbon $created_at
 */
final class Daily extends Model
{
    protected $table = 'clarto_casafari_dailies';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['zonas' => 'array', 'hecha_en' => 'datetime'];
    }

    /** @return HasMany<Lead, $this> */
    public function leads(): HasMany
    {
        return $this->hasMany(Lead::class, 'daily_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Not marked as done and with someone still to call. */
    public function scopePending(Builder $query): void
    {
        $query->whereNull('hecha_en')->whereHas('leads', fn (Builder $q) => $q->where('estado', 'nuevo'));
    }
}
