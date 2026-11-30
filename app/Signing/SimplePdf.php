<?php

declare(strict_types=1);

namespace App\Signing;

use App\Support\Brand;

/**
 * Minimal text-only PDF (A4, Helvetica, WinAnsi) for the preview of a filled template. Deterministic: the same text
 * gives the same bytes, so its SHA-256 identifies the content.
 *
 * Lines starting with "# " are bold headings; every page carries the CLARTO v2.0 header (logo as vectors and a green
 * rule, App\Support\Brand) and "<title> · Página n de N" at the foot. Also the document sent for signature when the
 * form's source is «panel» (DocuSeal text tags in the text are kept as is).
 *
 * ponytail: text with a brand header (no images or tables); a fully designed contract would be the DOCX sent to
 * DocuSeal's /submissions/docx with [[variables]], see docs/clarto/formularios-firma.md.
 */
final class SimplePdf
{
    public static function make(string $title, string $text): string
    {
        $lines = [['B', $title], ['', '']];
        foreach (preg_split('/\R/u', $text) ?: [] as $paragraph) {
            $heading = str_starts_with($paragraph, '# ');   // "# Title" → bold line with a space before it
            if ($heading) {
                $lines[] = ['', ''];
            }
            foreach (explode("\n", wordwrap($heading ? substr($paragraph, 2) : $paragraph, 95, "\n", true)) as $line) {
                $lines[] = [$heading ? 'B' : '', $line];
            }
        }

        $pages = array_chunk($lines, 54);
        $total = count($pages);
        $objects = [];
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        $kids = [];
        $n = 5;
        [$navy, $green] = [Brand::rgb(Brand::NAVY), Brand::rgb(Brand::GREEN)];
        // Identity v2.0 header on every page: CLARTO SOLUTIONS logo (vectors), green rule starting with a short orange one.
        $header = Brand::pdfVector(Brand::LOGO, 50, 26, 22, 842)
            .$green." RG 0.8 w 50 786 m 545 786 l S\n".Brand::rgb(Brand::ORANGE)." RG 2 w 50 786 m 74 786 l S\n";
        foreach ($pages as $p => $pageLines) {
            $stream = $header."BT\n/F1 10 Tf\n13 TL\n50 770 Td\n";
            foreach ($pageLines as [$style, $line]) {
                $stream .= ($style === 'B' ? '/F2 12 Tf '.$green : '/F1 10 Tf '.$navy).' rg ('.self::escape($line).") Tj T*\n";
            }
            $stream .= "ET\nBT /F1 8 Tf ".$navy.' rg 50 30 Td ('.self::escape($title.' · Página '.($p + 1).' de '.$total).') Tj ET';
            $objects[$n] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents ".($n + 1).' 0 R >>';
            $objects[$n + 1] = '<< /Length '.strlen($stream)." >>\nstream\n".$stream."\nendstream";
            $kids[] = $n.' 0 R';
            $n += 2;
        }
        $objects[2] = '<< /Type /Pages /Kids ['.implode(' ', $kids).'] /Count '.count($kids).' >>';
        ksort($objects);

        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $i => $body) {
            $offsets[$i] = strlen($pdf);
            $pdf .= $i." 0 obj\n".$body."\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= 'xref'."\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf.'trailer << /Size '.(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n".$xref."\n%%EOF\n";
    }

    private static function escape(string $line): string
    {
        $line = (string) mb_convert_encoding($line, 'Windows-1252', 'UTF-8');

        return strtr($line, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)', "\r" => '']);
    }
}
