<?php

declare(strict_types=1);

namespace App\Support;

use GdImage;

/**
 * CLARTO's watermark on a public photo (owner, 01/12/2026: «tenemos que poner nuestra marca de agua siempre… al final
 * tiene que ser transparente, o abajo poner el nombre clarto»). Design, from the v2.0 identity kit: the horizontal
 * logo (needle + «CLARTO», without «SOLUTIONS», unreadable that small) in pure white
 * (`public/brand/clarto-marca-agua.png` = CLARTO-L01-horizontal-12-monocromo-blanco-puro-transparente), at 70 % opacity
 * with a soft shadow so it also reads on light walls, bottom-right, 20 % of the photo's width — where buyers expect an
 * agency mark and where it hides nothing of the room.
 */
final class ClartoWatermark
{
    public const OPACITY = 0.70;

    public const SHADOW = 0.28;

    public const WIDTH = 0.20;

    public const MARGIN = 0.03;

    private static ?GdImage $logo = null;

    public static function apply(GdImage $image): void
    {
        $logo = self::logo();
        if ($logo === null) {
            return;
        }
        if (! imageistruecolor($image)) {
            imagepalettetotruecolor($image);   // a palette PNG would lose the translucency
        }
        $width = imagesx($image);
        $w = (int) max(110, min(420, round($width * self::WIDTH)));
        $h = (int) round($w * imagesy($logo) / imagesx($logo));
        $scaled = imagecreatetruecolor($w, $h);
        imagealphablending($scaled, false);
        imagesavealpha($scaled, true);
        imagefill($scaled, 0, 0, imagecolorallocatealpha($scaled, 0, 0, 0, 127));
        imagecopyresampled($scaled, $logo, 0, 0, 0, 0, $w, $h, imagesx($logo), imagesy($logo));

        $margin = (int) round(min($width, imagesy($image)) * self::MARGIN);
        $x = $width - $w - $margin;
        $y = imagesy($image) - $h - $margin;
        $offset = max(1, (int) round($w * 0.008));
        imagealphablending($image, true);
        self::paint($image, $scaled, $x + $offset, $y + $offset, self::SHADOW, [0, 0, 0]);   // soft shadow
        self::paint($image, $scaled, $x, $y, self::OPACITY, null);                            // the mark
    }

    /** Pastes $mark with its own alpha times $opacity; $rgb forces a colour (the shadow). */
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

    /** The logo without its transparent margins (read once per worker; the file never changes at runtime). */
    private static function logo(): ?GdImage
    {
        if (self::$logo !== null) {
            return self::$logo;
        }
        $path = public_path('brand/clarto-marca-agua.png');
        $png = is_file($path) ? @imagecreatefrompng($path) : false;
        if ($png === false) {
            return null;
        }
        [$minX, $minY, $maxX, $maxY] = [imagesx($png), imagesy($png), -1, -1];
        for ($j = 0; $j < imagesy($png); $j++) {
            for ($i = 0; $i < imagesx($png); $i++) {
                if (((imagecolorat($png, $i, $j) >> 24) & 0x7F) < 120) {
                    [$minX, $minY, $maxX, $maxY] = [min($minX, $i), min($minY, $j), max($maxX, $i), max($maxY, $j)];
                }
            }
        }
        if ($maxX < 0) {
            return null;
        }
        $trimmed = imagecrop($png, ['x' => $minX, 'y' => $minY, 'width' => $maxX - $minX + 1, 'height' => $maxY - $minY + 1]);
        if ($trimmed === false) {
            return null;
        }
        imagesavealpha($trimmed, true);

        return self::$logo = $trimmed;
    }
}
