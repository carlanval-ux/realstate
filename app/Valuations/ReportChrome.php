<?php

declare(strict_types=1);

namespace App\Valuations;

use App\Support\Brand;

/**
 * What every page of every report format shares with clarto.es: the colours, the colour logo on a light header and
 * the footer with the contact, labelled and printed once per page (with its tel:, wa.me and mailto: links).
 * Contrast also holds in greyscale: text is navy or dark green on light grounds, white only on dark green or, large
 * and bold, on orange.
 */
final class ReportChrome
{
    public const GREEN = Brand::GREEN;   // headlines

    public const DARK = Brand::EMERALD;   // price and range

    public const ORANGE = Brand::ORANGE;   // accents; white text on it only large and bold

    public const ORANGE_TEXT = Brand::ORANGE_TEXT;   // small orange labels on light grounds

    public const ORANGE_LIGHT = Brand::ORANGE_LIGHT;

    public const BLUE = Brand::BLUE;

    public const NAVY = Brand::NAVY;

    public const SECONDARY = '3B5B66';

    public const SAND = Brand::SAND;

    public const CREAM = Brand::SUN;

    public const MINT = 'E6F3F1';

    public const LINE = 'D5E6E3';

    public const FOOTER_TOP = 786.0;

    private const LEFT = 40.0;

    private const RIGHT = 555.0;

    /** Light header: colour logo on cream, what the document is and its reference, over a green rule. */
    public static function header(BrandPdf $pdf, string $eyebrow, string $detail): void
    {
        $pdf->rect(0, 0, BrandPdf::W, 62, self::CREAM);
        $pdf->vector(Brand::LOGO_REPORT, self::LEFT, 18, 28);
        $pdf->textRight(self::RIGHT, 29, $eyebrow, 'heading', 8, self::ORANGE_TEXT, 1.4);
        $pdf->textRight(self::RIGHT, 44, $detail, 'text', 8.5, self::SECONDARY);
        $pdf->rect(self::LEFT, 59, self::RIGHT - self::LEFT, 2, self::GREEN);
        $pdf->rect(self::LEFT, 58, 52, 4, self::ORANGE);
    }

    /** Footer: Teléfono · WhatsApp · Email (once, labelled), the web, the standing notice and the motto, in the language in use. */
    public static function footer(BrandPdf $pdf, ReportData $data, string $page = ''): void
    {
        $pdf->rect(0, self::FOOTER_TOP, BrandPdf::W, BrandPdf::H - self::FOOTER_TOP, self::SAND);
        $pdf->rect(0, self::FOOTER_TOP, BrandPdf::W, 2, self::ORANGE);
        $links = $data->links();
        $x = self::LEFT;
        foreach ([
            [ClientLanguage::t('pdf.pie.telefono'), ReportData::PHONE, $links['tel']],
            [ClientLanguage::t('pdf.pie.whatsapp'), ReportData::WHATSAPP, $links['whatsapp']],
            [ClientLanguage::t('pdf.pie.email'), ReportData::EMAIL, 'mailto:'.ReportData::EMAIL],
        ] as [$label, $value, $url]) {
            $labelWidth = $pdf->width($label.' ', 'heading', 9);
            $width = $labelWidth + $pdf->width($value, 'text-bold', 9);
            $pdf->text($x, 808, $label, 'heading', 9, self::DARK);
            $pdf->text($x + $labelWidth, 808, $value, 'text-bold', 9, self::NAVY);
            $pdf->link($x, 798, $width, 14, $url);
            $x += $width + 22;
        }
        $pdf->textRight(self::RIGHT, 808, ReportData::WEB, 'heading', 9, self::DARK);
        $pdf->text(self::LEFT, 826, ClientLanguage::t('pdf.pie.aviso').($page !== '' ? ' · '.$page : ''), 'text', 7.8, self::SECONDARY);
        $pdf->textRight(self::RIGHT, 826, ClientLanguage::t('pdf.pie.lema'), 'heading', 8.5, self::ORANGE_TEXT);
    }

    /** Section title: green headline with a short rounded orange rule. */
    public static function heading(BrandPdf $pdf, float $x, float $y, string $title): void
    {
        $pdf->text($x, $y + 14, $title, 'display', 14, self::GREEN);
        $pdf->roundRect($x, $y + 20, 30, 3, 1.5, self::ORANGE);
    }

    /** The price range, the figure that matters most: white on a dark green rounded band. */
    public static function range(BrandPdf $pdf, float $x, float $y, float $w, float $h, ReportData $data, float $size): void
    {
        $r = $data->r;
        $pdf->roundRect($x, $y, $w, $h, 10, self::DARK);
        $pdf->text($x + 14, $y + 15, ClientLanguage::t('pdf.intervalo'), 'heading', 7.5, self::ORANGE_LIGHT, 1.3);
        $pdf->text($x + 14, $y + $h - 11, ReportData::eur($r['intervalo']['min']).' – '.ReportData::eur($r['intervalo']['max']), 'display', $size, 'FFFFFF');
    }
}
