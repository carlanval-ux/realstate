<?php

declare(strict_types=1);

namespace App\Collaborators\Import;

use App\Ai\AiQuotaExceeded;
use App\Ai\AiUnavailable;
use App\Ai\PropertyTextWriter;
use App\Collaborators\Collaborations;
use App\Collaborators\Collaborator;
use App\Communications\Communications;
use App\Models\PropertyText;
use App\Models\User;
use App\Modules\ClartoModules;
use App\WeeklyReport\WeeklySettings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\RealEstate\MediaAndDocuments\Models\MediaDocument;
use Liberu\RealEstate\Properties\Domain\PropertyStatus;
use Liberu\RealEstate\Properties\Models\Property;

/**
 * «Publicar automáticamente» on a collaborator (owner, 01/12/2026: «un proceso 100 % automatizado sin supervisión,
 * tanto el alta como la baja»; «que se nos genere una [descripción] nueva con potencia SEO y que no evoque a la del
 * colaborador»). An imported draft goes public by itself once:
 *
 * 1. its photos are ready: every photo that carried the collaborator's mark is cleaned (WatermarkRemoval, approved at
 *    once) or hidden from the catalog, and at least one photo is public;
 * 2. CLARTO's own texts are public: the SEO writer of the listings (PropertyTextWriter::autoTranslate) rewrites the
 *    collaborator's Castilian in its own words and translates it into en, tr and va BEFORE the property goes public, so
 *    the collaborator's wording is never shown (its imported drafts are discarded too).
 *
 * Retirements were automatic already (CollaboratorImports::retireUnseen). Whatever is not ready yet (AI quota, a photo
 * that failed) is tried again after every import run (sweep), so nothing waits for a person.
 */
final class AutoPublish implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    /** Three AI answers in a row (es, en, tr). ponytail: above retry_after (90 s), safe with staging's single worker. */
    public int $timeout = 240;

    public int $tries = 1;

    /**
     * Set when the AI answered «quota used up»: no listing asks it again for an hour, so the queue is not held for
     * minutes per listing (each refused call waits and retries before giving up). The next import retries.
     * ponytail: fixed hour; the free models' daily cap resets at midnight UTC, credits can come back any time.
     */
    public const AI_PAUSED = 'clarto:publicacion-automatica:ia-agotada';

    /** Town, zone and type the texts were last rewritten for (relocate): not again for them for a month, even if the AI left them out once more. */
    public const RELOCATED = 'clarto:publicacion-automatica:reubicado:';

    public function __construct(public readonly int $propertyId) {}

    public function handle(): void
    {
        if (($property = Property::query()->find($this->propertyId)) !== null) {
            self::relocate($property);
            self::attempt($property);
        }
    }

    public static function enabled(Property $property): bool
    {
        $row = ImportedProperty::query()->where('property_id', $property->getKey())->where('team_id', $property->team_id)->first();

        return $row !== null && (bool) CollaboratorImport::query()->where('collaborator_id', $row->collaborator_id)->value('auto_publish');
    }

    public static function dispatchIfDraft(Property $property): void
    {
        if ($property->status === PropertyStatus::Draft && self::enabled($property)) {
            self::dispatch($property->getKey());
        }
    }

    /** After every import run: retry what failed and publish what is ready, for this collaborator's drafts. */
    public static function sweep(CollaboratorImport $import): void
    {
        if (! $import->auto_publish) {
            return;
        }
        // Cleaned while «Publicar automáticamente» was off (they wait for staff): approved now that it is on.
        PhotoCleanup::query()->where('collaborator_id', $import->collaborator_id)->where('status', PhotoCleanup::READY)->get()
            ->each(fn (PhotoCleanup $cleanup) => rescue(fn () => WatermarkRemoval::approve($cleanup), report: false));
        // Still «processing» an hour later: the worker stopped mid-photo (a deploy restarts it). Back to pending, as an
        // old one, so it is queued again just below.
        PhotoCleanup::query()->where('collaborator_id', $import->collaborator_id)->where('status', PhotoCleanup::PROCESSING)
            ->where('updated_at', '<', now()->subHour())->update(['status' => PhotoCleanup::PENDING, 'updated_at' => now()->subHours(2)]);
        // A cleanup still «pending» an hour later lost its job (a cleared queue, a restart): queued again. A second run of
        // one that did go through finds it done and does nothing.
        PhotoCleanup::query()->where('collaborator_id', $import->collaborator_id)->where('status', PhotoCleanup::PENDING)
            ->where('updated_at', '<', now()->subHour())->get()
            ->each(function (PhotoCleanup $cleanup): void {
                $cleanup->touch();
                CleanWatermarkJob::dispatch($cleanup->id)->onQueue(WatermarkRemoval::QUEUE);
            });
        ImportedProperty::query()->where('collaborator_id', $import->collaborator_id)->where('status', ImportedProperty::ACTIVE)->with('property')->get()
            ->each(function (ImportedProperty $row): void {
                $property = $row->property;
                if ($property === null) {
                    return;
                }
                if ($property->status !== PropertyStatus::Draft) {
                    if (self::staleTexts($property)) {
                        self::dispatch($property->getKey());   // published already: only its texts are rewritten
                    }

                    return;
                }
                if (WatermarkRemoval::refusal($property) === null) {
                    rescue(fn () => WatermarkRemoval::request($property), report: false);   // photos not cleaned yet, or that failed
                }
                self::dispatchIfDraft($property);
            });
    }

    /** @return string what happened: publicado | fotos | textos | no */
    public static function attempt(Property $property): string
    {
        if ($property->status !== PropertyStatus::Draft || ! self::enabled($property)) {
            return 'no';
        }
        if (! self::photosReady($property)) {
            return 'fotos';
        }
        if (! self::textsReady($property)) {
            return 'textos';
        }
        // Already translated into every language: the «saved» hook must not queue the same translation again.
        PropertyTextWriter::$publishing = collect(PropertyText::TRANSLATIONS)->every(fn (string $locale): bool => PropertyText::query()
            ->where('property_id', $property->getKey())->where('locale', $locale)->where('status', PropertyText::APPROVED)->exists());
        try {
            $property->forceFill(['status' => PropertyStatus::Available])->save();
        } finally {
            PropertyTextWriter::$publishing = false;
        }
        Collaborator::log($property, 'publicado_automaticamente', ['referencia' => $property->reference()]);
        rescue(fn () => self::tellOwner($property), report: true);

        return 'publicado';
    }

    /**
     * The collaborator's «Responsable interno» (else the team's owner) is told that a listing went public on its own, so
     * they review it (owner, 02/12/2026). WhatsApp from the panel's own line (WAHA) to their number in the partners' list
     * (weekly report), e-mail when they have none or it fails; never through GHL. Once per listing: the idempotency key
     * of Communications keeps a republication from sending it again.
     */
    private static function tellOwner(Property $property): void
    {
        $collaborator = Collaborator::query()->find(ImportedProperty::query()->where('property_id', $property->getKey())->value('collaborator_id'));
        $user = User::query()->find($collaborator?->owner_id) ?? User::query()->find(Team::query()->find($property->team_id)?->user_id);
        if ($user === null) {
            return;
        }
        $locale = $user->locale === 'en' ? 'en' : 'es';
        $t = fn (string $key, array $replace = []): string => __('importacion.published_notice.'.$key, $replace, $locale);
        $web = filled($template = config('catalogo.web_ficha')) ? str_replace('{ref}', rawurlencode($property->reference()), (string) $template) : null;
        $body = implode("\n", array_filter([
            $t('intro', ['colaborador' => $collaborator?->name ?? '—']), '', $property->reference().' · '.$property->title,
            $t('panel', ['url' => Collaborations::propertyUrl($property)]), $web !== null ? $t('web', ['url' => $web]) : null,
        ], fn (?string $line): bool => $line !== null));
        $o = ['subject' => $t('subject', ['ref' => $property->reference()]), 'related' => $property, 'source' => 'colaboradores'];
        $whatsapp = WeeklySettings::forTeam($property->team_id)->partner((int) $user->getKey())['whatsapp'] ?? null;
        if (filled($whatsapp) && ClartoModules::refusal(ClartoModules::WHATSAPP) === null) {
            $sent = rescue(fn () => Communications::send($property->team_id, null, 'whatsapp', (string) $whatsapp, $body,
                $o + ['key' => 'publicacion-automatica:'.$property->getKey().':whatsapp']), null, false);
            if ($sent?->status === 'enviado') {
                return;
            }
        }
        if (filled($user->email)) {
            Communications::send($property->team_id, null, 'email', (string) $user->email, $body, $o + ['key' => 'publicacion-automatica:'.$property->getKey().':email']);
        }
    }

    /** Words a title of each type carries (Castilian, without accents); a type not listed is not checked. */
    private const TYPE_WORDS = [
        'apartment' => 'piso|apartamento|atico|duplex|estudio|loft|planta baja|vivienda',
        'house' => 'casa|vivienda|chalet|finca|bungalow',
        'villa' => 'chalet|villa|casa|vivienda',
        'townhouse' => 'adosad|pareado|casa|vivienda',
        'commercial' => 'local|oficina|nave|comercial|despacho',
        'land' => 'terreno|parcela|solar',
        'hmo' => 'edificio',
        'parking' => 'garaje|aparcamiento|parking',
        'storage' => 'trastero',
    ];

    /**
     * Its AI texts name another town or type than its own: written while the import had not found them (Grocasa,
     * 02/12/2026: «Piso en venta en Valencia» for a parking space in Sagunto). Only texts the writer published itself and
     * nobody edited since, and once per town and type (relocate keeps which ones it wrote for).
     */
    public static function staleTexts(Property $property): bool
    {
        $town = $property->city?->name;
        if (! self::writerOwnsTexts($property) || Cache::get(self::RELOCATED.$property->getKey()) === self::placeAndType($property)) {
            return false;
        }
        $text = fn (string $t): string => Str::lower(Str::ascii($t));
        $words = self::TYPE_WORDS[(string) $property->property_type] ?? null;

        return ($town !== null && ! Str::contains($text($property->title.' '.$property->description), $text($town)))
            || ($words !== null && ! preg_match('/'.$words.'/', $text((string) $property->title)));
    }

    private static function placeAndType(Property $property): string
    {
        return $property->city_id.'|'.$property->district_id.'|'.$property->property_type;
    }

    /**
     * Texts with the wrong town or type written again, published or not. The collaborator's description is put back in
     * memory only: autoTranslate then takes the listing as not rewritten yet, rewrites it with the right town and type,
     * translates it and saves only its own result; when the AI fails nothing is saved and the next import tries again.
     */
    private static function relocate(Property $property): void
    {
        if (! Cache::has(self::AI_PAUSED) && self::staleTexts($property) && self::rewrite($property, 'textos_reubicados')) {
            Cache::put(self::RELOCATED.$property->getKey(), self::placeAndType($property), now()->addMonth());
        }
    }

    /** The public texts are still the writer's own: published by it (ia-auto) and nobody edited them since. */
    public static function writerOwnsTexts(Property $property): bool
    {
        $es = PropertyText::query()->where('property_id', $property->getKey())->where('locale', 'es')->where('status', PropertyText::APPROVED)->first();

        return $es?->source === PropertyText::SOURCE_AUTO && trim((string) $es->description) === trim((string) $property->description);
    }

    /**
     * The writer's texts written again from the collaborator's description, put back in memory only: autoTranslate then
     * takes the listing as not rewritten yet, rewrites and translates it and saves only its own result; when the AI fails
     * nothing is saved (the quota pauses the AI for an hour). Callers check writerOwnsTexts() first. True when published.
     */
    public static function rewrite(Property $property, string $event): bool
    {
        $original = data_get(ImportedProperty::query()->where('property_id', $property->getKey())->value('data'), 'description');
        if (! is_string($original) || blank($original)) {
            return false;
        }
        $property->description = $original;
        try {
            if (in_array('es', PropertyTextWriter::make()->autoTranslate($property), true)) {
                Collaborator::log($property, $event, ['municipio' => $property->city?->name, 'zona' => $property->district?->name, 'tipo' => $property->property_type]);

                return true;
            }
        } catch (AiQuotaExceeded $e) {
            Cache::put(self::AI_PAUSED, true, now()->addHour());
            Collaborator::log($property, 'publicacion_automatica_pendiente', ['motivo' => $e->getMessage()]);
        } catch (AiUnavailable $e) {
            Collaborator::log($property, 'publicacion_automatica_pendiente', ['motivo' => $e->getMessage()]);
        } finally {
            $property->refresh();
        }

        return false;
    }

    private static function photosReady(Property $property): bool
    {
        if (PhotoCleanup::query()->where('property_id', $property->getKey())->whereIn('status', [PhotoCleanup::PENDING, PhotoCleanup::PROCESSING])->exists()) {
            return false;
        }
        $row = ImportedProperty::query()->where('property_id', $property->getKey())->first();
        // With «Autoriza a retirar sus marcas de agua» every imported photo counts as marked (the review flag is a cheap
        // check that misses listings); without it, only the photos the check flagged.
        $marked = (bool) CollaboratorImport::query()->where('collaborator_id', $row?->collaborator_id)->value('watermark_removal_allowed')
            || isset($row?->review['fotos']);
        $public = 0;
        foreach (WatermarkRemoval::importedPhotos($property) as $doc) {
            if (data_get($doc->metadata, 'marca_agua_sin_retirar') || PhotoDuplicates::isRepeated($doc)) {
                continue;   // hidden from the catalog
            }
            if ($marked && ! data_get($doc->metadata, 'marca_agua_retirada')) {
                return false;   // still carries the collaborator's mark and is not hidden: wait for its cleanup
            }
            $public++;
        }

        return $public > 0 || MediaDocument::query()->where('property_id', $property->getKey())->where('kind', 'photo')->get()
            ->contains(fn (MediaDocument $d): bool => blank(data_get($d->metadata, 'origen')));   // or a photo of the team
    }

    private static function textsReady(Property $property): bool
    {
        // The collaborator's own wording never goes public: its imported texts go (drafts, or one approved as it came),
        // and its Castilian is rewritten; the writer then fills every language.
        PropertyText::query()->where('property_id', $property->getKey())->where('source', 'importado')->delete();
        if (PropertyTextWriter::importedOriginal($property) !== null) {
            if (Cache::has(self::AI_PAUSED)) {
                return false;   // quota used up a moment ago: not asked again yet
            }
            try {
                PropertyTextWriter::make()->autoTranslate($property);
            } catch (AiQuotaExceeded $e) {
                Cache::put(self::AI_PAUSED, true, now()->addHour());
                Collaborator::log($property, 'publicacion_automatica_pendiente', ['motivo' => $e->getMessage()]);
            } catch (AiUnavailable $e) {
                // Castilian may be rewritten already; missing translations follow once it is public (TranslatePropertyTexts).
                Collaborator::log($property, 'publicacion_automatica_pendiente', ['motivo' => $e->getMessage()]);
            }
            $property->refresh();
        }
        if (PropertyTextWriter::importedOriginal($property) !== null || blank($property->title) || blank($property->description)) {
            Collaborator::log($property, 'publicacion_automatica_pendiente', ['motivo' => 'texto del colaborador sin reescribir']);

            return false;
        }

        return true;
    }
}
