<?php

declare(strict_types=1);

namespace App\Collaborators\Import;

use App\Collaborators\Collaborator;
use GdImage;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Liberu\RealEstate\MediaAndDocuments\Models\MediaDocument;
use Liberu\RealEstate\Properties\Models\Property;
use RuntimeException;
use Throwable;

/**
 * Removing a collaborator's watermark from its photos (owner's request, 22/11/2026), within the law: a watermark is
 * rights-management information (LPI art. 162, InfoSoc art. 7), so it is removed ONLY for a collaborator whose record
 * says «Autoriza a retirar sus marcas de agua de las fotos» (+ the written authorization date), only on the photos
 * imported from that collaborator, never on CLARTO's own photos or anything else.
 *
 * Engine (owner, 01/12/2026: «debe ser automático»): WatermarkTemplate learns the collaborator's mark from its own
 * photos and subtracts it exactly; only what has nothing under it (the opaque logo, the mark's soft edge, pixels clipped
 * to white) goes to IOPaint/LaMa in its own container on the internal network (config importacion.marcas_agua.url),
 * one image at a time on the low-priority queue «marcas-agua»; no photo leaves the server, no paid API. The model's
 * output is pasted back ONLY inside its mask. The original is kept on the private disk. With «Publicar
 * automáticamente» on the collaborator, the cleaned photo becomes the public one at once (AutoPublish); otherwise
 * staff approve it in the property's photo review (side by side). A photo that could not be cleaned is hidden from
 * the public catalog until it is. Every step is logged.
 */
final class WatermarkRemoval
{
    public const QUEUE = 'marcas-agua';

    /** Why this property's photos may not be cleaned, or null. */
    public static function refusal(Property $property): ?string
    {
        if (blank(config('importacion.marcas_agua.url'))) {
            return __('importacion.cleanup.refusals.service');
        }
        $row = ImportedProperty::query()->where('property_id', $property->getKey())->where('team_id', $property->team_id)->first();
        if ($row === null) {
            return __('importacion.cleanup.refusals.not_imported');   // CLARTO's own or added by hand: never
        }
        $settings = CollaboratorImport::query()->where('collaborator_id', $row->collaborator_id)->first();

        return match (true) {
            ! ($settings?->watermark_removal_allowed ?? false) => __('importacion.cleanup.refusals.not_allowed'),
            ! ($settings?->isAuthorized() ?? false) => __('importacion.cleanup.refusals.authorization'),
            default => null,
        };
    }

    /**
     * Queues the imported photos of a property whose watermark was detected. Returns how many were queued.
     *
     * @throws RuntimeException when not allowed
     */
    public static function request(Property $property): int
    {
        if (($refusal = self::refusal($property)) !== null) {
            throw new RuntimeException($refusal);
        }
        $row = ImportedProperty::query()->where('property_id', $property->getKey())->firstOrFail();
        $docs = self::importedPhotos($property)->reject(fn (MediaDocument $d): bool => (bool) data_get($d->metadata, 'marca_agua_retirada') || PhotoDuplicates::isRepeated($d));
        $queued = 0;
        foreach ($docs as $doc) {
            if (PhotoCleanup::query()->where('media_document_id', $doc->getKey())->whereIn('status', PhotoCleanup::OPEN)->exists()) {
                continue;
            }
            $cleanup = PhotoCleanup::query()->create(['team_id' => $property->team_id, 'property_id' => $property->getKey(), 'media_document_id' => $doc->getKey(),
                'collaborator_id' => $row->collaborator_id, 'status' => PhotoCleanup::PENDING, 'requested_by' => auth()->id()]);
            CleanWatermarkJob::dispatch($cleanup->id)->onQueue(self::QUEUE);
            $queued++;
        }
        if ($queued > 0) {
            Collaborator::log($property, 'marca_agua_solicitada', ['colaborador' => $row->collaborator_id, 'fotos' => $queued]);
        }

        return $queued;
    }

    /** The queued work: original to the private disk, exact subtraction, inpainting of what is left, paste-back inside its mask only. */
    public static function process(PhotoCleanup $cleanup): void
    {
        $property = $cleanup->property;
        $doc = $cleanup->document;
        if ($property === null || $doc === null || ! in_array($cleanup->status, [PhotoCleanup::PENDING, PhotoCleanup::ERROR], true)) {
            return;
        }
        if (($refusal = self::refusal($property)) !== null || blank(data_get($doc->metadata, 'origen'))) {
            $cleanup->forceFill(['status' => PhotoCleanup::ERROR, 'error' => $refusal ?? __('importacion.cleanup.refusals.not_imported')])->save();
            self::hide($doc);

            return;
        }
        $cleanup->forceFill(['status' => PhotoCleanup::PROCESSING, 'error' => null])->save();
        try {
            $private = Storage::disk('local');
            $dir = 'marcas-agua/'.$cleanup->team_id.'/'.$cleanup->property_id;
            if (blank($cleanup->original_path)) {
                $bytes = (string) Storage::disk('public')->get($doc->path);
                throw_if($bytes === '', new RuntimeException(__('importacion.cleanup.errors.no_photo')));
                $original = $dir.'/'.$doc->getKey().'-original.'.(pathinfo((string) $doc->path, PATHINFO_EXTENSION) ?: 'jpg');
                $private->put($original, $bytes);
                $cleanup->forceFill(['original_path' => $original])->save();
            }
            $bytes = (string) $private->get((string) $cleanup->original_path);
            $image = @imagecreatefromstring($bytes) ?: throw new RuntimeException(__('importacion.cleanup.errors.no_photo'));
            [$width, $height] = [imagesx($image), imagesy($image)];
            $template = WatermarkTemplate::for($cleanup->collaborator_id, $width, $height)
                ?? throw new RuntimeException(__('importacion.cleanup.errors.no_template', ['size' => "{$width}×{$height}"]));
            ['image' => $image, 'inpaint' => $mask] = WatermarkTemplate::subtract($image, $template);

            if ($mask !== null) {
                $response = Http::timeout((int) config('importacion.marcas_agua.timeout', 75))->acceptJson()
                    ->post(rtrim((string) config('importacion.marcas_agua.url'), '/').'/api/v1/inpaint', [
                        'image' => base64_encode(self::png($image)),
                        'mask' => base64_encode(self::png($mask)),
                        'hd_strategy' => 'Crop', 'hd_strategy_crop_margin' => 128, 'hd_strategy_crop_trigger_size' => 800,
                    ])->throw();
                $result = @imagecreatefromstring($response->body()) ?: throw new RuntimeException(__('importacion.cleanup.errors.bad_answer'));
                throw_if(imagesx($result) !== $width || imagesy($result) !== $height, new RuntimeException(__('importacion.cleanup.errors.bad_answer')));
                // Only the masked pixels come from the model; everything else is the subtraction's (outside the mark: the original's).
                [$x0, $y0, $x1, $y1] = $template['meta']['area'];
                for ($y = max(0, $y0 - 3); $y <= min($height - 1, $y1 + 3); $y++) {
                    for ($x = max(0, $x0 - 3); $x <= min($width - 1, $x1 + 3); $x++) {
                        if ((imagecolorat($mask, $x, $y) & 255) > 0) {
                            imagesetpixel($image, $x, $y, imagecolorat($result, $x, $y));
                        }
                    }
                }
            }
            $cleaned = $dir.'/'.$doc->getKey().'-limpia.png';   // lossless: the untouched area keeps the original pixels
            $private->put($cleaned, self::png($image));
            $cleanup->forceFill(['status' => PhotoCleanup::READY, 'cleaned_path' => $cleaned, 'placement' => WatermarkTemplate::placement($template['meta'])])->save();
            Collaborator::log($property, 'marca_agua_procesada', ['foto' => $doc->getKey(), 'limpieza' => $cleanup->id]);
            if (AutoPublish::enabled($property)) {
                self::approve($cleanup);
            }
        } catch (Throwable $e) {
            $cleanup->forceFill(['status' => PhotoCleanup::ERROR, 'error' => Str::limit($e->getMessage(), 500)])->save();
            self::hide($doc);
            Collaborator::log($property, 'marca_agua_error', ['foto' => $doc->getKey(), 'limpieza' => $cleanup->id, 'error' => Str::limit($e->getMessage(), 200)]);
        }
        if ($cleanup->status !== PhotoCleanup::APPROVED) {
            self::recheckRepeated($property);   // approve() did it otherwise
        }
        AutoPublish::dispatchIfDraft($property);   // the last photo of the listing done: it may go public now
    }

    /** A photo still carrying the collaborator's mark never reaches the public catalog (CatalogoController). */
    private static function hide(MediaDocument $doc): void
    {
        if (! data_get($doc->metadata, 'marca_agua_retirada')) {
            $doc->forceFill(['metadata' => array_merge((array) $doc->metadata, ['marca_agua_sin_retirar' => true])])->save();
        }
    }

    /** Staff approved: the cleaned photo becomes the public one (same place in the gallery); the original stays private. */
    public static function approve(PhotoCleanup $cleanup): void
    {
        $doc = $cleanup->document;
        throw_unless($cleanup->status === PhotoCleanup::READY && $doc !== null && $cleanup->property !== null, new RuntimeException(__('importacion.cleanup.errors.not_ready')));
        throw_if(($refusal = self::refusal($cleanup->property)) !== null && $refusal !== __('importacion.cleanup.refusals.service'), new RuntimeException((string) $refusal));
        $public = Storage::disk('public');
        $path = 'inmuebles/importados/'.$cleanup->collaborator_id.'/'.$doc->getKey().'-'.now()->format('YmdHis').'-limpia.png';
        $public->put($path, (string) Storage::disk('local')->get((string) $cleanup->cleaned_path));
        $old = (string) $doc->path;
        $metadata = array_merge((array) $doc->metadata, ['marca_agua_retirada' => true, 'original_privado' => $cleanup->original_path, 'marca_clarto' => $cleanup->placement]);
        unset($metadata['marca_agua_sin_retirar']);
        $doc->forceFill(['path' => $path, 'metadata' => $metadata])->save();
        if ($old !== $path && str_starts_with($old, 'inmuebles/importados/')) {
            $public->delete($old);   // the watermarked copy leaves the public disk; the original is on the private one
        }
        $cleanup->forceFill(['status' => PhotoCleanup::APPROVED, 'decided_by' => auth()->id(), 'decided_at' => now()])->save();
        Collaborator::log($cleanup->property, 'marca_agua_aprobada', ['foto' => $doc->getKey(), 'limpieza' => $cleanup->id]);
        self::recheckRepeated($cleanup->property);
    }

    /**
     * Every photo of the listing cleaned and approved (or given up, hidden): repeated photos looked for again on what is
     * public now, without the collaborator's mark (the photo a hidden one repeats may be shown instead).
     */
    private static function recheckRepeated(Property $property): void
    {
        $open = [PhotoCleanup::PENDING, PhotoCleanup::PROCESSING, PhotoCleanup::READY];
        if (PhotoCleanup::query()->where('property_id', $property->getKey())->whereIn('status', $open)->doesntExist()) {
            rescue(fn () => PhotoDuplicates::mark($property), report: true);
        }
    }

    public static function discard(PhotoCleanup $cleanup): void
    {
        if (filled($cleanup->cleaned_path)) {
            Storage::disk('local')->delete((string) $cleanup->cleaned_path);
        }
        $cleanup->forceFill(['status' => PhotoCleanup::DISCARDED, 'cleaned_path' => null, 'decided_by' => auth()->id(), 'decided_at' => now()])->save();
        Collaborator::log($cleanup->property ?? $cleanup, 'marca_agua_descartada', ['foto' => $cleanup->media_document_id, 'limpieza' => $cleanup->id]);
    }

    /** @return \Illuminate\Support\Collection<int, MediaDocument> the photos imported from the collaborator (never staff uploads) */
    public static function importedPhotos(Property $property)
    {
        return MediaDocument::query()->where('property_id', $property->getKey())->where('kind', 'photo')->orderBy('sort_order')->get()
            ->filter(fn (MediaDocument $d): bool => filled(data_get($d->metadata, 'origen')))->values();
    }

    private static function png(GdImage $image): string
    {
        ob_start();
        imagepng($image, null, 6);

        return (string) ob_get_clean();
    }
}
