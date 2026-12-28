<?php

declare(strict_types=1);

namespace App\Transfers\Models;

use App\Transfers\TransferException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Liberu\RealEstate\Parties\Models\Party;

/**
 * Who pays a quote, how much and whether they have accepted it. The amounts are frozen with the quote; the person's details
 * may still be completed for their documents.
 *
 * @property int $quote_id
 * @property string $clave
 * @property string $rol vendedor|comprador
 * @property int $orden
 * @property ?int $party_id the contact of the CRM, when it is one
 * @property ?array<string, ?string> $cliente
 * @property ?string $porcentaje
 * @property int $servicio_cents
 * @property int $revision_cents
 * @property int $base_cents
 * @property int $iva_cents
 * @property int $total_cents
 * @property ?Carbon $aceptado_at
 * @property ?int $aceptado_por
 * @property ?string $aceptacion_nota
 */
final class Payer extends Model
{
    public const FROZEN = ['quote_id', 'clave', 'rol', 'porcentaje', 'servicio_cents', 'revision_cents', 'base_cents', 'iva_cents', 'total_cents'];

    protected $table = 'clarto_transfer_payers';

    protected $guarded = ['id'];

    protected $attributes = ['orden' => 0, 'servicio_cents' => 0, 'revision_cents' => 0, 'base_cents' => 0, 'iva_cents' => 0, 'total_cents' => 0];

    protected function casts(): array
    {
        return ['cliente' => 'array', 'orden' => 'integer', 'servicio_cents' => 'integer', 'revision_cents' => 'integer', 'base_cents' => 'integer', 'iva_cents' => 'integer',
            'total_cents' => 'integer', 'aceptado_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        self::updating(function (self $payer): void {
            if ($payer->isDirty(self::FROZEN)) {
                $payer->ensureQuoteOpen();
            }
        });
        self::deleting(fn (self $payer) => $payer->ensureQuoteOpen());
    }

    /** Asked to the database: the quote in memory may be an old copy. */
    private function ensureQuoteOpen(): void
    {
        if (Quote::query()->whereKey($this->getOriginal('quote_id'))->value('estado') !== 'simulacion') {
            throw new TransferException('presupuesto_bloqueado');
        }
    }

    /** @return BelongsTo<Quote, $this> */
    public function quote(): BelongsTo
    {
        return $this->belongsTo(Quote::class);
    }

    /** @return BelongsTo<Party, $this> */
    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class);
    }
}
