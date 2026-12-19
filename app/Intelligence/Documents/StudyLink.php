<?php

declare(strict_types=1);

namespace App\Intelligence\Documents;

use App\Intelligence\Data\Models\Study;
use App\Intelligence\IntelligenceAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * A document generated from a study and its public link (StudyLinks). Holds the SHA-256 of the code, never the code.
 *
 * @property Carbon|null $expires_at
 * @property Carbon|null $revoked_at
 */
final class StudyLink extends Model
{
    public const DISK = 'local';

    protected $table = 'clarto_ii_document_links';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        // Its PDF lives only here (the copies archived in the records are separate files).
        self::deleted(fn (self $link) => Storage::disk(self::DISK)->delete($link->pdf_path));
    }

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'revoked_at' => 'datetime', 'last_opened_at' => 'datetime', 'revisado_en' => 'datetime',
            'opens' => 'integer', 'study_version' => 'integer', 'comparables_retirados' => 'integer'];
    }

    /** @return BelongsTo<Study, $this> */
    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    /** pendiente (waiting for review) | activo | caducado | revocado */
    public function state(): string
    {
        return match (true) {
            $this->revoked_at !== null => 'revocado',
            $this->code_hash === null => 'pendiente',
            $this->expires_at === null || $this->expires_at->isPast() => 'caducado',
            default => 'activo',
        };
    }

    /** The teams where the user may see studies (as Study::scopeVisibleTo). */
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
}
