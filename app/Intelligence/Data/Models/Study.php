<?php

declare(strict_types=1);

namespace App\Intelligence\Data\Models;

use App\Intelligence\IntelligenceAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use InvalidArgumentException;

/**
 * A market study, valuation or investment analysis (D3: one table with tipo), with its market definition, version,
 * state and author. It may point at the property record and at the free valuation or the manual one, by id only:
 * those tables are read, never written (§0.1).
 */
final class Study extends Model
{
    public const TYPES = ['mercado', 'valoracion', 'inversion'];

    public const STATES = ['borrador', 'calculando', 'para_revisar', 'validado', 'compartido', 'error', 'datos_insuficientes'];

    protected $table = 'clarto_ii_studies';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        self::saving(function (self $study): void {
            if (! in_array($study->tipo, self::TYPES, true) || ! in_array($study->estado ?? 'borrador', self::STATES, true)) {
                throw new InvalidArgumentException(__('inteligencia.errores.estudio', ['tipo' => (string) $study->tipo, 'estado' => (string) $study->estado]));
            }
        });
    }

    protected function casts(): array
    {
        return ['definicion' => 'array', 'resultado' => 'array', 'faltas' => 'array', 'simulado' => 'boolean', 'validado_en' => 'datetime', 'version' => 'integer'];
    }

    /** Same rule as ValuationRequest::scopeVisibleTo(): the teams where the user holds «inteligencia.ver». */
    public function scopeVisibleTo(Builder $query, ?object $user): Builder
    {
        if ($user === null) {
            return $query->whereRaw('1 = 0');
        }
        if (method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin()) {
            return $query;
        }

        return $query->whereIn('team_id', IntelligenceAccess::teamsAllowing($user));
    }

    /** @return HasMany<StudyItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(StudyItem::class);
    }

    /** @return BelongsTo<self, $this> */
    public function previousVersion(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }
}
