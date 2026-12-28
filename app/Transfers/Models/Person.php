<?php

declare(strict_types=1);

namespace App\Transfers\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Liberu\RealEstate\Parties\Models\Party;

/**
 * Somebody who takes part in a transfer, and as what. Their details are those of the contact: nothing is copied here.
 *
 * @property int $transfer_id
 * @property int $party_id
 * @property string $rol one of ROLES
 * @property ?int $representa_id whom they represent, of the same transfer
 * @property ?string $nota
 */
final class Person extends Model
{
    public const ROLES = ['vendedor', 'comprador', 'interesado', 'representante', 'propietario_local', 'asesor', 'profesional'];

    protected $table = 'clarto_transfer_people';

    protected $guarded = ['id'];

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

    /** @return BelongsTo<self, $this> */
    public function represents(): BelongsTo
    {
        return $this->belongsTo(self::class, 'representa_id');
    }
}
