<?php

declare(strict_types=1);

namespace App\Intelligence\Data\Models;

use App\Intelligence\Data\Models\Concerns\HasProvenance;
use App\Intelligence\Data\Models\Concerns\HasSurfaces;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;

/**
 * A closed sale or rental (clarto_ii_transactions): notarial or registry data when the licence allows it, a provider's
 * closing, or one of CLARTO's own (origen = clarto). It needs evidence of the closing, a price and a closing date: a
 * withdrawn listing, on its own, is never a transaction (§3).
 */
final class Transaction extends Model
{
    use HasProvenance;
    use HasSurfaces;

    public const ORIGINS = ['proveedor', 'clarto'];

    /** What proves the closing. «Anuncio retirado» is deliberately not here. */
    public const EVIDENCE = ['escritura', 'notarial', 'registral', 'proveedor_cierre', 'cierre_clarto'];

    protected $table = 'clarto_ii_transactions';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        self::saving(function (self $transaction): void {
            if (! in_array($transaction->evidencia, self::EVIDENCE, true) || $transaction->fecha_cierre === null || $transaction->precio === null) {
                throw new InvalidArgumentException(__('inteligencia.errores.retirado_no_es_venta'));
            }
            if (! in_array($transaction->origen, self::ORIGINS, true)) {
                throw new InvalidArgumentException(__('inteligencia.errores.origen', ['origen' => (string) $transaction->origen]));
            }
        });
    }

    protected function casts(): array
    {
        return ['precio' => 'decimal:2', 'fecha_cierre' => 'date', 'atributos' => 'array'];
    }

    /** @return BelongsTo<Listing, $this> */
    public function listing(): BelongsTo
    {
        return $this->belongsTo(Listing::class);
    }
}
