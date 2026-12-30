<?php

declare(strict_types=1);

namespace App\Signing;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The text of a form made from a Word document, changed from the panel. What is in use or was sent is never touched: the
 * change goes to a new version, a draft until somebody turns it on. Signatures and fields are what they were.
 */
final class TemplateEditor
{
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
        $docx = self::bytes($template, $locale);
        if (! hash_equals(hash('sha256', $docx), $sha)) {
            throw new SigningFailed(__('plantillas.ha_cambiado'));
        }
        $now = DocxText::read($docx);
        $plain = fn (?string $text): string => trim(str_replace("\r\n", "\n", (string) $text));
        $paragraphs = array_filter(array_map($plain, array_intersect_key($paragraphs, $now['paragraphs'])), fn (string $text, int $i): bool => $text !== $plain($now['paragraphs'][$i]['text']), ARRAY_FILTER_USE_BOTH);
        $header = array_filter(array_map($plain, array_intersect_key($header, $now['header'])), fn (string $text, int $i): bool => $text !== $plain($now['header'][$i]), ARRAY_FILTER_USE_BOTH);
        if ($paragraphs === [] && $header === []) {
            throw new SigningFailed(__('plantillas.sin_cambios'));
        }
        $changed = DocxText::write($docx, $paragraphs, $header);
        self::check($template, $docx, $changed);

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
