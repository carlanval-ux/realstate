<?php

declare(strict_types=1);

namespace App\Transfers\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Something the independent review has found, how serious it is and what to do about it.
 *
 * @property int $review_id
 * @property ?int $request_id the document of the transfer it comes from
 * @property string $categoria one of App\Transfers\Fees\Calculator::AREAS
 * @property string $descripcion
 * @property ?string $evidencia
 * @property string $riesgo one of RISKS
 * @property ?int $impacto_cents
 * @property ?int $responsable_id
 * @property ?string $recomendacion
 * @property ?Carbon $limite_el
 * @property string $estado one of STATES
 * @property ?string $motivo why it was dismissed
 * @property ?int $user_id
 */
final class Finding extends Model
{
    /** The most serious first. */
    public const RISKS = ['critico', 'alto', 'moderado', 'bajo', 'sin_verificar'];

    public const STATES = ['abierto', 'en_tramite', 'resuelto', 'descartado'];

    protected $table = 'clarto_transfer_findings';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['review_id' => 'integer', 'request_id' => 'integer', 'descripcion' => 'encrypted', 'evidencia' => 'encrypted', 'recomendacion' => 'encrypted', 'motivo' => 'encrypted', 'impacto_cents' => 'integer', 'responsable_id' => 'integer', 'limite_el' => 'date'];
    }

    /** @return BelongsTo<Review, $this> */
    public function review(): BelongsTo
    {
        return $this->belongsTo(Review::class);
    }

    /** @return BelongsTo<DocumentRequest, $this> */
    public function request(): BelongsTo
    {
        return $this->belongsTo(DocumentRequest::class, 'request_id');
    }

    /** @return BelongsTo<User, $this> */
    public function responsable(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsable_id');
    }
}
