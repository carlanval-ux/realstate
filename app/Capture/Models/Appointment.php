<?php

declare(strict_types=1);

namespace App\Capture\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A call or a video call with an owner.
 *
 * @property string $modalidad llamada or videollamada
 * @property string $estado one of STATES
 * @property Carbon $empieza_en
 * @property Carbon $termina_en
 */
final class Appointment extends Model
{
    public const KINDS = ['llamada', 'videollamada'];

    public const STATES = ['confirmada', 'realizada', 'no_presentado', 'cancelada', 'reprogramada'];

    protected $table = 'clarto_captacion_appointments';

    protected $guarded = ['id'];

    protected $attributes = ['estado' => 'confirmada'];

    protected function casts(): array
    {
        return ['empieza_en' => 'datetime', 'termina_en' => 'datetime'];
    }

    /** @return BelongsTo<Opportunity, $this> */
    public function opportunity(): BelongsTo
    {
        return $this->belongsTo(Opportunity::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
