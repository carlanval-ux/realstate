<?php

declare(strict_types=1);

namespace App\Transfers\Models;

use App\Albaranes\Albaran;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A milestone that has been reached, and so is to be billed, or the fixed fee. App\Transfers\Charges writes it.
 *
 * @property int $transfer_id
 * @property ?int $quote_id the accepted quote it was worked out with
 * @property ?int $deposit_id where the fixed fee comes from
 * @property string $concepto one of CONCEPTS
 * @property string $rol the role of the payer
 * @property int $orden that of the milestone
 * @property string $hito
 * @property int $base_cents negative when it is given back
 * @property int $iva_cents
 * @property Carbon $alcanzado_el
 * @property ?int $albaran_id
 * @property ?Carbon $anulado_at
 * @property ?string $anulado_motivo
 * @property ?int $user_id
 */
final class Charge extends Model
{
    public const CONCEPTS = ['servicio', 'revision', 'fijo'];

    protected $table = 'clarto_transfer_charges';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['transfer_id' => 'integer', 'quote_id' => 'integer', 'deposit_id' => 'integer', 'orden' => 'integer', 'base_cents' => 'integer', 'iva_cents' => 'integer', 'alcanzado_el' => 'date', 'albaran_id' => 'integer', 'anulado_at' => 'datetime'];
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

    /** @return BelongsTo<Deposit, $this> */
    public function deposit(): BelongsTo
    {
        return $this->belongsTo(Deposit::class);
    }

    /**
     * Null once it is deleted, as if it had never been made.
     *
     * @return BelongsTo<Albaran, $this>
     */
    public function albaran(): BelongsTo
    {
        return $this->belongsTo(Albaran::class);
    }
}
