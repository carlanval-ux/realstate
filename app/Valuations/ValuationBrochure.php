<?php

declare(strict_types=1);

namespace App\Valuations;

use App\Support\Brand;

/**
 * Designed CLARTO report (ValuationReport formats «portada» and «esencial»), with the look of clarto.es: light
 * pages, Manrope / DM Sans, green headlines, orange accents, rounded cards (ReportChrome), a photo from the website,
 * vector icons for the property data, the interval as a highlighted band and gauge and the sales invitation. «portada» = cover + two content pages; «esencial» = the same two content pages, the first one with
 * the photo as header. If the content does not fit two pages, it is drawn again with shorter lists.
 */
final class ValuationBrochure
{
    private const GREEN = ReportChrome::GREEN;

    private const DARK = ReportChrome::DARK;

    private const ORANGE = ReportChrome::ORANGE;

    private const ORANGE_TEXT = ReportChrome::ORANGE_TEXT;

    private const SAND = ReportChrome::SAND;

    private const MINT = ReportChrome::MINT;

    private const INK = ReportChrome::NAVY;

    private const MUTED = ReportChrome::SECONDARY;

    private const NEEDLE = ReportChrome::NAVY;

    private const LEFT = 40.0;

    private const RIGHT = 555.0;

    private const BOTTOM = 776.0;

    private BrandPdf $pdf;

    private float $y = 0;

    private int $contentPages = 0;

    private bool $overflow = false;

    private function __construct(private readonly ReportData $d, private readonly bool $cover, private readonly bool $tight) {}

    /** Whether the last render still did not fit its pages (checked by clarto:valoraciones-prueba). */
    public static bool $lastOverflow = false;

    public static function render(ReportData $data, bool $cover): string
    {
        foreach ([false, true] as $tight) {
            $brochure = new self($data, $cover, $tight);
            $bytes = $brochure->draw();
            self::$lastOverflow = $brochure->overflow;
            if (! $brochure->overflow) {
                return $bytes;
            }
        }

        return $bytes;
    }

    private function draw(): string
    {
        $this->pdf = new BrandPdf;
        if ($this->cover) {
            $this->coverPage();
        }
        $this->estimatePage();
        $this->detailPage();
        $this->overflow = $this->overflow || $this->contentPages > 2;

        return $this->pdf->output('Estimación orientativa '.$this->d->reference(), $this->d->trace());
    }

    // ── Cover ────────────────────────────────────────────────────────────────────────────────────────────

    private function coverPage(): void
    {
        $d = $this->d;
        $r = $d->r;
        $pdf = $this->pdf;
        $pdf->addPage();
        $pdf->rect(0, 0, BrandPdf::W, BrandPdf::H, ReportChrome::CREAM);
        $pdf->vector(Brand::LOGO_REPORT, self::LEFT, 26, 38);
        $pdf->textRight(self::RIGHT, 40, 'INFORME DE ESTIMACIÓN', 'heading', 8.5, self::ORANGE_TEXT, 1.6);
        $pdf->textRight(self::RIGHT, 56, 'Ref. '.$d->reference().' · '.$d->date, 'text', 9, self::MUTED);

        [$photo, $caption, $fx, $fy] = $d->photo();
        $pdf->jpegCover($photo, self::LEFT, 84, self::RIGHT - self::LEFT, 324, $fx, $fy, 18);
        $pdf->textRight(self::RIGHT, 419, $caption, 'text', 6.5, self::MUTED);

        $pdf->roundRect(self::LEFT, 434, 48, 4, 2, self::ORANGE);
        $pdf->text(self::LEFT, 460, 'ESTIMACIÓN ORIENTATIVA DEL PRECIO DE VENTA', 'heading', 9, self::ORANGE_TEXT, 1.4);
        [$street, $unit] = $d->addressParts();
        $size = $pdf->width($street, 'display', 30) <= self::RIGHT - self::LEFT ? 30 : 23;
        $y = 466;
        foreach (array_slice($pdf->wrap($street, 'display', $size, self::RIGHT - self::LEFT), 0, 2) as $line) {
            $y += $size * 1.15;
            $pdf->text(self::LEFT, $y, $line, 'display', $size, self::GREEN);
        }
        $y += 24;
        $pdf->text(self::LEFT, $y, ($unit !== '' ? $unit.'  ·  ' : '').mb_convert_case($d->municipality(), MB_CASE_TITLE), 'heading', 12.5, self::INK);
        if ($d->contactName() !== '') {
            $pdf->text(self::LEFT, $y + 20, 'Preparado para '.$d->contactName(), 'text', 9.5, self::MUTED);
        }

        $top = 612;
        $pdf->roundRect(self::LEFT, $top, self::RIGHT - self::LEFT, 156, 18, self::MINT);
        $pdf->text(self::LEFT + 22, $top + 26, 'PRECIO ESTIMADO DE CIERRE', 'heading', 8.5, self::ORANGE_TEXT, 1.4);
        $pdf->text(self::LEFT + 22, $top + 66, ReportData::eur($r['precio_central']), 'display', 36, self::DARK);
        $pdf->textRight(self::RIGHT - 22, $top + 30, number_format((float) $r['eur_m2'], 0, ',', '.').' €/m²', 'heading', 12, self::DARK);
        $pdf->textRight(self::RIGHT - 22, $top + 48, 'Suficiencia de los datos: '.$r['suficiencia'], 'text', 9, self::INK);
        $pdf->textRight(self::RIGHT - 22, $top + 64, 'Fecha de la estimación: '.$d->date, 'text', 9, self::INK);
        ReportChrome::range($pdf, self::LEFT + 12, $top + 84, self::RIGHT - self::LEFT - 24, 60, $d, 24);

        ReportChrome::footer($pdf, $d);
    }

    // ── Content page 1: estimate, data, summary ─────────────────────────────────────────────────────────

    private function estimatePage(): void
    {
        $d = $this->d;
        $r = $d->r;
        $pdf = $this->pdf;
        $this->contentPage();

        if (! $this->cover) {
            [$photo, $caption, $fx, $fy] = $d->photo();
            $pdf->jpegCover($photo, self::LEFT, 70, self::RIGHT - self::LEFT, 112, $fx, $fy, 14);
            $pdf->textRight(self::RIGHT, 192, $caption, 'text', 6, self::MUTED);
            $pdf->text(self::LEFT, 214, 'Estimación del precio de venta', 'display', 22, self::GREEN);
            $pdf->text(self::LEFT, 232, $this->fit($d->displayAddress().' · '.mb_convert_case($d->municipality(), MB_CASE_TITLE), 'text-bold', 10.5, self::RIGHT - self::LEFT), 'text-bold', 10.5, self::INK);
            $this->y = 244;
        } else {
            $pdf->text(self::LEFT, $this->y + 10, 'SU ESTIMACIÓN', 'heading', 8.5, self::ORANGE_TEXT, 1.5);
            $pdf->text(self::LEFT, $this->y + 38, 'Estimación del precio de venta', 'display', 22, self::GREEN);
            $this->y = $pdf->paragraph(self::LEFT, $this->y + 44, self::RIGHT - self::LEFT, $d->displayAddress().' · '.mb_convert_case($d->municipality(), MB_CASE_TITLE), 'text', 10.5, self::MUTED) + 12;
        }

        // Price card with the gauge.
        $top = $this->y;
        $pdf->roundRect(self::LEFT, $top, self::RIGHT - self::LEFT, 156, 16, self::SAND);
        $this->gauge(self::LEFT + 104, $top + 98, 62);
        $x = self::LEFT + 216;
        $pdf->text($x, $top + 24, 'PRECIO ESTIMADO DE CIERRE', 'heading', 8, self::ORANGE_TEXT, 1.4);
        $pdf->text($x, $top + 56, ReportData::eur($r['precio_central']), 'display', 30, self::DARK);
        ReportChrome::range($pdf, $x, $top + 66, self::RIGHT - 14 - $x, 46, $d, 16);
        $pdf->text($x, $top + 128, number_format((float) $r['eur_m2'], 0, ',', '.').' €/m² · fecha '.$d->date.' · precio de cierre, no de oferta', 'text', 8.5, self::INK);
        $pdf->text($x, $top + 144, 'Suficiencia de los datos', 'text', 8.5, self::INK);
        $dots = $x + $pdf->width('Suficiencia de los datos', 'text', 8.5) + 12;
        for ($i = 1; $i <= 3; $i++) {
            $i <= $d->sufficiencyLevel()
                ? $pdf->circle($dots + ($i - 1) * 13, $top + 141, 4.2, self::DARK)
                : $pdf->circle($dots + ($i - 1) * 13, $top + 141, 4.2, self::DARK, false, 0.9);
        }
        $pdf->text($dots + 38, $top + 144, (string) $r['suficiencia'], 'text-bold', 8.5, self::DARK);
        $this->y = $top + 170;
        if (! empty($r['fiabilidad_limitada'])) {   // scarce data: the note right under the price
            $this->y = $pdf->paragraph(self::LEFT, $this->y - 4, self::RIGHT - self::LEFT, InHouseEstimator::LIMITED_NOTICE, 'text-bold', 9.5, self::DARK) + 12;
        }

        // Property data with icons.
        $this->heading('Datos del inmueble');
        $rows = $d->propertyRows();
        $cell = $this->tight ? 36 : 40;
        $col = (self::RIGHT - self::LEFT) / 2;
        foreach (array_chunk($rows, 2) as $pair) {
            foreach ($pair as $i => [$icon, $label, $value]) {
                $cx = self::LEFT + $i * $col;
                $cy = $this->y + $cell / 2;
                $pdf->withAlpha(0.12, fn () => $pdf->circle($cx + 14, $cy, 13, self::GREEN));
                $this->icon($icon, $cx + 14, $cy, 6.5, self::GREEN);
                $pdf->text($cx + 36, $cy - 3, mb_strtoupper($label), 'heading', 6.8, self::MUTED, 0.6);
                $pdf->text($cx + 36, $cy + 10, $this->fit($value, 'text-bold', 9.5, $col - 44), 'text-bold', 9.5, self::INK);
            }
            $this->y += $cell;
        }
        $this->y = $pdf->paragraph(self::LEFT, $this->y + 2, self::RIGHT - self::LEFT, $d->surfacesLine(), 'text', 8, self::MUTED) + 12;

        // Summary.
        $this->heading('Resumen');
        $pdf->text(self::LEFT - 2, $this->y + 32, '“', 'display', 40, self::ORANGE);
        // The summary takes the room left on the page (cut with «…» if needed: the full text is in the panel).
        $notes = ($d->run->summary_source === 'ia' ? 14 : 0) + ($d->run->simulated ? 30 : 0);
        $room = (int) floor((self::BOTTOM - $notes - $this->y) / 15);
        $summary = (string) ($d->run->summary ?? '');
        $lines = $pdf->wrap($summary, 'text', 10, self::RIGHT - self::LEFT - 26);
        if (count($lines) > $room) {   // whole sentences that fit; the full text is in page 2's calculation and in the panel
            $kept = '';
            foreach (preg_split('/(?<=\.)\s+/u', $summary) ?: [] as $sentence) {
                if (count($pdf->wrap(trim($kept.' '.$sentence), 'text', 10, self::RIGHT - self::LEFT - 26)) > $room) {
                    break;
                }
                $kept = trim($kept.' '.$sentence);
            }
            $lines = $kept !== '' ? $pdf->wrap($kept, 'text', 10, self::RIGHT - self::LEFT - 26) : array_slice($lines, 0, max(1, $room));
        }
        foreach ($lines as $line) {
            $this->y += 15;
            $pdf->text(self::LEFT + 26, $this->y - 2.8, $line, 'text', 10, self::INK);
        }
        $this->y += 4;
        if ($d->run->summary_source === 'ia') {
            $this->y = $pdf->paragraph(self::LEFT + 26, $this->y, self::RIGHT - self::LEFT - 26, 'Resumen generado automáticamente a partir de los datos calculados.', 'text', 8.5, self::MUTED);
        }
        if ($d->run->simulated) {
            $this->y = $pdf->paragraph(self::LEFT, $this->y + 6, self::RIGHT - self::LEFT, 'ATENCIÓN: este informe usa datos SIMULADOS de un proveedor (entorno de pruebas). No es una estimación real.', 'text-bold', 9, self::ORANGE_TEXT);
        }
        $this->overflow = $this->overflow || $this->y > self::BOTTOM;
    }

    // ── Content page 2: calculation, sources, observations, sales invitation ────────────────────────────

    private function detailPage(): void
    {
        $d = $this->d;
        $pdf = $this->pdf;
        $this->contentPage();

        $this->heading('Cómo se ha calculado');
        foreach ($d->calculationRows($this->tight ? 5 : 8) as $row => [$label, $value]) {
            $lines = $pdf->wrap($value, 'text', 9, self::RIGHT - self::LEFT - 136);
            $height = count($lines) * 12.5 + 6;
            if ($row % 2 === 0) {
                $pdf->roundRect(self::LEFT, $this->y, self::RIGHT - self::LEFT, $height, 4, self::SAND);
            }
            $pdf->text(self::LEFT + 8, $this->y + 12, $label, 'heading', 8.5, self::DARK);
            foreach ($lines as $i => $line) {
                $pdf->text(self::LEFT + 128, $this->y + 12 + $i * 12.5, $line, 'text', 9, self::INK);
            }
            $this->y += $height;
        }
        $this->y += 12;

        $this->heading('Fuentes');
        foreach ($d->sourceLines($this->tight ? 3 : 4) as $line) {
            $this->bullet($line);
        }
        $this->y += 8;
        $this->heading('Observaciones');
        foreach ($d->observations($this->tight ? 5 : 7) as $line) {
            $this->bullet($line);
        }

        $height = $this->salesBlock(0, false);
        $this->salesBlock(max($this->y + 14, self::BOTTOM - 2 - $height), true);
    }

    /** The sales invitation (ReportData::SALES_*). Returns its height; draws it only with $draw. */
    private function salesBlock(float $top, bool $draw): float
    {
        $pdf = $this->pdf;
        $x = self::LEFT + 24;
        $width = self::RIGHT - self::LEFT - 48;
        $titleSize = $pdf->width(ReportData::SALES_TITLE, 'display', 17) <= $width ? 17 : 15;
        $titleLines = $pdf->wrap(ReportData::SALES_TITLE, 'display', $titleSize, $width);
        $leadLines = $pdf->wrap(ReportData::SALES_LEAD, 'text', 9.5, $width);
        $colWidth = $width / 3;
        $pillarHeight = 0;
        foreach (ReportData::SALES_PILLARS as [, $title, $text]) {
            $pillarHeight = max($pillarHeight, max(26, count($pdf->wrap($title, 'heading', 9.3, $colWidth - 40)) * 11.5 + 4) + count($pdf->wrap($text, 'text', 7.9, $colWidth - 12)) * 10.3);
        }
        $titleTop = $top + 44;
        $leadTop = $titleTop + (count($titleLines) - 1) * 19 + 4;
        $pillarsTop = $leadTop + count($leadLines) * 13.2 + 14;
        $bar = $pillarsTop + $pillarHeight + 10;
        $height = $bar + 40 + 10 - $top;
        if (! $draw) {
            return $height;
        }
        if ($top + $height > self::BOTTOM) {
            $this->overflow = true;
        }

        $pdf->roundRect(self::LEFT, $top, self::RIGHT - self::LEFT, $height, 18, self::MINT);
        $pdf->text($x, $top + 24, ReportData::SALES_EYEBROW, 'heading', 8, self::ORANGE_TEXT, 1.6);
        foreach ($titleLines as $i => $line) {
            $pdf->text($x, $titleTop + $i * 19, $line, 'display', $titleSize, self::DARK);
        }
        foreach ($leadLines as $i => $line) {
            $pdf->text($x, $leadTop + 11 + $i * 13.2, $line, 'text', 9.5, self::INK);
        }
        foreach (ReportData::SALES_PILLARS as $i => [$icon, $title, $text]) {
            $px = $x + $i * $colWidth;
            $pdf->circle($px + 11, $pillarsTop + 11, 11, self::GREEN);
            $this->icon($icon, $px + 11, $pillarsTop + 11, 5.6, 'FFFFFF');
            $titleLines = $pdf->wrap($title, 'heading', 9.3, $colWidth - 40);
            foreach ($titleLines as $j => $line) {
                $pdf->text($px + 28, $pillarsTop + 9 + $j * 11.5 + (count($titleLines) === 1 ? 6 : 0), $line, 'heading', 9.3, self::DARK);
            }
            $pdf->paragraph($px, $pillarsTop + max(26, count($titleLines) * 11.5 + 4), $colWidth - 12, $text, 'text', 7.9, self::INK, 1.3);
        }
        // White on orange only large and bold. L-17: the bar opens the visit calendar; the contact links are in the footer.
        $pdf->roundRect($x - 10, $bar, $width + 20, 40, 20, self::ORANGE);
        $pdf->textCenter(BrandPdf::W / 2, $bar + 25, ReportData::SALES_CTA, 'display', 14, 'FFFFFF');
        $cita = $this->d->links()['cita'];
        if ($cita !== null) {
            $pdf->link($x - 10, $bar, $width + 20, 40, $cita);
        }
        $this->y = $top + $height;

        return $height;
    }

    // ── Shared pieces ────────────────────────────────────────────────────────────────────────────────────

    private function contentPage(): void
    {
        $pdf = $this->pdf;
        $pdf->addPage();
        $this->contentPages++;
        ReportChrome::header($pdf, 'ESTIMACIÓN ORIENTATIVA', 'Ref. '.$this->d->reference().' · '.$this->d->date);
        ReportChrome::footer($pdf, $this->d, 'página '.$pdf->pageCount().' de '.($this->cover ? 3 : 2));
        $this->y = 80;
    }

    private function heading(string $title): void
    {
        ReportChrome::heading($this->pdf, self::LEFT, $this->y, $title);
        $this->y += 32;
    }

    private function bullet(string $text): void
    {
        $this->pdf->circle(self::LEFT + 3, $this->y + 7.5, 2, self::ORANGE);
        $this->y = $this->pdf->paragraph(self::LEFT + 12, $this->y, self::RIGHT - self::LEFT - 12, $text, 'text', $this->tight ? 7.6 : 8.3, self::INK, $this->tight ? 1.3 : 1.35) + ($this->tight ? 2 : 3);
    }

    /** Semicircular gauge: the interval on a scale 15 % wider each side, the needle on the central price. */
    private function gauge(float $cx, float $cy, float $radius): void
    {
        $pdf = $this->pdf;
        $r = $this->d->r;
        [$min, $max, $central] = [(float) $r['intervalo']['min'], (float) $r['intervalo']['max'], (float) $r['precio_central']];
        $lo = $min * 0.85;
        $hi = max($max * 1.15, $lo + 1);
        $angle = fn (float $v): float => 180 - 180 * (max($lo, min($hi, $v)) - $lo) / ($hi - $lo);
        $pdf->arc($cx, $cy, $radius, 0, 180, 'FFFFFF', 14);
        $pdf->arc($cx, $cy, $radius, $angle($max), $angle($min), ReportChrome::BLUE, 14);
        $a = deg2rad($angle($central));
        $pdf->line($cx, $cy, $cx + ($radius - 4) * cos($a), $cy - ($radius - 4) * sin($a), self::NEEDLE, 2.8);
        $pdf->circle($cx, $cy, 5.5, self::NEEDLE);
        $pdf->textCenter($cx - $radius, $cy + 18, $this->short($min), 'text-bold', 8, self::MUTED);
        $pdf->textCenter($cx + $radius, $cy + 18, $this->short($max), 'text-bold', 8, self::MUTED);
        $pdf->textCenter($cx, $cy + 34, 'Intervalo orientativo', 'text', 7.5, self::MUTED);
    }

    /** «152.000 €» → «152 mil €» for the gauge ends. */
    private function short(float $value): string
    {
        return number_format(round($value / 1000), 0, ',', '.').' mil €';
    }

    /** The text, shortened with «…» to fit the width. */
    private function fit(string $text, string $font, float $size, float $width): string
    {
        if ($this->pdf->width($text, $font, $size) <= $width) {
            return $text;
        }
        while (mb_strlen($text) > 4 && $this->pdf->width($text.'…', $font, $size) > $width) {
            $text = mb_substr($text, 0, -1);
        }

        return rtrim($text).'…';
    }

    /** Line pictograms (stroke), centred on ($cx, $cy), half-size $s. */
    private function icon(string $name, float $cx, float $cy, float $s, string $hex): void
    {
        $p = $this->pdf;
        $w = 1.15;
        match ($name) {
            'documento' => (function () use ($p, $cx, $cy, $s, $hex, $w): void {
                $p->path([[$cx - 0.65 * $s, $cy - $s], [$cx + 0.3 * $s, $cy - $s], [$cx + 0.65 * $s, $cy - 0.6 * $s], [$cx + 0.65 * $s, $cy + $s], [$cx - 0.65 * $s, $cy + $s]], $hex, $w, false, true);
                foreach ([-0.25, 0.15, 0.55] as $k) {
                    $p->line($cx - 0.35 * $s, $cy + $k * $s, $cx + 0.35 * $s, $cy + $k * $s, $hex, $w * 0.8);
                }
            })(),
            'superficie' => (function () use ($p, $cx, $cy, $s, $hex, $w): void {
                $p->path([[$cx - $s, $cy - $s], [$cx + $s, $cy - $s], [$cx + $s, $cy + $s], [$cx - $s, $cy + $s]], $hex, $w, false, true);
                $p->line($cx - 0.5 * $s, $cy + 0.5 * $s, $cx + 0.5 * $s, $cy - 0.5 * $s, $hex, $w);
                $p->path([[$cx + 0.05 * $s, $cy - 0.5 * $s], [$cx + 0.5 * $s, $cy - 0.5 * $s], [$cx + 0.5 * $s, $cy - 0.05 * $s]], $hex, $w);
            })(),
            'casa' => $p->path([[$cx - $s, $cy - 0.05 * $s], [$cx, $cy - $s], [$cx + $s, $cy - 0.05 * $s], [$cx + 0.7 * $s, $cy - 0.05 * $s], [$cx + 0.7 * $s, $cy + $s], [$cx - 0.7 * $s, $cy + $s], [$cx - 0.7 * $s, $cy - 0.05 * $s]], $hex, $w, false, true),
            'calendario' => (function () use ($p, $cx, $cy, $s, $hex, $w): void {
                $p->path([[$cx - $s, $cy - 0.7 * $s], [$cx + $s, $cy - 0.7 * $s], [$cx + $s, $cy + $s], [$cx - $s, $cy + $s]], $hex, $w, false, true);
                $p->line($cx - $s, $cy - 0.15 * $s, $cx + $s, $cy - 0.15 * $s, $hex, $w);
                $p->line($cx - 0.45 * $s, $cy - $s, $cx - 0.45 * $s, $cy - 0.45 * $s, $hex, $w);
                $p->line($cx + 0.45 * $s, $cy - $s, $cx + 0.45 * $s, $cy - 0.45 * $s, $hex, $w);
            })(),
            'planta' => $p->path([[$cx - $s, $cy + $s], [$cx - $s, $cy + 0.33 * $s], [$cx - 0.33 * $s, $cy + 0.33 * $s], [$cx - 0.33 * $s, $cy - 0.33 * $s], [$cx + 0.33 * $s, $cy - 0.33 * $s], [$cx + 0.33 * $s, $cy - $s], [$cx + $s, $cy - $s]], $hex, $w),
            'estado', 'check' => (function () use ($p, $cx, $cy, $s, $hex, $w, $name): void {
                if ($name === 'estado') {
                    $p->circle($cx, $cy, $s, $hex, false, $w);
                }
                $p->path([[$cx - 0.5 * $s, $cy], [$cx - 0.1 * $s, $cy + 0.4 * $s], [$cx + 0.55 * $s, $cy - 0.45 * $s]], $hex, $w * 1.3);
            })(),
            'dormitorio' => (function () use ($p, $cx, $cy, $s, $hex, $w): void {
                $p->line($cx - $s, $cy - 0.7 * $s, $cx - $s, $cy + 0.8 * $s, $hex, $w);
                $p->path([[$cx - $s, $cy - 0.05 * $s], [$cx + $s, $cy - 0.05 * $s], [$cx + $s, $cy + 0.8 * $s]], $hex, $w);
                $p->line($cx - $s, $cy + 0.45 * $s, $cx + $s, $cy + 0.45 * $s, $hex, $w);
                $p->path([[$cx - 0.75 * $s, $cy - 0.05 * $s], [$cx - 0.75 * $s, $cy - 0.45 * $s], [$cx - 0.15 * $s, $cy - 0.45 * $s], [$cx - 0.15 * $s, $cy - 0.05 * $s]], $hex, $w);
            })(),
            'sol' => (function () use ($p, $cx, $cy, $s, $hex, $w): void {
                $p->circle($cx, $cy, 0.42 * $s, $hex, false, $w);
                for ($i = 0; $i < 8; $i++) {
                    $a = $i * M_PI / 4;
                    $p->line($cx + 0.68 * $s * cos($a), $cy + 0.68 * $s * sin($a), $cx + $s * cos($a), $cy + $s * sin($a), $hex, $w);
                }
            })(),
            'coche' => (function () use ($p, $cx, $cy, $s, $hex, $w): void {
                $p->path([[$cx - $s, $cy + 0.45 * $s], [$cx - $s, $cy - 0.05 * $s], [$cx - 0.6 * $s, $cy - 0.15 * $s], [$cx - 0.35 * $s, $cy - 0.65 * $s], [$cx + 0.35 * $s, $cy - 0.65 * $s], [$cx + 0.6 * $s, $cy - 0.15 * $s], [$cx + $s, $cy - 0.05 * $s], [$cx + $s, $cy + 0.45 * $s]], $hex, $w, false, true);
                $p->circle($cx - 0.5 * $s, $cy + 0.55 * $s, 0.22 * $s, $hex);
                $p->circle($cx + 0.5 * $s, $cy + 0.55 * $s, 0.22 * $s, $hex);
            })(),
            'globo' => (function () use ($p, $cx, $cy, $s, $hex, $w): void {
                $p->circle($cx, $cy, $s, $hex, false, $w);
                $p->line($cx - $s, $cy, $cx + $s, $cy, $hex, $w * 0.8);
                $p->line($cx, $cy - $s, $cx, $cy + $s, $hex, $w * 0.8);
                $p->line($cx - 0.85 * $s, $cy - 0.5 * $s, $cx + 0.85 * $s, $cy - 0.5 * $s, $hex, $w * 0.7);
                $p->line($cx - 0.85 * $s, $cy + 0.5 * $s, $cx + 0.85 * $s, $cy + 0.5 * $s, $hex, $w * 0.7);
            })(),
            'tecnologia' => (function () use ($p, $cx, $cy, $s, $hex, $w): void {
                $p->path([[$cx - 0.6 * $s, $cy - 0.6 * $s], [$cx + 0.6 * $s, $cy - 0.6 * $s], [$cx + 0.6 * $s, $cy + 0.6 * $s], [$cx - 0.6 * $s, $cy + 0.6 * $s]], $hex, $w, false, true);
                foreach ([-0.3, 0.3] as $k) {
                    $p->line($cx + $k * $s, $cy - 0.6 * $s, $cx + $k * $s, $cy - $s, $hex, $w);
                    $p->line($cx + $k * $s, $cy + 0.6 * $s, $cx + $k * $s, $cy + $s, $hex, $w);
                    $p->line($cx - 0.6 * $s, $cy + $k * $s, $cx - $s, $cy + $k * $s, $hex, $w);
                    $p->line($cx + 0.6 * $s, $cy + $k * $s, $cx + $s, $cy + $k * $s, $hex, $w);
                }
                $p->circle($cx, $cy, 0.2 * $s, $hex);
            })(),
            'video' => (function () use ($p, $cx, $cy, $s, $hex, $w): void {
                $p->path([[$cx - $s, $cy - 0.55 * $s], [$cx + 0.3 * $s, $cy - 0.55 * $s], [$cx + 0.3 * $s, $cy + 0.55 * $s], [$cx - $s, $cy + 0.55 * $s]], $hex, $w, false, true);
                $p->path([[$cx + 0.3 * $s, $cy - 0.12 * $s], [$cx + $s, $cy - 0.5 * $s], [$cx + $s, $cy + 0.5 * $s], [$cx + 0.3 * $s, $cy + 0.12 * $s]], $hex, $w, false, true);
                $p->circle($cx - 0.6 * $s, $cy - 0.18 * $s, 0.13 * $s, $hex);
            })(),
            'equipo' => (function () use ($p, $cx, $cy, $s, $hex, $w): void {
                foreach ([-0.42, 0.42] as $k) {
                    $p->circle($cx + $k * $s, $cy - 0.38 * $s, 0.27 * $s, $hex, false, $w);
                    $p->arc($cx + $k * $s, $cy + 0.75 * $s, 0.48 * $s, 0, 180, $hex, $w);
                }
            })(),
            default => $p->circle($cx, $cy, 0.4 * $s, $hex),
        };
    }
}
