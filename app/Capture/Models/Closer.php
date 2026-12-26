<?php

declare(strict_types=1);

namespace App\Capture\Models;

use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Someone who closes: the areas they carry, first or as substitute, their hours and how many they can take at once.
 *
 * @property int $user_id
 * @property string $papel principal or suplente
 * @property ?list<int> $zonas commercial areas; none means all
 * @property ?list<array{dia: int, desde: string, hasta: string}> $turnos none means the module's opening hours
 * @property ?Carbon $ausente_hasta
 * @property ?string $enlace_video their own room, for the video calls whose calendar makes no link
 */
final class Closer extends Model
{
    public const ROLES = ['principal', 'suplente'];

    protected $table = 'clarto_captacion_closers';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['zonas' => 'array', 'turnos' => 'array', 'ausente_hasta' => 'date', 'activo' => 'boolean', 'capacidad' => 'integer'];
    }

    public function awayOn(CarbonInterface $day): bool
    {
        return $this->ausente_hasta !== null && $day->toDateString() <= $this->ausente_hasta->toDateString();
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
