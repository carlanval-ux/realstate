<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Albaranes\Albaran;
use App\Albaranes\AlbaranPdf;
use App\Documents\RecordDocument;
use App\Filament\PropertyPhotos;
use App\Filament\Resources\FormTemplateResource;
use App\Signing\SignatureDocument;
use App\Signing\SignatureRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Liberu\RealEstate\Properties\Models\Property;
use Symfony\Component\HttpFoundation\Response;
use ZipArchive;

/**
 * Downloads of record files (session + team membership + the source's own permission). Another team's file, or a
 * restricted category without its permission, is a 404 (its existence is not revealed).
 */
final class DocumentDownloadController
{
    private const HEADERS = ['X-Content-Type-Options' => 'nosniff', 'X-Robots-Tag' => 'noindex', 'Cache-Control' => 'private, no-store'];

    /** Widest photo of the ZIP, in pixels: enough for any portal. */
    private const PHOTO_WIDTH = 2560;

    public function __invoke(string $source, int $id): Response
    {
        $user = auth()->user();

        return match ($source) {
            'archivo' => $this->record($user, RecordDocument::query()->findOrFail($id)),
            'firma' => $this->signed($user, SignatureDocument::query()->with('request')->findOrFail($id)),
            'firma-enviado' => $this->sent($user, SignatureRequest::query()->findOrFail($id)),
            'albaran' => $this->albaran($user, Albaran::query()->findOrFail($id)),
            'fotos' => $this->photos($user, Property::query()->findOrFail($id)),
            default => abort(404),
        };
    }

    private function record(?object $user, RecordDocument $document): Response
    {
        abort_unless($document->visibleTo($user), 404);
        abort_unless(Storage::disk($document->disk)->exists($document->path), 404);

        return Storage::disk($document->disk)->response($document->path, $document->original_name ?: basename($document->path), ['Content-Type' => $document->mime, ...self::HEADERS], 'attachment');
    }

    /** All the photos and plans of a property in a ZIP, as JPG, in the listing's order and with CLARTO's mark, to use them on another platform. */
    private function photos(?object $user, Property $property): Response
    {
        abort_unless($user !== null && RecordDocument::inTeam($user, $property->team_id), 404);
        setPermissionsTeamId($property->team_id);   // this route runs outside the panel's tenant middleware
        abort_unless(Gate::forUser($user)->allows('update', $property), 404);

        set_time_limit(180);   // some 50 photos to draw
        $name = preg_replace('/[^\w-]+/', '-', $property->reference());
        $disk = Storage::disk('public');
        $file = (string) tempnam(sys_get_temp_dir(), 'fotos');
        $zip = new ZipArchive;
        $zip->open($file, ZipArchive::OVERWRITE);
        $count = [];
        foreach (PropertyPhotos::downloadable($property) as $doc) {
            $image = $disk->exists($doc->path)
                ? CatalogoController::picture($disk->path($doc->path), self::PHOTO_WIDTH, CatalogoController::stamped($doc), data_get($doc->metadata, 'marca_clarto') ?: null)
                : null;
            if ($image === null) {
                continue;
            }
            ob_start();
            imagejpeg($image, null, 90);
            $kind = $doc->kind === 'photo' ? 'foto' : 'plano';
            $entry = sprintf('%s-%s-%02d.jpg', $name, $kind, $count[$kind] = ($count[$kind] ?? 0) + 1);
            $zip->addFromString($entry, (string) ob_get_clean());
            $zip->setCompressionName($entry, ZipArchive::CM_STORE);
        }
        $zip->close();
        if ($count === []) {
            @unlink($file);
            abort(404);
        }

        return response()->download($file, $name.'-fotos.zip', ['Content-Type' => 'application/zip', ...self::HEADERS])->deleteFileAfterSend();
    }

    private function signed(?object $user, SignatureDocument $document): Response
    {
        abort_unless($document->request && RecordDocument::inTeam($user, $document->request->team_id) && FormTemplateResource::staff(), 404);

        return Storage::disk(config('firma.disk'))->response($document->path, $document->kind.'-'.$document->signature_request_id.'.pdf', ['Content-Type' => 'application/pdf', ...self::HEADERS], 'attachment');
    }

    private function sent(?object $user, SignatureRequest $request): Response
    {
        abort_unless(filled($request->document_path) && RecordDocument::inTeam($user, $request->team_id) && FormTemplateResource::staff(), 404);

        return Storage::disk(config('firma.disk'))->response($request->document_path, 'enviado-'.$request->getKey().'.pdf', ['Content-Type' => 'application/pdf', ...self::HEADERS], 'attachment');
    }

    private function albaran(?object $user, Albaran $albaran): Response
    {
        abort_unless(RecordDocument::inTeam($user, $albaran->team_id), 404);

        return response(AlbaranPdf::render($albaran->loadMissing(['lines', 'property'])), 200, [
            'Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="'.$albaran->number.'.pdf"', ...self::HEADERS,
        ]);
    }
}
