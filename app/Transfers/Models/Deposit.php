<?php

declare(strict_types=1);

namespace App\Transfers\Models;

use App\Transfers\TransferException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * The deposit collected for a transfer and what became of it, or the fixed fee that is owed without having collected any.
 * App\Transfers\Deposits is what writes it. It is a note of what happened: nothing is charged, paid or invoiced with it.
 *
 * @property int $transfer_id
 * @property ?int $quote_id the accepted quote it was collected with
 * @property ?int $cierre_quote_id the one that counted when it ended
 * @property ?Carbon $cobrado_el null when nothing was collected
 * @property ?int $cobrado_cents VAT included
 * @property ?Carbon $caida_el
 * @property ?string $desenlace one of App\Transfers\Deposits::OUTCOMES
 * @property ?string $motivo
 * @property ?int $fijo_cents before VAT
 * @property ?int $fijo_iva_cents
 * @property ?int $devolucion_cents what goes back out of what was collected
 * @property ?int $pendiente_cents what is still owed of the fixed fee and its VAT
 * @property ?Carbon $devuelto_el
 * @property ?Carbon $pendiente_cobrado_el
 * @property ?string $estado_antes that of the transfer before it ended
 * @property ?Carbon $anulado_at
 * @property ?string $anulado_motivo
 * @property ?int $user_id who wrote it down
 */
final class Deposit extends Model
{
    /** Once written they stay as they are. What is wrong is annulled and written again. */
    public const FROZEN = ['transfer_id', 'quote_id', 'cierre_quote_id', 'cobrado_el', 'cobrado_cents', 'caida_el', 'desenlace', 'motivo', 'fijo_cents', 'fijo_iva_cents', 'devolucion_cents',
        'pendiente_cents', 'devuelto_el', 'pendiente_cobrado_el', 'estado_antes', 'anulado_at', 'anulado_motivo'];

    protected $table = 'clarto_transfer_deposits';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['transfer_id' => 'integer', 'quote_id' => 'integer', 'cierre_quote_id' => 'integer', 'cobrado_el' => 'date', 'cobrado_cents' => 'integer', 'caida_el' => 'date', 'fijo_cents' => 'integer',
            'fijo_iva_cents' => 'integer', 'devolucion_cents' => 'integer', 'pendiente_cents' => 'integer', 'devuelto_el' => 'date', 'pendiente_cobrado_el' => 'date', 'anulado_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        self::updating(function (self $deposit): void {
            $written = array_filter(self::FROZEN, fn (string $field): bool => $deposit->getRawOriginal($field) !== null);
            if ($deposit->getRawOriginal('anulado_at') !== null || $deposit->isDirty($written)) {
                throw new TransferException('traspasos_arras.motivos.congelado');
            }
        });
        self::deleting(fn () => throw new TransferException('traspasos_arras.motivos.congelado'));
    }

    /** Which date is missing: that of giving back what is left over or that of collecting what is still owed. Null when neither is. */
    public function awaits(): ?string
    {
        return match (true) {
            $this->anulado_at !== null => null,
            $this->devolucion_cents > 0 && $this->devuelto_el === null => 'devuelto_el',
            $this->pendiente_cents > 0 && $this->pendiente_cobrado_el === null => 'pendiente_cobrado_el',
            default => null,
        };
    }

    /** The fixed fee with its VAT, if it is owed. */
    public function fixed(): ?int
    {
        return $this->fijo_cents === null ? null : $this->fijo_cents + $this->fijo_iva_cents;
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

    /** @return BelongsTo<Quote, $this> */
    public function closing(): BelongsTo
    {
        return $this->belongsTo(Quote::class, 'cierre_quote_id');
    }
}
