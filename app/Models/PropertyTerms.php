<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Liberu\RealEstate\Properties\Models\Property;

/**
 * A property's data for its owner's mandate (1:1, `Property::clartoTerms`): cadastral reference, rent of the letting
 * mandate and «Configuración acuerdo de venta» of the sale mandate. Never published: the negotiation range and the
 * commission are internal.
 */
final class PropertyTerms extends Model
{
    protected $table = 'clarto_property_terms';

    protected $guarded = ['id'];

    /** Rent of the letting mandate: one fixed monthly amount, or CLARTO negotiates it between a minimum and a maximum. */
    public const RENT_MODES = ['fija', 'negociable'];

    /** Sale mandate: exclusive, or the owner may also sell through others. */
    public const SALE_MANDATES = ['exclusiva', 'sin_exclusiva'];

    /** On expiry: renewed for equal periods unless notice 15 days before, or only by written agreement. */
    public const SALE_RENEWALS = ['automatica', 'escrita'];

    /** The sale keys of a signing document (inmueble.* and contrato.*), see saleTerms(). */
    public const SALE_KEYS = ['venta_exclusiva', 'venta_sin_exclusiva', 'venta_duracion_meses', 'venta_con_plazo', 'venta_varios_meses', 'venta_sin_plazo', 'venta_prorroga_automatica', 'venta_prorroga_escrita',
        'venta_comision_pct', 'precio_venta', 'venta_comision_importe', 'venta_comision_total', 'venta_penalizacion_pct'];

    /** VAT on the fees: a private seller is told the whole amount. */
    public const VAT = 21;

    /** Weights and letters of the two control letters of a Spanish cadastral reference (Dirección General del Catastro). */
    private const CADASTRAL_WEIGHTS = [13, 15, 12, 5, 4, 17, 9, 21, 3, 7, 1];

    private const CADASTRAL_LETTERS = 'MQWERTYUIOPASDFGHJKLBZX';

    protected function casts(): array
    {
        return ['rent_fixed' => 'decimal:2', 'rent_fee' => 'decimal:2', 'rent_min' => 'decimal:2', 'rent_max' => 'decimal:2', 'sale_months' => 'integer',
            'sale_commission_pct' => 'decimal:2', 'sale_price' => 'decimal:2', 'sale_penalty_pct' => 'decimal:2'];
    }

    protected static function booted(): void
    {
        static::saving(function (self $terms): void {
            $terms->cadastral_reference = filled($terms->cadastral_reference) ? self::normalizeCadastral($terms->cadastral_reference) : null;
            // Only the amounts of the chosen rent mode are kept (no stale range behind a fixed rent, or the other way round).
            if ($terms->rent_mode !== 'fija') {
                $terms->rent_fixed = null;
            }
            if ($terms->rent_mode !== 'negociable') {
                $terms->rent_min = $terms->rent_max = null;
            }
        });
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public static function normalizeCadastral(string $value): string
    {
        return strtoupper((string) preg_replace('/[\s.\-]+/', '', $value));
    }

    /** 20 characters (14 of the plot, 4 of the unit) and its two control letters. */
    public static function isValidCadastral(?string $value): bool
    {
        $rc = self::normalizeCadastral((string) $value);
        if (! preg_match('/^[0-9A-Z]{18}[A-Z]{2}$/', $rc)) {
            return false;
        }
        $control = '';
        foreach ([substr($rc, 0, 7).substr($rc, 14, 4), substr($rc, 7, 7).substr($rc, 14, 4)] as $chunk) {
            $sum = 0;
            foreach (str_split($chunk) as $i => $char) {
                $value = ctype_digit($char) ? (int) $char : ($char <= 'N' ? ord($char) - 64 : ord($char) - 63);
                $sum = ($sum + $value * self::CADASTRAL_WEIGHTS[$i]) % 23;
            }
            $control .= self::CADASTRAL_LETTERS[$sum];
        }

        return $control === substr($rc, 18, 2);
    }

    /**
     * The rent keys of a signing document (inmueble.renta_*): «renta_fija» is filled only for a fixed rent and
     * «renta_negociable» only for a negotiable one, so the Word template's {{#renta_fija}}…{{/renta_fija}} and
     * {{#renta_negociable}}…{{/renta_negociable}} blocks show just the clause that applies.
     *
     * @return array{renta_fija: ?string, renta_negociable: ?string, renta_mensual: ?string, renta_minima: ?string, renta_maxima: ?string}
     */
    public function rentTerms(): array
    {
        $fixed = $this->rent_mode === 'fija';
        $negotiable = $this->rent_mode === 'negociable';

        return [
            'renta_fija' => $fixed ? __('propietarios.rent_modes.fija') : null,
            'renta_negociable' => $negotiable ? __('propietarios.rent_modes.negociable') : null,
            'renta_mensual' => $fixed ? $this->rent_fixed : null,
            'renta_minima' => $negotiable ? $this->rent_min : null,
            'renta_maxima' => $negotiable ? $this->rent_max : null,
        ];
    }

    /** «Precio fijo: 850 €» / «Negociable: 650 € – 750 €», or null. */
    public function rentSummary(): ?string
    {
        $rent = $this->rentTerms();
        $euros = fn (?string $v): string => number_format((float) $v, floor((float) $v) == (float) $v ? 0 : 2, ',', '.').' €';

        return match (true) {
            $rent['renta_fija'] !== null => $rent['renta_fija'].': '.$euros($rent['renta_mensual']),
            $rent['renta_negociable'] !== null => $rent['renta_negociable'].': '.$euros($rent['renta_minima']).' – '.$euros($rent['renta_maxima']),
            default => null,
        };
    }

    /**
     * «Honorarios del encargo de alquiler» before VAT: the amount set by hand when this mandate differs, else one month of
     * the fixed rent (encargo de alquiler, clause 2.2). Null with a negotiable or missing rent and no amount set.
     */
    public function rentFee(): ?string
    {
        return match (true) {
            is_numeric($this->rent_fee) => number_format((float) $this->rent_fee, 2, '.', ''),
            $this->rent_mode === 'fija' && is_numeric($this->rent_fixed) => number_format((float) $this->rent_fixed, 2, '.', ''),
            default => null,
        };
    }

    /** The seller's commission on the sale price (price × % ÷ 100), for information; null without both. */
    public function saleCommission(): ?string
    {
        return is_numeric($this->sale_price) && is_numeric($this->sale_commission_pct)
            ? number_format((float) $this->sale_price * (float) $this->sale_commission_pct / 100, 2, '.', '') : null;
    }

    /**
     * The sale keys of a signing document, like rentTerms(): one key per option, so the Word template's
     * {{#venta_exclusiva}}…{{/venta_exclusiva}} or {{#venta_prorroga_escrita}}…{{/venta_prorroga_escrita}} blocks show just
     * the clause that applies. Amounts as decimals (the signing formats them: 185.000, 4, 7.400). With no months agreed (0)
     * it has no term: nothing to renew, to be exclusive for nor to leave early.
     *
     * @return array<string, ?string>
     */
    public function saleTerms(): array
    {
        $option = fn (string $value, ?string $chosen, string $group): ?string => $chosen === $value ? __('propietarios.'.$group.'.'.$value) : null;
        $open = $this->sale_months === 0;
        $mandate = $open ? 'sin_exclusiva' : $this->sale_mandate;
        $renewal = $open ? null : $this->sale_renewal;
        $when = fn (bool $so): ?string => $so ? '1' : null;

        return [
            'venta_exclusiva' => $option('exclusiva', $mandate, 'sale_mandates'),
            'venta_sin_exclusiva' => $option('sin_exclusiva', $mandate, 'sale_mandates'),
            'venta_duracion_meses' => $this->sale_months !== null ? (string) $this->sale_months : null,
            'venta_con_plazo' => $when((int) $this->sale_months > 0),
            'venta_varios_meses' => $when((int) $this->sale_months > 1),
            'venta_sin_plazo' => $when($open),
            'venta_prorroga_automatica' => $option('automatica', $renewal, 'sale_renewals'),
            'venta_prorroga_escrita' => $option('escrita', $renewal, 'sale_renewals'),
            'venta_comision_pct' => $this->sale_commission_pct,
            'precio_venta' => $this->sale_price,
            'venta_comision_importe' => $this->saleCommission(),
            'venta_comision_total' => ($fee = $this->saleCommission()) === null ? null : number_format((float) $fee * (100 + self::VAT) / 100, 2, '.', ''),
            'venta_penalizacion_pct' => $mandate === 'exclusiva' ? $this->sale_penalty_pct : null,
        ];
    }

    /** «Venta: 185.000 € · 4 % (7.400 €) · Exclusiva», or null without a sale price. */
    public function saleSummary(): ?string
    {
        if (! is_numeric($this->sale_price)) {
            return null;
        }
        $number = fn (?string $v): string => number_format((float) $v, floor((float) $v) == (float) $v ? 0 : 2, ',', '.');

        return implode(' · ', array_filter([
            __('propietarios.sale_summary', ['price' => $number($this->sale_price)]),
            is_numeric($this->sale_commission_pct) ? $number($this->sale_commission_pct).' % ('.$number($this->saleCommission()).' €)' : null,
            filled($this->sale_mandate) ? __('propietarios.sale_mandates.'.$this->sale_mandate) : null,
        ]));
    }
}
