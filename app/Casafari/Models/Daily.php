<?php

declare(strict_types=1);

namespace App\Casafari\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * The adverts one morning brought, to be called by whoever DailyReport::recipients says. It keeps no personal data: that stays in the leads.
 *
 * @property int $team_id
 * @property int $nuevos
 * @property list<array{0: string, 1: string}> $zonas
 * @property ?Carbon $enviado_en when its notices went out
 * @property ?Carbon $created_at
 */
final class Daily extends Model
{
    protected $table = 'clarto_casafari_dailies';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['zonas' => 'array', 'hecha_en' => 'datetime', 'enviado_en' => 'datetime'];
    }

    /** @return HasMany<Lead, $this> */
    public function leads(): HasMany
    {
        return $this->hasMany(Lead::class, 'daily_id');
    }

    /** Not marked as done and with someone still to call. */
    public function scopePending(Builder $query, int|string|null $teamId): void
    {
        $query->where('team_id', $teamId)->whereNull('hecha_en')->whereHas('leads', fn (Builder $q) => $q->where('estado', 'nuevo')->inCoverage($teamId));
    }
}
