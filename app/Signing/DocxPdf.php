<?php

declare(strict_types=1);

namespace App\Signing;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use ZipArchive;

/**
 * A form whose source is a Word document («docx»): the owner's own document with {{campo}} where each value goes
 * ({{#campo}}…{{/campo}} only when that field has a value) and DocuSeal's signature tags. The panel fills it and
 * LibreOffice turns it into the PDF that is previewed and sent, with the brand fonts of resources/fonts/clarto.
 */
final class DocxPdf
{
    private const PARTS = '#^word/(document|header\d*|footer\d*)\.xml$#';

    private const TIMEOUT = 120;

    /**
     * @param  array<string, ?string>  $values
     * @param  array<string, string>  $labels  key => label (for «[falta: …]»)
     * @param  array<string, bool>  $required
     */
    public static function make(string $docx, array $values, array $labels, array $required): string
    {
        return self::toPdf(self::fill($docx, $values, $labels, $required));
    }

    /**
     * The document with the values written in (XML-escaped). An empty optional field leaves nothing; an empty required
     * one leaves «[falta: …]» (it cannot be sent anyway).
     *
     * @param  array<string, ?string>  $values
     * @param  array<string, string>  $labels
     * @param  array<string, bool>  $required
     */
    public static function fill(string $docx, array $values, array $labels, array $required): string
    {
        // U+2028 (line separator) in a value is a line break in the document.
        $esc = fn (string $v): string => str_replace("\u{2028}", '</w:t><w:br/><w:t xml:space="preserve">', htmlspecialchars($v, ENT_XML1 | ENT_QUOTES, 'UTF-8'));

        return self::edit($docx, function (string $xml) use ($values, $labels, $required, $esc): string {
            $xml = self::withoutEmptyParagraphs($xml, $values);
            $xml = preg_replace_callback('/\{\{#([a-zA-Z0-9_]+)\}\}(.*?)\{\{\/\1\}\}/s', fn (array $m): string => filled($values[$m[1]] ?? null) ? $m[2] : '', $xml);

            return (string) preg_replace_callback('/\{\{([a-zA-Z0-9_]+)\}\}/', fn (array $m): string => filled($values[$m[1]] ?? null)
                ? $esc((string) $values[$m[1]])
                : (($required[$m[1]] ?? false) ? $esc('['.__('missing').': '.($labels[$m[1]] ?? $m[1]).']') : ''), (string) $xml);
        });
    }

    /** The document filled in, to be read and not signed: without its signature fields and with that notice at the head of every page. */
    public static function draft(string $docx, string $notice): string
    {
        $mark = '<w:p><w:pPr><w:spacing w:after="80"/><w:jc w:val="center"/></w:pPr><w:r><w:rPr><w:b/><w:color w:val="B84A00"/><w:sz w:val="18"/></w:rPr><w:t>'.htmlspecialchars($notice, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</w:t></w:r></w:p>';
        $marked = false;
        $put = fn (string $xml, string $after): string => (string) preg_replace_callback('#<'.$after.'\b[^>]*>#', fn (array $m): string => $m[0].$mark, $xml, 1);
        $docx = self::edit($docx, function (string $xml, string $part) use (&$marked, $put): string {
            // Whatever is between braces, even split by Word in pieces, without breaking what holds them.
            $xml = (string) preg_replace_callback('/\{\{(?:[^{}<]|<[^>]*>)*\}\}/', fn (array $m): string => implode('', preg_match_all('/<[^>]*>/', $m[0], $tags) ? $tags[0] : []), $xml);
            if (! str_starts_with($part, 'word/header')) {
                return $xml;
            }
            $marked = true;

            return $put($xml, 'w:hdr');
        });

        return $marked ? $docx : self::edit($docx, fn (string $xml, string $part): string => $part === 'word/document.xml' ? $put($xml, 'w:body') : $xml);
    }

    /** @param callable(string, string): string $change  what each part with text in it (body, headers and footers) becomes */
    public static function edit(string $docx, callable $change): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'firma-docx-');
        file_put_contents($tmp, $docx);
        try {
            $zip = new ZipArchive;
            if ($zip->open($tmp) !== true) {
                throw new SigningFailed(__('The Word document of the form cannot be read.'));
            }
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                if (! preg_match(self::PARTS, $name)) {
                    continue;
                }
                $zip->addFromString($name, $change((string) $zip->getFromIndex($i), $name));
            }
            $zip->close();

            return (string) file_get_contents($tmp);
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * A paragraph that is all of it one optional part without a value goes away whole, and does not leave a blank line. A
     * table cell always keeps one paragraph: Word does not open a document with an empty cell.
     *
     * @param  array<string, ?string>  $values
     */
    private static function withoutEmptyParagraphs(string $xml, array $values): string
    {
        $xml = (string) preg_replace_callback('#<w:p[ >].*?</w:p>#s', fn (array $m): string => ! str_contains($m[0], '<w:sectPr')
            && preg_match('/^\s*\{\{#([a-zA-Z0-9_]+)\}\}.*\{\{\/\1\}\}\s*$/s', strip_tags($m[0]), $part) === 1 && blank($values[$part[1]] ?? null) ? '' : $m[0], $xml);

        return (string) preg_replace('#(<w:tc>(?:<w:tcPr/>|<w:tcPr>(?:(?!</w:tcPr>).)*</w:tcPr>)?)(</w:tc>)#s', '$1<w:p/>$2', $xml);
    }

    /** Plain text of the document (to check its DocuSeal tags). */
    public static function text(string $docx): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'firma-docx-');
        file_put_contents($tmp, $docx);
        try {
            $zip = new ZipArchive;
            if ($zip->open($tmp) !== true) {
                return '';
            }
            preg_match_all('/<w:t(?: [^>]*)?>([^<]*)<\/w:t>/', (string) $zip->getFromName('word/document.xml'), $m);
            $zip->close();

            return html_entity_decode(implode('', $m[1]), ENT_XML1 | ENT_QUOTES, 'UTF-8');
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * LibreOffice headless, one conversion per call with its own throwaway profile and a fontconfig that adds the brand
     * fonts. Macros never run in a conversion.
     *
     * ponytail: one soffice process per document (several seconds); a long-running converter if sends ever pile up.
     */
    public static function toPdf(string $docx): string
    {
        $binary = (string) config('clarto.documentacion.soffice', 'soffice');
        $binary = is_file($binary) && is_executable($binary) ? $binary : (new ExecutableFinder)->find($binary);
        if ($binary === null) {
            throw new SigningFailed(__('LibreOffice is not installed on the server: the Word document cannot be turned into PDF.'));
        }
        $work = storage_path('framework/cache/firma-docx-'.Str::random(12));
        File::ensureDirectoryExists($work.'/cache');
        try {
            file_put_contents($work.'/documento.docx', $docx);
            file_put_contents($work.'/fonts.conf', '<?xml version="1.0"?><!DOCTYPE fontconfig SYSTEM "fonts.dtd"><fontconfig>'
                .'<include ignore_missing="yes">/etc/fonts/fonts.conf</include><dir>'.e(resource_path('fonts/clarto')).'</dir>'
                .'<cachedir>'.e($work.'/cache').'</cachedir></fontconfig>');
            $process = new Process([$binary, '--headless', '--norestore', '--nolockcheck', '--nodefault', '--nologo', '--nofirststartwizard',
                '-env:UserInstallation=file://'.$work.'/perfil', '--convert-to', 'pdf', '--outdir', $work, $work.'/documento.docx'],
                $work, ['HOME' => $work, 'FONTCONFIG_FILE' => $work.'/fonts.conf'], null, self::TIMEOUT);
            $process->run();
            $pdf = $work.'/documento.pdf';
            if (! $process->isSuccessful() || ! is_file($pdf)) {
                throw new SigningFailed(__('LibreOffice could not turn the Word document into PDF.'));
            }

            return (string) file_get_contents($pdf);
        } finally {
            File::deleteDirectory($work);
        }
    }
}
