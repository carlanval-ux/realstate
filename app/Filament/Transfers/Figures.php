<?php

declare(strict_types=1);

namespace App\Filament\Transfers;

/**
 * Amounts as they are typed and read in Spain («80.000», «1.234,56 €») and as the calculator wants them («80000»,
 * «1234.56»). What is not a figure is handed over as typed, for the calculator to refuse it: nothing is guessed.
 */
final class Figures
{
    /** «80.000» is eighty thousand; «80000.5», eighty thousand and a half. */
    public static function amount(mixed $typed): ?string
    {
        $text = self::bare($typed);
        if ($text === null || preg_match('/^([1-9]\d{0,2}(?:\.\d{3})+|\d+)(?:,(\d+))?$/D', $text, $parts) !== 1) {
            return $text;
        }
        $whole = ltrim(str_replace('.', '', $parts[1]), '0');

        return ($whole === '' ? '0' : $whole).(isset($parts[2]) ? '.'.$parts[2] : '');
    }

    /** The same where there may be a loss: «-1.234,5». */
    public static function signed(mixed $typed): ?string
    {
        $text = self::bare($typed);

        return $text !== null && str_starts_with($text, '-') ? '-'.self::amount(substr($text, 1)) : self::amount($text);
    }

    /** In a percentage the point is never of thousands. */
    public static function percent(mixed $typed): ?string
    {
        $text = self::bare($typed);

        return $text === null ? null : str_replace(',', '.', $text);
    }

    /** «1234.5» → «1.234,5», to be put back in its field. */
    public static function shown(mixed $decimal): ?string
    {
        if (blank($decimal)) {
            return null;
        }
        [$whole, $decimals] = [...explode('.', (string) $decimal, 2), null];

        return preg_replace('/\B(?=(\d{3})+$)/', '.', $whole).($decimals === null ? '' : ','.$decimals);
    }

    public static function shownPercent(mixed $decimal): ?string
    {
        return blank($decimal) ? null : str_replace('.', ',', (string) $decimal);
    }

    public static function euros(?int $cents): string
    {
        return $cents === null ? '—' : number_format($cents / 100, 2, ',', '.')."\u{A0}€";
    }

    private static function bare(mixed $typed): ?string
    {
        $text = is_string($typed) || is_int($typed) ? (string) preg_replace('/[\s\x{00A0}\x{202F}€%]+/u', '', (string) $typed) : '';

        return $text === '' ? null : $text;
    }
}
