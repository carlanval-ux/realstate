<?php

declare(strict_types=1);

namespace App\Signing;

use Closure;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;

/**
 * The words of a Word document, paragraph by paragraph, to be read or changed from the panel: «**bold**» and a line break
 * are all the format they carry. Only the paragraphs that change are written again, and in them only what is different:
 * the rest of the document stays as it was made.
 */
final class DocxText
{
    private const W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    /** A signature or date field of DocuSeal. */
    public const TAG = '/\{\{[^{}]*;[^{}]*\}\}/u';

    /** @return array{paragraphs: array<int, array{text: string, heading: bool}>, header: array<int, string>} by their place in the document */
    public static function read(string $docx): array
    {
        $out = ['paragraphs' => [], 'header' => []];
        DocxPdf::edit($docx, function (string $xml, string $part) use (&$out): string {
            $path = self::open($xml);
            if (str_starts_with($part, 'word/header')) {
                foreach ($path->query('//w:t') as $node) {
                    $out['header'][] = $node->textContent;
                }
            } elseif ($part === 'word/document.xml') {
                foreach ($path->query('//w:body//w:p') as $i => $p) {
                    $text = self::markup(self::chars($path, $p));
                    if (trim($text) !== '' && self::editable($path, $p)) {
                        $out['paragraphs'][$i] = ['text' => $text, 'heading' => self::heading($path, $p)];
                    }
                }
            }

            return $xml;
        });
        $out['header'] = array_filter($out['header'], fn (string $text): bool => trim($text) !== '');

        return $out;
    }

    /**
     * An empty paragraph goes away; a blank line in between makes two of it.
     *
     * @param  array<int, string>  $paragraphs  only the ones that change
     * @param  array<int, string>  $header
     */
    public static function write(string $docx, array $paragraphs, array $header = []): string
    {
        $at = 0;

        return DocxPdf::edit($docx, function (string $xml, string $part) use ($paragraphs, $header, &$at): string {
            $path = self::open($xml);
            if (str_starts_with($part, 'word/header')) {
                foreach (iterator_to_array($path->query('//w:t'), false) as $node) {
                    if (isset($header[$at])) {
                        $node->textContent = $header[$at];
                    }
                    $at++;
                }
            } elseif ($part === 'word/document.xml') {
                $all = iterator_to_array($path->query('//w:body//w:p'), false);
                $usual = self::formats(array_merge(...array_map(fn (DOMElement $p): array => self::heading($path, $p) ? [] : self::chars($path, $p), $all)));
                foreach (array_intersect_key($paragraphs, $all) as $i => $text) {
                    self::rewrite($path, $all[$i], $text, $usual);
                }
            } else {
                return $xml;
            }

            return (string) $path->document->saveXML();
        });
    }

    /**
     * To be read on a screen: headings, paragraphs and tables, all of it escaped.
     *
     * @param  ?Closure(int, string, bool, bool, bool): string  $write  how a paragraph is written: its place, its text, and whether it is a heading, an item of a list and one that can be changed
     */
    public static function html(string $docx, ?Closure $write = null): string
    {
        $html = '';
        $write ??= function (int $place, string $text, bool $heading, bool $item): string {
            $inner = nl2br((string) preg_replace('/\*\*(.+?)\*\*/us', '<strong>$1</strong>', e($text)));

            return $heading ? '<h4>'.$inner.'</h4>' : '<p>'.($item ? '• ' : '').$inner.'</p>';
        };
        DocxPdf::edit($docx, function (string $xml, string $part) use (&$html, $write): string {
            if ($part === 'word/document.xml') {
                $path = self::open($xml);
                $places = array_flip(array_map(fn (DOMNode $p): string => (string) $p->getNodePath(), iterator_to_array($path->query('//w:body//w:p'), false)));
                $html = self::block($path, $path->query('//w:body')->item(0), $places, $write);
            }

            return $xml;
        });

        return $html;
    }

    /**
     * @param  array<string, int>  $places
     * @param  Closure(int, string, bool, bool, bool): string  $write
     */
    private static function block(DOMXPath $path, ?DOMNode $of, array $places, Closure $write): string
    {
        $html = '';
        foreach ($of?->childNodes ?? [] as $node) {
            $html .= match ($node->nodeName) {
                'w:tbl' => '<table><tbody>'.self::block($path, $node, $places, $write).'</tbody></table>',
                'w:tr' => '<tr>'.self::block($path, $node, $places, $write).'</tr>',
                'w:tc' => '<td>'.self::block($path, $node, $places, $write).'</td>',
                'w:p' => trim($text = self::markup(self::chars($path, $node))) === '' ? '' : $write($places[(string) $node->getNodePath()], $text, self::heading($path, $node), $path->query('./w:pPr/w:numPr', $node)->length > 0, self::editable($path, $node)),
                default => '',
            };
        }

        return $html;
    }

    private static function open(string $xml): DOMXPath
    {
        $dom = new DOMDocument();
        if (! @$dom->loadXML($xml, LIBXML_NONET)) {
            throw new SigningFailed(__('The Word document of the form cannot be read.'));
        }
        $path = new DOMXPath($dom);
        $path->registerNamespace('w', self::W);

        return $path;
    }

    private static function heading(DOMXPath $path, DOMElement $p): bool
    {
        return preg_match('/^(Heading|Ttulo|Title)/i', (string) $path->evaluate('string(./w:pPr/w:pStyle/@w:val)', $p)) === 1;
    }

    /** One with only text in it: a drawing, a field or a link would be lost on writing it again. */
    private static function editable(DOMXPath $path, DOMElement $p): bool
    {
        return $path->query('./*[not(self::w:pPr or self::w:r or self::w:proofErr or self::w:bookmarkStart or self::w:bookmarkEnd)]', $p)->length === 0
            && $path->query('./w:r/*[not(self::w:rPr or self::w:t or self::w:lastRenderedPageBreak or self::w:br[not(@w:type)])]', $p)->length === 0;
    }

    /** @return list<array{0: string, 1: bool, 2: ?DOMElement, 3: bool}> each letter, whether it is bold, its format, and whether it is a mark of ours: a signature field or the number of a clause */
    private static function chars(DOMXPath $path, DOMElement $p): array
    {
        $out = [];
        foreach ($path->query('.//w:r', $p) as $run) {
            $format = $path->query('./w:rPr', $run)->item(0);
            $bold = $path->query('./w:rPr/w:b[not(@w:val) or not(@w:val="0" or @w:val="false")]', $run)->length > 0;
            foreach ($path->query('./w:t | ./w:br', $run) as $piece) {
                foreach ($piece->nodeName === 'w:br' ? ["\n"] : mb_str_split($piece->textContent) as $char) {
                    $out[] = [$char, $bold, $format, false];
                }
            }
        }
        $text = implode('', array_column($out, 0));
        $marks = [...self::spans(self::TAG, $text), ...self::spans('/^[\d.]+\s+/u', $text)];
        foreach ($marks as [$from, $length]) {
            for ($i = $from; $i < $from + $length; $i++) {
                $out[$i][3] = true;
            }
        }

        return $out;
    }

    /** @return list<array{0: int, 1: int, 2: string}> where each one starts, how long it is and what it says, in letters */
    private static function spans(string $pattern, string $text): array
    {
        preg_match_all($pattern, $text, $found, PREG_OFFSET_CAPTURE);

        return array_map(fn (array $one): array => [mb_strlen(substr($text, 0, $one[1])), mb_strlen($one[0]), $one[0]], $found[0]);
    }

    /** @param list<array{0: string, 1: bool}> $chars */
    private static function markup(array $chars): string
    {
        $out = '';
        $bold = false;
        foreach ($chars as $char) {
            $out .= ($char[1] !== $bold ? '**' : '').$char[0];
            $bold = $char[1];
        }

        return $out.($bold ? '**' : '');
    }

    /** @return list<array{0: string, 1: bool}> */
    private static function parse(string $text): array
    {
        $out = [];
        foreach (preg_split('/\*\*(.+?)\*\*/us', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [] as $i => $piece) {
            foreach (mb_str_split($piece) as $char) {
                $out[] = [$char, $i % 2 === 1];
            }
        }

        return $out;
    }

    /**
     * The format most of the text has, plain (0) and bold (1).
     *
     * @param  list<array{0: string, 1: bool, 2: ?DOMElement, 3: bool}>  $chars
     * @return array<int, ?DOMElement>
     */
    private static function formats(array $chars): array
    {
        $count = $which = [];
        foreach ($chars as [, $bold, $format, $mark]) {
            if (! $mark) {
                $key = (string) $format?->ownerDocument->saveXML($format);   // not C14N(): it goes through the whole document, for every letter
                $count[(int) $bold][$key] = ($count[(int) $bold][$key] ?? 0) + 1;
                $which[$key] ??= $format;
            }
        }

        return array_map(fn (array $of): ?DOMElement => $which[array_search(max($of), $of, true)], $count);
    }

    /** @param array<int, ?DOMElement> $usual */
    private static function rewrite(DOMXPath $path, DOMElement $p, string $text, array $usual): void
    {
        $text = trim(str_replace("\r\n", "\n", $text));
        $old = self::chars($path, $p);
        $formats = self::formats($old) + $usual;
        if ($text === '') {
            $alone = $p->parentNode?->nodeName === 'w:tc' && $path->query('./w:p', $p->parentNode)->length === 1;
            if ($alone) {   // a table cell without a paragraph is a broken document
                self::fill($path, $p, []);
            } else {
                $p->parentNode?->removeChild($p);
            }

            return;
        }
        $tags = [];
        foreach (self::spans(self::TAG, implode('', array_column($old, 0))) as [$from, , $tag]) {
            $tags[$tag] = $old[$from][2];
        }
        $last = $p;
        foreach (preg_split('/\n\s*\n/u', $text) ?: [] as $n => $piece) {
            $new = self::parse($piece);
            $same = fn (array $a, array $b): bool => $a[0] === $b[0] && $a[1] === $b[1];
            $most = $n === 0 ? min(count($old), count($new)) : 0;
            $head = $tail = 0;
            while ($head < $most && $same($old[$head], $new[$head])) {
                $head++;
            }
            while ($tail < $most - $head && $same($old[count($old) - 1 - $tail], $new[count($new) - 1 - $tail])) {
                $tail++;
            }
            foreach ($new as $i => $char) {
                $new[$i][2] = match (true) {
                    $i < $head => $old[$i][2],
                    $i >= count($new) - $tail => $old[count($old) - count($new) + $i][2],
                    default => $formats[(int) $char[1]] ?? self::toggled($formats[(int) ! $char[1]] ?? null, $char[1]),
                };
            }
            foreach (self::spans(self::TAG, implode('', array_column($new, 0))) as [$from, $length, $tag]) {
                for ($i = $from; $i < $from + $length; $i++) {
                    $new[$i][2] = $tags[$tag] ?? $new[$i][2];
                }
            }
            $into = $n === 0 ? $p : $p->cloneNode(true);
            if ($n > 0) {
                $last->parentNode?->insertBefore($into, $last->nextSibling);
            }
            self::fill($path, $into, $new);
            $last = $into;
        }
    }

    /** The same format with or without bold, when the document has none of that kind. */
    private static function toggled(?DOMElement $format, bool $bold): ?DOMElement
    {
        if ($format === null) {
            return null;
        }
        $copy = $format->cloneNode(true);
        foreach (iterator_to_array($copy->childNodes, false) as $one) {
            if ($one->nodeName === 'w:b') {
                $copy->removeChild($one);
            }
        }
        if ($bold) {
            $before = null;   // the schema wants it right after the style and the font
            foreach ($copy->childNodes as $one) {
                if (! in_array($one->nodeName, ['w:rStyle', 'w:rFonts'], true)) {
                    $before = $one;
                    break;
                }
            }
            $copy->insertBefore($format->ownerDocument->createElementNS(self::W, 'w:b'), $before);
        }

        return $copy;
    }

    /** @param list<array{0: string, 1: bool, 2: ?DOMElement}> $chars */
    private static function fill(DOMXPath $path, DOMElement $p, array $chars): void
    {
        foreach (iterator_to_array($path->query('./w:r | ./w:proofErr', $p), false) as $gone) {
            $p->removeChild($gone);
        }
        $runs = [];
        foreach ($chars as [$char, , $format]) {
            $n = count($runs) - 1;
            if ($n >= 0 && $runs[$n][0] === $format) {
                $runs[$n][1] .= $char;
            } else {
                $runs[] = [$format, $char];
            }
        }
        $make = fn (string $name): DOMElement => $path->document->createElementNS(self::W, $name);
        foreach ($runs as [$format, $text]) {
            $run = $p->appendChild($make('w:r'));
            if ($format !== null) {
                $run->appendChild($format->cloneNode(true));
            }
            foreach (explode("\n", $text) as $i => $line) {
                if ($i > 0) {
                    $run->appendChild($make('w:br'));
                }
                if ($line !== '') {
                    $piece = $run->appendChild($make('w:t'));
                    $piece->setAttribute('xml:space', 'preserve');
                    $piece->textContent = $line;
                }
            }
        }
    }
}
