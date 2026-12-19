<?php

declare(strict_types=1);

namespace App\Intelligence\Documents;

use App\Http\Controllers\InformeEnlaceController;
use App\Http\Controllers\ValoracionesController;
use App\Support\Brand;
use App\Valuations\ReportData;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Public links of study documents on the valuations host (StudyLinks), with the guarantees of /r/*:
 *  GET /r/e/{codigo}               page in the document's language (opens counted; previews and scanners not)
 *  GET /r/e/{codigo}/documento.pdf the reviewed PDF, inline (?descargar=1: attachment)
 * No redirect, no session, no cookies; GET changes only the open counters; the same headers as the valuation links
 * (InformeEnlaceController::headers: noindex, no-referrer, strict CSP, no cache, nosniff, DENY). Any other host: 404.
 */
final class StudyLinkController
{
    public function show(Request $request, string $codigo): Response
    {
        [$link, $refusal] = $this->resolve($request, $codigo);
        if ($refusal !== null) {
            return $refusal;
        }
        if (! ValoracionesController::isPreview($request)) {
            $link->forceFill(['opens' => $link->opens + 1, 'last_opened_at' => now()])->save();
        }

        return self::page('activo', 200, [], ['link' => $link, 'codigo' => $codigo, 'locale' => $link->idioma]);
    }

    public function pdf(Request $request, string $codigo): Response
    {
        [$link, $refusal] = $this->resolve($request, $codigo);
        if ($refusal !== null) {
            return $refusal;
        }
        $disk = Storage::disk(StudyLink::DISK);
        abort_unless($disk->exists($link->pdf_path), 404);

        return response((string) $disk->get($link->pdf_path), 200, InformeEnlaceController::headers("default-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'") + [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => ($request->boolean('descargar') ? 'attachment' : 'inline').'; filename="'.StudyLinks::filename($link).'"',
        ]);
    }

    /** Rendered page with the links' headers (also the rate limiter's 429). */
    public static function page(string $estado, int $status, array $headers = [], array $data = []): Response
    {
        $nonce = Str::random(24);
        $html = view('inteligencia-documentos::enlace', $data + [
            'estado' => $estado, 'nonce' => $nonce, 'locale' => 'es', 'logo' => self::logo(),
            'phone' => ReportData::PHONE, 'whatsapp' => ReportData::WHATSAPP, 'email' => ReportData::EMAIL,
        ])->render();

        return response($html, $status, InformeEnlaceController::headers(
            "default-src 'none'; style-src 'nonce-{$nonce}'; img-src data:; base-uri 'none'; form-action 'none'; frame-ancestors 'none'",
        ) + ['Content-Type' => 'text/html; charset=utf-8'] + $headers);
    }

    /** @return array{0: ?StudyLink, 1: ?Response} the active link, or the page that explains why not */
    private function resolve(Request $request, string $codigo): array
    {
        if (Str::lower($request->getHost()) !== Str::lower(StudyLinks::host())) {
            abort(404);
        }
        $found = StudyLinks::resolve($codigo);
        if ($found['estado'] !== 'activo') {
            $estado = $found['estado'] === 'pendiente' ? 'desconocido' : $found['estado'];

            return [null, self::page($estado, $estado === 'desconocido' ? 404 : 410, [], ['locale' => $found['link']?->idioma ?? 'es'])];
        }

        return [$found['link'], null];
    }

    private static function logo(): string
    {
        static $logo = null;

        return $logo ??= 'data:image/svg+xml;base64,'.base64_encode((string) file_get_contents(public_path(Brand::LOGO_REPORT)));
    }
}
