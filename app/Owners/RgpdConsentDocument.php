<?php

declare(strict_types=1);

namespace App\Owners;

use App\Documents\RecordDocument;
use App\Filament\Communications\CommunicationsUi;
use App\Signing\FormTemplate;
use App\Signing\SignatureRequest;
use App\Signing\Signing;
use App\Signing\SigningFailed;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Storage;
use Liberu\RealEstate\Instructions\Models\Instruction;
use Liberu\RealEstate\Parties\Models\Party;

/**
 * The owner's RGPD consent document («Consentimientos (RGPD)» in the owner file): the active form
 * «consentimiento-rgpd-propietario» filled in from the file, printed (PDF for paper) or sent for signature like any
 * owner document. When it comes back signed (DocuSeal) or its signed scan is uploaded, the file's consent fields are
 * filled in (privacy, and marketing from the owner's own Sí/No) and a line is added to «Prueba del consentimiento»,
 * never replacing what was there.
 */
final class RgpdConsentDocument
{
    public const TEMPLATE_KEY = 'consentimiento-rgpd-propietario';

    /** The form's DocuSeal radio (Sí / No, none ticked beforehand) for commercial communications. */
    public const MARKETING_FIELD = 'Comunicaciones comerciales';

    /** The active form (latest version; same version: the newest). Never a draft: the lawyer reviews it first. */
    public static function template(): ?FormTemplate
    {
        return FormTemplate::query()->where('status', 'activo')->where('key', 'like', self::TEMPLATE_KEY.'%')
            ->orderByDesc('version')->orderByDesc('id')->first();
    }

    /**
     * The document's values from the file (with the policy version in force) and the fields still missing.
     *
     * @return array{values: array<string, ?string>, missing: list<string>, context: array<string, mixed>}
     */
    public static function fill(FormTemplate $template, Party $party): array
    {
        // The property of the owner's latest mandate, if any (the document then names it).
        $instruction = Instruction::query()->where('party_id', $party->getKey())->whereNotNull('property_id')->latest('id')->first();
        $ctx = Signing::context($party, null, $instruction);
        $values = ['politica_version' => OwnerProfile::CONSENT_VERSION] + Signing::prefill($template, $ctx)['values'];   // no source: always the version in force

        return ['values' => $values, 'missing' => Signing::missing($template, $values), 'context' => $ctx];
    }

    /** The PDF to print and sign on paper (the signature tags are invisible: white, tiny). */
    public static function pdf(Party $party): string
    {
        $template = self::template() ?? throw new SigningFailed(__('propietarios.rgpd.sin_plantilla'));

        return Signing::documentPdf($template, self::fill($template, $party)['values'], self::title($template, $party));
    }

    /**
     * Sends it for signature (the signing code by SMS to the owner's mobile) and, when the provider gives a signing
     * link, sends that link by WhatsApp or e-mail with the panel's channels.
     *
     * @return array{0: SignatureRequest, 1: bool} the request and whether the link message went out
     */
    public static function send(Party $party, string $channel, ?int $actorId): array
    {
        $template = self::template() ?? throw new SigningFailed(__('propietarios.rgpd.sin_plantilla'));
        $filled = self::fill($template, $party);
        $models = $filled['context']['_models'];
        $ownerRoles = self::ownerRoles($template);
        $signers = array_map(fn (array $s): array => in_array($s['role'], $ownerRoles, true) && filled($s['phone']) ? ['require_phone_2fa' => true] + $s : $s,
            Signing::defaultSigners($template, $filled['context'], null));
        $request = Signing::make()->send([
            'template_id' => $template->getKey(), 'title' => self::title($template, $party), 'party_id' => $party->getKey(),
            'property_id' => $models['property']?->getKey(), 'instruction_id' => $models['instruction']?->getKey(),
            'values' => $filled['values'], 'signers' => $signers,
        ], $actorId);

        $link = $request->signers()->whereIn('role', $ownerRoles)->first()?->sign_url;
        $sent = filled($link) && CommunicationsUi::deliver($party, ['to' => CommunicationsUi::defaultTo($party, $channel),
            'subject' => __('propietarios.rgpd.asunto'), 'body' => __('propietarios.rgpd.mensaje', ['name' => strtok((string) $party->name, ' '), 'link' => $link]),
            'key' => 'rgpd-consentimiento:'.$request->getKey()], $channel);

        return [$request, $sent];
    }

    /**
     * A consent document has just been signed by everyone (Signing::reconcile): the consent goes into the owner's
     * file, with the Sí/No the owner ticked for commercial communications.
     *
     * @param  array{submitters?: list<array<string, mixed>>}  $state  the provider's state of the submission
     */
    public static function signed(SignatureRequest $request, array $state): void
    {
        $party = $request->party_id && str_starts_with((string) $request->template_key, self::TEMPLATE_KEY) ? Party::query()->find($request->party_id) : null;
        if ($party === null) {
            return;
        }
        $owner = $request->signers()->whereIn('role', self::ownerRoles($request->template))->first();
        $submitter = collect($state['submitters'] ?? [])->firstWhere('external_id', $owner?->external_id) ?? [];
        $marketing = self::yesNo(((array) ($submitter['values'] ?? []))[self::MARKETING_FIELD] ?? null);
        $at = $request->completed_at ?? now();
        $version = (string) (($request->values['politica_version'] ?? null) ?: OwnerProfile::CONSENT_VERSION);
        $document = $request->documents()->where('kind', 'firmado')->first();

        self::record($party, $at, $version, 'firma', $marketing, __('propietarios.rgpd.evidencia_firma', [
            'at' => self::when($at), 'version' => $version, 'id' => $request->getKey(), 'title' => $request->title,
            'hash' => $document?->sha256 ?? $request->document_sha256, 'marketing' => self::marketingText($marketing),
        ]), ['solicitud' => $request->getKey()]);
    }

    /**
     * The signed paper document, scanned: filed among the owner's documents and the consent recorded with the Sí/No the
     * team reads on the paper.
     */
    public static function paper(Party $party, string $path, ?string $originalName, string $marketing, CarbonInterface $signedAt, ?int $actorId): RecordDocument
    {
        $disk = Storage::disk(RecordDocument::DISK);
        $bytes = (string) $disk->get($path);
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);   // from the bytes: the disk guesses by extension when unsure
        $size = (int) $disk->size($path);
        if (! in_array($mime, ['application/pdf', 'image/jpeg', 'image/png'], true) || $size > RecordDocument::MAX_KB * 1024) {
            $disk->delete($path);

            throw new SigningFailed(__('documentos.refused'));
        }
        $document = RecordDocument::query()->create([
            'team_id' => $party->team_id, 'party_id' => $party->getKey(), 'category' => 'consentimiento_rgpd',
            'title' => __('propietarios.rgpd.titulo_escaneado', ['date' => $signedAt->format('d/m/Y')]),
            'disk' => RecordDocument::DISK, 'path' => $path, 'original_name' => $originalName, 'mime' => $mime, 'size' => $size,
            'sha256' => hash('sha256', $bytes), 'created_by' => $actorId,
        ]);
        $marketing = self::yesNo($marketing);
        self::record($party, $signedAt, OwnerProfile::CONSENT_VERSION, 'papel', $marketing, __('propietarios.rgpd.evidencia_papel', [
            'date' => $signedAt->format('d/m/Y'), 'version' => OwnerProfile::CONSENT_VERSION, 'id' => $document->getKey(), 'hash' => $document->sha256,
            'by' => auth()->user()?->name ?? '—', 'at' => self::when(now()), 'marketing' => self::marketingText($marketing),
        ]), ['documento' => $document->getKey()]);

        return $document;
    }

    /** @param array<string, mixed> $log */
    private static function record(Party $party, CarbonInterface $at, string $version, string $source, ?bool $marketing, string $line, array $log): void
    {
        $profile = OwnerProfile::for($party);
        $profile->forceFill([
            'privacy_consent_at' => $at, 'privacy_consent_version' => $version, 'consent_source' => $source,
            // The owner's own answer: «Sí» gives the consent, «No» withdraws an earlier one.
            ...($marketing === null ? [] : ['marketing_consent_at' => $marketing ? $at : null, 'marketing_consent_version' => $marketing ? $version : null,
                'marketing_consent_channel' => $marketing ? 'any' : null]),
            'consent_evidence' => implode("\n\n", array_filter([trim((string) $profile->consent_evidence), $line])),
        ])->save();
        OwnerProfile::log($party, 'rgpd_consent', $log + ['source' => $source, 'marketing' => $marketing]);
    }

    /** @return list<string> */
    private static function ownerRoles(?FormTemplate $template): array
    {
        return collect((array) $template?->roles)->whereIn('from', ['owner', 'owner_2'])->pluck('key')->values()->all();
    }

    private static function title(FormTemplate $template, Party $party): string
    {
        return $template->name.' · '.$party->name;
    }

    private static function yesNo(mixed $value): ?bool
    {
        $v = mb_strtolower(trim((string) $value));

        return match (true) {
            in_array($v, ['sí', 'si', 'yes', 'true', '1'], true) => true,
            in_array($v, ['no', 'false', '0'], true) => false,
            default => null,
        };
    }

    private static function marketingText(?bool $marketing): string
    {
        return __('propietarios.rgpd.comerciales_'.($marketing === null ? 'sin_marcar' : ($marketing ? 'si' : 'no')));
    }

    private static function when(CarbonInterface $at): string
    {
        return $at->copy()->timezone('Europe/Madrid')->format('d/m/Y H:i T');
    }
}
