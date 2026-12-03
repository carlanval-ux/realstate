<?php

declare(strict_types=1);

namespace App\Support;

use RuntimeException;

/**
 * CLARTO corporate identity v2.0 («Lo complejo, claro», 30/11/2026): the one place for the brand files and colours
 * used by the panels (App\Filament\ClartoBrand), the PDFs and the e-mails. Manual: verde #108474 and azul #117D9B
 * lead; naranja solar #EF6500 only as a punctual accent (≤ 5 %), always the needle of the isotipo.
 *
 * The SVGs in public/brand are the pack's own vectors (L05 CLARTO SOLUTIONS horizontal, L03 isotipo «aguja naranja»)
 * with the clear space cropped from the viewBox; their paths are drawn into PDFs as vectors by pdfVector().
 */
final class Brand
{
    public const GREEN = '108474';

    public const BLUE = '117D9B';

    /** Text and dark surfaces (wordmark, body text). */
    public const NAVY = '0B3C4D';

    /** Dark green for headers and bands (successor of the v1 petrol #173D38). */
    public const EMERALD = '094D43';

    /** Accent only: small marks, short rules, the isotipo's needle. */
    public const ORANGE = 'EF6500';

    /** Accessible orange for small labels on light backgrounds. */
    public const ORANGE_TEXT = 'B84A00';

    /** Light orange for small labels on dark bands. */
    public const ORANGE_LIGHT = 'FFB188';

    /** Secondary text (navy, softened; 6.4:1 on white). */
    public const MUTED = '46626C';

    public const SUN = 'FFFDF9';

    public const SAND = 'F6EFE2';

    public const AQUA = 'E3F6F3';

    public const LINE = 'D8ECEA';

    public const LOGO = 'brand/clarto-solutions.svg';

    /** White lettering, orange needle: for dark backgrounds. */
    public const LOGO_NEGATIVE = 'brand/clarto-solutions-negativo.svg';

    /** The logo of clarto.es (public/brand/v2 of the website, clear space cropped): reports and what goes with them. */
    public const LOGO_REPORT = 'brand/clarto-horizontal.svg';

    public const ISOTIPO = 'brand/clarto-isotipo.svg';

    public const ISOTIPO_NEGATIVE = 'brand/clarto-isotipo-negativo.svg';

    /**
     * Filament palettes: Filament's lightness ladder on the brand hue, shade 600 = the brand colour. Shade 500 (button
     * hover) is darker than Filament's (L 0.60, not 0.68) so that buttons keep the brand colour with white text:
     * Filament's contrast check otherwise falls back to the pale 400 shade with dark text.
     */
    public const GREEN_PALETTE = [50 => 'oklch(0.977 0.008 180.0)', 100 => 'oklch(0.950 0.019 180.0)', 200 => 'oklch(0.905 0.036 180.0)', 300 => 'oklch(0.840 0.061 180.0)', 400 => 'oklch(0.754 0.086 180.0)', 500 => 'oklch(0.600 0.097 180.0)', 600 => '#108474', 700 => 'oklch(0.515 0.085 180.0)', 800 => 'oklch(0.446 0.071 180.0)', 900 => 'oklch(0.395 0.057 180.0)', 950 => 'oklch(0.278 0.041 180.0)'];

    public const BLUE_PALETTE = [50 => 'oklch(0.977 0.008 223.2)', 100 => 'oklch(0.950 0.019 223.2)', 200 => 'oklch(0.905 0.037 223.2)', 300 => 'oklch(0.840 0.062 223.2)', 400 => 'oklch(0.754 0.088 223.2)', 500 => 'oklch(0.600 0.099 223.2)', 600 => '#117D9B', 700 => 'oklch(0.515 0.087 223.2)', 800 => 'oklch(0.446 0.072 223.2)', 900 => 'oklch(0.395 0.058 223.2)', 950 => 'oklch(0.278 0.042 223.2)'];

    /** @var array<string, array{box: array{0: float, 1: float, 2: float, 3: float}, paths: list<array{0: string, 1: string}>}> */
    private static array $vectors = [];

    /** Favicon, app icons and web manifest for a page's <head>. */
    public static function headLinks(): string
    {
        return '<link rel="icon" href="'.e(asset('favicon.ico')).'" sizes="48x48">'
            .'<link rel="apple-touch-icon" href="'.e(asset('apple-touch-icon.png')).'">'
            .'<link rel="manifest" href="'.e(asset('site.webmanifest')).'">'
            .'<meta name="theme-color" content="#'.self::GREEN.'">';
    }

    /** Small orange label under the logo on the sign-in screens (accessible orange; light orange in dark mode). */
    public static function eyebrow(string $text): string
    {
        return '<style>.clarto-eyebrow{margin-top:-.5rem;text-align:center;letter-spacing:.18em;text-transform:uppercase;font-size:.72rem;font-weight:600;color:#'.self::ORANGE_TEXT.'}'
            .'.dark .clarto-eyebrow{color:#'.self::ORANGE_LIGHT.'}</style><p class="clarto-eyebrow">'.e($text).'</p>';
    }

    /** Width in points of a brand SVG drawn $height points high. */
    public static function pdfWidth(string $file, float $height): float
    {
        $box = self::vector($file)['box'];

        return $height * $box[2] / $box[3];
    }

    /**
     * PDF content-stream operators drawing a brand SVG at ($x, $top) — top-left origin, points — $height points high,
     * on a page $pageHeight points high. Deterministic (same input, same bytes).
     */
    public static function pdfVector(string $file, float $x, float $top, float $height, float $pageHeight): string
    {
        ['box' => [$vx, $vy, , $vh], 'paths' => $paths] = self::vector($file);
        $s = $height / $vh;
        $ops = sprintf("q %.4F 0 0 %.4F %.4F %.4F cm\n", $s, -$s, $x - $vx * $s, $pageHeight - $top + $vy * $s);
        foreach ($paths as [$hex, $d]) {
            $ops .= self::rgb($hex).' rg '.$d." f*\n";
        }

        return $ops."Q\n";
    }

    /** "r g b" (0–1) of a hex colour, for PDF operators. */
    public static function rgb(string $hex): string
    {
        $hex = ltrim($hex, '#');

        return sprintf('%.3F %.3F %.3F', hexdec(substr($hex, 0, 2)) / 255, hexdec(substr($hex, 2, 2)) / 255, hexdec(substr($hex, 4, 2)) / 255);
    }

    /**
     * viewBox and filled paths of a brand SVG, the path data already in PDF syntax. The pack's vectors only use
     * absolute M, L, C and Z with even-odd fills; anything else is refused rather than drawn wrong.
     *
     * @return array{box: array{0: float, 1: float, 2: float, 3: float}, paths: list<array{0: string, 1: string}>}
     */
    private static function vector(string $file): array
    {
        if (isset(self::$vectors[$file])) {
            return self::$vectors[$file];
        }
        $svg = (string) file_get_contents(public_path($file));
        if (! preg_match('/viewBox="([-\d.]+) ([-\d.]+) ([\d.]+) ([\d.]+)"/', $svg, $box) || preg_match('/transform=|<(rect|circle|ellipse|polygon|text|use)\b/', $svg)) {
            throw new RuntimeException("Unsupported brand SVG: {$file}");
        }
        preg_match_all('/<path\b[^>]*\bfill="#([0-9A-Fa-f]{6})"[^>]*\sd="([^"]+)"/', $svg, $m, PREG_SET_ORDER);
        $paths = [];
        foreach ($m as [, $hex, $d]) {
            if (preg_match('/[^MLCZ\d.\s,-]/', $d)) {
                throw new RuntimeException("Unsupported path data in {$file}");
            }
            preg_match_all('/([MLCZ])([^MLCZ]*)/', $d, $segments, PREG_SET_ORDER);
            $out = [];
            foreach ($segments as [, $command, $args]) {
                $numbers = preg_split('/[\s,]+/', trim($args), -1, PREG_SPLIT_NO_EMPTY) ?: [];
                if ($command === 'Z') {
                    $out[] = 'h';

                    continue;
                }
                foreach (array_chunk($numbers, $command === 'C' ? 6 : 2) as $i => $chunk) {
                    $out[] = implode(' ', $chunk).' '.($command === 'C' ? 'c' : ($command === 'M' && $i === 0 ? 'm' : 'l'));
                }
            }
            $paths[] = [$hex, implode(' ', $out)];
        }

        return self::$vectors[$file] = ['box' => [(float) $box[1], (float) $box[2], (float) $box[3], (float) $box[4]], 'paths' => $paths];
    }
}
