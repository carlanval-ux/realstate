<?php

declare(strict_types=1);

namespace App\Collaborators\Import;

use GdImage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Liberu\RealEstate\MediaAndDocuments\Models\MediaDocument;
use SplFixedArray;

/**
 * A collaborator's watermark learned from its own photos, removed EXACTLY (owner, 01/12/2026: the AI-only cleanup left
 * a blur; «la G del medio está muy bien solucionada»). Every photo of one size carries the same mark in the same place:
 *
 * - translucent white mark (Grocasa's «G»): J = α·255 + (1−α)·I. α is measured from the per-pixel darkest value of ~30 photos
 *   against a smooth background, and inverted per photo, I = (J − 255α)/(1−α): the room under the mark comes back as it
 *   was, nothing is invented;
 * - opaque mark (the corner logo): pixels that are the same in every photo. Nothing is under them, so its box goes to
 *   IOPaint/LaMa (our server), with the thin soft edge of the translucent mark and pixels clipped to white. (Measured on
 *   Grocasa: subtracting the edge with its own α leaves a thin outline, filling it from the neighbours blurs textures.)
 *
 * Learned once per collaborator and photo size (≥ 15 photos), kept on the private disk: «alpha» PNG (red = α·255,
 * green 255 = opaque mark to inpaint) + JSON (the «G» and logo boxes, where CLARTO's own marks go). A size with too
 * few photos uses the template of the same aspect ratio, scaled.
 *
 * ponytail: assumes one fixed mark per size; if the collaborator changes its mark, delete its folder
 * (marcas-agua/plantillas/{id}) and it is learned again.
 */
final class WatermarkTemplate
{
    public const SAMPLES = 30;

    /** A photo must be learned again only when this many more photos of its size arrived since a failed attempt. */
    private const RELEARN_AFTER = 10;

    /** @return ?array{alpha: GdImage, meta: array<string, mixed>} the template for this collaborator and size, learned if needed */
    public static function for(int $collaboratorId, int $width, int $height): ?array
    {
        if (($stored = self::load($collaboratorId, $width, $height)) !== null && $stored['meta']['ok']) {
            return $stored;
        }
        $sizes = self::photosBySize($collaboratorId);
        $exact = $sizes["{$width}x{$height}"] ?? [];
        if (count($exact) >= self::minPhotos()) {
            return self::learnFor($collaboratorId, $width, $height, $exact, $stored);
        }
        // Too few photos of this size: the most common size with the same proportions, scaled.
        foreach ($sizes as $size => $files) {
            [$w, $h] = array_map('intval', explode('x', $size));
            if (count($files) < self::minPhotos() || abs($w / $h - $width / $height) > 0.01) {
                continue;
            }
            $base = self::load($collaboratorId, $w, $h);
            $base = $base !== null && $base['meta']['ok'] ? $base : self::learnFor($collaboratorId, $w, $h, $files, $base);

            return $base === null ? null : self::scale($base, $width, $height);
        }

        return null;
    }

    /**
     * The photo without the mark, plus what IOPaint must fill (white = inpaint), or null if nothing.
     *
     * @param  array{alpha: GdImage, meta: array<string, mixed>}  $template
     * @return array{image: GdImage, inpaint: ?GdImage}
     */
    public static function subtract(GdImage $photo, array $template): array
    {
        $alpha = $template['alpha'];
        $meta = $template['meta'];
        [$W, $H] = [imagesx($photo), imagesy($photo)];
        $out = imagecreatetruecolor($W, $H);
        imagecopy($out, $photo, 0, 0, 0, 0, $W, $H);
        $mask = imagecreatetruecolor($W, $H);
        $white = imagecolorallocate($mask, 255, 255, 255);
        $core = (float) ($meta['core'] ?? 0.5);
        $inpaint = 0;
        [$x0, $y0, $x1, $y1] = $meta['area'];
        for ($y = $y0; $y <= $y1; $y++) {
            for ($x = $x0; $x <= $x1; $x++) {
                $t = imagecolorat($alpha, $x, $y);
                if ((($t >> 8) & 255) > 0) {   // opaque mark: nothing to recover
                    imagesetpixel($mask, $x, $y, $white);
                    $inpaint++;

                    continue;
                }
                $a = (($t >> 16) & 255) / 255;
                if ($a <= 0) {
                    continue;
                }
                if ($a > 0.6 || $a < $core * 0.8) {   // nearly opaque, or the soft edge JPEG blurred (it never lines up to the
                    // pixel with the template, so subtracting it leaves a thin outline): inpainted, 2 px around
                    imagefilledrectangle($mask, max(0, $x - 2), max(0, $y - 2), min($W - 1, $x + 2), min($H - 1, $y + 2), $white);
                    $inpaint++;

                    continue;
                }
                $c = imagecolorat($photo, $x, $y);
                $rgb = [($c >> 16) & 255, ($c >> 8) & 255, $c & 255];
                if (min($rgb) >= 250) {   // clipped to white: nothing left under it
                    imagefilledrectangle($mask, max(0, $x - 2), max(0, $y - 2), min($W - 1, $x + 2), min($H - 1, $y + 2), $white);
                    $inpaint++;

                    continue;
                }
                $o = array_map(fn (int $v): int => (int) max(0, min(255, round(($v - 255 * $a) / (1 - $a)))), $rgb);
                imagesetpixel($out, $x, $y, imagecolorallocate($out, $o[0], $o[1], $o[2]));
            }
        }

        return ['image' => $out, 'inpaint' => $inpaint > 0 ? $mask : null];
    }

    /**
     * Where CLARTO's marks go on this photo, as proportions (they fit every served width): the isotype centred on the
     * collaborator's «G» with its height, the logo in the collaborator's logo box with its width.
     *
     * @param  array<string, mixed>  $meta
     * @return array{centro?: array{0: float, 1: float, 2: float}, logo?: array{0: float, 1: float, 2: float, 3: float}}
     */
    public static function placement(array $meta): array
    {
        [$W, $H] = [(float) $meta['width'], (float) $meta['height']];
        $out = [];
        if (($g = $meta['g'] ?? null) !== null) {
            $out['centro'] = [round(($g[0] + $g[2] + 1) / 2 / $W, 4), round(($g[1] + $g[3] + 1) / 2 / $H, 4), round(($g[3] - $g[1] + 1) / $H, 4)];
        }
        if (($l = $meta['logo'] ?? null) !== null) {
            $out['logo'] = [round($l[0] / $W, 4), round($l[1] / $H, 4), round(($l[2] + 1) / $W, 4), round(($l[3] + 1) / $H, 4)];
        }

        return $out;
    }

    /**
     * Learns the mark from photos of one size (local file paths). Pure: reads the files, returns the template.
     *
     * @param  list<string>  $files
     * @return array{alpha: GdImage, meta: array<string, mixed>}
     */
    public static function learn(array $files, int $W, int $H): array
    {
        $imgs = [];
        foreach ($files as $f) {
            $im = @imagecreatefromstring((string) @file_get_contents($f));
            if ($im instanceof GdImage && imagesx($im) === $W && imagesy($im) === $H) {
                $imgs[] = $im;
            }
        }
        $n = count($imgs);
        $fail = ['ok' => false, 'fotos' => $n, 'width' => $W, 'height' => $H];
        if ($n < self::minPhotos()) {
            return ['alpha' => imagecreatetruecolor(1, 1), 'meta' => $fail];
        }

        // 1. Per pixel, the darkest luminance over the photos but one (5 % of them with many, so a photo without the mark
        //    does not spoil it). A white mark of opacity α never goes below 255·α there, while the room under it is dark
        //    in some photo almost everywhere; the blend is monotonic, so this value is the blend of the same value of the
        //    rooms and the formula holds for it, over a dark (well-conditioned) background. Pixels (nearly) equal in every
        //    photo are an opaque mark.
        $low = new SplFixedArray($W * $H);
        $col = array_fill(0, $n, 0);
        $constant = [];
        [$lo, $hi] = [(int) floor($n * 0.1), (int) ceil($n * 0.9) - 1];
        $dark = max(1, (int) floor($n * 0.05));
        for ($y = 0; $y < $H; $y++) {
            for ($x = 0; $x < $W; $x++) {
                foreach ($imgs as $k => $im) {
                    $c = imagecolorat($im, $x, $y);
                    $col[$k] = ((($c >> 16) & 255) * 299 + (($c >> 8) & 255) * 587 + ($c & 255) * 114) / 1000;
                }
                sort($col);
                $low[$y * $W + $x] = $col[$dark];
                if ($col[$hi] - $col[$lo] < 18) {
                    $constant[$y * $W + $x] = true;
                }
            }
        }
        unset($imgs);

        // Opaque mark: compact constant groups (30 px … 3 % of the photo), filled as ONE box around all of them plus 12 px
        // (the anti-aliased edges of the letters change with the room behind them, so they are not constant, and left
        // behind they show as a ghost of the logo). A box that would be oversized (pieces far apart) falls back to one
        // box per piece.
        $fill = [];
        $logo = null;
        $boxes = [];
        foreach (self::groups($constant, $W, $H) as $group) {
            if (count($group) < 30 || count($group) > $W * $H * 0.03) {
                continue;
            }
            $b = self::box($group, $W);
            $boxes[] = $b;
            $logo = $logo === null ? $b : [min($logo[0], $b[0]), min($logo[1], $b[1]), max($logo[2], $b[2]), max($logo[3], $b[3])];
        }
        if ($logo !== null && ($logo[2] - $logo[0] + 25) * ($logo[3] - $logo[1] + 25) <= $W * $H * 0.03) {
            $boxes = [$logo];
        }
        foreach ($boxes as $b) {
            for ($y = max(0, $b[1] - 12); $y <= min($H - 1, $b[3] + 12); $y++) {
                for ($x = max(0, $b[0] - 12); $x <= min($W - 1, $b[2] + 12); $x++) {
                    $fill[$y * $W + $x] = true;
                }
            }
        }
        unset($constant);

        // 2. Translucent mark: cells of the ¼-scale darkest image clearly brighter than their wide local average.
        $s = 4;
        [$w4, $h4] = [intdiv($W, $s), intdiv($H, $s)];
        $small = array_fill(0, $w4 * $h4, 0.0);
        for ($y = 0; $y < $h4; $y++) {
            for ($x = 0; $x < $w4; $x++) {
                $sum = 0;
                for ($j = 0; $j < $s; $j++) {
                    for ($i = 0; $i < $s; $i++) {
                        $sum += $low[($y * $s + $j) * $W + $x * $s + $i];
                    }
                }
                $small[$y * $w4 + $x] = $sum / ($s * $s);
            }
        }
        $bg = self::boxBlur($small, $w4, $h4, max(8, intdiv($w4, 12)));
        $bright = [];
        foreach ($small as $i => $v) {
            if ($v - $bg[$i] > 20) {
                $bright[$i] = true;
            }
        }
        $groups = array_values(array_filter(self::groups($bright, $w4, $h4), fn (array $g): bool => count($g) >= max(40, (int) ($w4 * $h4 * 0.0015))));
        unset($bright, $bg);
        // The mark is the group nearest the centre, joined with the pieces around it (a «G» comes apart in pieces).
        $centroid = fn (array $g): array => [array_sum(array_map(fn ($i) => $i % $w4, $g)) / count($g), array_sum(array_map(fn ($i) => intdiv($i, $w4), $g)) / count($g)];
        usort($groups, function (array $a, array $b) use ($centroid, $w4, $h4): int {
            [$ax, $ay] = $centroid($a);
            [$bx, $by] = $centroid($b);

            return hypot($ax - $w4 / 2, $ay - $h4 / 2) <=> hypot($bx - $w4 / 2, $by - $h4 / 2);
        });
        $mark = [];
        if ($groups !== []) {
            $box = self::box($groups[0], $w4);
            [$ex, $ey] = [($box[2] - $box[0]) * 0.6, ($box[3] - $box[1]) * 0.6];
            $mark = $groups[0];
            foreach (array_slice($groups, 1) as $g) {
                [$cx, $cy] = $centroid($g);
                if ($cx >= $box[0] - $ex && $cx <= $box[2] + $ex && $cy >= $box[1] - $ey && $cy <= $box[3] + $ey) {
                    $mark = [...$mark, ...$g];
                }
            }
        }
        if ($mark === [] && $logo === null) {
            return ['alpha' => imagecreatetruecolor(1, 1), 'meta' => $fail];
        }

        $alpha = imagecreatetruecolor($W, $H);
        $g = null;
        $core = null;
        $area = $logo !== null ? [max(0, $logo[0] - 12), max(0, $logo[1] - 12), min($W - 1, $logo[2] + 12), min($H - 1, $logo[3] + 12)] : null;
        if ($mark !== []) {
            $cells = array_fill_keys($mark, true);
            // Background under the mark: dilate 3 cells, then fill by diffusion from the unmasked neighbours (inside its box only).
            for ($pass = 0; $pass < 3; $pass++) {
                foreach (array_keys($cells) as $i) {
                    foreach ([$i - 1, $i + 1, $i - $w4, $i + $w4] as $j) {
                        if ($j >= 0 && $j < $w4 * $h4) {
                            $cells[$j] = true;
                        }
                    }
                }
            }
            $bb = self::box(array_keys($cells), $w4);
            $filled = $small;
            for ($it = 0; $it < 600; $it++) {
                for ($y = max(1, $bb[1]); $y <= min($h4 - 2, $bb[3]); $y++) {
                    for ($x = max(1, $bb[0]); $x <= min($w4 - 2, $bb[2]); $x++) {
                        $i = $y * $w4 + $x;
                        if (isset($cells[$i])) {
                            $filled[$i] = ($filled[$i - 1] + $filled[$i + 1] + $filled[$i - $w4] + $filled[$i + $w4]) / 4;
                        }
                    }
                }
            }
            // 3. α at full resolution, background bilinearly upsampled.
            $values = [];
            [$px0, $py0, $px1, $py1] = [$bb[0] * $s, $bb[1] * $s, min($W - 1, ($bb[2] + 1) * $s - 1), min($H - 1, ($bb[3] + 1) * $s - 1)];
            for ($y = $py0; $y <= $py1; $y++) {
                for ($x = $px0; $x <= $px1; $x++) {
                    if (! isset($cells[min($h4 - 1, intdiv($y, $s)) * $w4 + min($w4 - 1, intdiv($x, $s))])) {
                        continue;
                    }
                    $m = self::bilinear($filled, $w4, $h4, $x / $s - 0.5, $y / $s - 0.5);
                    $a = max(0.0, min(0.97, ($low[$y * $W + $x] - $m) / max(1.0, 255 - $m)));
                    if ($a >= 0.02) {
                        $values[$y * $W + $x] = $a;
                    }
                }
            }
            // A flat translucent mark has ONE α inside: the peak of the histogram (a bright window joined by mistake
            // spreads over many values, the mark piles up on one). Estimates near it snap to it; the rest only counts
            // as the mark's soft edge when it touches the mark (3 px), otherwise it is scenery and left alone.
            $bins = [];
            foreach ($values as $a) {
                if ($a > 0.08 && $a < 0.7) {
                    $bins[(int) round($a * 100)] = ($bins[(int) round($a * 100)] ?? 0) + 1;
                }
            }
            if ($bins !== []) {
                $peak = array_search(max($bins), $bins, true) / 100;
                $near = array_filter($values, fn (float $a): bool => abs($a - $peak) <= 0.02);
                $core = array_sum($near) / count($near);
            }
            $isCore = [];
            foreach ($values as $i => $a) {
                if ($core !== null && abs($a - $core) < 0.1) {
                    $isCore[$i] = true;
                }
            }
            // The mark's shape: the core pixels closed by 3 px (scene lines and holes inside the letter filled, the mark is
            // flat), keeping only its main piece and the pieces inside that piece's box (the «G» and its arrow), never a
            // bright window elsewhere. Inside the shape α is the core; around it (3 px) the measured α is the soft edge.
            $shape = self::close($isCore, $W, $H, 3);
            $pieces = self::groups($shape, $W, $H);
            usort($pieces, fn (array $a, array $b): int => count($b) <=> count($a));
            $shape = [];
            if ($pieces !== []) {
                $main = self::box($pieces[0], $W);
                [$ex, $ey] = [($main[2] - $main[0]) * 0.05, ($main[3] - $main[1]) * 0.05];
                foreach ($pieces as $piece) {
                    $b = self::box($piece, $W);
                    [$cx, $cy] = [($b[0] + $b[2]) / 2, ($b[1] + $b[3]) / 2];
                    if ($cx >= $main[0] - $ex && $cx <= $main[2] + $ex && $cy >= $main[1] - $ey && $cy <= $main[3] + $ey && count($piece) >= max(50, count($pieces[0]) * 0.05)) {
                        $shape += array_fill_keys($piece, true);
                    }
                }
            }
            $g = null;
            foreach (array_keys($shape) as $i) {
                [$x, $y] = [$i % $W, intdiv($i, $W)];
                $g = $g === null ? [$x, $y, $x, $y] : [min($g[0], $x), min($g[1], $y), max($g[2], $x), max($g[3], $y)];
                imagesetpixel($alpha, $x, $y, imagecolorallocate($alpha, (int) round($core * 255), 0, 0));
            }
            foreach ($values as $i => $a) {
                if (isset($shape[$i]) || ! self::near($shape, $i, $W, 3)) {
                    continue;
                }
                imagesetpixel($alpha, $i % $W, intdiv($i, $W), imagecolorallocate($alpha, (int) round(min($a, $core) * 255), 0, 0));
            }
            if ($g !== null) {
                $markArea = [max(0, $g[0] - 4), max(0, $g[1] - 4), min($W - 1, $g[2] + 4), min($H - 1, $g[3] + 4)];
                $area = $area === null ? $markArea : [min($area[0], $markArea[0]), min($area[1], $markArea[1]), max($area[2], $markArea[2]), max($area[3], $markArea[3])];
            }
        }
        foreach (array_keys($fill) as $i) {
            $c = imagecolorat($alpha, $i % $W, intdiv($i, $W));
            imagesetpixel($alpha, $i % $W, intdiv($i, $W), imagecolorallocate($alpha, ($c >> 16) & 255, 255, 0));
        }
        // A «G» whose α is not that of a translucent mark (a bright window repeated by chance) is not trusted.
        $ok = $logo !== null || ($core !== null && $core >= 0.08 && $core <= 0.7);

        return ['alpha' => $alpha, 'meta' => ['ok' => $ok, 'fotos' => $n, 'width' => $W, 'height' => $H, 'core' => $core, 'g' => $g, 'logo' => $logo, 'area' => $area, 'aprendida' => now()->toIso8601String()]];
    }

    // ------------------------------------------------------------------- internals --

    /**
     * @param  list<string>  $files
     * @param  ?array{alpha: GdImage, meta: array<string, mixed>}  $previous
     * @return ?array{alpha: GdImage, meta: array<string, mixed>}
     */
    private static function learnFor(int $collaboratorId, int $W, int $H, array $files, ?array $previous): ?array
    {
        if ($previous !== null && count($files) < (int) $previous['meta']['fotos'] + self::RELEARN_AFTER) {
            return null;   // learned before from about as many photos and found no mark: not again for every photo
        }
        $lock = Cache::lock("clarto:marca-plantilla:{$collaboratorId}:{$W}x{$H}", 600);

        return $lock->block(300, function () use ($collaboratorId, $W, $H, $files): ?array {
            if (($stored = self::load($collaboratorId, $W, $H)) !== null && $stored['meta']['ok']) {
                return $stored;   // another worker learned it while this one waited
            }
            // Different listings spread over the set: the median needs different rooms under the mark.
            $step = max(1, intdiv(count($files), self::SAMPLES));
            $pick = array_slice(array_values(array_filter($files, fn ($k) => $k % $step === 0, ARRAY_FILTER_USE_KEY)), 0, self::SAMPLES);
            $previousLimit = ini_get('memory_limit');
            ini_set('memory_limit', '1600M');   // ~30 full-size photos in memory at once
            try {
                $template = self::learn($pick, $W, $H);
            } finally {
                ini_set('memory_limit', (string) $previousLimit);
            }
            $template['meta']['fotos'] = count($files);
            $dir = self::dir($collaboratorId);
            Storage::disk('local')->put("{$dir}/{$W}x{$H}.json", (string) json_encode($template['meta']));
            if ($template['meta']['ok']) {
                ob_start();
                imagepng($template['alpha'], null, 6);
                Storage::disk('local')->put("{$dir}/{$W}x{$H}.png", (string) ob_get_clean());
            }

            return $template['meta']['ok'] ? $template : null;
        });
    }

    /** @return ?array{alpha: GdImage, meta: array<string, mixed>} */
    private static function load(int $collaboratorId, int $W, int $H): ?array
    {
        $disk = Storage::disk('local');
        $dir = self::dir($collaboratorId);
        if (! $disk->exists("{$dir}/{$W}x{$H}.json")) {
            return null;
        }
        $meta = (array) json_decode((string) $disk->get("{$dir}/{$W}x{$H}.json"), true) + ['ok' => false, 'fotos' => 0];
        $alpha = $meta['ok'] && $disk->exists("{$dir}/{$W}x{$H}.png") ? @imagecreatefromstring((string) $disk->get("{$dir}/{$W}x{$H}.png")) : false;
        if ($meta['ok'] && $alpha === false) {
            $meta = ['ok' => false, 'fotos' => 0] + $meta;   // the image went missing: learn again
        }

        return ['alpha' => $alpha ?: imagecreatetruecolor(1, 1), 'meta' => $meta];
    }

    /**
     * @param  array{alpha: GdImage, meta: array<string, mixed>}  $base
     * @return array{alpha: GdImage, meta: array<string, mixed>}
     */
    private static function scale(array $base, int $W, int $H): array
    {
        $alpha = imagecreatetruecolor($W, $H);
        imagecopyresampled($alpha, $base['alpha'], 0, 0, 0, 0, $W, $H, imagesx($base['alpha']), imagesy($base['alpha']));
        [$fx, $fy] = [$W / $base['meta']['width'], $H / $base['meta']['height']];
        $box = fn (?array $b): ?array => $b === null ? null : [(int) floor($b[0] * $fx), (int) floor($b[1] * $fy), min($W - 1, (int) ceil($b[2] * $fx)), min($H - 1, (int) ceil($b[3] * $fy))];

        return ['alpha' => $alpha, 'meta' => ['width' => $W, 'height' => $H, 'g' => $box($base['meta']['g'] ?? null), 'logo' => $box($base['meta']['logo'] ?? null),
            'area' => $box($base['meta']['area']), 'escalada_de' => $base['meta']['width'].'x'.$base['meta']['height']] + $base['meta']];
    }

    /** @return array<string, list<string>> local paths of the collaborator's imported photos (the original when cleaned), by «WxH» */
    private static function photosBySize(int $collaboratorId): array
    {
        $properties = ImportedProperty::query()->where('collaborator_id', $collaboratorId)->pluck('property_id');
        $out = [];
        MediaDocument::query()->whereIn('property_id', $properties)->where('kind', 'photo')->orderBy('property_id')->orderBy('sort_order')
            ->each(function (MediaDocument $doc) use (&$out): void {
                if (blank(data_get($doc->metadata, 'origen'))) {
                    return;
                }
                $private = data_get($doc->metadata, 'original_privado');
                $path = filled($private) ? Storage::disk('local')->path((string) $private) : Storage::disk('public')->path((string) $doc->path);
                $size = is_file($path) ? @getimagesize($path) : false;
                if ($size !== false) {
                    $out[$size[0].'x'.$size[1]][] = $path;
                }
            });
        uasort($out, fn (array $a, array $b): int => count($b) <=> count($a));

        return $out;
    }

    private static function minPhotos(): int
    {
        return max(3, (int) config('importacion.marcas_agua.min_fotos', 15));
    }

    private static function dir(int $collaboratorId): string
    {
        return 'marcas-agua/plantillas/'.$collaboratorId;
    }

    /**
     * 4-connected groups of the set cells.
     *
     * @param  array<int, true>  $on
     * @return list<list<int>>
     */
    private static function groups(array $on, int $w, int $h): array
    {
        $seen = [];
        $out = [];
        foreach ($on as $start => $_) {
            if (isset($seen[$start])) {
                continue;
            }
            $stack = [$start];
            $seen[$start] = true;
            $group = [];
            while (($i = array_pop($stack)) !== null) {
                $group[] = $i;
                $x = $i % $w;
                foreach ([$x > 0 ? $i - 1 : -1, $x < $w - 1 ? $i + 1 : -1, $i - $w, $i + $w] as $j) {
                    if ($j >= 0 && $j < $w * $h && isset($on[$j]) && ! isset($seen[$j])) {
                        $seen[$j] = true;
                        $stack[] = $j;
                    }
                }
            }
            $out[] = $group;
        }

        return $out;
    }

    /**
     * Morphological closing of a pixel set (dilate, then erode, by $r): fills holes and thin gaps.
     *
     * @param  array<int, true>  $on
     * @return array<int, true>
     */
    private static function close(array $on, int $w, int $h, int $r): array
    {
        $grown = [];
        foreach (array_keys($on) as $i) {
            [$x, $y] = [$i % $w, intdiv($i, $w)];
            for ($dy = max(-$r, -$y); $dy <= min($r, $h - 1 - $y); $dy++) {
                for ($dx = max(-$r, -$x); $dx <= min($r, $w - 1 - $x); $dx++) {
                    $grown[$i + $dy * $w + $dx] = true;
                }
            }
        }
        $out = [];
        foreach (array_keys($grown) as $i) {
            [$x, $y] = [$i % $w, intdiv($i, $w)];
            $all = true;
            for ($dy = -$r; $dy <= $r && $all; $dy++) {
                for ($dx = -$r; $dx <= $r; $dx++) {
                    $xx = $x + $dx;
                    $yy = $y + $dy;
                    if ($xx >= 0 && $xx < $w && $yy >= 0 && $yy < $h && ! isset($grown[$yy * $w + $xx])) {
                        $all = false;
                        break;
                    }
                }
            }
            if ($all) {
                $out[$i] = true;
            }
        }

        return $out;
    }

    /** @param array<int, true> $on whether a set pixel lies within $r pixels of $i */
    private static function near(array $on, int $i, int $w, int $r): bool
    {
        for ($dy = -$r; $dy <= $r; $dy++) {
            for ($dx = -$r; $dx <= $r; $dx++) {
                if (isset($on[$i + $dy * $w + $dx])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  list<int>  $cells
     * @return array{0: int, 1: int, 2: int, 3: int}
     */
    private static function box(array $cells, int $w): array
    {
        $xs = array_map(fn (int $i): int => $i % $w, $cells);
        $ys = array_map(fn (int $i): int => intdiv($i, $w), $cells);

        return [min($xs), min($ys), max($xs), max($ys)];
    }

    /**
     * @param  array<int, float>  $a
     * @return array<int, float>
     */
    private static function boxBlur(array $a, int $w, int $h, int $r): array
    {
        $tmp = $a;
        for ($y = 0; $y < $h; $y++) {
            [$acc, $cnt] = [0.0, 0];
            for ($x = -$r; $x < $w; $x++) {
                if ($x + $r < $w) {
                    $acc += $a[$y * $w + $x + $r];
                    $cnt++;
                }
                if ($x - $r - 1 >= 0) {
                    $acc -= $a[$y * $w + $x - $r - 1];
                    $cnt--;
                }
                if ($x >= 0) {
                    $tmp[$y * $w + $x] = $acc / $cnt;
                }
            }
        }
        $out = $tmp;
        for ($x = 0; $x < $w; $x++) {
            [$acc, $cnt] = [0.0, 0];
            for ($y = -$r; $y < $h; $y++) {
                if ($y + $r < $h) {
                    $acc += $tmp[($y + $r) * $w + $x];
                    $cnt++;
                }
                if ($y - $r - 1 >= 0) {
                    $acc -= $tmp[($y - $r - 1) * $w + $x];
                    $cnt--;
                }
                if ($y >= 0) {
                    $out[$y * $w + $x] = $acc / $cnt;
                }
            }
        }

        return $out;
    }

    /** @param array<int, float> $a */
    private static function bilinear(array $a, int $w, int $h, float $fx, float $fy): float
    {
        $fx = max(0, min($w - 1.001, $fx));
        $fy = max(0, min($h - 1.001, $fy));
        [$x0, $y0] = [(int) $fx, (int) $fy];
        [$dx, $dy] = [$fx - $x0, $fy - $y0];

        return $a[$y0 * $w + $x0] * (1 - $dx) * (1 - $dy) + $a[$y0 * $w + $x0 + 1] * $dx * (1 - $dy)
            + $a[($y0 + 1) * $w + $x0] * (1 - $dx) * $dy + $a[($y0 + 1) * $w + $x0 + 1] * $dx * $dy;
    }
}
