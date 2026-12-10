<?php

declare(strict_types=1);

namespace App\Valuations;

/**
 * The CLARTO report of one run, in the format chosen in the module («Formato del informe»):
 *  - compacta: two A4 pages, text first (this class);
 *  - portada: designed cover + two content pages (ValuationBrochure) — the two-page limit applies to the content;
 *  - esencial: two designed pages with the photo as page header (ValuationBrochure).
 * Page counts are verified from the bytes in clarto:valoraciones-prueba. If the content does not fit, it is drawn
 * again with shorter lists. The calculation version and data snapshot go into the PDF metadata, not the page.
 */
final class ValuationReport
{
    public const FORMATS = ['portada' => 'Con portada (portada + 2 páginas)', 'esencial' => 'Esencial ilustrada (2 páginas)', 'compacta' => 'Compacta (2 páginas)'];

    public const DEFAULT_FORMAT = 'portada';

    private const GREEN = ReportChrome::GREEN;

    private const DARK = ReportChrome::DARK;

    private const ORANGE = ReportChrome::ORANGE;

    private const ORANGE_TEXT = ReportChrome::ORANGE_TEXT;

    private const SAND = ReportChrome::SAND;

    private const MINT = ReportChrome::MINT;

    private const INK = ReportChrome::NAVY;

    private const MUTED = ReportChrome::SECONDARY;

    private const LINE = ReportChrome::LINE;

    private const LEFT = 48.0;

    private const RIGHT = 547.0;

    private const BOTTOM = 770.0;

    private BrandPdf $pdf;

    private float $y = 0;

    private bool $overflow = false;

    private function __construct(private readonly ReportData $d, private readonly bool $compact) {}

    public static function render(ValuationRequest $request, ValuationRun $run, ?string $format = null): string
    {
        $format ??= ValuationSetting::current()->reportFormat();
        $data = new ReportData($request, $run);
        if ($format !== 'compacta') {
            return ValuationBrochure::render($data, $format === 'portada');
        }
        foreach ([false, true] as $compact) {
            $report = new self($data, $compact);
            $bytes = $report->draw();
            if (! $report->overflow) {
                return $bytes;
            }
        }

        return $bytes;   // compact mode cuts lists to fit; overflow here is not expected
    }

    private function draw(): string
    {
        $this->pdf = new BrandPdf;
        $d = $this->d;
        $r = $d->r;

        // ── Page 1 ────────────────────────────────────────────────────────────────────────────────────
        $this->page(1);
        $this->pdf->text(self::LEFT, $this->y + 10, 'ESTIMACIÓN ORIENTATIVA', 'heading', 8.5, self::ORANGE_TEXT, 1.4);
        $this->y += 20;
        $this->pdf->text(self::LEFT, $this->y + 20, 'Estimación del precio de venta', 'display', 21, self::GREEN);
        $this->y += 30;
        $this->y = $this->pdf->paragraph(self::LEFT, $this->y, self::RIGHT - self::LEFT, $d->address().($d->cat ? ' · '.$d->cat['municipio'] : ''), 'text', 10.5, self::MUTED) + 12;

        // Price card with the highlighted range.
        $top = $this->y;
        $this->pdf->roundRect(self::LEFT, $top, self::RIGHT - self::LEFT, 134, 16, self::MINT);
        $this->pdf->text(self::LEFT + 20, $top + 24, 'PRECIO ESTIMADO DE CIERRE', 'heading', 8, self::ORANGE_TEXT, 1.2);
        $this->pdf->text(self::LEFT + 20, $top + 58, ReportData::eur($r['precio_central']), 'display', 30, self::DARK);
        $this->pdf->textRight(self::RIGHT - 20, $top + 28, number_format((float) ($r['eur_m2'] ?? 0), 0, ',', '.').' €/m²', 'heading', 12, self::DARK);
        $this->pdf->textRight(self::RIGHT - 20, $top + 45, 'Suficiencia de datos: '.($r['suficiencia'] ?? '—'), 'text', 9, self::INK);
        $this->pdf->textRight(self::RIGHT - 20, $top + 60, 'Fecha: '.$d->date.' · precio de cierre, no de oferta', 'text', 9, self::INK);
        ReportChrome::range($this->pdf, self::LEFT + 12, $top + 72, self::RIGHT - self::LEFT - 24, 50, $d, 19);
        $this->y = $top + 134 + 20;
        if (! empty($r['fiabilidad_limitada'])) {   // scarce data: the note right under the price
            $this->y = $this->pdf->paragraph(self::LEFT, $this->y - 6, self::RIGHT - self::LEFT, InHouseEstimator::LIMITED_NOTICE, 'text-bold', 9.5, self::DARK) + 14;
        }

        $this->heading('Datos del inmueble');
        foreach ($d->propertyRows() as [, $label, $value]) {
            $this->row($label, $value);
        }
        $this->y = $this->pdf->paragraph(self::LEFT, $this->y + 2, self::RIGHT - self::LEFT, $d->surfacesLine(), 'text', 8.5, self::MUTED) + 8;

        $this->heading('Resumen');
        $this->y = $this->pdf->paragraph(self::LEFT, $this->y, self::RIGHT - self::LEFT, (string) ($d->run->summary ?? ''), 'text', 10, self::INK, 1.45) + 4;
        if ($d->run->summary_source === 'ia') {
            $this->y = $this->pdf->paragraph(self::LEFT, $this->y, self::RIGHT - self::LEFT, 'Resumen generado automáticamente a partir de los datos calculados.', 'text', 8, self::MUTED);
        }
        if ($d->run->simulated) {
            $this->y = $this->pdf->paragraph(self::LEFT, $this->y + 4, self::RIGHT - self::LEFT, 'ATENCIÓN: este informe usa datos SIMULADOS de un proveedor (entorno de pruebas). No es una estimación real.', 'text-bold', 9, self::ORANGE_TEXT);
        }

        // ── Page 2 ────────────────────────────────────────────────────────────────────────────────────
        $this->page(2);
        $this->heading('Cómo se ha calculado');
        foreach ($d->calculationRows($this->compact ? 5 : 9) as [$label, $value]) {
            $this->row($label, $value);
        }
        $this->y += 10;

        $this->heading('Fuentes');
        foreach ($d->sourceLines($this->compact ? 4 : 6) as $line) {
            $this->bullet($line, 8.5);
        }
        $this->y += 8;

        $this->heading('Observaciones');
        foreach ($d->observations($this->compact ? 5 : 8) as $line) {
            $this->bullet($line, 8.5);
        }
        $this->y += 12;

        // Sales invitation (ReportData::SALES_*).
        $inner = self::RIGHT - self::LEFT - 40;
        $lead = $this->pdf->wrap(ReportData::SALES_LEAD, 'text', 8.8, $inner);
        $pillars = array_map(fn (array $p): array => $this->pdf->wrap($p[1].': '.$p[2], 'text', 8.3, $inner - 12), ReportData::SALES_PILLARS);
        $height = 46 + count($lead) * 11.5 + 6 + array_sum(array_map(fn (array $l): float => count($l) * 10.8 + 3, $pillars)) + 46;
        $this->room($height + 6);
        $top = $this->y;
        $this->pdf->roundRect(self::LEFT, $top, self::RIGHT - self::LEFT, $height, 16, self::MINT);
        $this->pdf->text(self::LEFT + 20, $top + 20, ReportData::SALES_EYEBROW, 'heading', 7.5, self::ORANGE_TEXT, 1.3);
        $this->pdf->text(self::LEFT + 20, $top + 38, ReportData::SALES_TITLE, 'display', 13, self::DARK);
        $y = $top + 46;
        foreach ($lead as $line) {
            $y += 11.5;
            $this->pdf->text(self::LEFT + 20, $y - 2.5, $line, 'text', 8.8, self::INK);
        }
        $y += 6;
        foreach ($pillars as $i => $lines) {
            $this->pdf->circle(self::LEFT + 23, $y + 6, 2, self::ORANGE);
            foreach ($lines as $j => $line) {
                $y += 10.8;
                $this->pdf->text(self::LEFT + 32, $y - 2.4, $line, 'text', 8.3, self::INK);
            }
            $y += 3;
        }
        $bar = $top + $height - 40;
        $this->pdf->roundRect(self::LEFT + 12, $bar, self::RIGHT - self::LEFT - 24, 32, 16, self::ORANGE);
        $this->pdf->textCenter(BrandPdf::W / 2, $bar + 21, ReportData::SALES_CTA, 'display', 14, 'FFFFFF');
        $links = $d->links();
        if ($links['cita'] !== null) {
            $this->pdf->link(self::LEFT + 12, $bar, self::RIGHT - self::LEFT - 24, 32, $links['cita']);
        }
        $this->y = $top + $height;

        $bytes = $this->pdf->output('Estimación orientativa '.$d->reference(), $d->trace());
        if ($this->pdf->pageCount() > 2) {
            $this->overflow = true;
        }

        return $bytes;
    }

    private function page(int $number): void
    {
        if ($this->pdf->pageCount() >= $number) {
            return;
        }
        $this->pdf->addPage();
        ReportChrome::header($this->pdf, 'INFORME DE ESTIMACIÓN', 'Ref. '.$this->d->reference().' · '.$this->d->date);
        ReportChrome::footer($this->pdf, $this->d, 'página '.$number.' de 2');
        $this->y = 90;
    }

    /** Moves to page 2 when the next block does not fit; a third page is never kept (overflow → compact). */
    private function room(float $height): void
    {
        if ($this->y + $height <= self::BOTTOM) {
            return;
        }
        if ($this->pdf->pageCount() < 2) {
            $this->page(2);

            return;
        }
        $this->overflow = true;
        $this->pdf->addPage();
        $this->y = 60;
    }

    private function heading(string $title): void
    {
        $this->room(40);
        ReportChrome::heading($this->pdf, self::LEFT, $this->y, $title);
        $this->y += 30;
    }

    private function row(string $label, string $value): void
    {
        $lines = $this->pdf->wrap($value, 'text', 9.5, self::RIGHT - self::LEFT - 150);
        $height = count($lines) * 13 + 4;
        $this->room($height);
        $this->pdf->text(self::LEFT, $this->y + 10, $label, 'heading', 9, self::DARK);
        foreach ($lines as $i => $line) {
            $this->pdf->text(self::LEFT + 150, $this->y + 10 + $i * 13, $line, 'text', 9.5, self::INK);
        }
        $this->y += $height;
        $this->pdf->line(self::LEFT, $this->y - 1, self::RIGHT, $this->y - 1, self::LINE, 0.4);
    }

    private function bullet(string $text, float $size): void
    {
        $lines = $this->pdf->wrap($text, 'text', $size, self::RIGHT - self::LEFT - 14);
        $this->room(count($lines) * $size * 1.38 + 3);
        $this->pdf->circle(self::LEFT + 3, $this->y + $size * 0.9, 2, self::ORANGE);
        $this->y = $this->pdf->paragraph(self::LEFT + 12, $this->y, self::RIGHT - self::LEFT - 14, $text, 'text', $size, self::INK) + 3;
    }
}
