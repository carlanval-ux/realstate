<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Liberu\RealEstate\Properties\Models\Property;

/**
 * A property's data for its owner's mandate (1:1, `Property::clartoTerms`): cadastral reference and rent of the
 * letting mandate. Never published: the negotiation range is internal.
 */
final class PropertyTerms extends Model
{
    protected $table = 'clarto_property_terms';

    protected $guarded = ['id'];

    /** Rent of the letting mandate: one fixed monthly amount, or CLARTO negotiates it between a minimum and a maximum. */
    public const RENT_MODES = ['fija', 'negociable'];

    /** Weights and letters of the two control letters of a Spanish cadastral reference (Dirección General del Catastro). */
    private const CADASTRAL_WEIGHTS = [13, 15, 12, 5, 4, 17, 9, 21, 3, 7, 1];

    private const CADASTRAL_LETTERS = 'MQWERTYUIOPASDFGHJKLBZX';

    protected function casts(): array
    {
        return ['rent_fixed' => 'decimal:2', 'rent_min' => 'decimal:2', 'rent_max' => 'decimal:2'];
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
}
