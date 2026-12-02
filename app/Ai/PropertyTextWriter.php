<?php

declare(strict_types=1);

namespace App\Ai;

use App\Ai\Contracts\TextCompleter;
use App\Http\Controllers\CatalogoController;
use App\Models\PropertyText;
use App\Modules\ClartoModules;
use App\Support\PropertyDetails;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Liberu\RealEstate\Properties\Models\Property;

/**
 * Drafts a property's public texts with AI: Castilian from the confirmed data of the property, English
 * and Turkish translated from Castilian. Results are saved as editable drafts (status borrador, source ia)
 * one language at a time, so a quota error never loses what was already generated. Nothing is published
 * until a person approves the draft.
 *
 * What a person wrote is never replaced: approved texts are separate rows the AI never writes, a draft a
 * person corrected (source manual) or imported is skipped, and «Translate approved Spanish» leaves out a
 * language whose approved translation is already reviewed (unless the Castilian changed since).
 *
 * The automatic translation (autoTranslate, run by TranslatePropertyTexts when the approved Castilian of a public
 * property changes) is the exception: it publishes en, tr and va directly (source ia-auto), never over a current
 * text by a person.
 */
final class PropertyTextWriter
{
    /** Version of the writing rules: clarto:reescribir-anuncios rewrites once the texts written under an older one. */
    public const RULES = '2026-12-02-sin-999-ni-marca';

    private const LANGUAGE_NAMES =['en' => 'inglés (británico)', 'tr' => 'turco (Turquía)', 'va' => 'valenciano (normativa de la Acadèmia Valenciana de la Llengua)'];

    public function __construct(private readonly TextCompleter $client) {}

    /** With the configured provider (or whatever is bound as TextCompleter: the extension point for a self-hosted model). */
    public static function make(): self
    {
        return new self(app(TextCompleter::class));
    }

    /** @return array<string, string> confirmed, public data of the property (no address, owner or internal notes) */
    public static function facts(Property $p): array
    {
        $type = CatalogoController::TIPOS[(string) $p->property_type] ?? 'otro';
        $operation = CatalogoController::OPERACIONES[$p->deal_type?->value ?? 'sale'] ?? 'venta';
        $price = $p->price !== null ? number_format((float) $p->price, 0, ',', '.').' '.strtoupper((string) ($p->currency ?: 'EUR')) : null;
        $features = collect(is_array($p->features) ? $p->features : [])
            ->map(fn ($v, $k) => is_string($k) ? ($v ? $k : null) : (is_string($v) ? $v : null))->filter()->implode(', ');

        return array_filter([
            'Referencia' => $p->reference(),
            'Tipo de inmueble' => CatalogoController::TIPO_NOMBRES[$type] ?? null,
            'Operación' => CatalogoController::OPERACION_NOMBRES[$operation] ?? null,
            'Precio' => $price ? $price.($operation === 'alquiler' ? ' al mes' : ($operation === 'alquiler-temporal' ? ' por noche' : '')) : null,
            'Superficie construida' => $p->area_sqft ? rtrim(rtrim(number_format((float) $p->area_sqft, 2, ',', '.'), '0'), ',').' m²' : null,
            'Dormitorios' => $p->bedrooms ? (string) $p->bedrooms : null,
            'Baños' => $p->bathrooms ? (string) $p->bathrooms : null,
            'Salones' => $p->reception_rooms ? (string) $p->reception_rooms : null,
            'Año de construcción' => $p->year_built ? (string) $p->year_built : null,
            'Certificado energético' => $p->energy_rating ? strtoupper((string) $p->energy_rating) : null,
            'Zona' => $p->district?->name,
            'Municipio' => $p->city?->name,
            'Provincia' => $p->region?->name,
            'Características' => $features ?: null,
            'Plaza de garaje' => $p->has_parking ? 'sí' : null,
        ], fn ($v): bool => filled($v)) + PropertyDetails::facts($p);   // «Detalles»: planta, cocina, calefacción… only when filled
    }

    /**
     * SEO rules for every text the writer produces, whatever the language (owner's rule: «todo enfocado siempre al SEO»).
     * Keyword = what a buyer or tenant types: type + operation + place (zone or municipality).
     */
    private const SEO_RULES = 'Escribe para posicionar en buscadores (SEO) sin perder naturalidad: '
        .'la palabra clave principal es lo que teclearía un comprador o inquilino (tipo de inmueble + operación + zona o municipio, por ejemplo «piso en venta en Puerto de Sagunto»). '
        .'Ponla al principio de title y de seo_title, una vez en el primer párrafo de description y en seo_description. Llama al inmueble siempre por su tipo exacto (un piso no es un apartamento, un bajo no es un local); como variante solo valen palabras genéricas como «vivienda» o «inmueble». '
        .'seo_title de 50 a 60 caracteres; seo_description de 140 a 155 caracteres, con una llamada a la acción (por ejemplo «pide información» o «solicita una visita»); title de máximo 80; summary de máximo 300; description de uno a cuatro párrafos breves, máximo 1500, con lo más importante primero. '
        .'La longitud la marcan los datos: con pocos datos, texto corto. Nunca rellenes. ';

    /**
     * The writer's hard limit (owner: «no inventar cosas: otra redacción, pero no se puede inventar el contenido»).
     * Same rule for drafting and translating.
     */
    private const NO_INVENTION = 'LÍMITE ESTRICTO: tu trabajo es redactar de otra forma, nunca añadir contenido. Cada afirmación del texto tiene que estar en los datos confirmados'
        .' (o en el texto original del anunciante, si lo recibes). Si algo no consta, no lo menciones: ni cifras, distancias, orientación, materiales, vistas, luz, tamaño de las estancias («amplio»), reformas,'
        .' estado, tranquilidad, vecindario, comercios, colegios ni transporte. Si los datos confirmados y el texto original se contradicen, manda el dato confirmado y omite lo contrario.'
        .' No uses superlativos ni valoraciones que no estén en la fuente («ideal», «oportunidad única», «excelente»). ';

    /**
     * Castilian from the confirmed data. With $original (the collaborator's text of an imported listing) the writer
     * rewrites it in its own words: the website must not copy another site's text (duplicate content hurts SEO).
     *
     * @return array{fields: array<string, ?string>, model: string, notes: list<string>}
     */
    public function writeSpanish(Property $property, ?string $original = null): array
    {
        $facts = self::facts($property);
        $system = 'Eres redactor inmobiliario especializado en SEO de CLARTO, una firma de Valencia. Escribe en castellano de España, con tono profesional, claro y cercano, sin exageraciones ni superlativos vacíos. '
            .self::SEO_RULES
            .self::NO_INVENTION
            .'Respeta exactamente las cifras, la superficie, el precio y los nombres de lugar. No incluyas dirección exacta, teléfonos, correos ni el nombre de otra inmobiliaria. '
            .($original !== null ? 'Recibes también el texto original del anunciante: úsalo solo como fuente de información y reescríbelo por completo con tus palabras, sin copiar frases. '
                .'Deja fuera lo que el anunciante dice de sí mismo (sus servicios, «llámanos», «te acompañamos», apoyo legal) y sus elogios genéricos. ' : '')
            .'Responde solo con un objeto JSON con estas claves: title, summary, description, seo_title, seo_description.';
        $user = "Datos confirmados del inmueble:\n".collect($facts)->map(fn ($v, $k) => "- {$k}: {$v}")->implode("\n")
            .($original !== null ? "\n\nTexto original del anunciante (no lo copies):\n".\Illuminate\Support\Str::limit($original, 3000) : '');

        [$answer, $fields] = $this->ask('writing', $system, $user);
        $notes = self::check($facts, $fields);
        // The text about the area is written by a person (the AI only translates it): kept as it is.
        $fields['zone_text'] = PropertyText::resolve($property, 'es')['values']['zone_text'];

        return ['fields' => $fields, 'model' => $answer['model'], 'notes' => $notes];
    }

    /**
     * @param  array<string, ?string>  $spanish
     * @return array{fields: array<string, ?string>, model: string, notes: list<string>}
     */
    public function translate(Property $property, string $locale, array $spanish): array
    {
        $language = self::LANGUAGE_NAMES[$locale] ?? throw new AiUnavailable("Unsupported language {$locale}");
        $system = "Eres redactor inmobiliario especializado en SEO internacional. Adapta del castellano al {$language} el anuncio inmobiliario que recibes en JSON: no es una traducción literal, "
            .'sino el anuncio que escribiría un nativo para posicionar en los buscadores de ese idioma, con las palabras clave que de verdad usan allí los compradores e inquilinos. '
            .self::SEO_RULES
            .'Mantén exactamente cifras, superficies, precios, moneda y número de dormitorios y baños. No traduzcas los nombres de lugar (por ejemplo Puerto de Sagunto, Ruzafa, Valencia, Sagunto). '
            .'LÍMITE ESTRICTO: adapta solo lo que dice el texto en castellano; no añadas ni quites información sobre el inmueble, ni adjetivos o valoraciones que no estén en él. Usa un registro profesional y natural para un comprador o inquilino nativo'
            .($locale === 'tr' ? ', con ortografía turca correcta (ı, İ, ş, ğ, ç, ö, ü) y tratamiento formal' : '')
            .($locale === 'va' ? ', con las formas valencianas (per exemple «este», «eixir», «vosté», «habitacions») y no las del catalán central' : '')
            .'. zone_text (texto sobre la zona) se traduce fielmente, sin añadir nada. Responde solo con un objeto JSON con las mismas claves (title, summary, description, seo_title, seo_description, zone_text); deja null las que lleguen vacías.';

        [$answer, $fields] = $this->ask('translation', $system, json_encode(array_intersect_key($spanish, array_flip(PropertyText::FIELDS)), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

        return ['fields' => $fields, 'model' => $answer['model'], 'notes' => self::check(self::facts($property), $fields, $spanish)];
    }

    // ---------------------------------------------------------------- persistence --

    /**
     * "Generate ES · EN · TR": Castilian draft from the data, then English and Turkish from that draft. A Castilian
     * draft corrected by a person is kept and translated as it is.
     *
     * @return array{saved: list<string>, skipped: array<string, string>, error: ?string}
     */
    public function generateAll(Property $property): array
    {
        return $this->run(function (array &$saved, array &$skipped) use ($property): void {
            if (($kept = PropertyText::protectedDraft($property, 'es')) !== null) {
                $skipped['es'] = $kept;
                $es = $property->clartoDraftEs()->firstOrFail()->only(PropertyText::FIELDS);
            } else {
                $es = $this->saveDraft($property, 'es', $this->writeSpanish($property));
                $saved[] = 'es';
            }
            foreach (PropertyText::TRANSLATIONS as $locale) {
                if (($kept = PropertyText::protectedDraft($property, $locale)) !== null) {
                    $skipped[$locale] = $kept;

                    continue;
                }
                $this->saveDraft($property, $locale, $this->translate($property, $locale, $es));
                $saved[] = $locale;
            }
        });
    }

    /**
     * Translate the approved Castilian into en and tr (or only one language), as drafts. A language whose approved
     * translation is already reviewed is left out (a new proposal for it is asked for in its own tab), and so is one
     * whose draft a person corrected.
     *
     * @param  list<string>  $locales
     * @return array{saved: list<string>, skipped: array<string, string>, error: ?string}
     */
    public function translateApproved(Property $property, array $locales = PropertyText::TRANSLATIONS): array
    {
        $spanish = PropertyText::resolve($property, 'es')['values'];
        if (blank($spanish['title']) || blank($spanish['description'])) {
            return ['saved' => [], 'skipped' => [], 'error' => __('Approve a Spanish title and long description first.')];
        }

        return $this->run(function (array &$saved, array &$skipped) use ($property, $locales, $spanish): void {
            foreach ($locales as $locale) {
                if (PropertyText::reviewedTranslation($property, $locale)) {
                    $skipped[$locale] = __('already reviewed: the approved translation is kept (ask for a new proposal in its tab if needed)');

                    continue;
                }
                if (($kept = PropertyText::protectedDraft($property, $locale)) !== null) {
                    $skipped[$locale] = $kept;

                    continue;
                }
                $this->saveDraft($property, $locale, $this->translate($property, $locale, $spanish));
                $saved[] = $locale;
            }
        });
    }

    /**
     * Automatic translation: the approved Castilian into every other language, published at once (source ia-auto).
     * A language with a current text by a person is skipped. Quota errors are thrown (the job retries later);
     * what was already translated stays published.
     *
     * @return list<string> languages published
     *
     * @throws AiUnavailable
     */
    public function autoTranslate(Property $property): array
    {
        if (ClartoModules::refusal(ClartoModules::IDIOMAS) !== null || $this->pendingConfiguration() !== null) {
            return [];
        }
        // A listing is published complete or not at all (owner's rule): every answer is collected first and kept in
        // the cache, so a quota that runs out halfway loses nothing and the retry only asks for what is missing.
        $original = self::importedOriginal($property);
        $source = PropertyText::resolve($property, 'es')['values'];
        $key = 'clarto:traduccion:'.$property->getKey();
        $fingerprint = sha1((string) json_encode([$source, $original]));
        $pending = Cache::get($key);
        $pending = is_array($pending) && ($pending['_huella'] ?? null) === $fingerprint ? $pending : ['_huella' => $fingerprint];
        $locales = array_values(array_filter(PropertyText::TRANSLATIONS, fn (string $l): bool => PropertyText::autoUpdatable($property, $l)));

        try {
            // An imported listing still showing the collaborator's own text: rewritten for SEO first (no duplicate content).
            if ($original !== null) {
                $pending['es'] ??= $this->writeSpanish($property, $original);
                Cache::put($key, $pending, now()->addDays(7));
            }
            $spanish = isset($pending['es']) ? array_merge($source, array_filter($pending['es']['fields'], 'filled')) : $source;
            if (blank($spanish['title']) || blank($spanish['description'])) {
                Cache::forget($key);

                return [];
            }
            foreach ($locales as $locale) {
                $pending[$locale] ??= $this->translate($property, $locale, $spanish);
                Cache::put($key, $pending, now()->addDays(7));
            }
        } catch (AiUnavailable $e) {   // quota, empty answer…: keep what was already answered for the retry
            Cache::put($key, $pending, now()->addDays(7));

            throw $e;
        }

        $published = [];
        DB::transaction(function () use ($property, $pending, $locales, &$published): void {
            foreach (['es', ...$locales] as $locale) {
                if (isset($pending[$locale])) {
                    $this->publish($property, $locale, $pending[$locale]);
                    $published[] = $locale;
                }
            }
        });
        Cache::forget($key);

        return $published;
    }

    /** The collaborator's description while the property still shows it word for word (nobody rewrote it), or null. */
    public static function importedOriginal(Property $property): ?string
    {
        $data = \App\Collaborators\Import\ImportedProperty::query()->where('property_id', $property->getKey())->value('data');
        $original = is_array($data) ? ($data['description'] ?? null) : null;

        return is_string($original) && filled($original) && trim($original) === trim((string) $property->description) ? $original : null;
    }

    /** True while the writer publishes Castilian itself: the property's «saved» hook must not queue another translation. */
    public static bool $publishing = false;

    /**
     * Publish an AI result at once (source ia-auto). Castilian goes to the property's title and description (and the
     * rest to its es row); other languages to their approved row. A current text by a person is never passed here.
     *
     * @param  array{fields: array<string, ?string>, model: string, notes: list<string>}  $result
     */
    private function publish(Property $property, string $locale, array $result): void
    {
        $fields = $result['fields'];
        if ($locale === 'es') {
            self::$publishing = true;
            try {
                $property->forceFill(array_filter(['title' => $fields['title'] ?? null, 'description' => $fields['description'] ?? null], 'filled'))->save();
            } finally {
                self::$publishing = false;
            }
        }
        $row = PropertyText::query()->firstOrNew(['property_id' => $property->getKey(), 'locale' => $locale, 'status' => PropertyText::APPROVED]);
        $row->fill($fields + ['source' => PropertyText::SOURCE_AUTO, 'model' => $result['model'], 'review_required_at' => null,
            'notes' => $result['notes'] === [] ? null : implode("\n", $result['notes'])]);
        $row->machineWrite = true;
        $row->save();
        // A draft of the same language is superseded by what was just published.
        PropertyText::query()->where('property_id', $property->getKey())->where('locale', $locale)->where('status', PropertyText::DRAFT)
            ->whereIn('source', [PropertyText::SOURCE_AI, 'importado'])->delete();
    }

    /** «Publish AI texts without review» (Providers → AI), on unless an administrator switched it off. */
    public static function autoPublishes(): bool
    {
        return (bool) (\App\Models\AiSetting::query()->value('auto_publish_texts') ?? true);
    }

    /** @return array{saved: list<string>, skipped: array<string, string>, error: ?string} */
    public function regenerate(Property $property, string $locale): array
    {
        $source = null;
        if ($locale !== 'es') {
            $approved = PropertyText::resolve($property, 'es');
            $draft = $property->clartoDraftEs()->first();
            $source = filled($approved['values']['title']) && filled($approved['values']['description'])
                ? $approved['values']
                : ($draft ? $draft->only(PropertyText::FIELDS) : null);

            if ($source === null) {
                return ['saved' => [], 'skipped' => [], 'error' => __('There is no Spanish text to translate yet.')];
            }
        }

        return $this->run(function (array &$saved, array &$skipped) use ($property, $locale, $source): void {
            if (($kept = PropertyText::protectedDraft($property, $locale)) !== null) {
                $skipped[$locale] = $kept;

                return;
            }
            $this->saveDraft($property, $locale, $locale === 'es' ? $this->writeSpanish($property) : $this->translate($property, $locale, $source));
            $saved[] = $locale;
        });
    }

    /**
     * Approve a draft: it becomes the text the website shows. Castilian title/description go to the property. The
     * approved text counts as a person's (source manual); the model that proposed it is kept for reference.
     */
    public static function approve(Property $property, string $locale): void
    {
        $draft = PropertyText::query()->where('property_id', $property->getKey())->where('locale', $locale)->where('status', PropertyText::DRAFT)->firstOrFail();

        if ($locale === 'es') {
            $property->forceFill(['title' => $draft->title, 'description' => $draft->description])->save();
        }

        $approved = PropertyText::query()->firstOrNew(['property_id' => $property->getKey(), 'locale' => $locale, 'status' => PropertyText::APPROVED]);
        $fields = $locale === 'es' ? ['summary', 'seo_title', 'seo_description', 'zone_text'] : PropertyText::FIELDS;
        $approved->fill($draft->only($fields) + ['source' => PropertyText::SOURCE_MANUAL, 'model' => $draft->model, 'review_required_at' => null, 'notes' => null])->save();
        $draft->delete();
    }

    /** Why the AI cannot be asked yet («Pendiente de configurar»: no key), or null. */
    public function pendingConfiguration(): ?string
    {
        $missing = $this->client->missingConfiguration();

        return $missing === null ? null : __('Pending configuration').': '.$missing.' '.__('An administrator adds it in Platform settings → Artificial intelligence.');
    }

    /** @param  array{fields: array<string, ?string>, model: string, notes: list<string>}  $result */
    private function saveDraft(Property $property, string $locale, array $result): array
    {
        if (self::autoPublishes()) {
            $this->publish($property, $locale, $result);

            return $result['fields'];
        }
        $draft = PropertyText::query()->firstOrNew(['property_id' => $property->getKey(), 'locale' => $locale, 'status' => PropertyText::DRAFT]);
        $draft->fill($result['fields'] + ['source' => PropertyText::SOURCE_AI, 'model' => $result['model'], 'notes' => $result['notes'] === [] ? null : implode("\n", $result['notes'])]);
        $draft->machineWrite = true;
        $draft->save();

        return $result['fields'];
    }

    /**
     * @param  callable(list<string>&, array<string, string>&): void  $work
     * @return array{saved: list<string>, skipped: array<string, string>, error: ?string}
     */
    private function run(callable $work): array
    {
        // AI drafting and translation belong to the «Idiomas y traducción» module: nothing is asked of the AI while it is off.
        if (($refusal = ClartoModules::refusal(ClartoModules::IDIOMAS)) !== null) {
            return ['saved' => [], 'skipped' => [], 'error' => $refusal];
        }
        if (($pending = $this->pendingConfiguration()) !== null) {
            return ['saved' => [], 'skipped' => [], 'error' => $pending];
        }

        $saved = [];
        $skipped = [];
        try {
            $work($saved, $skipped);

            return ['saved' => $saved, 'skipped' => $skipped, 'error' => null];
        } catch (AiUnavailable $e) {
            return ['saved' => $saved, 'skipped' => $skipped, 'error' => $e->getMessage()];
        }
    }

    // ------------------------------------------------------------------- helpers --

    /**
     * One answer read as the listing JSON. A model that now and then answers in another shape (OpenCode's DeepSeek
     * did, 02/12/2026) is asked once more before giving up.
     *
     * @param  'writing'|'translation'  $task
     * @return array{0: array{content: string, model: string}, 1: array<string, ?string>}
     */
    private function ask(string $task, string $system, string $user): array
    {
        $answer = $this->client->complete($task, $system, $user);
        try {
            return [$answer, self::parse($answer['content'])];
        } catch (AiUnavailable) {
            $answer = $this->client->complete($task, $system, $user);

            return [$answer, self::parse($answer['content'])];
        }
    }

    /** @return array<string, ?string> */
    public static function parse(string $content): array
    {
        $content = (string) preg_replace('/<think>.*?<\/think>/s', '', $content);
        $json = preg_replace('/^```(?:json)?\s*|\s*```$/m', '', trim($content));
        $start = strpos((string) $json, '{');
        $end = strrpos((string) $json, '}');
        $data = $start !== false && $end !== false ? json_decode(substr((string) $json, $start, $end - $start + 1), true) : null;
        if (! is_array($data)) {
            throw new AiUnavailable(__('The model did not return the expected format. Try again or choose another model.'));
        }

        $limits = ['title' => 255, 'summary' => 500, 'description' => 5000, 'seo_title' => 70, 'seo_description' => 170, 'zone_text' => 2000];
        $out = [];
        foreach ($limits as $field => $max) {
            $value = $data[$field] ?? null;
            $out[$field] = is_string($value) && trim($value) !== '' ? mb_substr(trim($value), 0, $max) : null;
        }
        // The listing title shows on the web's cards: no «| CLARTO» tail (the model copied it from page titles).
        if ($out['title'] !== null) {
            $out['title'] = (string) preg_replace('/\s*[|·–—-]\s*CLARTO\s*$/iu', '', $out['title']);
        }

        return $out;
    }

    /**
     * Data accuracy checks: figures not present in the confirmed data and place names left out.
     *
     * @param  array<string, string>  $facts
     * @param  array<string, ?string>  $fields
     * @param  array<string, ?string>|null  $source  Castilian original, for translations
     * @return list<string>
     */
    public static function check(array $facts, array $fields, ?array $source = null): array
    {
        $text = implode("\n", array_filter($fields));
        $allowed = self::numbers(implode(' ', $facts).' '.($source ? implode(' ', array_filter($source)) : ''));
        $unknown = array_values(array_diff(self::numbers($text), $allowed));

        $notes = [];
        if ($unknown !== []) {
            $notes[] = __('Figures not in the property data: :n', ['n' => implode(', ', $unknown)]);
        }
        foreach (array_filter([$facts['Zona'] ?? null, $facts['Municipio'] ?? null]) as $place) {
            if (! str_contains(mb_strtolower($text), mb_strtolower($place))) {
                $notes[] = __('Does not mention :place', ['place' => $place]);
            }
        }
        if (blank($fields['title'] ?? null) || blank($fields['description'] ?? null)) {
            $notes[] = __('Title or long description missing.');
        }

        return $notes;
    }

    /** @return list<string> numbers normalised: 189.000 / 189,000 / 189 000 → 189000, 96,5 → 96.5 */
    public static function numbers(string $text): array
    {
        preg_match_all('/\d{1,3}(?:[.,\x{00A0}\s]\d{3})+(?!\d)|\d+(?:[.,]\d{1,2})?(?!\d)/u', $text, $m);

        return array_values(array_unique(array_map(function (string $n): string {
            if (preg_match('/^\d{1,3}(?:[.,\x{00A0}\s]\d{3})+$/u', $n)) {
                return (string) preg_replace('/\D/u', '', $n);
            }
            $n = str_replace(',', '.', $n);

            return str_contains($n, '.') ? rtrim(rtrim($n, '0'), '.') : $n;
        }, $m[0])));
    }
}
