<?php

declare(strict_types=1);

namespace App\Casafari\Models;

use App\Models\User;
use App\Valuations\Municipalities;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A home its owner advertises. Not a client: it never becomes a contact of the panel on its own. The owner's name,
 * phone and email are encrypted and the row is deleted on borrar_en (12 months, CASAFARI's terms).
 *
 * @property int $team_id
 * @property string $psl_id
 * @property ?string $telefono
 * @property ?string $email
 * @property ?Carbon $informado_en
 * @property ?Carbon $volver_en the day to call again
 * @property ?string $motivo one of REASONS
 * @property ?string $ciudad the town; null until it is known (searches of a comarca or a province)
 * @property ?string $lugar the neighbourhood or village inside it; empty when there is nothing smaller to say
 */
final class Lead extends Model
{
    public const STATES = ['nuevo', 'no_contesta', 'contactado', 'cita', 'captado', 'descartado'];

    /** Someone spoke to the owner. */
    public const TALKED = ['contactado', 'cita', 'captado'];

    /** The states that may have a day to call again. */
    public const OPEN = ['no_contesta', 'contactado'];

    /** Why it was discarded. */
    public const REASONS = ['zona', 'no_quiere', 'vendido', 'agencia', 'precio', 'no_encaja', 'otro'];

    protected $table = 'clarto_casafari_leads';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['nombre' => 'encrypted', 'telefono' => 'encrypted', 'email' => 'encrypted', 'precio' => 'float', 'superficie' => 'float',
            'visto_en' => 'date', 'contactado_en' => 'datetime', 'informado_en' => 'datetime', 'volver_en' => 'date', 'borrar_en' => 'date'];
    }

    /** The town, else the place it was searched in when that is one. A comarca or a province does not say where it is. */
    public function place(): ?string
    {
        $zone = $this->zone;

        return $this->ciudad ?? ($zone?->ine === null || Municipalities::name($zone->ine) !== null ? $zone?->nombre : null);
    }

    /** «Puerto de Sagunto · San José» */
    public function exactPlace(): string
    {
        return implode(' · ', array_filter([$this->place(), $this->lugar]));
    }

    /** @return BelongsTo<User, $this> */
    public function asignado(): BelongsTo
    {
        return $this->belongsTo(User::class, 'asignado_id');
    }

    /** @return BelongsTo<Zone, $this> */
    public function zone(): BelongsTo
    {
        return $this->belongsTo(Zone::class);
    }

    /** @return BelongsTo<Daily, $this> the morning that brought it */
    public function daily(): BelongsTo
    {
        return $this->belongsTo(Daily::class);
    }
}
