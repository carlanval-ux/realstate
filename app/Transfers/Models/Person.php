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
 * @property ?array<string, array<string, mixed>> $textos what was changed in the text of each of their papers (App\Signing\TemplateEditor::own)
 */
final class Person extends Model
{
    public const ROLES = ['vendedor', 'comprador', 'interesado', 'representante', 'propietario_local', 'asesor', 'profesional'];

    protected $table = 'clarto_transfer_people';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['textos' => 'array', 'transfer_id' => 'integer', 'party_id' => 'integer', 'representa_id' => 'integer'];
    }

    public function name(): string
    {
        return $this->party->name ?? __('traspasos_participantes.contacto_borrado');
    }

    /** Their name and as what they take part, to be read. */
    public function label(): string
    {
        return $this->name().' · '.__('traspasos_participantes.roles.'.$this->rol);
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

    /** @return BelongsTo<self, $this> */
    public function represents(): BelongsTo
    {
        return $this->belongsTo(self::class, 'representa_id');
    }
}
