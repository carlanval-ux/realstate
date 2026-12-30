<?php

declare(strict_types=1);

namespace App\Owners;

use App\Communications\Communications;
use App\Filament\Communications\CommunicationsUi;
use App\Signing\DocxPdf;
use App\Signing\FormTemplate;
use App\Signing\SignatureRequest;
use App\Signing\Signing;
use Illuminate\Support\Facades\Storage;
use Liberu\RealEstate\Instructions\Models\Instruction;
use Liberu\RealEstate\Parties\Models\Party;
use Liberu\RealEstate\Properties\Models\Property;
use Throwable;

/**
 * Documents sent to an owner from their file (RGPD consent, key handover…): the active form filled in from the file
 * plus what the team typed, sent for signature like the owner contract (signing code by SMS, CLARTO signs by itself),
 * the signing link also by WhatsApp or e-mail, and the courtesy translation when the owner reads English or Turkish.
 */
final class OwnerDocuments
{
    /** The active form whose key starts with $key (latest version; same version: the newest). */
    public static function template(string $key): ?FormTemplate
    {
        return FormTemplate::query()->where('status', 'activo')->where('key', 'like', $key.'%')->orderByDesc('version')->orderByDesc('id')->first();
    }

    /**
     * The form's values from the file (the property's latest mandate, or the owner's latest one), $typed on top, and
     * the required fields still empty.
     *
     * @param  array<string, ?string>  $typed
     * @return array{values: array<string, ?string>, missing: list<string>, context: array<string, mixed>}
     */
    public static function fill(FormTemplate $template, Party $party, ?Property $property = null, array $typed = []): array
    {
        $instruction = Instruction::query()->where('party_id', $party->getKey())
            ->when($property, fn ($q) => $q->where('property_id', $property->getKey()), fn ($q) => $q->whereNotNull('property_id'))->latest('id')->first();
        $ctx = Signing::context($party, $property, $instruction);
        $values = array_merge(Signing::prefill($template, $ctx)['values'], array_map(fn ($v): ?string => blank($v) ? null : trim((string) $v), $typed));

        return ['values' => $values, 'missing' => Signing::missing($template, $values), 'context' => $ctx];
    }

    /**
     * Sends it for signature; the signing link also goes by $channel when the provider gives one.
     *
     * @param  array<string, ?string>  $typed
     * @param  ?array<string, mixed>  $own  what was changed in its text for this owner (App\Signing\TemplateEditor::own)
     * @return array{0: SignatureRequest, 1: bool, 2: ?string} the request, whether the link message went out, and the courtesy translation line (null: owner reads Spanish)
     */
    public static function send(FormTemplate $template, Party $party, ?Property $property, array $typed, string $channel, ?int $actorId, string $title, ?array $own = null): array
    {
        $filled = self::fill($template, $party, $property, $typed);
        $models = $filled['context']['_models'];
        $ownerRoles = self::ownerRoles($template);
        $signers = array_map(fn (array $s): array => in_array($s['role'], $ownerRoles, true) && filled($s['phone']) ? ['require_phone_2fa' => true] + $s : $s,
            Signing::defaultSigners($template, $filled['context'], null));
        $request = Signing::make()->send([
            'template_id' => $template->getKey(), 'title' => $title, 'party_id' => $party->getKey(),
            'property_id' => $models['property']?->getKey(), 'instruction_id' => $models['instruction']?->getKey(),
            'values' => $filled['values'], 'signers' => $signers, 'texto' => $own,
        ], $actorId);

        $link = $request->signers()->whereIn('role', $ownerRoles)->first()?->sign_url;
        $sent = filled($link) && CommunicationsUi::deliver($party, ['to' => CommunicationsUi::defaultTo($party, $channel),
            'subject' => __('propietarios.documentos.asunto', ['document' => $template->name]),
            'body' => __('propietarios.documentos.mensaje', ['name' => strtok((string) $party->name, ' '), 'document' => $template->name, 'link' => $link]),
            'key' => 'documento-propietario:'.$request->getKey()], $channel);
        $translation = self::courtesyTranslation(self::locale($party), $actorId, $template, $request, $party, $models['property'], $models['instruction'], $typed);

        return [$request, $sent, $translation];
    }

    /**
     * The language the owner reads, for rentals and sales alike: «Idioma de preferencia» of the file (the owner form
     * sets it when filled in English or Turkish), else the language of their latest form. Only es/en/tr have documents;
     * any other preference reads Spanish.
     */
    public static function locale(Party $party): string
    {
        $locale = OwnerProfile::query()->where('party_id', $party->getKey())->value('preferred_language')
            ?? OwnerIntake::query()->where('party_id', $party->getKey())->whereNotNull('locale')->latest('id')->value('locale');

        return in_array($locale, OwnerIntake::LOCALES, true) ? $locale : 'es';
    }

    /**
     * After a send from «Preparar documento»: the courtesy translation for the owner in their language, like every
     * other document of the owner. Values that differ from the file's Spanish ones (typed by the team) are kept; the
     * rest is read again in that language. Null: no owner, no owner signer, or the owner reads Spanish.
     */
    public static function courtesyAfterSend(SignatureRequest $request, ?int $userId): ?string
    {
        $template = $request->template()->first();
        $party = $request->party_id !== null ? Party::query()->find($request->party_id) : null;
        if ($template === null || $party === null || self::ownerRoles($template, ['owner']) === []) {
            return null;
        }
        $property = $request->property_id !== null ? Property::query()->find($request->property_id) : null;
        $instruction = $request->instruction_id !== null ? Instruction::query()->find($request->instruction_id) : null;
        $spanish = Signing::prefill($template, Signing::context($party, $property, $instruction))['values'];
        $typed = array_filter((array) $request->values, fn ($value, $key): bool => filled($value) && $value !== ($spanish[$key] ?? null), ARRAY_FILTER_USE_BOTH);

        return self::courtesyTranslation(self::locale($party), $userId, $template, $request, $party, $property, $instruction, $typed);
    }

    /**
     * For an owner who reads English or Turkish, the courtesy translation of what was sent for signature, by e-mail:
     * the form's Word document for that language with the same data (list values in that language). Only the Spanish
     * document is signed. Returns the line for the team (null: Spanish).
     *
     * @param  array<string, ?string>  $typed  what the team typed (same in every language)
     */
    public static function courtesyTranslation(string $locale, ?int $userId, FormTemplate $template, SignatureRequest $request, Party $party, ?Property $property, ?Instruction $instruction, array $typed = []): ?string
    {
        if (! in_array($locale, ['en', 'tr'], true)) {
            return null;
        }
        $language = __('propietarios.formulario.evidencia.idiomas.'.$locale);
        if (filled($request->template_snapshot['texto'] ?? null)) {   // the translation is of the form, and this one no longer says that
            return __('plantillas.sin_traduccion', ['language' => $language]);
        }
        $path = ((array) $template->translations)[$locale] ?? null;
        $disk = Storage::disk(config('firma.disk'));
        if (blank($path) || ! $disk->exists($path)) {
            return __('propietarios.formulario.traduccion_falta', ['language' => $language]);
        }
        $signer = $request->signers()->whereIn('role', self::ownerRoles($template, ['owner']))->first();
        if (blank($signer?->email)) {
            return __('propietarios.formulario.traduccion_sin_correo', ['language' => $language]);
        }
        try {
            $values = array_merge(Signing::prefill($template, Signing::context($party, $property, $instruction, locale: $locale))['values'], array_filter($typed, 'filled'));
            $pdf = DocxPdf::make((string) $disk->get($path), $values, collect((array) $template->fields)->pluck('label', 'key')->all(), []);
            $sent = Communications::send($party->team_id, $party, 'email', (string) $signer->email,
                trans('propietarios.formulario.traduccion_cuerpo', ['name' => $signer->name], $locale), [
                    'subject' => trans('propietarios.formulario.traduccion_asunto', [], $locale), 'key' => 'traduccion-cortesia:'.$request->getKey(),
                    'related' => $request, 'user_id' => $userId,
                    'attachments' => [[trans('propietarios.formulario.traduccion_archivo', [], $locale), $pdf, 'application/pdf']],
                ]);
        } catch (Throwable $e) {
            report($e);

            return __('propietarios.formulario.traduccion_error', ['language' => $language, 'error' => $e->getMessage()]);
        }

        return $sent->status === 'enviado'
            ? __('propietarios.formulario.traduccion_enviada', ['language' => $language, 'email' => $signer->email])
            : __('propietarios.formulario.traduccion_error', ['language' => $language, 'error' => $sent->error]);
    }

    /**
     * The roles the owner's side signs with; with the second ones, also the co-owners' («propietario_2»…).
     *
     * @param  list<string>  $from
     * @return list<string>
     */
    public static function ownerRoles(?FormTemplate $template, array $from = ['owner', 'owner_2']): array
    {
        return collect((array) $template?->roles)
            ->filter(fn (array $role): bool => in_array($role['from'] ?? null, $from, true) || (in_array('owner_2', $from, true) && preg_match('/^propietario_\d+$/', (string) $role['key']) === 1))
            ->pluck('key')->values()->all();
    }
}
