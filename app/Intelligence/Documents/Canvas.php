<?php

declare(strict_types=1);

namespace App\Intelligence\Documents;

use App\Valuations\BrandPdf;
use App\Valuations\ReportChrome;
use Closure;

/**
 * Page flow, tables and vector charts for the intelligence documents, drawn with BrandPdf's existing primitives
 * (decision D9: BrandPdf itself is not changed, so the free valuation's PDFs stay byte-identical by construction).
 * A cursor ($y) runs down the page; anything that does not fit starts a new page, decorated by the caller's header and
 * footer. Tables split across pages and repeat their header row.
 */
final class Canvas
{
    public const LEFT = 48.0;

    public const RIGHT = 547.0;

    public const TOP = 88.0;

    public const BOTTOM = 772.0;

    public const INK = ReportChrome::NAVY;

    public const MUTED = ReportChrome::SECONDARY;

    public float $y = self::TOP;

    /** @param Closure(BrandPdf, int): void $decorate header and footer of page n */
    public function __construct(public readonly BrandPdf $pdf, private readonly Closure $decorate) {}

    public function newPage(): void
    {
        $this->pdf->addPage();
        ($this->decorate)($this->pdf, $this->pdf->pageCount());
        $this->y = self::TOP;
    }

    /** Starts a new page unless $height still fits. */
    public function room(float $height): void
    {
        if ($this->y + $height > self::BOTTOM) {
            $this->newPage();
        }
    }

    public function heading(string $title): void
    {
        $this->room(70);
        ReportChrome::heading($this->pdf, self::LEFT, $this->y, $title);
        $this->y += 36;
    }

    public function subheading(string $title): void
    {
        $this->room(46);
        $this->pdf->text(self::LEFT, $this->y + 10, $title, 'heading', 10.5, ReportChrome::DARK);
        $this->y += 18;
    }

    /** Wrapped text that may continue on the next page. */
    public function paragraph(string $text, string $font = 'text', float $size = 9.5, string $hex = self::INK, float $indent = 0, float $leading = 1.4): void
    {
        $lines = $this->pdf->wrap($text, $font, $size, self::RIGHT - self::LEFT - $indent);
        if (count($lines) <= 4) {   // a short paragraph is never split across pages
            $this->room(count($lines) * $size * $leading);
        }
        foreach ($lines as $line) {
            $this->room($size * $leading);
            $this->y += $size * $leading;
            $this->pdf->text(self::LEFT + $indent, $this->y - $size * 0.28, $line, $font, $size, $hex);
        }
        $this->y += 4;
    }

    /** @param list<string> $items */
    public function bullets(array $items, float $size = 9.2, string $font = 'text'): void
    {
        foreach ($items as $item) {
            $this->room($size * 1.4 + 2);
            $this->pdf->circle(self::LEFT + 4, $this->y + $size * 0.85, 1.8, ReportChrome::ORANGE);
            $this->paragraph($item, $font, $size, self::INK, 12);
        }
    }

    /**
     * Table across the text width; long rows wrap in their cell, a row never splits, the header repeats on each page.
     *
     * @param  list<array{0: string, 1: float, 2?: string}>  $columns  [title, width share, align l|r|c]
     * @param  list<list<string|array{0: string, 1: string}>>  $rows  a cell may carry its own font: [text, font]
     * @param  list<string>  $fonts  font per column (default «text»)
     */
    public function table(array $columns, array $rows, float $size = 8.2, array $fonts = []): void
    {
        $total = array_sum(array_column($columns, 1));
        $widths = array_map(fn (array $c): float => (self::RIGHT - self::LEFT) * $c[1] / $total, $columns);
        $pad = 4.0;
        $line = $size * 1.32;
        $header = function () use ($columns, $widths, $pad, $size): void {
            $height = $size * 1.32 + 8;
            $this->pdf->rect(self::LEFT, $this->y, self::RIGHT - self::LEFT, $height, ReportChrome::DARK);
            $x = self::LEFT;
            foreach ($columns as $i => $column) {
                $this->cell($x, $this->y + $size + 3, $widths[$i] - 2 * $pad, $column[0], $column[2] ?? 'l', 'heading', $size - 0.4, 'FFFFFF', $pad);
                $x += $widths[$i];
            }
            $this->y += $height;
        };
        $this->room(($size * 1.32 + 8) + $line * 2 + 8);
        $header();
        foreach ($rows as $r => $row) {
            [$wrapped, $cellFonts] = [[], []];
            foreach ($columns as $i => $column) {
                $cell = $row[$i] ?? '';
                [$text, $cellFonts[$i]] = is_array($cell) ? [(string) $cell[0], (string) $cell[1]] : [(string) $cell, $fonts[$i] ?? 'text'];
                $wrapped[$i] = $this->pdf->wrap($text, $cellFonts[$i], $size, $widths[$i] - 2 * $pad);
            }
            $height = max(array_map('count', $wrapped)) * $line + 6;
            if ($this->y + $height > self::BOTTOM) {
                $this->newPage();
                $header();
            }
            if ($r % 2 === 1) {
                $this->pdf->rect(self::LEFT, $this->y, self::RIGHT - self::LEFT, $height, ReportChrome::MINT);
            }
            $x = self::LEFT;
            foreach ($columns as $i => $column) {
                foreach ($wrapped[$i] as $k => $text) {
                    $this->cell($x, $this->y + 3 + $line * ($k + 1) - $size * 0.3, $widths[$i] - 2 * $pad, $text, $column[2] ?? 'l', $cellFonts[$i], $size, self::INK, $pad);
                }
                $x += $widths[$i];
            }
            $this->y += $height;
            $this->pdf->line(self::LEFT, $this->y, self::RIGHT, $this->y, ReportChrome::LINE, 0.5);
        }
        $this->y += 10;
    }

    /**
     * Horizontal bars, one per item, with the value printed at the end of each bar.
     *
     * @param  list<array{0: string, 1: float, 2: string}>  $items  [label, value, printed value]
     */
    public function bars(array $items, ?int $highlight = null, float $barHeight = 16): void
    {
        $max = max(1e-9, ...array_map(fn (array $i): float => abs($i[1]), $items));
        $labelWidth = 150.0;
        $width = self::RIGHT - self::LEFT - $labelWidth - 80;
        $this->room(count($items) * ($barHeight + 8) + 10);
        foreach ($items as $i => [$label, $value, $printed]) {
            $length = max(2, $width * abs($value) / $max);
            $this->pdf->text(self::LEFT, $this->y + $barHeight * 0.7, $this->fit($label, $labelWidth - 8, 'text', 8.8), 'text', 8.8, self::INK);
            $this->pdf->roundRect(self::LEFT + $labelWidth, $this->y, $length, $barHeight, 3, $i === $highlight ? ReportChrome::ORANGE : ReportChrome::GREEN);
            $this->pdf->text(self::LEFT + $labelWidth + $length + 6, $this->y + $barHeight * 0.7, $printed, 'text-bold', 8.8, ReportChrome::DARK);
            $this->y += $barHeight + 8;
        }
        $this->y += 6;
    }

    /**
     * Histogram of $values in $bins equal classes between their minimum and maximum; each bar shows its count.
     *
     * @param  list<float>  $values
     * @param  Closure(float): string  $format  class bound label
     */
    public function histogram(array $values, int $bins, Closure $format, float $height = 120): void
    {
        if ($values === []) {
            return;
        }
        [$min, $max] = [min($values), max($values)];
        $bins = $max > $min ? max(1, $bins) : 1;
        $step = $bins > 1 ? ($max - $min) / $bins : 1;
        $counts = array_fill(0, $bins, 0);
        foreach ($values as $value) {
            $counts[$bins > 1 ? min($bins - 1, (int) floor(($value - $min) / $step)) : 0]++;
        }
        $this->room($height + 40);
        $top = $this->y;
        $plotWidth = self::RIGHT - self::LEFT - 20;
        $barWidth = $plotWidth / $bins;
        $peak = max($counts);
        $this->pdf->line(self::LEFT + 10, $top + $height, self::RIGHT - 10, $top + $height, self::MUTED, 0.6);
        foreach ($counts as $i => $count) {
            $h = $peak > 0 ? ($height - 16) * $count / $peak : 0;
            $x = self::LEFT + 10 + $i * $barWidth;
            if ($count > 0) {
                $this->pdf->rect($x + 2, $top + $height - $h, $barWidth - 4, $h, ReportChrome::GREEN);
                $this->pdf->textCenter($x + $barWidth / 2, $top + $height - $h - 4, (string) $count, 'text-bold', 8, ReportChrome::DARK);
            }
            $this->pdf->textCenter($x + $barWidth / 2, $top + $height + 12, $format($min + $i * $step).'–'.$format($bins > 1 ? $min + ($i + 1) * $step : $max), 'text', 6.8, self::MUTED);
        }
        $this->y = $top + $height + 26;
    }

    /**
     * Line chart of a series in order, with its first and last value printed and the period labels on the axis.
     *
     * @param  list<array{0: string, 1: float}>  $series  [period, value]
     * @param  Closure(float): string  $format
     */
    public function lineChart(array $series, Closure $format, float $height = 130): void
    {
        if (count($series) < 2) {
            return;
        }
        $values = array_column($series, 1);
        [$min, $max] = [min($values), max($values)];
        $span = $max - $min ?: max(1.0, abs($max) * 0.1);
        [$min, $max] = [$min - $span * 0.12, $max + $span * 0.12];
        $this->room($height + 34);
        $top = $this->y + 6;
        [$x0, $x1] = [self::LEFT + 56, self::RIGHT - 16];
        $point = fn (int $i, float $v): array => [$x0 + ($x1 - $x0) * $i / (count($series) - 1), $top + $height - ($v - $min) / ($max - $min) * $height];
        foreach ([0, 0.5, 1] as $f) {
            $v = $min + ($max - $min) * $f;
            $y = $top + $height - $height * $f;
            $this->pdf->line($x0, $y, $x1, $y, ReportChrome::LINE, 0.5);
            $this->pdf->textRight($x0 - 6, $y + 3, $format($v), 'text', 7, self::MUTED);
        }
        $points = array_map(fn (int $i): array => $point($i, (float) $series[$i][1]), array_keys($series));
        $this->pdf->path($points, ReportChrome::GREEN, 1.8);
        $every = max(1, (int) ceil(count($series) / 8));
        foreach ($points as $i => [$x, $y]) {
            $this->pdf->circle($x, $y, 2.2, $i === count($points) - 1 ? ReportChrome::ORANGE : ReportChrome::GREEN);
            if ($i % $every === 0 || $i === count($points) - 1) {
                $this->pdf->textCenter($x, $top + $height + 12, (string) $series[$i][0], 'text', 6.8, self::MUTED);
            }
        }
        foreach ([0, count($points) - 1] as $i) {
            $this->pdf->textCenter($points[$i][0], $points[$i][1] - 6, $format((float) $series[$i][1]), 'text-bold', 7.6, ReportChrome::DARK);
        }
        $this->y = $top + $height + 24;
    }

    /**
     * Schematic map: the subject and the comparables placed from their coordinates (equirectangular, true scale in both
     * axes), a scale bar and a north arrow. No tiles and no third-party cartography.
     *
     * @param  array{0: float, 1: float}|null  $subject  [lat, lng]
     * @param  list<array{0: float, 1: float, 2: string, 3: bool}>  $points  [lat, lng, label, included]
     */
    public function sketchMap(?array $subject, array $points, ?float $radius = null, string $north = 'N', float $height = 220): void
    {
        $all = [...($subject !== null ? [$subject] : []), ...array_map(fn (array $p): array => [$p[0], $p[1]], $points)];
        if (count($all) < 2) {
            return;
        }
        $lat0 = deg2rad(array_sum(array_column($all, 0)) / count($all));
        $meters = fn (array $p): array => [deg2rad($p[1]) * cos($lat0) * 6371000, -deg2rad($p[0]) * 6371000];
        $xy = array_map($meters, $all);
        $center = $subject !== null ? $meters($subject) : [array_sum(array_column($xy, 0)) / count($xy), array_sum(array_column($xy, 1)) / count($xy)];
        $reach = max(50.0, $radius ?? 0, ...array_map(fn (array $p): float => max(abs($p[0] - $center[0]), abs($p[1] - $center[1])), $xy));
        $width = self::RIGHT - self::LEFT;
        $scale = min($width, $height) / 2 / ($reach * 1.12);
        $this->room($height + 26);
        $top = $this->y;
        [$cx, $cy] = [self::LEFT + $width / 2, $top + $height / 2];
        $place = fn (array $p): array => [$cx + ($p[0] - $center[0]) * $scale, $cy + ($p[1] - $center[1]) * $scale];
        $this->pdf->roundRect(self::LEFT, $top, $width, $height, 10, ReportChrome::MINT);
        if ($radius !== null && $radius > 0) {
            $this->pdf->circle($cx, $cy, $radius * $scale, ReportChrome::GREEN, false, 0.8);
        }
        foreach ($points as $p) {
            [$x, $y] = $place($meters($p));
            $this->pdf->circle($x, $y, 4.2, $p[3] ? ReportChrome::GREEN : 'A9B8BC');
            $this->pdf->text($x + 6, $y + 3, $p[2], 'text-bold', 7.2, $p[3] ? ReportChrome::DARK : self::MUTED);
        }
        if ($subject !== null) {
            [$x, $y] = $place($meters($subject));
            $this->pdf->circle($x, $y, 6.5, ReportChrome::ORANGE);
            $this->pdf->circle($x, $y, 2.4, 'FFFFFF');
        }
        // Scale bar: a round length close to a quarter of the width.
        $target = $width / 4 / $scale;
        $magnitude = 10 ** floor(log10($target));
        $length = max(array_filter([1, 2, 5, 10], fn (int $m): bool => $m * $magnitude <= $target) ?: [1]) * $magnitude;
        $barX = self::LEFT + 14;
        $barY = $top + $height - 14;
        $this->pdf->line($barX, $barY, $barX + $length * $scale, $barY, self::INK, 1.6);
        $this->pdf->text($barX, $barY - 5, $length >= 1000 ? rtrim(rtrim(number_format($length / 1000, 1, ',', ''), '0'), ',').' km' : (int) $length.' m', 'text-bold', 7.4, self::INK);
        $nx = self::RIGHT - 22;
        $this->pdf->path([[$nx, $top + 12], [$nx - 5, $top + 26], [$nx + 5, $top + 26]], self::INK, 1, true);
        $this->pdf->textCenter($nx, $top + 38, $north, 'heading', 8, self::INK);
        $this->y = $top + $height + 10;
    }

    /** Text cut with «…» to fit $width. */
    public function fit(string $text, float $width, string $font, float $size): string
    {
        if ($this->pdf->width($text, $font, $size) <= $width) {
            return $text;
        }
        while (mb_strlen($text) > 1 && $this->pdf->width($text.'…', $font, $size) > $width) {
            $text = mb_substr($text, 0, -1);
        }

        return rtrim($text).'…';
    }

    private function cell(float $x, float $baseline, float $width, string $text, string $align, string $font, float $size, string $hex, float $pad): void
    {
        match ($align) {
            'r' => $this->pdf->textRight($x + $pad + $width, $baseline, $text, $font, $size, $hex),
            'c' => $this->pdf->textCenter($x + $pad + $width / 2, $baseline, $text, $font, $size, $hex),
            default => $this->pdf->text($x + $pad, $baseline, $text, $font, $size, $hex),
        };
    }
}
