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

    /** Sale mandate, clause 2.3: when the buyer forfeits the arras, CLARTO refunds this share of what the owner paid. */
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
