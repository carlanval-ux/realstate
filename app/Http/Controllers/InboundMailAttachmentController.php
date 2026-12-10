<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\InboundMail\InboundMail;
use App\InboundMail\InboundMailAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * Attachment of a message read from the company mailbox: staff of its team with «correo.contenido», or its assignee.
 * A PDF or an image opens inside the panel (inline, framable by the panel only); anything else, or ?descargar=1, is a
 * download. The sender's declared type is never trusted: only the types in INLINE are served as themselves.
 */
final class InboundMailAttachmentController
{
    /** Shown in the panel's viewer, by declared type or, when the sender declared a generic one, by extension. */
    public const INLINE = ['pdf' => 'application/pdf', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp'];

    public function __invoke(Request $request, InboundMail $mail, int $index): Response
    {
        abort_unless(InboundMailAccess::canReadMail($request->user(), $mail), 404);
        $file = ((array) $mail->attachments)[$index] ?? abort(404);
        abort_unless(filled($file['path'] ?? null) && Storage::disk(InboundMail::DISK)->exists($file['path']), 404);

        $type = self::inlineType($file);
        $download = $type === null || $request->boolean('descargar');

        return Storage::disk(InboundMail::DISK)->response($file['path'], $file['name'], [
            'Content-Type' => $download ? 'application/octet-stream' : $type,
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex',
            'Cache-Control' => 'private, no-store',
        ] + ($download ? [] : [
            // The panel sends DENY everywhere (SecurityHeaders keeps a header already set): the viewer frames this.
            'X-Frame-Options' => 'SAMEORIGIN',
            'Content-Security-Policy' => "frame-ancestors 'self'",
        ]), $download ? 'attachment' : 'inline');
    }

    /**
     * The type an attachment is shown with in the panel, or null when it is only downloaded.
     *
     * @param  array{name?: string, type?: string|null}  $file
     */
    public static function inlineType(array $file): ?string
    {
        $declared = strtolower(trim(explode(';', (string) ($file['type'] ?? ''))[0]));
        if (in_array($declared, self::INLINE, true)) {
            return $declared;
        }
        $extension = strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));

        return in_array($declared, ['', 'application/octet-stream', 'binary/octet-stream'], true) ? (self::INLINE[$extension] ?? null) : null;
    }
}
