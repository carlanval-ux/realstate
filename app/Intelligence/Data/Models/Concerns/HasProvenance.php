<?php

declare(strict_types=1);

namespace App\Intelligence\Data\Models\Concerns;

use App\Intelligence\Data\Contracts\Provenance;
use App\Intelligence\Data\Models\Source;
use App\Intelligence\IntelligenceAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;

/**
 * An observation of the data engine (listing, listing event, transaction, indicator): it always says where it comes
 * from, when it was obtained, under which licence, which of the four provenance marks it carries, whether it is
 * simulated and until when it may be kept (§3.1). Refused on save: no provenance, no date, or real data of a source
 * whose licence does not allow storing it. Market data with team_id NULL is shared between companies.
 *
 * @property Provenance $procedencia
 */
trait HasProvenance
{
    public static function bootHasProvenance(): void
    {
        static::saving(function (self $model): void {
            if (! $model->procedencia instanceof Provenance) {
                throw new InvalidArgumentException(__('inteligencia.errores.sin_procedencia'));
            }
            if ($model->obtenido_en === null) {
                throw new InvalidArgumentException(__('inteligencia.errores.sin_fecha'));
            }
            $source = $model->provenanceSource();
            if (! $model->simulado && $source !== null && ! $source->allows('almacenar')) {
                throw new InvalidArgumentException(__('inteligencia.errores.licencia_almacenar', ['fuente' => $source->nombre]));
            }
        });
    }

    public function initializeHasProvenance(): void
    {
        $this->mergeCasts(['procedencia' => Provenance::class, 'obtenido_en' => 'datetime', 'conservar_hasta' => 'datetime', 'simulado' => 'boolean']);
    }

    /** @return BelongsTo<Source, $this> */
    public function source(): BelongsTo
    {
        return $this->belongsTo(Source::class, 'source_id');
    }

    public function provenanceSource(): ?Source
    {
        return $this->source;
    }

    /** Shared market data and the data of the teams where the user may see studies. */
    public function scopeVisibleTo(Builder $query, ?object $user): Builder
    {
        if ($user === null) {
            return $query->whereRaw('1 = 0');
        }
        if (method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin()) {
            return $query;
        }
        $teams = IntelligenceAccess::teamsAllowing($user);

        return $query->where(fn (Builder $q) => $q->whereNull($this->qualifyColumn('team_id'))->orWhereIn($this->qualifyColumn('team_id'), $teams));
    }

    public function scopeExpired(Builder $query): Builder
    {
        return $query->whereNotNull('conservar_hasta')->where('conservar_hasta', '<', now());
    }
}
