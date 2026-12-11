<?php

declare(strict_types=1);

namespace App\Owners;

use App\Documents\RecordDocument;
use App\Signing\FormTemplate;
use App\Signing\SignatureRequest;
use App\Signing\Signing;
use App\Signing\SigningFailed;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Storage;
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
        return OwnerDocuments::template(self::TEMPLATE_KEY);
    }

    /**
     * The document's values from the file (the property of the owner's latest mandate, if any; the policy version in
     * force) and the fields still missing.
     *
     * @return array{values: array<string, ?string>, missing: list<string>, context: array<string, mixed>}
     */
    public static function fill(FormTemplate $template, Party $party): array
    {
        return OwnerDocuments::fill($template, $party, null, ['politica_version' => OwnerProfile::CONSENT_VERSION]);
    }

    /** The PDF to print and sign on paper (the signature tags are invisible: white, tiny). */
    public static function pdf(Party $party): string
    {
        $template = self::template() ?? throw new SigningFailed(__('propietarios.rgpd.sin_plantilla'));

        return Signing::documentPdf($template, self::fill($template, $party)['values'], self::title($template, $party));
    }

    /**
     * Sends it for signature like any document of the owner (OwnerDocuments::send).
     *
     * @return array{0: SignatureRequest, 1: bool, 2: ?string}
     */
    public static function send(Party $party, string $channel, ?int $actorId): array
    {
        $template = self::template() ?? throw new SigningFailed(__('propietarios.rgpd.sin_plantilla'));

        return OwnerDocuments::send($template, $party, null, ['politica_version' => OwnerProfile::CONSENT_VERSION], $channel, $actorId, self::title($template, $party));
    }

    /**
     * A consent document has just been signed by everyone (Signing: electronically, or its scan signed on paper): the
     * consent goes into the owner's file, with the Sí/No the owner ticked for commercial communications.
     *
     * @param  array{submitters?: list<array<string, mixed>>}  $state  the provider's state of the submission (on paper: what the team read)
     * @param  string  $source  «firma» or «papel»
     */
    public static function signed(SignatureRequest $request, array $state, string $source = 'firma'): void
    {
        $party = $request->party_id && str_starts_with((string) $request->template_key, self::TEMPLATE_KEY) ? Party::query()->find($request->party_id) : null;
        if ($party === null) {
            return;
        }
        $owner = $request->signers()->whereIn('role', OwnerDocuments::ownerRoles($request->template))->first();
        $submitter = collect($state['submitters'] ?? [])->firstWhere('external_id', $owner?->external_id) ?? [];
        $marketing = self::yesNo(((array) ($submitter['values'] ?? []))[self::MARKETING_FIELD] ?? null);
        $at = $request->completed_at ?? now();
        $version = (string) (($request->values['politica_version'] ?? null) ?: OwnerProfile::CONSENT_VERSION);
        $paper = $source === 'papel';
        $document = $request->documents()->where('kind', $paper ? 'papel' : 'firmado')->latest('id')->first();

        self::record($party, $at, $version, $source, $marketing, __($paper ? 'propietarios.rgpd.evidencia_papel_solicitud' : 'propietarios.rgpd.evidencia_firma', [
            'at' => self::when($at), 'date' => $at->copy()->timezone('Europe/Madrid')->format('d/m/Y'), 'version' => $version, 'id' => $request->getKey(),
            'title' => $request->title, 'hash' => $document?->sha256 ?? $request->document_sha256, 'by' => auth()->user()?->name ?? '—',
            'uploaded' => self::when(now()), 'marketing' => self::marketingText($marketing),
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
        $at = $at->copy()->timezone(config('app.timezone'));   // stored as the app's time, like every other date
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
