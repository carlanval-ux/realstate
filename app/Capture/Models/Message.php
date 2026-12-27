<?php

declare(strict_types=1);

namespace App\Capture\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One message, waiting, sent or received. Its key is unique: the same message is never made twice. What was sent keeps the
 * version of the text it came from.
 *
 * @property string $canal whatsapp or email
 * @property string $direccion in or out
 * @property string $etapa one of Text::STAGES, or manual, respuesta (received) or agente (written by GoHighLevel's)
 * @property ?string $cuerpo encrypted; empty once the person's data is gone
 * @property string $estado one of STATES
 * @property ?Carbon $enviar_en
 */
final class Message extends Model
{
    public const STATES = ['pendiente', 'enviando', 'simulado', 'enviado', 'entregado', 'leido', 'recibido', 'error', 'cancelado'];

    /** It reached WhatsApp. */
    public const SENT = ['enviado', 'entregado', 'leido'];

    protected $table = 'clarto_captacion_messages';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['cuerpo' => 'encrypted', 'enviar_en' => 'datetime', 'enviado_en' => 'datetime'];
    }

    /** @return BelongsTo<Opportunity, $this> */
    public function opportunity(): BelongsTo
    {
        return $this->belongsTo(Opportunity::class);
    }

    /** @return BelongsTo<Campaign, $this> */
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }

    /** @return BelongsTo<Text, $this> */
    public function text(): BelongsTo
    {
        return $this->belongsTo(Text::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
