<?php

declare(strict_types=1);

namespace App\Transfers\Models;

use App\Documents\RecordDocument;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A document that is needed for a transfer, from whom and how it stands.
 *
 * @property int $transfer_id
 * @property ?int $person_id
 * @property string $parte one of SIDES
 * @property string $categoria
 * @property ?string $clave of traspasos_documentacion.lista, where its text is; null in those added by hand
 * @property string $nombre
 * @property string $estado one of STATES
 * @property ?Carbon $pedido_el
 * @property ?Carbon $caduca_el
 * @property ?string $nota
 * @property ?int $revisado_por
 * @property ?Carbon $revisado_at
 */
final class DocumentRequest extends Model
{
    public const SIDES = ['vendedor', 'comprador', 'interno'];

    /** Categories only seen with TransferAccess::FINANCE: what the business earns and owes, and its staff. */
    public const RESERVED = ['contabilidad', 'impuestos', 'titularidad', 'personal'];

    /** What is kept. «caducado» is not: state() works it out. */
    public const STATES = ['pendiente', 'solicitado', 'recibido', 'en_revision', 'validado', 'incompleto', 'no_aplicable'];

    /** Those of state() in which it still has to come. */
    public const MISSING = ['pendiente', 'solicitado', 'incompleto', 'caducado'];

    protected $table = 'clarto_transfer_requests';

    protected $guarded = ['id'];

    protected $attributes = ['estado' => 'pendiente'];

    protected function casts(): array
    {
        return ['pedido_el' => 'date', 'caduca_el' => 'date', 'revisado_at' => 'datetime'];
    }

    /** One of STATES or, once past its last day, «caducado». */
    public function state(): string
    {
        return $this->estado !== 'no_aplicable' && $this->caduca_el !== null && now('Europe/Madrid')->toDateString() > $this->caduca_el->toDateString() ? 'caducado' : $this->estado;
    }

    /** What it is called on screen: the text of the list, or what was written by hand. */
    public function label(): string
    {
        return $this->clave === null ? $this->nombre : __('traspasos_documentacion.lista.'.$this->categoria.'.documentos.'.$this->clave);
    }

    /** @return BelongsTo<Transfer, $this> */
    public function transfer(): BelongsTo
    {
        return $this->belongsTo(Transfer::class);
    }

    /** @return BelongsTo<Person, $this> */
    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    /** @return HasMany<RecordDocument, $this> */
    public function files(): HasMany
    {
        return $this->hasMany(RecordDocument::class, 'transfer_request_id');
    }
}
