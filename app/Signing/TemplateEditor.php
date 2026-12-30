<?php

declare(strict_types=1);

namespace App\Signing;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The text of a form made from a Word document, changed from the panel. What is in use or was sent is never touched: the
 * change goes to a new version, a draft until somebody turns it on. Signatures and fields are what they were.
 *
 * And the text of one contract changed for one client: the form stays as it is, and what changes is kept with that contract
 * (own) and written on it each time it is made (tailored).
 */
final class TemplateEditor
{
    private const LONGEST = 6000;

    /** Where the Word document of that language is; the Spanish one is the one that is signed. */
    public static function path(FormTemplate $template, string $locale): ?string
    {
        $path = $locale === 'es' ? $template->pdf_path : ($template->translations[$locale] ?? null);

        return $template->source === 'docx' && filled($path) && Storage::disk(config('firma.disk'))->exists($path) ? $path : null;
    }

    /** @return array{sha: string, paragraphs: array<int, array{text: string, heading: bool}>, header: array<int, string>} */
    public static function read(FormTemplate $template, string $locale): array
    {
        $docx = self::bytes($template, $locale);

        return ['sha' => hash('sha256', $docx), ...DocxText::read($docx)];
    }

    /**
     * @param  string  $sha  the document it was read from: with another one in its place, each paragraph would land on a different one
     * @param  array<int, ?string>  $paragraphs
     * @param  array<int, ?string>  $header
     * @return FormTemplate the version with the change: the same one if it was a draft, else a new one
     *
     * @throws SigningFailed
     */
    public static function save(FormTemplate $template, string $locale, string $sha, array $paragraphs, array $header = []): FormTemplate
    {
        [$paragraphs, $header, $changed] = self::changes($template, $locale, $sha, $paragraphs, $header);
        if ($paragraphs === [] && $header === []) {
            throw new SigningFailed(__('plantillas.sin_cambios'));
        }

        return DB::transaction(function () use ($template, $locale, $changed): FormTemplate {
            $version = $template->status === 'borrador' && ! $template->isLocked() ? $template : $template->newVersion();
            $path = 'firma/plantillas/'.($locale === 'es' ? '' : 'traducciones/').$version->key.'-v'.$version->version.($locale === 'es' ? '' : '-'.$locale).'-'.Str::lower(Str::random(8)).'.docx';
            if (! Storage::disk(config('firma.disk'))->put($path, $changed)) {
                throw new SigningFailed(__('plantillas.no_guardado'));
            }
            $version->forceFill($locale === 'es' ? ['pdf_path' => $path] : ['translations' => [...(array) $version->translations, $locale => $path]])->save();

            return $version;
        });
    }

    /**
     * What the editor sends (App\Filament\Documents\ContractEditor), whatever comes in it.
     *
     * @return array{sha: string, parrafo: array<int, string>, cabecera: array<int, string>}
     */
    public static function typed(mixed $state): array
    {
        $state = is_string($state) ? json_decode($state, true) : null;
        $texts = fn (string $key): array => array_filter(is_array($state[$key] ?? null) ? $state[$key] : [], fn (mixed $text, int|string $i): bool => is_int($i) && is_string($text), ARRAY_FILTER_USE_BOTH);

        return ['sha' => is_string($state['sha'] ?? null) ? $state['sha'] : '', 'parrafo' => $texts('parrafo'), 'cabecera' => $texts('cabecera')];
    }

    /**
     * What somebody has changed in one contract, checked, to be kept with it.
     *
     * @return ?array{plantilla: int, version: int, sha: string, parrafo: array<int, string>, cabecera: array<int, string>, por: ?int, en: string} null when it says what the form says
     *
     * @throws SigningFailed
     */
    public static function own(FormTemplate $template, mixed $state, ?int $userId): ?array
    {
        $typed = self::typed($state);
        if ($typed['parrafo'] === [] && $typed['cabecera'] === []) {
            return null;
        }
        if (! hash_equals(hash('sha256', self::bytes($template, 'es')), $typed['sha'])) {
            throw new SigningFailed(__('plantillas.otra_version'));
        }
        [$paragraphs, $header] = self::changes($template, 'es', $typed['sha'], array_map(self::paired(...), $typed['parrafo']), $typed['cabecera']);

        return $paragraphs === [] && $header === [] ? null : ['plantilla' => (int) $template->getKey(), 'version' => (int) $template->version, 'sha' => $typed['sha'],
            'parrafo' => $paragraphs, 'cabecera' => $header, 'por' => $userId, 'en' => now()->toIso8601String()];
    }

    /**
     * The Word document of the form with what was changed for that contract. If the form is another one by now, somebody has to
     * look at it: the change is never left out without saying so.
     *
     * @param  ?array<string, mixed>  $own
     *
     * @throws SigningFailed
     */
    public static function tailored(FormTemplate $template, ?array $own, string $locale = 'es'): string
    {
        $docx = self::bytes($template, $locale);
        if (blank($own)) {
            return $docx;
        }
        if (! hash_equals(hash('sha256', $docx), (string) ($own['sha'] ?? ''))) {
            throw new SigningFailed(__('plantillas.otra_version'));
        }

        return DocxText::write($docx, (array) $own['parrafo'], (array) $own['cabecera']);
    }

    /**
     * The form to be read or used by hand: with the company's own data, a line where each of the others goes, nowhere to sign
     * electronically and, around what is only written in some contracts, when it is. Of the owners, the first two.
     *
     * @return string the Word document
     *
     * @throws SigningFailed
     */
    public static function blank(FormTemplate $template, string $locale = 'es'): string
    {
        $fields = collect((array) $template->fields)->keyBy('key');
        $docx = DocxPdf::edit(self::bytes($template, $locale), fn (string $xml): string => (string) preg_replace_callback('/\{\{#([a-zA-Z0-9_]+)\}\}(.*?)\{\{\/\1\}\}/s', function (array $m) use ($fields, $locale): string {
            if (preg_match('/^propietario_[3-9]_/', $m[1]) === 1) {
                return $m[0];   // left for fill(), that takes out the whole paragraph
            }
            $words = trim((string) preg_replace('/\{\{[^{}]*\}\}/', '', strip_tags($m[2])));
            if (mb_strlen($words) <= 3) {   // the end of a word («mes(es)») or only its value
                return str_contains($m[2], '{{') ? $m[2] : '('.$m[2].')';
            }

            return ' ['.e(__('plantillas.solo_si', ['dato' => self::when($fields[$m[1]]['label'] ?? $m[1])], $locale)).' → '.$m[2].']';
        }, (string) preg_replace('/\{\{[^{}<]*;[^{}<]*\}\}/', '', $xml)));
        preg_match_all('/\{\{([a-zA-Z0-9_]+)\}\}/', DocxPdf::text($docx), $used);
        $values = array_filter(array_fill_keys($used[1], Signing::BLANK), fn (string $key): bool => preg_match('/^propietario_[3-9]_/', $key) !== 1, ARRAY_FILTER_USE_KEY);
        $ours = array_filter(Signing::prefill($template, Signing::context(null, null, null, locale: $locale))['values'], fn (?string $value, string $key): bool => filled($value) && (str_starts_with($key, 'clarto_') || str_starts_with((string) ($fields[$key]['source'] ?? ''), 'clarto.')), ARRAY_FILTER_USE_BOTH);
        $values = [...$values, ...$ours];

        return DocxPdf::fill($docx, $values, [], []);
    }

    /** The name of a field that decides whether something is written, without the note for whoever set it up: «Prórroga (se pone solo)». */
    public static function when(string $label): string
    {
        return (string) preg_replace('/\s*\([^()]*\)\s*$/u', '', $label);
    }

    /**
     * Only what is different, and the document with it, once checked.
     *
     * @param  array<int, ?string>  $paragraphs
     * @param  array<int, ?string>  $header
     * @return array{0: array<int, string>, 1: array<int, string>, 2: string}
     */
    private static function changes(FormTemplate $template, string $locale, string $sha, array $paragraphs, array $header): array
    {
        $docx = self::bytes($template, $locale);
        if (! hash_equals(hash('sha256', $docx), $sha)) {
            throw new SigningFailed(__('plantillas.ha_cambiado'));
        }
        $now = DocxText::read($docx);
        $plain = fn (?string $text): string => trim(str_replace("\r\n", "\n", (string) $text));
        $paragraphs = array_filter(array_map($plain, array_intersect_key($paragraphs, $now['paragraphs'])), fn (string $text, int $i): bool => $text !== $plain($now['paragraphs'][$i]['text']), ARRAY_FILTER_USE_BOTH);
        $header = array_filter(array_map($plain, array_intersect_key($header, $now['header'])), fn (string $text, int $i): bool => $text !== $plain($now['header'][$i]), ARRAY_FILTER_USE_BOTH);
        if (array_any([...$paragraphs, ...$header], fn (string $text): bool => mb_strlen($text) > self::LONGEST)) {
            throw new SigningFailed(__('plantillas.muy_largo', ['n' => self::LONGEST]));
        }
        $changed = DocxText::write($docx, $paragraphs, $header);
        self::check($template, $docx, $changed);

        return [$paragraphs, $header, $changed];
    }

    /** Without the «only if» marks left alone when the text around them was deleted: whoever deleted it could not see them. */
    private static function paired(string $text): string
    {
        $kept = [];
        $text = (string) preg_replace_callback('/\{\{#([a-zA-Z0-9_]+)\}\}(.*?)\{\{\/\1\}\}/us', function (array $m) use (&$kept): string {
            $inside = (string) preg_replace('/\{\{[#\/][a-zA-Z0-9_]+\}\}/', '', $m[2]);
            $kept[] = trim($inside) === '' ? '' : '{{#'.$m[1].'}}'.$inside.'{{/'.$m[1].'}}';

            return "\0".(count($kept) - 1)."\0";
        }, str_replace("\0", '', $text));

        return (string) preg_replace_callback('/\0(\d+)\0/', fn (array $m): string => $kept[(int) $m[1]], (string) preg_replace('/\{\{[#\/][a-zA-Z0-9_]+\}\}/', '', $text));
    }

    /** The same signatures as before, every «only if» closed in its own paragraph, and no field the form does not know. */
    private static function check(FormTemplate $template, string $before, string $after): void
    {
        $text = fn (string $docx): array => array_map(fn (array $one): string => str_replace('**', '', $one['text']), DocxText::read($docx)['paragraphs']);
        [$old, $new] = [$text($before), $text($after)];
        $tags = function (array $in): array {
            preg_match_all(DocxText::TAG, implode("\n", $in), $found);
            sort($found[0]);

            return $found[0];
        };
        if ($tags($old) !== $tags($new)) {
            throw new SigningFailed(__('plantillas.firmas_cambiadas'));
        }
        $keys = function (array $in): array {
            preg_match_all('/\{\{[#\/]?([a-zA-Z0-9_]+)\}\}/', implode("\n", $in), $found);

            return array_unique($found[1]);
        };
        $known = [...collect((array) $template->fields)->pluck('key')->all(), ...$keys($old)];
        $unknown = array_filter(array_diff($keys($new), $known), fn (string $key): bool => preg_match('/^propietario_(\d+_(nombre|documento|titularidad)|titularidad)$/', $key) !== 1);
        if ($unknown !== []) {
            throw new SigningFailed(__('plantillas.dato_desconocido', ['datos' => implode(', ', array_map(fn (string $key): string => '{{'.$key.'}}', $unknown))]));
        }
        foreach (array_diff($new, $old) as $paragraph) {
            // Whole ones out of the way, whatever is left was not written right.
            $left = preg_replace(['/\{\{#([a-zA-Z0-9_]+)\}\}((?:(?!\{\{#).)*?)\{\{\/\1\}\}/us', '/\{\{[a-zA-Z0-9_]+\}\}/', DocxText::TAG], ['$2', '', ''], $paragraph);
            if (preg_match('/\{\{|\}\}/', (string) $left) === 1) {
                throw new SigningFailed(__('plantillas.llaves', ['texto' => Str::limit($paragraph, 90)]));
            }
        }
    }

    private static function bytes(FormTemplate $template, string $locale): string
    {
        $path = self::path($template, $locale) ?? throw new SigningFailed(__('plantillas.sin_documento'));

        return (string) Storage::disk(config('firma.disk'))->get($path);
    }
}
