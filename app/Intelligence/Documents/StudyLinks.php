<?php

declare(strict_types=1);

namespace App\Intelligence\Documents;

use App\Documents\RecordDocument;
use App\Intelligence\Data\Models\Study;
use App\Intelligence\IntelligenceAccess;
use App\Modules\ClartoModules;
use App\Valuations\ReportLinks;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Liberu\RealEstate\Parties\Models\Party;
use Liberu\RealEstate\Properties\Models\Property;

/**
 * The ONE way a study document reaches a third party (docs/clarto/inteligencia-inmobiliaria.md D10, §9; #196). Same
 * scheme as ReportLinks, in its own table and class (ReportLinks and its table do not change):
 *
 * 1. prepare(): renders the third-party PDF of a validated study (StudyReport refuses simulated data, missing figures
 *    and sources whose licence does not allow a third-party PDF) and keeps it, waiting for review. No link yet.
 * 2. The professional opens THAT PDF in the panel (pdfResponse) and approve()s it: only then is a code issued, the
 *    reviewer and the time recorded, a copy archived in the property's (and, if given, the owner's) documents with its
 *    SHA-256, and the study marked «compartido». What is shared is byte for byte what was reviewed.
 * 3. https://{valoraciones host}/r/e/{codigo}: 16 bytes from the CSPRNG (128 bits), base64url, 22 characters; only its
 *    SHA-256 is stored; expiry; revocation (410); opens counted without link previews or scanners.
 *
 * The path lives under /r/ on purpose: Caddy already forwards /r/* of that host only, StaffOnlyPaths lets r/* through
 * and Apache logs any /r/ request as «/r/[codigo-oculto]». No infrastructure change.
 */
final class StudyLinks
{
    public const PATTERN = ReportLinks::PATTERN;

    public const PREFIX = 'r/e';

    public static function host(): string
    {
        return (string) (config('inteligencia.enlaces.host') ?: ReportLinks::host());
    }

    public static function url(string $code): string
    {
        return 'https://'.self::host().'/'.self::PREFIX.'/'.$code;
    }

    public static function days(): int
    {
        return max(1, (int) config('inteligencia.enlaces.dias', 30));
    }

    /**
     * Renders and keeps the third-party PDF of a validated study, waiting for the professional's review.
     *
     * @throws DocumentRefused
     */
    public static function prepare(Study $study, string $document, string $locale, ?object $user): StudyLink
    {
        ClartoModules::ensureEnabled(IntelligenceAccess::MODULE);
        self::authorize($study, $user, $locale);
        $report = StudyReport::from($study, $document, $locale, StudyReport::THIRD_PARTY);
        $bytes = StudyPdf::render($report);
        $path = 'inteligencia/documentos/'.$study->team_id.'/'.$study->getKey().'/'.Str::uuid()->toString().'.pdf';
        Storage::disk(StudyLink::DISK)->put($path, $bytes);

        return StudyLink::query()->create([
            'team_id' => $study->team_id, 'study_id' => $study->getKey(), 'study_version' => $study->version,
            'documento' => $document, 'idioma' => $locale, 'pdf_path' => $path, 'pdf_sha256' => hash('sha256', $bytes),
            'huella' => $report->fingerprint(), 'comparables_retirados' => $report->withheld, 'created_by' => $user?->getKey(),
        ]);
    }

    /**
     * The professional's approval after reviewing the prepared PDF: issues the link and archives the document.
     * $partyId: the owner (or client) whose documents also get a copy, from the study's team.
     *
     * @return array{url: string, expires_at: CarbonInterface, link: StudyLink}
     *
     * @throws DocumentRefused
     */
    public static function approve(StudyLink $link, ?object $user, bool $reviewed, ?int $partyId = null, ?int $days = null): array
    {
        ClartoModules::ensureEnabled(IntelligenceAccess::MODULE);
        $study = $link->study;
        $locale = $link->idioma;
        self::authorize($study, $user, $locale);
        $t = fn (string $key): string => __('inteligencia_informes.errores.'.$key, [], $locale);
        if (! $reviewed) {
            throw new DocumentRefused($t('sin_revision'));
        }
        if ($link->state() !== 'pendiente') {
            throw new DocumentRefused($t('ya_compartido'));
        }
        // The study may have changed since: it must still be validated, the same version and show the same data.
        $current = StudyReport::from($study->refresh(), $link->documento, $locale, StudyReport::THIRD_PARTY);
        if ($study->version !== $link->study_version || $current->fingerprint() !== $link->huella) {
            throw new DocumentRefused(__('inteligencia_informes.errores.no_validado', ['estado' => __('inteligencia.estados.'.$study->estado, [], $locale)], $locale));
        }
        $disk = Storage::disk(StudyLink::DISK);
        $bytes = $disk->exists($link->pdf_path) ? (string) $disk->get($link->pdf_path) : '';
        if ($bytes === '' || hash('sha256', $bytes) !== $link->pdf_sha256) {
            throw new DocumentRefused($t('sin_pdf'));
        }
        $party = null;
        if ($partyId !== null) {
            $party = Party::query()->whereKey($partyId)->first();
            if ($party === null || (string) $party->getAttribute('team_id') !== (string) $study->team_id) {
                throw new DocumentRefused($t('otra_empresa'));
            }
        }
        $property = $study->property_id !== null ? Property::query()->whereKey($study->property_id)->first() : null;
        if ($property !== null && (string) $property->getAttribute('team_id') !== (string) $study->team_id) {
            throw new DocumentRefused($t('otra_empresa'));
        }

        $code = ReportLinks::newCode();
        $expires = now()->addDays(max(1, $days ?? self::days()));
        DB::transaction(function () use ($link, $user, $code, $expires, $bytes, $property, $party, $study): void {
            $link->forceFill([
                'code_hash' => ReportLinks::hash($code), 'expires_at' => $expires,
                'revisado_por' => $user?->getKey(), 'revisado_en' => now(),
                'property_document_id' => $property !== null ? self::archive($link, $bytes, 'property', $property->getKey(), $user)->getKey() : null,
                'party_document_id' => $party !== null ? self::archive($link, $bytes, 'party', $party->getKey(), $user)->getKey() : null,
            ])->save();
            if ($study->estado === 'validado') {
                $study->forceFill(['estado' => 'compartido'])->save();
            }
        });

        return ['url' => self::url($code), 'expires_at' => $expires, 'link' => $link->refresh()];
    }

    /**
     * @return array{estado: string, link: ?StudyLink} estado: activo | caducado | revocado | desconocido
     */
    public static function resolve(string $code): array
    {
        if (! preg_match('/^'.self::PATTERN.'$/', $code)) {
            return ['estado' => 'desconocido', 'link' => null];
        }
        $link = StudyLink::query()->where('code_hash', ReportLinks::hash($code))->first();

        return ['estado' => $link?->state() ?? 'desconocido', 'link' => $link];
    }

    /** Revokes one link (or a document waiting for review): its public page answers 410 from now on. */
    public static function revoke(StudyLink $link, ?object $user): bool
    {
        if ($link->revoked_at !== null) {
            return false;
        }
        self::authorize($link->study, $user, $link->idioma);

        return (bool) $link->forceFill(['revoked_at' => now(), 'revoked_by' => $user?->getKey()])->save();
    }

    /** Revokes every link of a study. Returns how many were active or waiting. */
    public static function revokeStudy(Study $study, ?object $user): int
    {
        self::authorize($study, $user, 'es');

        return StudyLink::query()->where('study_id', $study->getKey())->whereNull('revoked_at')
            ->update(['revoked_at' => now(), 'revoked_by' => $user?->getKey(), 'updated_at' => now()]);
    }

    /** For logs: «…/r/e/AbCd…» instead of the whole code. */
    public static function redact(string $text): string
    {
        return (string) preg_replace('#/r/e/([A-Za-z0-9_-]{4})[A-Za-z0-9_-]{18}(?![A-Za-z0-9_-])#', '/r/e/$1…', $text);
    }

    public static function filename(StudyLink $link): string
    {
        return 'CLARTO-'.str_replace('_', '-', $link->documento).'-'.$link->study_id.'-v'.$link->study_version.'-'.$link->idioma.'.pdf';
    }

    /** «inteligencia.compartir» in the study's team. */
    private static function authorize(?Study $study, ?object $user, string $locale): void
    {
        if ($study === null || ! IntelligenceAccess::allows($user, $study->team_id, IntelligenceAccess::SHARE)) {
            throw new DocumentRefused(__('inteligencia_informes.errores.sin_permiso', [], in_array($locale, StudyReport::LOCALES, true) ? $locale : 'es'));
        }
    }

    /** A separate copy in the record's documents (deleting it there never breaks the link). */
    private static function archive(StudyLink $link, string $bytes, string $owner, int|string $ownerId, ?object $user): RecordDocument
    {
        $path = 'documentos/'.$link->team_id.'/'.Str::uuid()->toString().'.pdf';
        Storage::disk(RecordDocument::DISK)->put($path, $bytes);
        $title = __('inteligencia_informes.archivo.titulo', [
            'documento' => __('inteligencia_informes.documentos.'.$link->documento, [], 'es'), 'id' => $link->study_id,
            'version' => $link->study_version, 'idioma' => $link->idioma, 'fecha' => now()->timezone('Europe/Madrid')->format('d/m/Y'),
        ], 'es');

        return RecordDocument::query()->create([
            'team_id' => $link->team_id, $owner.'_id' => $ownerId, 'category' => $link->documento, 'title' => $title,
            'disk' => RecordDocument::DISK, 'path' => $path, 'original_name' => self::filename($link), 'mime' => 'application/pdf',
            'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes), 'created_by' => $user?->getKey(),
        ]);
    }
}
