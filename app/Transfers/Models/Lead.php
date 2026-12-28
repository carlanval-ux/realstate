<?php

declare(strict_types=1);

namespace App\Transfers\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Liberu\RealEstate\Parties\Models\Party;

/**
 * Another service of CLARTO that somebody who takes part in a transfer may want. App\Transfers\Leads is what writes it.
 *
 * @property int $transfer_id
 * @property int $party_id
 * @property string $servicio one of SERVICES
 * @property string $estado one of STATES
 * @property ?string $consentimiento how they agreed to be passed on, one of WAYS
 * @property ?Carbon $consentimiento_el
 * @property ?string $nota
 * @property ?string $motivo why it was lost
 * @property ?int $user_id who added it
 */
final class Lead extends Model
{
    public const SERVICES = ['gestoria_autonomos', 'gestoria_sociedades', 'constitucion', 'fiscal', 'laboral', 'juridico', 'viabilidad', 'seguros', 'energia', 'telecomunicaciones', 'reformas', 'otro'];

    public const STATES = ['propuesta', 'interesado', 'derivada', 'ganada', 'perdida'];

    /** What nobody reaches without having agreed to it. */
    public const AGREED = ['derivada', 'ganada'];

    public const WAYS = ['escrito', 'llamada', 'persona'];

    protected $table = 'clarto_transfer_leads';

    protected $guarded = ['id'];

    protected $attributes = ['estado' => 'propuesta'];

    protected function casts(): array
    {
        return ['transfer_id' => 'integer', 'party_id' => 'integer', 'user_id' => 'integer', 'consentimiento_el' => 'date'];
    }

    public function name(): string
    {
        return $this->party->name ?? __('traspasos_participantes.contacto_borrado');
    }

    /** The service and for whom, to be read. */
    public function label(): string
    {
        return __('traspasos_servicios.servicios.'.$this->servicio).' · '.$this->name();
    }

    /** It changes when anything in it does. */
    public function mark(): string
    {
        return sha1((string) json_encode($this->only(['estado', 'consentimiento', 'nota', 'motivo']) + ['el' => $this->consentimiento_el?->toDateString()]));
    }

    /** @return BelongsTo<Transfer, $this> */
    public function transfer(): BelongsTo
    {
        return $this->belongsTo(Transfer::class);
    }

    /** @return BelongsTo<Party, $this> */
    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class);
    }
}
