<?php

declare(strict_types=1);

namespace App\Transfers\Models;

use App\Models\User;
use App\Transfers\TransferException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A quote for the transfer of a business: a simulation while it is being worked on and, once issued, what was offered,
 * with its price frozen whatever happens to the fee schedule. A change is another quote that replaces it (replaces_id).
 * App\Transfers\Quotes is what creates, issues and changes them.
 *
 * @property int $team_id
 * @property string $referencia
 * @property ?int $user_id who carries it
 * @property ?string $titulo
 * @property string $estado one of STATES
 * @property array<string, mixed> $entrada what was asked for
 * @property ?array<string, mixed> $resultado what App\Transfers\Fees\Calculator answered
 * @property ?array<string, mixed> $negocio
 * @property ?int $tariff_id
 * @property ?int $replaces_id
 * @property ?int $transfer_id the file of the business, when it has one
 * @property ?string $motivo_cambio
 * @property int $total_cents
 * @property ?array<string, mixed> $conflicto
 * @property ?array<string, mixed> $aprobacion
 * @property ?Carbon $valido_hasta
 * @property ?Carbon $emitido_at
 * @property ?Carbon $aceptado_at
 * @property ?list<array{at: string, user_id: ?int, nombre: ?string, que: string, datos: array<string, mixed>}> $historial
 */
final class Quote extends Model
{
    public const STATES = ['simulacion', 'emitido', 'aceptado', 'rechazado', 'sustituido'];

    /** What an issued quote can no longer change. */
    public const FROZEN = ['entrada', 'resultado', 'tariff_id', 'total_cents', 'negocio'];

    /** changes() when whoever is changing it read it, if they say so: App\Transfers\Quotes refuses to work on what they have not seen. */
    public ?int $read = null;

    protected $table = 'clarto_transfer_quotes';

    protected $guarded = ['id'];

    protected $attributes = ['estado' => 'simulacion', 'total_cents' => 0];

    protected function casts(): array
    {
        return ['entrada' => 'array', 'resultado' => 'array', 'negocio' => 'array', 'conflicto' => 'array', 'aprobacion' => 'array', 'historial' => 'array',
            'total_cents' => 'integer', 'transfer_id' => 'integer', 'valido_hasta' => 'date', 'emitido_at' => 'datetime', 'aceptado_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        self::creating(function (self $quote): void {
            if ($quote->getAttribute('referencia') === null) {
                $quote->referencia = self::nextReference((int) $quote->team_id);
            }
        });
        self::updating(function (self $quote): void {
            // Back to simulation would unlock it, so that is refused as well.
            if ($quote->getOriginal('estado') !== 'simulacion' && ($quote->isDirty(self::FROZEN) || $quote->estado === 'simulacion')) {
                throw new TransferException('presupuesto_bloqueado');
            }
        });
        self::deleting(function (self $quote): void {
            if ($quote->getOriginal('estado') !== 'simulacion') {
                throw new TransferException('presupuesto_bloqueado');
            }
        });
    }

    /**
     * TR-2027-00001 for a quote, TN-2027-00001 for a transfer: correlative per company and year. The counter row stays locked
     * until the commit, so two made at once never share a number; unique (team_id, referencia) is the last guard.
     */
    public static function nextReference(int $teamId, string $series = 'TR'): string
    {
        $column = $series === 'TN' ? 'last_transfer' : 'last';
        $year = (int) now('Europe/Madrid')->year;

        return DB::transaction(function () use ($teamId, $year, $series, $column): string {
            $counter = DB::table('clarto_transfer_counters')->where('team_id', $teamId)->where('year', $year);
            DB::table('clarto_transfer_counters')->insertOrIgnore(['team_id' => $teamId, 'year' => $year]);
            (clone $counter)->increment($column);

            return sprintf('%s-%d-%05d', $series, $year, (int) (clone $counter)->value($column));
        });
    }

    /** Issued and past its last day, which still counts. An accepted one no longer expires. */
    public function expired(): bool
    {
        return $this->estado === 'emitido' && $this->valido_hasta !== null && now('Europe/Madrid')->toDateString() > $this->valido_hasta->toDateString();
    }

    public function editable(): bool
    {
        return $this->estado === 'simulacion';
    }

    /** Its fees do not follow the price of the transfer: they come from no formula or something was agreed on top. */
    public function fixed(): bool
    {
        $service = $this->resultado['servicio'] ?? null;

        return ! is_array($service['formula'] ?? null) || ($service['suplementos'] ?? []) !== [] || ($service['ajustes'] ?? []) !== [];
    }

    /** Nothing in its fees is left to be known: they are fixed or that price is the final one. Otherwise its papers say they are an estimate. */
    public function closed(): bool
    {
        return $this->fixed() || ($this->entrada['origen_precio'] ?? null) === 'definitivo';
    }

    /**
     * Its service is shared out, or charged to somebody no new quote may charge it to: it comes from when that could be
     * chosen. Now the seller pays all of A and one side, either of them, all of B (App\Transfers\Quotes::charged).
     */
    public function shared(): bool
    {
        $service = $this->entrada['modalidad'] ?? null;
        $type = $this->entrada['reparto']['tipo'] ?? 'vendedor';

        return $service !== null && $type !== 'vendedor' && ! ($service === 'B' && $type === 'comprador');
    }

    /** How many times it has changed: everything done to it leaves a line in its history. */
    public function changes(): int
    {
        return count($this->historial ?? []);
    }

    /**
     * Adds a line to its history, without saving.
     *
     * @param  array<string, mixed>  $datos
     */
    public function log(string $que, ?User $quien, array $datos = []): void
    {
        $this->historial = [...($this->historial ?? []), ['at' => now()->toIso8601String(), 'user_id' => $quien?->getKey(), 'nombre' => $quien?->name, 'que' => $que, 'datos' => $datos]];
    }

    /** @return HasMany<Payer, $this> */
    public function payers(): HasMany
    {
        return $this->hasMany(Payer::class)->orderBy('orden')->orderBy('id');
    }

    /** @return BelongsTo<Tariff, $this> */
    public function tariff(): BelongsTo
    {
        return $this->belongsTo(Tariff::class);
    }

    /** @return BelongsTo<self, $this> */
    public function replaces(): BelongsTo
    {
        return $this->belongsTo(self::class, 'replaces_id');
    }

    /** @return HasMany<self, $this> */
    public function replacements(): HasMany
    {
        return $this->hasMany(self::class, 'replaces_id');
    }

    /** @return BelongsTo<Transfer, $this> */
    public function transfer(): BelongsTo
    {
        return $this->belongsTo(Transfer::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
