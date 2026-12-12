<?php

declare(strict_types=1);

namespace App\Valuations;

/**
 * «Propuesta de valoración ajustada a mercado»: the PDF of a manual valuation, drawn with the same canvas, colours,
 * header and headings as the automatic reports (BrandPdf, ReportChrome). Printed from the auditor's final figures,
 * never from the raw AI proposal. Says on every page that it is a valuation, not an appraisal.
 */
final class MarketValuationReport
{
    public const NOTICE = 'Valoración ajustada a mercado: no es una tasación oficial (Orden ECO/805/2003), no tiene validez ante entidades financieras ni sirve para fines hipotecarios.';

    private const LEFT = 48.0;

    private const RIGHT = 547.0;

    private const BOTTOM = 770.0;

    private BrandPdf $pdf;

    private float $y = 0;

    private int $page = 0;

    private function __construct(private readonly MarketValuation $v) {}

    public static function render(MarketValuation $valuation): string
    {
        throw_if($valuation->final === null, new \InvalidArgumentException('Falta fijar el precio final de la valoración.'));

        return (new self($valuation))->draw();
    }

    private function draw(): string
    {
        $this->pdf = new BrandPdf;
        $v = $this->v;
        $f = (array) $v->final;
        $eur = fn ($n): string => number_format((float) $n, 0, ',', '.').' €';
        $this->newPage();

        $this->pdf->text(self::LEFT, $this->y + 10, 'PROPUESTA DE VALORACIÓN', 'heading', 8.5, ReportChrome::ORANGE_TEXT, 1.4);
        $this->y += 20;
        $this->pdf->text(self::LEFT, $this->y + 20, 'Valoración ajustada a mercado', 'display', 21, ReportChrome::GREEN);
        $this->y += 30;
        $this->y = $this->pdf->paragraph(self::LEFT, $this->y, self::RIGHT - self::LEFT, $v->address().' · '.$v->municipality(), 'text', 10.5, ReportChrome::SECONDARY) + 12;

        // Price card: the auditor's price, €/m² and range.
        $top = $this->y;
        $this->pdf->roundRect(self::LEFT, $top, self::RIGHT - self::LEFT, 134, 16, ReportChrome::MINT);
        $this->pdf->text(self::LEFT + 20, $top + 24, $v->operation === 'alquiler' ? 'RENTA MENSUAL PROPUESTA' : 'PRECIO DE VENTA PROPUESTO', 'heading', 8, ReportChrome::ORANGE_TEXT, 1.2);
        $this->pdf->text(self::LEFT + 20, $top + 58, $eur($f['precio']), 'display', 30, ReportChrome::DARK);
        if (filled($f['eur_m2'] ?? null)) {
            $this->pdf->textRight(self::RIGHT - 20, $top + 28, number_format((float) $f['eur_m2'], 0, ',', '.').' €/m²', 'heading', 12, ReportChrome::DARK);
        }
        $this->pdf->textRight(self::RIGHT - 20, $top + 45, 'Confianza: '.($f['confianza'] ?? '—'), 'text', 9, ReportChrome::NAVY);
        $this->pdf->textRight(self::RIGHT - 20, $top + 60, 'Fecha: '.($v->closed_at ?? now())->timezone('Europe/Madrid')->format('d/m/Y'), 'text', 9, ReportChrome::NAVY);
        $this->pdf->roundRect(self::LEFT + 12, $top + 72, self::RIGHT - self::LEFT - 24, 50, 10, ReportChrome::DARK);
        $this->pdf->text(self::LEFT + 26, $top + 87, 'HORQUILLA DE MERCADO', 'heading', 7.5, ReportChrome::ORANGE_LIGHT, 1.3);
        $this->pdf->text(self::LEFT + 26, $top + 111, $eur($f['minimo']).' – '.$eur($f['maximo']), 'display', 19, 'FFFFFF');
        $this->y = $top + 134 + 14;
        $this->y = $this->pdf->paragraph(self::LEFT, $this->y, self::RIGHT - self::LEFT, self::NOTICE, 'text-bold', 9, ReportChrome::DARK) + 10;

        if (filled($f['resumen'] ?? null)) {
            $this->heading('Resumen');
            $this->y = $this->pdf->paragraph(self::LEFT, $this->y, self::RIGHT - self::LEFT, (string) $f['resumen'], 'text', 10, ReportChrome::NAVY, 1.45) + 8;
        }

        $this->heading('Datos del inmueble');
        $subject = $v->subject();
        foreach (array_filter([
            'Referencia catastral' => $v->catastro['rc'] ?? $v->property['rc'] ?? null,
            'Tipo' => MarketSurvey::TYPES[$subject['tipo']] ?? $subject['tipo'],
            'Planta' => $subject['planta'] === null ? null : ($subject['planta'] === 0 ? 'Baja' : $subject['planta'].'.ª'),
            'Superficie de cálculo' => filled($f['superficie_m2'] ?? null) ? number_format((float) $f['superficie_m2'], 1, ',', '.').' m² construidos' : null,
            'Año de construcción' => $subject['ano'] ?? null,
        ]) as $label => $value) {
            $this->row($label, (string) $value);
        }
        foreach (MarketSurvey::readable((array) $v->survey, forAi: true) as $key => $line) {
            if (in_array($key, ['expectativa_precio_eur', 'motivo_venta', 'observaciones', 'descripcion'], true)) {
                continue;   // the owner's position and internal notes stay in the panel
            }
            [$label, $value] = explode(': ', $line, 2);
            $this->row($label, $value);
        }

        $adjustments = (array) ($f['ajustes'] ?? []);
        if ($adjustments !== []) {
            $this->heading('Ajustes aplicados');
            if (filled($f['eur_m2_base'] ?? null)) {
                $this->row('Precio de referencia de la zona', number_format((float) $f['eur_m2_base'], 0, ',', '.').' €/m²');
            }
            foreach ($adjustments as $a) {
                $amount = is_numeric($a['porcentaje'] ?? null) ? sprintf('%+.1f %%', (float) $a['porcentaje']) : (filled($a['importe'] ?? null) ? sprintf('%+d €', (int) $a['importe']) : '');
                $this->row((string) $a['caracteristica'], trim(str_replace('.', ',', $amount).' · '.($a['justificacion'] ?? ''), ' ·'));
            }
        }

        $this->heading('Método y alcance');
        foreach ([
            'Método de comparación: precio de cierre de referencia de la zona (fuentes oficiales y estadísticas) homogeneizado con ajustes por las características comprobadas en la visita del equipo de CLARTO.',
            'Propuesta preparada con ayuda de un modelo de inteligencia artificial y revisada y ajustada por '.($v->auditor?->name ?? 'el equipo de CLARTO').'.',
            'Datos de superficie y año según la Dirección General del Catastro cuando están disponibles'.(filled($v->catastro['rc'] ?? null) ? ' (consulta del '.($v->created_at ?? now())->format('d/m/Y').').' : '.'),
            'El precio final de una operación depende de la negociación y del momento del mercado. Validez orientativa: 3 meses.',
            self::NOTICE,
        ] as $line) {
            $this->bullet($line);
        }

        return $this->pdf->output('Propuesta de valoración ajustada a mercado '.$v->reference, 'Valoración ajustada a mercado; no es una tasación');
    }

    private function newPage(): void
    {
        $this->pdf->addPage();
        $this->page++;
        ReportChrome::header($this->pdf, 'VALORACIÓN AJUSTADA A MERCADO', 'Ref. '.$this->v->reference.' · '.now()->timezone('Europe/Madrid')->format('d/m/Y'));
        $this->footer();
        $this->y = 90;
    }

    /** Same footer as the automatic reports (ReportChrome::footer), with this document's notice. */
    private function footer(): void
    {
        $pdf = $this->pdf;
        $pdf->rect(0, ReportChrome::FOOTER_TOP, BrandPdf::W, BrandPdf::H - ReportChrome::FOOTER_TOP, ReportChrome::SAND);
        $pdf->rect(0, ReportChrome::FOOTER_TOP, BrandPdf::W, 2, ReportChrome::ORANGE);
        $x = 40.0;
        foreach ([
            ['Teléfono', ReportData::PHONE, 'tel:+34'.preg_replace('/\D/', '', ReportData::PHONE)],
            ['WhatsApp', ReportData::WHATSAPP, 'https://wa.me/34'.preg_replace('/\D/', '', ReportData::WHATSAPP).'?text='.rawurlencode('Hola, quisiera hablar sobre mi valoración '.$this->v->reference)],
            ['Email', ReportData::EMAIL, 'mailto:'.ReportData::EMAIL],
        ] as [$label, $value, $url]) {
            $labelWidth = $pdf->width($label.' ', 'heading', 9);
            $width = $labelWidth + $pdf->width($value, 'text-bold', 9);
            $pdf->text($x, 808, $label, 'heading', 9, ReportChrome::DARK);
            $pdf->text($x + $labelWidth, 808, $value, 'text-bold', 9, ReportChrome::NAVY);
            $pdf->link($x, 798, $width, 14, $url);
            $x += $width + 22;
        }
        $pdf->textRight(555, 808, ReportData::WEB, 'heading', 9, ReportChrome::DARK);
        $pdf->text(40, 826, 'Valoración ajustada a mercado · no es una tasación · página '.$this->page, 'text', 7.8, ReportChrome::SECONDARY);
        $pdf->textRight(555, 826, 'Lo complejo, claro.', 'heading', 8.5, ReportChrome::ORANGE_TEXT);
    }

    private function room(float $height): void
    {
        if ($this->y + $height > self::BOTTOM) {
            $this->newPage();
        }
    }

    private function heading(string $title): void
    {
        $this->room(46);
        ReportChrome::heading($this->pdf, self::LEFT, $this->y, $title);
        $this->y += 30;
    }

    private function row(string $label, string $value): void
    {
        $lines = $this->pdf->wrap($value, 'text', 9.5, self::RIGHT - self::LEFT - 170);
        $labels = $this->pdf->wrap($label, 'heading', 9, 160);
        $height = max(count($lines), count($labels)) * 13 + 4;
        $this->room($height);
        foreach ($labels as $i => $l) {
            $this->pdf->text(self::LEFT, $this->y + 10 + $i * 13, $l, 'heading', 9, ReportChrome::DARK);
        }
        foreach ($lines as $i => $line) {
            $this->pdf->text(self::LEFT + 170, $this->y + 10 + $i * 13, $line, 'text', 9.5, ReportChrome::NAVY);
        }
        $this->y += $height;
        $this->pdf->line(self::LEFT, $this->y - 1, self::RIGHT, $this->y - 1, ReportChrome::LINE, 0.4);
    }

    private function bullet(string $text): void
    {
        $lines = $this->pdf->wrap($text, 'text', 8.8, self::RIGHT - self::LEFT - 14);
        $this->room(count($lines) * 8.8 * 1.38 + 3);
        $this->pdf->circle(self::LEFT + 3, $this->y + 8, 2, ReportChrome::ORANGE);
        $this->y = $this->pdf->paragraph(self::LEFT + 12, $this->y, self::RIGHT - self::LEFT - 14, $text, 'text', 8.8, ReportChrome::NAVY) + 3;
    }
}
