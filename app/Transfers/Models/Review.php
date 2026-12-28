<?php

declare(strict_types=1);

namespace App\Transfers\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * The independent review of a business, for whoever contracts it. Its scope is that of its quote. App\Transfers\Reviews writes it.
 *
 * @property int $transfer_id
 * @property ?int $quote_id the accepted quote it comes from
 * @property string $para the role of the payer who contracts it
 * @property string $estado one of STATES
 * @property ?int $encargado_id who does it
 * @property ?Carbon $plazo_el
 * @property ?string $conclusiones
 * @property ?string $motivo why it was called off or opened again
 * @property ?int $user_id
 */
final class Review extends Model
{
    public const STATES = ['en_curso', 'nota_entregada', 'informe_entregado', 'cancelada'];

    protected $table = 'clarto_transfer_reviews';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['transfer_id' => 'integer', 'quote_id' => 'integer', 'encargado_id' => 'integer', 'plazo_el' => 'date', 'conclusiones' => 'encrypted', 'motivo' => 'encrypted'];
    }

    /** @return BelongsTo<Transfer, $this> */
    public function transfer(): BelongsTo
    {
        return $this->belongsTo(Transfer::class);
    }

    /** @return BelongsTo<Quote, $this> */
    public function quote(): BelongsTo
    {
        return $this->belongsTo(Quote::class);
    }

    /** @return BelongsTo<User, $this> */
    public function encargado(): BelongsTo
    {
        return $this->belongsTo(User::class, 'encargado_id');
    }

    /** @return HasMany<Finding, $this> */
    public function findings(): HasMany
    {
        return $this->hasMany(Finding::class);
    }

    /** @return HasMany<Report, $this> */
    public function reports(): HasMany
    {
        return $this->hasMany(Report::class);
    }
}
