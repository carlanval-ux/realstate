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
 * @property ?string $resultado what came of it, one of RESULTS; null until whoever had it says so
 */
final class Appointment extends Model
{
    public const KINDS = ['llamada', 'videollamada'];

    public const STATES = ['confirmada', 'realizada', 'no_presentado', 'cancelada', 'reprogramada'];

    /** What whoever had it can say of it. Having been held says nothing about a mandate. */
    public const RESULTS = ['no_asiste', 'acepta', 'propuesta', 'pensarlo', 'seguimiento', 'no_interesado', 'no_elegible'];

    protected $table = 'clarto_captacion_appointments';

    protected $guarded = ['id'];

    protected $attributes = ['estado' => 'confirmada'];

    protected function casts(): array
    {
        return ['empieza_en' => 'datetime', 'termina_en' => 'datetime', 'resultado_en' => 'datetime'];
    }

    /** Its time has come and nobody has said what came of it: that is not taken for held. */
    public function unanswered(): bool
    {
        return $this->resultado === null && in_array($this->estado, ['confirmada', 'realizada'], true) && $this->empieza_en->isPast();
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
