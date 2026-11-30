<?php

declare(strict_types=1);

namespace App\WeeklyReport;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An agreement of the Thursday meeting (what, who, by when); followed up in the next week's report. */
final class WeeklyAgreement extends Model
{
    public const STATUSES = ['pendiente', 'en_curso', 'hecho'];

    protected $table = 'clarto_weekly_agreements';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['due_on' => 'date'];   // week stays 'Y-m-d' text: queried by equality
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
