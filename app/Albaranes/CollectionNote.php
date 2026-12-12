<?php

declare(strict_types=1);

namespace App\Albaranes;

use App\Models\DealClosing;
use App\Models\PropertyTerms;
use App\Owners\OwnerIntakes;
use App\Signing\SignatureRequest;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\RealEstate\Instructions\Models\Instruction;
use Liberu\RealEstate\Parties\Models\Party;
use Liberu\RealEstate\Properties\Models\Property;
use RuntimeException;

/**
 * «Nota» de cobro: what a signed mandate is expected to bring in, before the albarán (Prefactura → Notas).
 * Created when an owner mandate is signed (Signing::afterSigned) or by hand (e.g. the buyer's fees).
 * prevista → convertida (it became an albarán, same numbering and circuit as any other) | perdida (date and reason).
 * A note is never deleted, and its amount is never invented: without data it stays empty with a warning.
 */
final class CollectionNote extends Model
{
    public const EXPECTED = 'prevista';

    public const CONVERTED = 'convertida';

    public const LOST = 'perdida';

    public const STATUSES = [self::EXPECTED, self::CONVERTED, self::LOST];

    public const COLORS = [self::EXPECTED => 'warning', self::CONVERTED => 'success', self::LOST => 'danger'];

    public const PAYERS = ['propiedad', 'comprador', 'inquilino'];

    /** VAT on CLARTO's fees (encargo de venta 2.3, encargo de alquiler 2.2: «más IVA» / «más los impuestos»). */
    public const VAT = 21.0;

    protected $table = 'clarto_collection_notes';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['base_amount' => 'decimal:2', 'vat_pct' => 'decimal:2', 'issued_on' => 'date', 'lost_on' => 'date', 'converted_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::creating(function (self $n): void {
            $n->number ??= 'tmp-'.Str::ulid();
            $n->status ??= self::EXPECTED;
            $n->issued_on ??= now();
        });
        // Correlative like the albaranes (ALB-…), from the id: never repeated.
        static::created(function (self $n): void {
            if (str_starts_with($n->number, 'tmp-')) {
                $n->forceFill(['number' => sprintf('NOTA-%d-%05d', now()->year, $n->getKey())])->saveQuietly();
            }
        });
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class);
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public function instruction(): BelongsTo
    {
        return $this->belongsTo(Instruction::class);
    }

    public function albaran(): BelongsTo
    {
        return $this->belongsTo(Albaran::class)->withTrashed();
    }

    public function signatureRequest(): BelongsTo
    {
        return $this->belongsTo(SignatureRequest::class);
    }

    public function isOpen(): bool
    {
        return $this->status === self::EXPECTED;
    }

    /** Base plus VAT, or null without an amount. */
    public function total(): ?float
    {
        return $this->base_amount === null ? null : round((float) $this->base_amount * (1 + (float) $this->vat_pct / 100), 2);
    }

    /**
     * The note of a signed owner mandate (rental «contrato-propietario*», sale «encargo-venta*»), once: a repeated webhook
     * returns the same note (unique signature_request_id). Null for any other document or a fictitious («PRUEBA») template.
     */
    public static function fromSignature(SignatureRequest $request): ?self
    {
        $key = (string) $request->template_key;
        $origin = str_starts_with($key, OwnerIntakes::SALE_TEMPLATE_KEY) ? 'venta' : (str_starts_with($key, OwnerIntakes::TEMPLATE_KEY) ? 'alquiler' : null);
        $party = $request->party_id ? Party::query()->find($request->party_id) : null;
        if ($origin === null || $party === null || $request->template()->value('fictitious')) {
            return null;
        }
        $instruction = $request->instruction_id ? Instruction::query()->find($request->instruction_id) : null;
        $propertyId = $request->property_id ?? $instruction?->property_id;
        $terms = $propertyId ? PropertyTerms::query()->where('property_id', $propertyId)->first() : null;
        [$base, $concept, $warning] = self::expected($origin, $terms);

        return self::query()->createOrFirst(['signature_request_id' => $request->getKey()], [
            'team_id' => $request->team_id ?? $party->team_id, 'party_id' => $party->getKey(), 'property_id' => $propertyId,
            'instruction_id' => $instruction?->getKey(), 'origin' => $origin, 'payer' => 'propiedad', 'concept' => $concept,
            'base_amount' => $base, 'vat_pct' => self::VAT, 'amount_warning' => $warning,
            'issued_on' => ($request->completed_at ?? now())->toDateString(), 'created_by' => $request->created_by,
        ]);
    }

    /**
     * Expected fees (before VAT) of a mandate, from the property's terms when the mandate was signed:
     * sale = price × commission % (clause 2.3); rental = «Honorarios del encargo de alquiler» (PropertyTerms::rentFee(): the
     * amount set by hand, else one month of a fixed rent, clause 2.2). A negotiable or
     * missing rent, or a sale without price or %, gives no amount and says why.
     *
     * @return array{0: ?float, 1: string, 2: ?string} base, concept, warning
     */
    public static function expected(string $origin, ?PropertyTerms $terms): array
    {
        $eur = fn (float $v): string => number_format($v, floor($v) == $v ? 0 : 2, ',', '.');
        if ($origin === 'venta') {
            if (is_numeric($terms?->sale_price) && is_numeric($terms?->sale_commission_pct)) {
                return [(float) $terms->saleCommission(), __('albaranes.notas.conceptos.venta_con', ['pct' => $eur((float) $terms->sale_commission_pct), 'precio' => $eur((float) $terms->sale_price)]), null];
            }

            return [null, __('albaranes.notas.conceptos.venta'), __('albaranes.notas.avisos.venta')];
        }
        if (is_numeric($terms?->rent_fee)) {   // «Honorarios del encargo de alquiler» set by hand for this mandate
            return [(float) $terms->rent_fee, __('albaranes.notas.conceptos.alquiler_pactado', ['importe' => $eur((float) $terms->rent_fee)]), null];
        }
        if ($terms?->rentFee() !== null) {
            return [(float) $terms->rentFee(), __('albaranes.notas.conceptos.alquiler_con', ['renta' => $eur((float) $terms->rent_fixed)]), null];
        }

        return [null, __('albaranes.notas.conceptos.alquiler'),
            $terms?->rent_mode === 'negociable' ? __('albaranes.notas.avisos.negociable', ['resumen' => (string) $terms->rentSummary()]) : __('albaranes.notas.avisos.alquiler')];
    }

    /**
     * Amount to propose on «Pasar a albarán»: the fees of the «Cierre de la operación» for this payer, else the note's.
     * The owner's come from DealClosing::proposedOwnerFee() (PR #172) when present: after arras lost by a buyer and before
     * the new closing is recorded, the resale fees less the 50 % already kept (clause 2.3).
     */
    public function proposedAmount(): ?float
    {
        $property = $this->property_id ? Property::query()->find($this->property_id) : null;
        // ponytail: method_exists until #172 is merged; then call DealClosing::proposedOwnerFee() directly.
        $fee = match (true) {
            $property === null => null,
            $this->payer !== 'propiedad' => DealClosing::current($property)?->fee_buyer,
            method_exists(DealClosing::class, 'proposedOwnerFee') => DealClosing::proposedOwnerFee($property),
            default => DealClosing::current($property)?->fee_owner,
        };

        return $fee !== null ? (float) $fee : ($this->base_amount === null ? null : (float) $this->base_amount);
    }

    /** «Pasar a albarán»: a draft albarán of the client with one line, linked back; the note is marked converted. */
    public function convertToAlbaran(string $concept, float $amount, float $vatPct, ?int $userId = null): Albaran
    {
        return DB::transaction(function () use ($concept, $amount, $vatPct, $userId): Albaran {
            $note = self::query()->lockForUpdate()->findOrFail($this->getKey());
            if (! $note->isOpen()) {
                throw new RuntimeException(__('albaranes.notas.no_prevista'));
            }
            $party = Party::query()->findOrFail($note->party_id);
            $albaran = Albaran::query()->create(Albaran::clientDataFor($party) + [
                'team_id' => $note->team_id, 'created_by' => $userId, 'party_id' => $party->getKey(), 'property_id' => $note->property_id,
                'instruction_id' => $note->instruction_id, 'service_date' => now()->toDateString(), 'notes' => __('albaranes.notas.desde', ['n' => $note->number]),
            ]);
            $albaran->lines()->create(['description' => $concept, 'quantity' => 1, 'unit_price' => $amount, 'discount_pct' => 0, 'vat_pct' => $vatPct, 'sort' => 1]);
            $note->forceFill(['status' => self::CONVERTED, 'albaran_id' => $albaran->getKey(), 'converted_at' => now()])->save();
            $this->setRawAttributes($note->getAttributes(), true);

            return $albaran;
        });
    }

    /** «Dar por perdida»: the operation fell through. The note stays, with the date and the reason. */
    public function markLost(CarbonInterface $on, string $reason): void
    {
        if (! $this->isOpen()) {
            throw new RuntimeException(__('albaranes.notas.no_prevista'));
        }
        $this->forceFill(['status' => self::LOST, 'lost_on' => $on->toDateString(), 'lost_reason' => $reason])->save();
    }
}
