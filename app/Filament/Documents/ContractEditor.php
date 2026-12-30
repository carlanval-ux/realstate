<?php

declare(strict_types=1);

namespace App\Filament\Documents;

use App\Signing\DocxText;
use App\Signing\FormTemplate;
use App\Signing\SigningFailed;
use App\Signing\TemplateEditor;
use Closure;
use Filament\Forms\Components\Field;
use RuntimeException;

/**
 * A contract as it is read, to be changed where it is read: its headings, tables and bold, with the data in their place.
 * What somebody changes belongs to that contract (App\Signing\TemplateEditor::own), except in «Formularios», where it is the
 * form itself. The data and the signatures cannot be typed over: they keep their field inside.
 *
 * Its state is a string, only with what has changed: {"sha": …, "parrafo": {"12": "…"}, "cabecera": {}}.
 */
final class ContractEditor extends Field
{
    protected string $view = 'filament.documents.contract-editor';

    protected FormTemplate|Closure|null $contractForm = null;

    /** @var array<string, ?string>|Closure|null */
    protected array|Closure|null $contractData = null;

    protected string $contractLanguage = 'es';

    /**
     * @param  FormTemplate|Closure|null  $form  the closure may say why there is none with a CaptureException, TransferException or SigningFailed
     * @param  array<string, ?string>|Closure|null  $data  what goes in each field; null shows the fields themselves
     */
    public function contract(FormTemplate|Closure|null $form, array|Closure|null $data = null, string $language = 'es'): static
    {
        $this->contractForm = $form;
        $this->contractData = $data;
        $this->contractLanguage = $language;

        return $this;
    }

    /** What was changed before, as the field takes it. @param ?array<string, mixed> $own */
    public static function fromOwn(?array $own): ?string
    {
        return blank($own) ? null : (string) json_encode(['sha' => $own['sha'], 'parrafo' => (object) $own['parrafo'], 'cabecera' => (object) $own['cabecera']], JSON_UNESCAPED_UNICODE);
    }

    /** @return array{problema?: string, sha?: string, html?: string, clave?: string, anterior?: list<string>, plantilla?: bool} */
    public function getPaper(): array
    {
        try {
            $form = $this->evaluate($this->contractForm) ?? throw new SigningFailed(__('plantillas.sin_plantilla'));
            $data = $this->evaluate($this->contractData);
            $docx = TemplateEditor::tailored($form, null, $this->contractLanguage);
        } catch (RuntimeException $e) {
            if (! str_starts_with($e::class, 'App\\')) {   // those of ours come with their reason ready to show
                throw $e;
            }

            return ['problema' => $e->getMessage()];
        }
        $sha = hash('sha256', $docx);
        $typed = TemplateEditor::typed($this->getState());
        $same = $typed['sha'] === $sha;
        $fields = collect((array) $form->fields)->keyBy('key')->all();
        $show = function (string $base, ?string $changed, string $tag, string $place, string $class, string $label) use ($data, $fields): string {
            $html = self::words($base, $data, $fields);
            if ($changed === null && trim(strip_tags($html)) === '') {
                return '';   // all of it depends on something this contract does not have
            }

            return '<'.$tag.' class="cl-ed__p '.$class.'" contenteditable="true" role="textbox" aria-multiline="true" aria-label="'.e($label).'" '.$place.' data-base="'.e($base).'"'
                .($changed === null ? '' : ' data-html="'.e($html).'" data-cambiado').'>'.($changed === null ? $html : self::words($changed, $data, $fields)).'</'.$tag.'>';
        };
        $html = '';
        foreach (DocxText::read($docx)['header'] as $i => $text) {
            $html .= $show($text, $same ? ($typed['cabecera'][$i] ?? null) : null, 'div', 'data-c="'.$i.'"', 'cl-ed__cabecera', __('plantillas.cabecera'));
        }
        $n = 0;
        $html .= DocxText::html($docx, function (int $i, string $text, bool $heading, bool $item, bool $editable) use ($show, $typed, $same, $data, $fields, &$n): string {
            $class = ($heading ? 'cl-ed__titulo' : '').($item ? ' cl-ed__punto' : '');
            if (! $editable) {
                return '<p class="cl-ed__p '.$class.'">'.self::words($text, $data, $fields).'</p>';
            }

            return $show($text, $same ? ($typed['parrafo'][$i] ?? null) : null, $heading ? 'h4' : 'p', 'data-p="'.$i.'"', $class, $heading ? __('plantillas.titulo') : __('plantillas.parrafo', ['n' => ++$n]));
        });

        return ['sha' => $sha, 'html' => $html, 'plantilla' => $data === null, 'clave' => hash('xxh32', $sha.json_encode($data)),
            // Written on another version: each one would land on a different paragraph.
            'anterior' => $same ? [] : array_values(array_map(fn (string $text): string => trim((string) preg_replace('/\*\*|\{\{[#\/][^{}]*\}\}/', '', $text)), [...$typed['cabecera'], ...$typed['parrafo']]))];
    }

    /**
     * A paragraph to be read and typed on. What is not text is a piece that keeps in data-raw what the document says there.
     *
     * @param  ?array<string, ?string>  $data
     * @param  array<string, array<string, mixed>>  $fields
     */
    private static function words(string $text, ?array $data, array $fields): string
    {
        $piece = fn (string $kind, string $raw, string $shown = ''): string => '<span class="cl-ed__'.$kind.'" contenteditable="false" data-raw="'.e($raw).'">'.str_replace(["\u{2028}", "\n"], '<br>', e($shown)).'</span>';
        $name = fn (string $key): string => (string) ($fields[$key]['label'] ?? $key);
        $html = '';
        $bold = false;
        $left = preg_split('/(\*\*|\{\{[^{}]*\}\})/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [];
        while (($one = array_shift($left)) !== null) {
            if ($one === '**') {
                $bold = ! $bold;

                continue;
            }
            $turns = false;
            preg_match('/^\{\{([#\/]?)([a-zA-Z0-9_]+)\}\}$/', $one, $mark);
            [, $kind, $key] = $mark + [null, null, ''];
            $value = $data[$key] ?? null;
            if ($kind === '#' && $data !== null && blank($value) && in_array($end = '{{/'.$key.'}}', $left, true)) {
                do {
                    $one .= $next = array_shift($left);
                } while ($next !== $end);
                $turns = substr_count($one, '**') % 2 === 1;
                $shown = $piece('oculto', $one);
            } else {
                $shown = match (true) {
                    ! str_starts_with($one, '{{') => str_replace("\n", '<br>', e($one)),
                    $kind === null => $piece('firma', $one, '✍ '.trim(strtok($one, '{;') ?: '')),
                    $kind !== '' => $data !== null ? $piece('oculto', $one) : $piece('si', $one, $kind === '#' ? __('plantillas.solo_si', ['dato' => TemplateEditor::when($name($key))]) : __('plantillas.fin_si')),
                    $data === null => $piece('dato', $one, $name($key)),
                    filled($value) => $piece('dato', $one, (string) $value),
                    (bool) ($fields[$key]['required'] ?? false) => $piece('falta', $one, $name($key)),
                    default => $piece('oculto', $one),
                };
            }
            $html .= $bold ? '<strong>'.$shown.'</strong>' : $shown;
            $bold = $bold !== $turns;
        }

        return $html;
    }
}
