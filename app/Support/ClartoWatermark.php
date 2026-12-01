<?php

declare(strict_types=1);

namespace App\Support;

use GdImage;

/**
 * CLARTO's marks on a public photo (owner, 01/12/2026: «tenemos que poner nuestra marca de agua siempre»; design approved
 * on the Grocasa tests: «debe usarse… una versión blanca… poniendo la punta de la brújula en naranja. También faltaría el
 * isotipo en el centro, una versión blanca, muy transparente, como la G de Grocasa»), from the v2.0 identity kit:
 *
 * - centre: the isotype (needle) in white at 30 % opacity (`public/brand/clarto-marca-agua-centro.png`), as tall as the
 *   collaborator's mark it replaces (the «G»), on it; on other photos 30 % of the photo's height, centred;
 * - corner: the horizontal logo in white with the needle's tip orange #EF6500 (`public/brand/clarto-marca-agua.png`) at
 *   85 % with a soft shadow, in the collaborator's logo box with its width; on other photos 16.5 % of the width
 *   (Grocasa's logo measured), bottom-right with a 3 % margin.
 *
 * $placement comes from WatermarkTemplate::placement() (proportions, so it fits every served width).
 */
final class ClartoWatermark
{
    public const CENTRE_OPACITY = 0.30;

    public const CENTRE_HEIGHT = 0.30;

    public const LOGO_OPACITY = 0.85;

    public const SHADOW = 0.28;

    public const LOGO_WIDTH = 0.165;

    public const MARGIN = 0.03;

    /** @var array<string, GdImage|false> trimmed marks, read once per worker (the files never change at runtime) */
    private static array $marks = [];

    /** @param  array{centro?: array{0: float, 1: float, 2: float}, logo?: array{0: float, 1: float, 2: float, 3: float}}|null  $placement */
    public static function apply(GdImage $image, ?array $placement = null): void
    {
        if (! imageistruecolor($image)) {
            imagepalettetotruecolor($image);   // a palette PNG would lose the translucency
        }
        [$W, $H] = [imagesx($image), imagesy($image)];
        imagealphablending($image, true);

        if (($iso = self::mark('clarto-marca-agua-centro.png')) !== null) {
            [$cx, $cy, $h] = $placement['centro'] ?? [0.5, 0.5, self::CENTRE_HEIGHT];
            $scaled = self::scaled($iso, (int) round($h * $H * imagesx($iso) / imagesy($iso)));
            self::paint($image, $scaled, (int) round($cx * $W - imagesx($scaled) / 2), (int) round($cy * $H - imagesy($scaled) / 2), self::CENTRE_OPACITY, [255, 255, 255]);
        }
        if (($logo = self::mark('clarto-marca-agua.png')) !== null) {
            $margin = (int) round(min($W, $H) * self::MARGIN);
            [$x0, , $x1, $y1] = $placement['logo'] ?? [1 - self::LOGO_WIDTH - $margin / $W, 0, 1 - $margin / $W, 1 - $margin / $H];
            $scaled = self::scaled($logo, max(60, (int) round(($x1 - $x0) * $W)));
            [$x, $y] = [(int) round($x1 * $W) - imagesx($scaled), (int) round($y1 * $H) - imagesy($scaled)];
            $offset = max(1, (int) round(imagesx($scaled) * 0.008));
            self::paint($image, $scaled, $x + $offset, $y + $offset, self::SHADOW, [0, 0, 0]);   // soft shadow
            self::paint($image, $scaled, $x, $y, self::LOGO_OPACITY, null);                      // the mark
        }
    }

    private static function scaled(GdImage $mark, int $width): GdImage
    {
        $width = max(1, $width);
        $height = max(1, (int) round($width * imagesy($mark) / imagesx($mark)));
        $out = imagecreatetruecolor($width, $height);
        imagealphablending($out, false);
        imagesavealpha($out, true);
        imagefill($out, 0, 0, imagecolorallocatealpha($out, 0, 0, 0, 127));
        imagecopyresampled($out, $mark, 0, 0, 0, 0, $width, $height, imagesx($mark), imagesy($mark));

        return $out;
    }

    /** Pastes $mark with its own alpha times $opacity; $rgb forces a colour (the shadow, the white isotype). */
    private static function paint(GdImage $image, GdImage $mark, int $x, int $y, float $opacity, ?array $rgb): void
    {
        $layer = imagecreatetruecolor(imagesx($mark), imagesy($mark));
        imagealphablending($layer, false);
        imagesavealpha($layer, true);
        for ($j = 0; $j < imagesy($mark); $j++) {
            for ($i = 0; $i < imagesx($mark); $i++) {
                $c = imagecolorat($mark, $i, $j);
                $alpha = 127 - (int) round((127 - (($c >> 24) & 0x7F)) * $opacity);
                [$r, $g, $b] = $rgb ?? [($c >> 16) & 0xFF, ($c >> 8) & 0xFF, $c & 0xFF];
                imagesetpixel($layer, $i, $j, imagecolorallocatealpha($layer, $r, $g, $b, $alpha));
            }
        }
        imagecopy($image, $layer, $x, $y, 0, 0, imagesx($mark), imagesy($mark));
    }

    /** The mark without its transparent margins, or null if the file is missing. */
    private static function mark(string $file): ?GdImage
    {
        if (! isset(self::$marks[$file])) {
            $path = public_path('brand/'.$file);
            $png = is_file($path) ? @imagecreatefrompng($path) : false;
            self::$marks[$file] = $png === false ? false : self::trim($png);
        }

        return self::$marks[$file] ?: null;
    }

    private static function trim(GdImage $png): GdImage|false
    {
        [$minX, $minY, $maxX, $maxY] = [imagesx($png), imagesy($png), -1, -1];
        for ($j = 0; $j < imagesy($png); $j++) {
            for ($i = 0; $i < imagesx($png); $i++) {
                if (((imagecolorat($png, $i, $j) >> 24) & 0x7F) < 120) {
                    [$minX, $minY, $maxX, $maxY] = [min($minX, $i), min($minY, $j), max($maxX, $i), max($maxY, $j)];
                }
            }
        }
        if ($maxX < 0) {
            return false;
        }
        $trimmed = imagecrop($png, ['x' => $minX, 'y' => $minY, 'width' => $maxX - $minX + 1, 'height' => $maxY - $minY + 1]);
        if ($trimmed !== false) {
            imagesavealpha($trimmed, true);
        }

        return $trimmed;
    }
}
