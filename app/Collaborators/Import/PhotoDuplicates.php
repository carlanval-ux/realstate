<?php

declare(strict_types=1);

namespace App\Collaborators\Import;

use App\Collaborators\Collaborator;
use GdImage;
use Illuminate\Support\Facades\Storage;
use Liberu\RealEstate\MediaAndDocuments\Models\MediaDocument;
use Liberu\RealEstate\Properties\Models\Property;
use Throwable;

/**
 * Repeated photos are never published (owner, 02/12/2026: «debemos añadir un criterio adicional de NO INCLUIR fotos
 * repetidas»). Grocasa lists some rooms twice: the same photo under another URL or size, or once as shot and once
 * «enhanced» (brighter, with another framing). The FIRST one in the listing's order stays; every later imported photo
 * showing the same picture is flagged «foto_repetida» (the id of the one kept) and, like a photo still carrying the
 * collaborator's mark, never reaches the catalog, pisos.com or the watermark cleanup. Flags are worked out again from
 * the photos themselves every time (import, end of the cleanup, `clarto:fotos-repetidas`), so nothing is lost: a photo
 * stops being «repetida» when the one it repeats goes away. Staff uploads are never flagged.
 *
 * Same picture = the content, not the URL: both photos are reduced to 96×72 grey levels (any size, compression or
 * aspect), the framing of one is searched inside the other (crops down to 60 %, any position, then refined), and at
 * the best framing two normalized correlations must both be high: the tones (brightness and contrast removed) and the
 * local structure (each cell against its neighbours, so a brighter «enhanced» copy still matches while two plain walls
 * of different rooms do not). A nearly plain photo (a bare wall) has too little detail to tell: never hidden.
 * ponytail: tuned on the 21 Grocasa listings in the panel on 02/12/2026 (453 photos); two shots of a room from
 * another spot, or before and after tidying it, are different photos and stay.
 */
final class PhotoDuplicates
{
    public const FLAG = 'foto_repetida';

    /** Both correlations at the best framing must reach these (1 = identical). */
    public const MIN_TONES = 0.80;

    public const MIN_STRUCTURE = 0.60;

    /**
     * Share of the photo with visible detail (cells standing out from their neighbourhood) below which it is too plain
     * to tell apart from another plain one: never taken as repeated (nor two plain ones carrying the same mark). Real
     * photos of the panel: 40 % or more.
     */
    public const MIN_DETAIL = 0.20;

    private const W = 96;

    private const H = 72;

    private const TW = 24;

    private const TH = 18;

    /**
     * Flags the repeated imported photos of a property (and clears the flag of those no longer repeated).
     *
     * @return array<int, int> photo id => id of the photo it repeats (the one kept)
     */
    public static function mark(Property $property): array
    {
        $repeated = self::find($property);
        $changed = false;
        foreach (self::photos($property) as $doc) {
            $twin = $repeated[$doc->getKey()] ?? null;
            if (data_get($doc->metadata, self::FLAG) !== $twin) {
                $metadata = (array) $doc->metadata;
                unset($metadata[self::FLAG]);
                $doc->forceFill(['metadata' => $twin === null ? $metadata : $metadata + [self::FLAG => $twin]])->save();
                $changed = true;
            }
        }
        if ($changed) {
            Collaborator::log($property, 'fotos_repetidas', ['fotos' => $repeated]);
        }

        return $repeated;
    }

    /**
     * Which imported photos repeat an earlier one, without changing anything (the dry run of `clarto:fotos-repetidas`).
     *
     * @return array<int, int> photo id => id of the photo it repeats
     */
    public static function find(Property $property): array
    {
        $prints = [];
        foreach (self::photos($property) as $doc) {
            if (data_get($doc->metadata, 'marca_agua_sin_retirar')) {
                continue;   // not public anyway: never the one kept, and its twin may be shown instead
            }
            $bytes = (string) rescue(fn () => Storage::disk('public')->get((string) $doc->path), '', false);
            $print = self::fingerprint($bytes);
            if ($print !== null && is_array($placement = data_get($doc->metadata, 'marca_clarto')) && ($size = @getimagesizefromstring($bytes))) {
                $print[2] = self::withoutMark($print[2], $placement, $size[0] / max(1, $size[1]));
            }
            if ($print !== null) {
                $prints[] = [$doc, $print];
            }
        }
        // Detail found in the same place in (nearly) every photo is the collaborator's mark, not the photo's own.
        if (count($prints) >= 3) {
            $common = array_map(fn (int $k): bool => count(array_filter($prints, fn (array $p): bool => $p[1][2][$k])) >= 0.8 * count($prints), array_keys($prints[0][1][2]));
            foreach ($prints as $i => $p) {
                $prints[$i][1][2] = array_map(fn (bool $detail, bool $mark): bool => $detail && ! $mark, $p[1][2], $common);
            }
        }
        $kept = [];
        $repeated = [];
        foreach ($prints as [$doc, $print]) {
            $twin = null;
            if (filled(data_get($doc->metadata, 'origen'))) {   // staff uploads are never hidden
                foreach ($kept as [$keptId, $keptPrint]) {
                    if (self::same($keptPrint, $print)) {
                        $twin = $keptId;
                        break;
                    }
                }
            }
            if ($twin === null) {
                $kept[] = [$doc->getKey(), $print];
            } else {
                $repeated[$doc->getKey()] = $twin;
            }
        }

        return $repeated;
    }

    /** @return \Illuminate\Support\Collection<int, MediaDocument> the property's photos in the listing's order */
    private static function photos(Property $property)
    {
        return MediaDocument::query()->where('property_id', $property->getKey())->where('kind', 'photo')->orderBy('sort_order')->orderBy('id')->get();
    }

    public static function isRepeated(MediaDocument $doc): bool
    {
        return data_get($doc->metadata, self::FLAG) !== null;
    }

    /** @return ?array{0: list<float>, 1: list<float>, 2: list<bool>} integral image of the 96×72 grey levels, the whole photo's tones, where it has detail */
    public static function fingerprint(string $bytes): ?array
    {
        try {
            $image = $bytes === '' ? false : @imagecreatefromstring($bytes);
        } catch (Throwable) {
            $image = false;
        }
        if (! $image instanceof GdImage) {
            return null;
        }
        $small = imagecreatetruecolor(self::W, self::H);
        imagecopyresampled($small, $image, 0, 0, 0, 0, self::W, self::H, imagesx($image), imagesy($image));
        $integral = array_fill(0, (self::W + 1) * (self::H + 1), 0.0);
        for ($y = 0; $y < self::H; $y++) {
            $row = 0.0;
            for ($x = 0; $x < self::W; $x++) {
                $c = imagecolorat($small, $x, $y);
                $row += (($c >> 16) & 255) * 0.299 + (($c >> 8) & 255) * 0.587 + ($c & 255) * 0.114;
                $integral[($y + 1) * (self::W + 1) + $x + 1] = $integral[$y * (self::W + 1) + $x + 1] + $row;
            }
        }

        $cells = self::cells($integral, 0, 0, self::W, self::H);
        $detail = array_map(fn (float $v): bool => abs($v) > 0.3, self::contrast($cells));

        return [$integral, self::tones($cells), $detail];
    }

    /**
     * A cleaned photo's detail without where the collaborator's mark was (WatermarkTemplate::placement): what the
     * cleanup leaves there is not the photo's own.
     *
     * @param  list<bool>  $detail
     * @param  array{centro?: array{0: float, 1: float, 2: float}, logo?: array{0: float, 1: float, 2: float, 3: float}}  $placement
     * @return list<bool>
     */
    private static function withoutMark(array $detail, array $placement, float $aspect): array
    {
        $boxes = isset($placement['logo']) ? [$placement['logo']] : [];
        if (isset($placement['centro'])) {
            [$cx, $cy, $h] = $placement['centro'];
            $boxes[] = [$cx - $h / $aspect / 2, $cy - $h / 2, $cx + $h / $aspect / 2, $cy + $h / 2];   // as wide as tall
        }
        foreach ($detail as $k => $on) {
            [$i, $j] = [$k % (self::TW - 6) + 3, intdiv($k, self::TW - 6) + 3];
            foreach ($boxes as [$x0, $y0, $x1, $y1]) {
                if ($on && ($i + 1) / self::TW > $x0 && $i / self::TW < $x1 && ($j + 1) / self::TH > $y0 && $j / self::TH < $y1) {
                    $detail[$k] = false;
                }
            }
        }

        return $detail;
    }

    /** @param array{0: list<float>, 1: list<float>, 2: list<bool>} $a */
    public static function same(array $a, array $b): bool
    {
        if (min(array_sum($a[2]) / count($a[2]), array_sum($b[2]) / count($b[2])) < self::MIN_DETAIL) {
            return false;
        }
        [$tones, $structure] = self::similarity($a, $b);

        return $tones >= self::MIN_TONES && $structure >= self::MIN_STRUCTURE;
    }

    /**
     * Best framing of each photo inside the other; the correlations of tones and of structure there.
     *
     * @param  array{0: list<float>, 1: list<float>}  $a
     * @param  array{0: list<float>, 1: list<float>}  $b
     * @return array{0: float, 1: float}
     */
    public static function similarity(array $a, array $b): array
    {
        if (self::dot($a[1], $b[1]) < 0.4) {   // not even alike as a whole: skip the search
            return [self::dot($a[1], $b[1]), 0.0];
        }
        [$tonesAB, $frameAB] = self::search($a, $b);
        [$tonesBA, $frameBA] = self::search($b, $a);
        [$whole, $inside, $frame, $tones] = $tonesAB >= $tonesBA ? [$a, $b, $frameAB, $tonesAB] : [$b, $a, $frameBA, $tonesBA];
        $structure = self::dot(self::structure(self::cells($whole[0], 0, 0, self::W, self::H)), self::structure(self::cells($inside[0], ...$frame)));

        return [$tones, $structure];
    }

    /**
     * Photo A whole, looked for inside B: a coarse grid of crops (100 % to 60 % of each side, five positions), then a
     * climb on position and size in finer and finer steps.
     *
     * @return array{0: float, 1: array{0: float, 1: float, 2: float, 3: float}} correlation of tones, frame in B
     */
    private static function search(array $a, array $b): array
    {
        $template = $a[1];
        $score = fn (array $f): float => $f[2] < self::W * 0.55 || $f[3] < self::H * 0.55 || $f[0] < 0 || $f[1] < 0
            || $f[0] + $f[2] > self::W + 0.01 || $f[1] + $f[3] > self::H + 0.01 ? -1.0 : self::dot($template, self::tones(self::cells($b[0], ...$f)));
        $best = [0.0, 0.0, (float) self::W, (float) self::H];
        $top = $score($best);
        foreach ([1.0, 0.9, 0.8, 0.7, 0.6] as $sx) {
            foreach ([1.0, 0.9, 0.8, 0.7, 0.6] as $sy) {
                [$w, $h] = [self::W * $sx, self::H * $sy];
                foreach ($sx === 1.0 ? [0] : range(0, 4) as $kx) {
                    foreach ($sy === 1.0 ? [0] : range(0, 4) as $ky) {
                        $f = [(self::W - $w) * $kx / 4, (self::H - $h) * $ky / 4, $w, $h];
                        if (($s = $score($f)) > $top) {
                            [$top, $best] = [$s, $f];
                        }
                    }
                }
            }
        }
        $moves = [[1, 0, 0, 0], [-1, 0, 0, 0], [0, 1, 0, 0], [0, -1, 0, 0], [0, 0, 1, 0], [0, 0, -1, 0], [0, 0, 0, 1], [0, 0, 0, -1],
            [-0.5, -0.375, 1, 0.75], [0.5, 0.375, -1, -0.75]];   // last two: grow / shrink around the centre
        foreach ([4.0, 2.0, 1.0, 0.5] as $step) {
            do {
                $moved = false;
                foreach ($moves as $m) {
                    $f = [$best[0] + $m[0] * $step, $best[1] + $m[1] * $step, $best[2] + $m[2] * $step, $best[3] + $m[3] * $step];
                    if (($s = $score($f)) > $top + 1e-4) {
                        [$top, $best, $moved] = [$s, $f, true];
                    }
                }
            } while ($moved);
        }

        return [$top, $best];
    }

    /** @return list<float> 24×18 mean grey levels of a frame of the 96×72 image (box averages from the integral image) */
    private static function cells(array $integral, float $x0, float $y0, float $w, float $h): array
    {
        $stride = self::W + 1;
        $out = [];
        [$cw, $ch] = [$w / self::TW, $h / self::TH];
        for ($j = 0; $j < self::TH; $j++) {
            $ya = (int) round($y0 + $j * $ch);
            $yb = max($ya + 1, min(self::H, (int) round($y0 + ($j + 1) * $ch)));
            for ($i = 0; $i < self::TW; $i++) {
                $xa = (int) round($x0 + $i * $cw);
                $xb = max($xa + 1, min(self::W, (int) round($x0 + ($i + 1) * $cw)));
                $out[] = ($integral[$yb * $stride + $xb] - $integral[$ya * $stride + $xb] - $integral[$yb * $stride + $xa] + $integral[$ya * $stride + $xa]) / (($xb - $xa) * ($yb - $ya));
            }
        }

        return $out;
    }

    /** @param list<float> $cells @return list<float> zero mean, unit length (brightness and contrast removed) */
    private static function tones(array $cells): array
    {
        $mean = array_sum($cells) / count($cells);
        $norm = sqrt(array_sum(array_map(fn (float $v): float => ($v - $mean) ** 2, $cells))) ?: 1.0;

        return array_map(fn (float $v): float => ($v - $mean) / $norm, $cells);
    }

    /**
     * The local contrast, normalized.
     *
     * @param  list<float>  $cells
     * @return list<float>
     */
    private static function structure(array $cells): array
    {
        return self::tones(self::contrast($cells));
    }

    /**
     * Each cell against its 7×7 neighbourhood (0 on a plain or evenly shaded surface). Only cells with a whole
     * neighbourhood: at the edges a smooth gradient (a plain wall, the sky) would leave the same pattern in every photo.
     *
     * @param  list<float>  $cells
     * @return list<float>
     */
    private static function contrast(array $cells): array
    {
        $out = [];
        for ($j = 3; $j < self::TH - 3; $j++) {
            for ($i = 3; $i < self::TW - 3; $i++) {
                [$sum, $squares, $n] = [0.0, 0.0, 0];
                for ($y = $j - 3; $y <= $j + 3; $y++) {
                    for ($x = $i - 3; $x <= $i + 3; $x++) {
                        $v = $cells[$y * self::TW + $x];
                        [$sum, $squares, $n] = [$sum + $v, $squares + $v * $v, $n + 1];
                    }
                }
                $mean = $sum / $n;
                $out[] = ($cells[$j * self::TW + $i] - $mean) / (sqrt(max(0.0, $squares / $n - $mean * $mean)) + 6);
            }
        }

        return $out;
    }

    /** @param list<float> $a @param list<float> $b */
    private static function dot(array $a, array $b): float
    {
        $s = 0.0;
        foreach ($a as $k => $v) {
            $s += $v * $b[$k];
        }

        return $s;
    }
}
