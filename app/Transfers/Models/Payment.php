<?php

declare(strict_types=1);

namespace App\Transfers\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Money that has come in, or gone back, apart from the deposit. A note of what happened: nothing is charged with it.
 *
 * @property int $transfer_id
 * @property ?int $quote_id the accepted quote it was for: it says which engagement
 * @property string $concepto servicio or revision
 * @property string $rol the role of the payer
 * @property int $cents VAT included; negative when it was given back
 * @property Carbon $fecha
 * @property ?string $nota
 * @property ?Carbon $anulado_at
 * @property ?string $anulado_motivo
 * @property ?int $user_id
 */
final class Payment extends Model
{
    protected $table = 'clarto_transfer_payments';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['transfer_id' => 'integer', 'quote_id' => 'integer', 'cents' => 'integer', 'fecha' => 'date', 'anulado_at' => 'datetime'];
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
}
