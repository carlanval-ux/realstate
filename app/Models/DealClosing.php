<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Liberu\RealEstate\Properties\Domain\PropertyStatus;
use Liberu\RealEstate\Properties\Models\Property;

/**
 * «Cierre de la operación» of a property: one row per attempt (see the migration). The current one is the latest not
 * forfeited; forfeited ones stay as history.
 */
final class DealClosing extends Model
{
    public const SALE = 'venta';

    public const RENT = 'alquiler';

    /**
     * Sale mandate, clause 2.3: when the buyer forfeits the arras, CLARTO refunds this share of what the OWNER paid, and
     * keeps the rest, which is discounted from the owner's fees of the next sale (resaleOwnerFee()). Only the owner's fees:
     * the buyer's fees will depend on a contract with the buyer that does not exist yet (owner, 2026-12-12), so they are
     * neither refunded nor discounted here.
     */
    public const FORFEIT_REFUND = 0.5;

    protected $table = 'clarto_deal_closings';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['deposit_on' => 'date', 'completion_on' => 'date', 'forfeited_on' => 'date', 'listed_price' => 'decimal:2', 'final_price' => 'decimal:2',
            'fee_owner' => 'decimal:2', 'fee_buyer' => 'decimal:2', 'owner_refund' => 'decimal:2'];
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public static function current(Property $property): ?self
    {
        return self::query()->where('property_id', $property->getKey())->whereNull('forfeited_on')->latest('id')->first();
    }

    public static function operationFor(Property $property): string
    {
        $deal = $property->deal_type instanceof \BackedEnum ? $property->deal_type->value : $property->deal_type;

        return $deal === 'sale' || $deal === null ? self::SALE : self::RENT;
    }

    public static function suggestedRefund(?self $closing): ?float
    {
        return $closing?->fee_owner === null ? null : round((float) $closing->fee_owner * self::FORFEIT_REFUND, 2);
    }

    /**
     * Owner's fees of the next sale after forfeited arras (clause 2.3), for the same mandate: the full fees minus what CLARTO
     * kept of the forfeited attempts (fee_owner − owner_refund). Null when there is nothing kept, a closing is in progress,
     * the property is for rent, or a new mandate was signed after the forfeit.
     * Full fees = the mandate's commission % × its sale price (else the property's price), else the first forfeited fee_owner.
     *
     * @return array{full: float, kept: float, due: float}|null
     */
    public static function resaleOwnerFee(Property $property): ?array
    {
        if (self::operationFor($property) !== self::SALE || self::current($property) !== null) {
            return null;
        }
        $mandate = DB::table('clarto_signature_requests')->where('property_id', $property->getKey())->where('status', 'completada')
            ->where('template_key', 'like', \App\Owners\OwnerIntakes::SALE_TEMPLATE_KEY.'%')->max('completed_at');   // the SALE mandate (and its company variant)
        $forfeited = self::query()->where('property_id', $property->getKey())->where('operation', self::SALE)->whereNotNull('forfeited_on')
            ->when($mandate !== null, fn ($q) => $q->where('forfeited_on', '>=', substr((string) $mandate, 0, 10)))->orderBy('id')->get();
        $kept = round($forfeited->sum(fn (self $c): float => max(0, (float) $c->fee_owner - (float) $c->owner_refund)), 2);
        if ($kept <= 0) {
            return null;
        }
        $terms = DB::table('clarto_property_terms')->where('property_id', $property->getKey())->first(['sale_commission_pct', 'sale_price']);
        $price = $terms?->sale_price ?? $property->price;
        $full = is_numeric($terms?->sale_commission_pct) && is_numeric($price) ? round((float) $price * (float) $terms->sale_commission_pct / 100, 2)
            : (float) $forfeited->first()->fee_owner;

        return ['full' => $full, 'kept' => $kept, 'due' => max(0.0, round($full - $kept, 2))];
    }

    /**
     * The owner's fees to charge now (e.g. «Pasar a albarán»): those of the closing in progress, else the resale ones
     * already discounted (resaleOwnerFee()), else null.
     */
    public static function proposedOwnerFee(Property $property): ?float
    {
        $current = self::current($property);

        return $current !== null ? ($current->fee_owner === null ? null : (float) $current->fee_owner) : self::resaleOwnerFee($property)['due'] ?? null;
    }

    /**
     * The buyer forfeited the arras: keep this attempt with the date and the refund, and put the property back on sale
     * (written in its status history, as the panel's status actions do). The mandate counts again from $on (clause 2.3).
     */
    public function forfeit(CarbonInterface $on, ?float $refund, ?int $userId): void
    {
        DB::transaction(function () use ($on, $refund, $userId): void {
            $this->forceFill(['forfeited_on' => $on->toDateString(), 'owner_refund' => $refund, 'updated_by' => $userId])->save();
            $property = Property::query()->find($this->property_id);
            $from = $property?->getRawOriginal('status');
            if ($property !== null && $from !== PropertyStatus::Available->value) {
                $property->forceFill(['status' => PropertyStatus::Available])->save();
                $property->history()->create(['team_id' => $property->team_id, 'actor_id' => $userId ?? $property->created_by, 'event' => 'status_changed',
                    'changes' => ['from' => $from, 'to' => PropertyStatus::Available->value]]);
            }
        });
    }
}
