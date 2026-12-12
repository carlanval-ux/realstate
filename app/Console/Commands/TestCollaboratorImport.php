<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Collaborators\Collaborations;
use App\Collaborators\Collaborator;
use App\Collaborators\CollaboratorProperty;
use App\Collaborators\Import\CollaboratorImport;
use App\Collaborators\Import\CollaboratorImports;
use App\Collaborators\Import\ImportedProperty;
use App\Collaborators\Import\ImportHttp;
use App\Collaborators\Import\ImportScope;
use App\Collaborators\Import\ListingAi;
use App\Collaborators\Import\PhotoCleanup;
use App\Collaborators\Import\PhotoDuplicates;
use App\Ai\Contracts\TextCompleter;
use App\Collaborators\Import\AutoPublish;
use App\Collaborators\Import\WatermarkRemoval;
use App\Collaborators\Import\WatermarkTemplate;
use App\Filament\Collaborators\PropertyPhotoCleanups;
use App\Filament\Resources\CollaboratorResource\Pages\EditCollaborator;
use App\Filament\PropertyPortals;
use App\Models\PortalListing;
use App\Models\PropertyText;
use App\Models\User;
use App\Portals\Pisos\PisosConnector;
use App\Portals\Portals;
use App\Filament\Collaborators\PropertyOrigin;
use Liberu\RealEstate\PropertiesFilament\Resources\PropertyResource\Pages\EditProperty;
use Liberu\RealEstate\PropertiesFilament\Resources\PropertyResource\Pages\ListProperties;
use App\Modules\ClartoModules;
use Carbon\CarbonInterval;
use Filament\Facades\Filament;
use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\RealEstate\MediaAndDocuments\Models\MediaDocument;
use Liberu\RealEstate\Properties\Domain\PropertyStatus;
use Liberu\RealEstate\Properties\Models\Property;
use RuntimeException;
use Throwable;

/**
 * «Importación de inmuebles» of collaborators end to end with FICTITIOUS data and SIMULATED sites: local fixtures
 * (database/fixtures/importacion) served through Http::fake — no real third-party site is ever contacted — and a
 * simulated AI. Covers the authorization gate (no request at all without it), Kyero and generic JSON feeds, the web
 * crawl (robots.txt, pause, User-Agent, page cap, JSON-LD → OpenGraph → AI), drafts never in the public catalog,
 * updates that respect staff edits, «retirado» instead of deleting, no owner data, no GoHighLevel. Rolled back.
 *
 *   php artisan clarto:importacion-prueba
 */
final class TestCollaboratorImport extends Command
{
    protected $signature = 'clarto:importacion-prueba';

    protected $description = 'Test the collaborator property importer with local fixtures (simulated sites, database rolled back)';

    private const FEED = 'https://feeds.colaborador-ficticio.test/kyero.xml';

    private const JSON = 'https://feeds.colaborador-ficticio.test/generico.json';

    private const WEB = 'https://web.colaborador-ficticio.test';

    private const IOPAINT = 'http://iopaint.prueba.test:8080';

    /** Fictitious national network with the shape of the real one studied (sitemap, robots.txt, listing state). */
    private const RED = 'https://red-nacional-ficticia.test';

    /** @var array<string, array<string, mixed>> simulated listings of the national network, by reference */
    private array $red = [];

    private string $redSitemap = '';

    private bool $redesign = false;

    private int $pass = 0;

    private int $fail = 0;

    private string $feed = '';

    private int $feedStatus = 200;

    /** @var list<float> */
    private array $slept = [];

    private int $aiCalls = 0;

    private const WAHA = 'http://waha.prueba.test:3000';

    /** @var list<array<string, mixed>> WhatsApps the simulated WAHA received */
    private array $whatsappSent = [];

    /** @var list<int> */
    private array $collaborators = [];

    /** @var list<array{0: int, 1: int}> team id, property id with watermark-removal files on the private disk */
    private array $cleanedProperties = [];

    public function handle(): int
    {
        config(['whatsapp.url' => self::WAHA, 'whatsapp.api_key' => 'clave-prueba', 'whatsapp.session' => 'default', 'mail.default' => 'array']);
        config(['queue.default' => 'sync', 'importacion.web.pausa' => 1, 'importacion.web.max_paginas' => 50, 'ghl.token' => 'token-prueba', 'ghl.api_url' => 'https://ghl.prueba']);
        $this->fakeSites();
        Sleep::fake();
        Sleep::whenFakingSleep(function (CarbonInterval $duration): void {
            $this->slept[] = $duration->totalSeconds;
        });
        $this->fakeAi();
        Http::preventStrayRequests();   // belt and braces: fakeSites() answers every URL, nothing ever reaches the network

        DB::beginTransaction();
        try {
            $this->scenarios();
        } catch (Throwable $e) {
            $this->check('sin excepciones inesperadas', false, $e::class.': '.$e->getMessage().' @ '.basename($e->getFile()).':'.$e->getLine());
        } finally {
            DB::rollBack();
            $public = Storage::disk('public');
            foreach ($this->collaborators as $id) {
                $public->deleteDirectory('inmuebles/importados/'.$id);
            }
            foreach (['inmuebles/importados', 'inmuebles'] as $dir) {   // leave no empty folders behind (never touches real files)
                if ($public->exists($dir) && $public->allFiles($dir) === [] && $public->allDirectories($dir) === []) {
                    $public->deleteDirectory($dir);
                }
            }
            $private = Storage::disk('local');
            foreach ($this->collaborators as $id) {
                $private->deleteDirectory('marcas-agua/plantillas/'.$id);   // fictitious collaborators only
            }
            if ($private->exists('marcas-agua/plantillas') && $private->allFiles('marcas-agua/plantillas') === []) {
                $private->deleteDirectory('marcas-agua/plantillas');
            }
            foreach ($this->cleanedProperties as [$teamId, $propertyId]) {
                $private->deleteDirectory("marcas-agua/{$teamId}/{$propertyId}");
                foreach (["marcas-agua/{$teamId}", 'marcas-agua'] as $dir) {
                    if ($private->exists($dir) && $private->allFiles($dir) === [] && $private->allDirectories($dir) === []) {
                        $private->deleteDirectory($dir);
                    }
                }
            }
            auth()->guard('web')->logout();
        }

        $this->line(sprintf('RESULT: %d passed, %d failed (sites and AI simulated; database rolled back)', $this->pass, $this->fail));

        return $this->fail === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function scenarios(): void
    {
        $team = Team::query()->oldest()->firstOrFail();
        $teamId = (int) $team->getKey();
        $staff = User::query()->findOrFail($team->user_id);
        $staff->forceFill(['current_team_id' => $teamId]);
        $this->actAs($staff);
        ClartoModules::enable(Collaborations::MODULE);
        $tag = Str::upper(Str::random(5));
        $propertiesBefore = Property::withTrashed()->count();

        $inmo = $this->collaborator($teamId, $staff, "Inmo Ficticia Importaciones {$tag} SL");
        $this->feed = $this->fixture('kyero.xml');

        // 1. The gate: configured but without written authorization → nothing runs, not one request.
        $import = CollaboratorImport::query()->create(['team_id' => $teamId, 'collaborator_id' => $inmo->id, 'source' => 'feed', 'feed_url' => self::FEED, 'feed_format' => 'kyero']);
        $requests = $this->requests();
        $r = CollaboratorImports::run($import);
        $this->check('sin autorización por escrito: no se ejecuta (estado «sin_autorizacion»)', ! $r['ok'] && $r['status'] === 'sin_autorizacion' && $import->refresh()->last_status === 'sin_autorizacion', json_encode($r));
        $import->forceFill(['requested_at' => now()])->save();
        // Only this test's import may be due: real collaborators' imports in the copied database (Grocasa since
        // 01/12/2026) are parked inside the rolled-back transaction, so runDue() never picks them up here.
        CollaboratorImport::query()->whereKeyNot($import->getKey())->update(['schedule' => 'manual', 'requested_at' => null]);
        CollaboratorImports::runDue(daily: false);
        CollaboratorImports::runDue(daily: true);
        $this->check('ni manual («Importar ahora») ni programada: cero peticiones HTTP y ningún inmueble creado', $this->requests() === $requests
            && Property::withTrashed()->count() === $propertiesBefore && $import->refresh()->requested_at === null);
        $this->check('la ficha explica el motivo (aún no hay acuerdos firmados con colaboradores)', str_contains(__('importacion.gate.none_signed'), 'ningún acuerdo firmado')
            && str_contains(__('importacion.gate.refused'), 'autorización por escrito'));

        // 2. Settings saved from the collaborator's record (relationship section) — authorization date included.
        Filament::setCurrentPanel('admin');
        Filament::setTenant($team, isQuiet: true);
        $form = \Livewire\Livewire::test(EditCollaborator::class, ['record' => $inmo->id]);
        $form->set('data.import.source', 'feed')->set('data.import.feed_url', self::FEED)->set('data.import.feed_format', 'kyero')
            ->set('data.import.schedule', 'diario')->set('data.import.authorized_at', now()->subDay()->toDateString())->call('save');
        $import->refresh();
        $this->check('la sección «Importación de inmuebles» de la ficha guarda origen, formato, programación y fecha de autorización',
            $import->source === 'feed' && $import->feed_format === 'kyero' && $import->schedule === 'diario' && $import->isAuthorized(),
            json_encode($form->errors()->toArray()).' '.json_encode($import->only(['source', 'feed_format', 'authorized_at'])));
        $before = $inmo->refresh()->portals;
        \Livewire\Livewire::test(EditCollaborator::class, ['record' => $inmo->id])->set('data.portals', ['pisos'])->call('save');
        $saved = $inmo->refresh()->portals;
        $inmo->forceFill(['portals' => null])->save();
        $html = (string) \Livewire\Livewire::test(EditCollaborator::class, ['record' => $inmo->id])->html();
        $this->check('pestaña «Portales» de la ficha: todos los portales vinculados (pisos.com), ninguno marcado por defecto, y se guarda lo que marque el equipo',
            blank($before) && $saved === ['pisos'] && str_contains($html, e(__('portales.tab.title'))) && str_contains($html, 'pisos.com') && str_contains($html, e(__('portales.tab.field'))),
            json_encode([$before, $saved]));
        $this->check('la ficha muestra la sección, la explicación de la autorización y «Importar ahora»', str_contains($html, e(__('importacion.section')))
            && str_contains($html, e(__('importacion.gate.title'))) && str_contains($html, e(__('importacion.actions.now'))));
        $form = \Livewire\Livewire::test(EditCollaborator::class, ['record' => $inmo->id])
            ->set('data.import.detail_mapping', ['fila' => ['etiqueta' => 'Solárium', 'campo' => 'terraza']])->call('save');
        $this->check('«Campos del colaborador» en su ficha: lista de campos sin correspondencia y la tabla de correspondencias, que se guarda',
            $form->errors()->isEmpty() && array_values((array) $import->refresh()->detail_mapping) === [['etiqueta' => 'Solárium', 'campo' => 'terraza']]
            && str_contains($html, e(__('importacion.fields.detail_mapping'))) && str_contains($html, e(__('importacion.fields.unmapped_none'))),
            json_encode([$form->errors()->toArray(), $import->detail_mapping], JSON_UNESCAPED_UNICODE));
        $import->forceFill(['detail_mapping' => null])->save();

        // 3. Kyero feed, authorized: drafts, linked to the collaborator, marked with their source, photos downloaded.
        $r = CollaboratorImports::run($import);
        $rows = ImportedProperty::query()->where('collaborator_id', $inmo->id)->get()->keyBy('external_ref');
        $a = Property::query()->find($rows['FIC-A1']->property_id ?? 0);
        $b = Property::query()->find($rows['FIC-B2']->property_id ?? 0);
        $c = Property::query()->find($rows['FIC-C3']->property_id ?? 0);
        $this->check('feed Kyero: 3 inmuebles nuevos, estado correcto', $r['status'] === 'ok' && $r['counts']['nuevos'] === 3 && $a && $b && $c, json_encode($r));
        $ids = array_filter([$a?->id, $b?->id, $c?->id]);
        $this->check('entran como borrador: ninguno en el catálogo público (/api/v1/catalogo) por defecto',
            Property::query()->whereKey($ids)->whereIn('status', array_keys(config('catalogo.estados_publicos')))->count() === 0
            && Property::query()->whereKey($ids)->where('status', 'draft')->count() === 3);
        $this->check('vinculados al colaborador («aportado», sin avisos) y marcados con su origen',
            CollaboratorProperty::query()->where('collaborator_id', $inmo->id)->where('relation', 'aportado')->whereIn('property_id', $ids)->count() === 3
            && $rows->every(fn (ImportedProperty $row): bool => $row->source === 'feed' && $row->status === 'activo')
            && str_contains((string) $a?->internal_notes, $inmo->name) && str_contains((string) $a?->internal_notes, 'FIC-A1')
            && DB::table('clarto_collaborator_notices')->where('collaborator_id', $inmo->id)->count() === 0);
        $this->check('campos: precio, operación, tipo, m², habitaciones, baños, municipio/zona',
            (float) $a?->price === 250000.0 && $a?->deal_type?->value === 'sale' && $a?->property_type === 'villa' && (float) $a?->area_sqft === 180.0
            && $a?->bedrooms === 4 && $a?->bathrooms === 3 && $a?->address === 'Urbanización Inventada, Pueblo Ficticio'
            && $b?->deal_type?->value === 'rent' && $b?->property_type === 'apartment' && $c?->property_type === 'townhouse',
            json_encode($a?->only(['price', 'deal_type', 'property_type', 'area_sqft', 'address', 'title'])));
        $photos = MediaDocument::query()->whereIn('property_id', $ids)->where('kind', 'photo')->get();
        $aPhotos = $this->origins($a, 'photo');
        $expected = array_map(fn (int $i) => "https://img.colaborador-ficticio.test/fic-a1-{$i}.jpg", [1, 2, 3, 4, 5, 6, 8, 9, 10, 11, 12, 13]);
        $this->check('TODAS las fotos (12 + 1) descargadas al disco público, en el orden del anuncio; la primera es la portada', $photos->count() === 13
            && $aPhotos === $expected && $photos->every(fn (MediaDocument $d): bool => Storage::disk('public')->exists($d->path) && str_starts_with($d->path, 'inmuebles/importados/'.$inmo->id.'/')),
            json_encode($aPhotos));
        $this->check('planos, vídeos; la visita virtual del colaborador queda en «otros datos» (no se publica)', count($this->origins($a, 'floorplan')) === 1
            && str_ends_with((string) MediaDocument::query()->where('property_id', $a?->id)->where('kind', 'floorplan')->value('path'), '.pdf')
            && $this->origins($a, 'video') === ['https://www.youtube.com/watch?v=ficticio01'] && $a?->virtual_tour_url === null && ($rows['FIC-A1']->refresh()->extra[__('importacion.extra.tour')] ?? []) === ['https://my.matterport.com/show/?m=ficticio01']);
        $features = (array) $a?->features;
        $this->check('toda la información: características, certificado energético, año, comunidad, CP, coordenadas',
            array_diff(['Ascensor', 'Garaje', 'Trastero', 'Piscina', 'Terraza', 'Aire acondicionado', 'Calefacción', 'Amueblado', 'Barbacoa'], $features) === []
            && $a?->has_parking === true && $a?->energy_rating === 'E' && ($a?->epc['calificacion_emisiones'] ?? null) === 'F' && (float) ($a?->epc['consumo_kwh_m2_ano'] ?? 0) === 120.5
            && (float) ($a?->epc['emisiones_kg_co2_m2_ano'] ?? 0) === 25.0 && (int) $a?->year_built === 1998 && (float) $a?->service_charge === 60.0
            && $a?->postal_code === '03999' && round((float) $a?->latitude, 4) === 38.1234 && $a?->title === 'Chalet ficticio con piscina',
            json_encode($a?->only(['features', 'energy_rating', 'epc', 'year_built', 'service_charge', 'postal_code', 'latitude', 'title']), JSON_UNESCAPED_UNICODE));
        $extra = $rows['FIC-A1']->refresh()->extra ?? [];
        $this->check('lo que Liberu no tiene va a «otros datos»: útil, parcela, planta, orientación, estado, IBI, calefacción, alemán',
            ($extra['Superficie útil'] ?? '') === '150 m²' && ($extra['Superficie de parcela'] ?? '') === '800 m²' && ($extra['Planta'] ?? '') === '3ª'
            && ($extra['Orientación'] ?? '') === 'Sur' && ($extra['Estado de conservación'] ?? '') === 'Buen estado' && ($extra['IBI'] ?? '') === '420,00 €/año'
            && ($extra['Heating type'] ?? '') === 'Gas natural' && str_contains((string) ($extra['Descripciones en otros idiomas']['de'] ?? ''), 'Fiktive Villa'),
            json_encode($extra, JSON_UNESCAPED_UNICODE));
        $details = (array) $a?->characteristics;
        $this->check('«Detalles» del inmueble rellenos con lo que trae el feed (tipo, útil, parcela, planta, orientación, estado, amueblado, energía, certificado), sin inventar el resto',
            ($details['tipologia'] ?? null) === 'chalet_independiente' && (float) ($details['superficie_util'] ?? 0) === 150.0 && (float) ($details['superficie_parcela'] ?? 0) === 800.0
            && ($details['planta'] ?? null) === '3' && ($details['orientacion'] ?? null) === ['sur'] && ($details['estado'] ?? null) === 'buen_estado'
            && ($details['amueblado'] ?? null) === 'amueblado' && ($details['energia_fuente'] ?? null) === ['gas_natural'] && ($details['certificado'] ?? null) === 'si'
            && ! array_key_exists('cocina', $details) && ! array_key_exists('calefaccion', $details), json_encode($details, JSON_UNESCAPED_UNICODE));
        $en = PropertyText::query()->where('property_id', $a?->id)->where('locale', 'en')->first();
        $this->check('descripción en cada idioma: inglés como traducción en BORRADOR (la web solo lee aprobadas)', $en?->status === PropertyText::DRAFT
            && $en?->title === 'Fictitious villa with pool' && str_contains((string) $en?->description, 'Fictitious villa') && ! str_contains((string) $en?->description, '600 123 456'));
        $this->check('«otros datos» visibles en la pestaña «Colaboradores» de la ficha del inmueble', $this->propertyPage($a, $team, ['Datos importados del colaborador', 'Superficie útil', '150 m²', 'Gas natural']));
        $this->check('una foto que apunta a una dirección interna (169.254…) no se pide ni se guarda',
            Http::recorded(fn (ClientRequest $q): bool => str_contains($q->url(), '169.254'))->isEmpty() && ! isset($rows['FIC-A1']->photos['http://169.254.169.254/latest/meta-data/foto.jpg']));
        $all = json_encode([Property::query()->whereKey($ids)->get()->toArray(), ImportedProperty::query()->where('collaborator_id', $inmo->id)->get()->toArray(),
            PropertyText::query()->whereIn('property_id', $ids)->get()->toArray()], JSON_UNESCAPED_UNICODE);
        $this->check('ningún dato personal: ni el propietario ni los teléfonos/correos de la descripción', ! str_contains($all, 'Propietario Ficticio')
            && ! str_contains($all, '611 222 333') && ! str_contains($all, '600 123 456') && ! str_contains($all, 'propietario.uno@') && ! str_contains($all, 'Agencia Ficticia Feed')
            && str_contains((string) $a?->description, '250.000 €'), Str::limit((string) $a?->description, 200));
        $this->check('cambios registrados (auditoría de colaboradores)', DB::table('activity_log')->where('log_name', 'colaboradores')->where('event', 'importado')
            ->whereIn('subject_id', $ids)->count() === 3);

        // 4. Same feed again: nothing changes, no photo downloaded twice.
        $photoRequests = $this->requests('img.colaborador-ficticio.test');
        $r = CollaboratorImports::run($import);
        $this->check('segunda lectura igual: 3 sin cambios, ninguna foto descargada de nuevo', $r['counts']['sin_cambios'] === 3 && $r['counts']['nuevos'] === 0
            && $this->requests('img.colaborador-ficticio.test') === $photoRequests, json_encode($r['counts']));

        // 4b. The source changes its gallery: a new cover, photo 3 gone. Staff's own upload stays, after the source's.
        MediaDocument::query()->create(['team_id' => $teamId, 'property_id' => $a->id, 'kind' => 'photo', 'path' => 'inmuebles/subida-del-equipo.jpg', 'title' => 'Foto del equipo', 'sort_order' => 99]);
        $first = '<image id="1"><url>https://img.colaborador-ficticio.test/fic-a1-1.jpg';
        $this->feed = str_replace(['<image id="3"><url>https://img.colaborador-ficticio.test/fic-a1-3.jpg</url></image>', $first],
            ['', '<image id="0"><url>https://img.colaborador-ficticio.test/fic-a1-nueva.jpg</url></image>'.$first], $this->fixture('kyero.xml'));
        $before = $this->requests('img.colaborador-ficticio.test');
        $r = CollaboratorImports::run($import);
        $order = MediaDocument::query()->where('property_id', $a->id)->where('kind', 'photo')->orderBy('sort_order')->get();
        $originsNow = $this->origins($a, 'photo');
        $this->check('resincronizar fotos: añade la nueva (portada), quita la que ya no está, no duplica, conserva la del equipo al final',
            $r['counts']['fotos'] === 1 && $r['counts']['fotos_quitadas'] === 1 && $this->requests('img.colaborador-ficticio.test') === $before + 1
            && ($originsNow[0] ?? '') === 'https://img.colaborador-ficticio.test/fic-a1-nueva.jpg' && ! in_array('https://img.colaborador-ficticio.test/fic-a1-3.jpg', $originsNow, true)
            && count($originsNow) === 12 && count(array_unique($originsNow)) === 12 && $order->count() === 13 && $order->last()?->path === 'inmuebles/subida-del-equipo.jpg'
            && $order->pluck('sort_order')->all() === range(1, 13), json_encode($r['counts']).' '.json_encode($originsNow));

        // 4c. The team deletes an imported photo in the panel: the next import does not bring it back.
        $deleted = MediaDocument::query()->where('property_id', $a->id)->where('metadata->origen', 'https://img.colaborador-ficticio.test/fic-a1-2.jpg')->first();
        $deleted?->delete();
        $before = $this->requests('img.colaborador-ficticio.test');
        $r = CollaboratorImports::run($import);
        $originsNow = $this->origins($a, 'photo');
        $this->check('foto borrada por el equipo: la siguiente importación no la vuelve a descargar ni a poner',
            $deleted !== null && $r['counts']['fotos'] === 0 && $this->requests('img.colaborador-ficticio.test') === $before
            && ! in_array('https://img.colaborador-ficticio.test/fic-a1-2.jpg', $originsNow, true) && count($originsNow) === 11, json_encode($r['counts']).' '.json_encode($originsNow));
        $deleted?->restore();

        // 5. Staff edits the title of A; the source changes A's price and drops B.
        $a->forceFill(['title' => 'Título revisado por el equipo', 'characteristics' => ['cocina' => 'office', 'planta' => '4'] + (array) $a->characteristics])->save();
        $this->feed = str_replace(['<price>250000</price>', '<ref>FIC-B2</ref>', '<orientation>Sur</orientation>'], ['<price>239000</price>', '<ref>FIC-B2-NO</ref>', '<orientation>Noreste</orientation>'], $this->fixture('kyero.xml'));
        $this->feed = (string) preg_replace('~<property>\s*<id>102</id>.*?</property>~s', '', $this->feed);
        $r = CollaboratorImports::run($import);
        $a->refresh();
        $b->refresh();
        $this->check('cambio en origen: se actualiza el precio y se respeta el título editado por el equipo', (float) $a->price === 239000.0 && $a->title === 'Título revisado por el equipo'
            && $r['counts']['actualizados'] === 1, json_encode($r['counts']));
        $this->check('«Detalles»: se actualiza solo lo que cambió en el origen (orientación) y se respetan los del equipo (cocina, planta)',
            ($a->characteristics['orientacion'] ?? null) === ['noreste'] && ($a->characteristics['cocina'] ?? null) === 'office' && ($a->characteristics['planta'] ?? null) === '4'
            && (float) ($a->characteristics['superficie_parcela'] ?? 0) === 800.0, json_encode($a->characteristics));
        $this->check('anuncio desaparecido: «retirado» (inmueble retirado, nunca borrado)', $r['counts']['retirados'] === 1 && ImportedProperty::query()->find($rows['FIC-B2']->id)?->status === 'retirado'
            && $b->status?->value === 'withdrawn' && ! $b->trashed() && Property::withTrashed()->whereKey($ids)->whereNotNull('deleted_at')->count() === 0);
        $this->check('el cambio queda en la auditoría con valor anterior y nuevo', DB::table('activity_log')->where('event', 'importacion_actualizado')->where('subject_id', $a->id)
            ->get()->contains(fn ($log): bool => str_contains((string) $log->properties, '239000')) && DB::table('activity_log')->where('event', 'importacion_retirado')->where('subject_id', $b->id)->exists());

        // 6. Safety: a broken or empty read retires nothing; a published property stays published.
        $c->forceFill(['status' => 'available'])->save();
        $this->feedStatus = 500;
        $r = CollaboratorImports::run($import);
        $this->feedStatus = 200;
        $this->feed = '<?xml version="1.0"?><root><kyero><feed_version>3</feed_version></kyero></root>';
        $r2 = CollaboratorImports::run($import);
        $this->check('feed caído (500) o vacío: estado «error»/«parcial» y no se retira nada', $r['status'] === 'error' && $r2['counts']['retirados'] === 0
            && $c->refresh()->status?->value === 'available' && ImportedProperty::query()->where('collaborator_id', $inmo->id)->where('status', 'activo')->count() === 2, $r['status'].' '.json_encode($r2));
        $this->check('publicar sigue siendo decisión manual del equipo (el que el equipo publicó sigue publicado)', $c->status?->value === 'available');

        // 7. B comes back: reactivated as a draft (never straight to the public catalog).
        $this->feed = $this->fixture('kyero.xml');
        $r = CollaboratorImports::run($import);
        $this->check('anuncio que reaparece: vuelve a «activo» como borrador', ImportedProperty::query()->find($rows['FIC-B2']->id)?->status === 'activo'
            && $b->refresh()->status?->value === 'draft', json_encode($r['counts']));

        // 8. Generic JSON feed with field mapping (second collaborator).
        $gen = $this->collaborator($teamId, $staff, 'Inmobiliaria Ejemplo Costa SL');
        $jsonImport = CollaboratorImport::query()->create(['team_id' => $teamId, 'collaborator_id' => $gen->id, 'source' => 'feed', 'feed_url' => self::JSON, 'feed_format' => 'json',
            'authorized_at' => now()->subDays(3), 'feed_mapping' => ['elementos' => 'datos.anuncios', 'referencia' => 'codigo', 'precio' => 'importe', 'operacion' => 'modalidad',
                'tipo' => 'clase', 'm2' => 'detalle.superficie', 'habitaciones' => 'detalle.dormitorios', 'banos' => 'detalle.aseos', 'municipio' => 'localidad',
                'zona' => 'barrio', 'titulo' => 'titulo', 'descripcion' => 'texto', 'fotos' => 'galeria']]);
        $r = CollaboratorImports::run($jsonImport);
        $g1 = Property::query()->find(ImportedProperty::query()->where('collaborator_id', $gen->id)->where('external_ref', 'GEN-1')->value('property_id'));
        $g2 = Property::query()->find(ImportedProperty::query()->where('collaborator_id', $gen->id)->where('external_ref', 'GEN-2')->value('property_id'));
        $this->check('feed JSON genérico con correspondencia: «189.500 €», «92,5 m²», ático→piso, alquiler de local', $r['counts']['nuevos'] === 2
            && (float) $g1?->price === 189500.0 && (float) $g1?->area_sqft === 92.5 && $g1?->property_type === 'apartment' && $g1?->bedrooms === 3
            && (float) $g2?->price === 1200.0 && $g2?->deal_type?->value === 'rent' && $g2?->property_type === 'commercial'
            && MediaDocument::query()->where('property_id', $g1?->id)->where('kind', 'photo')->count() === 1
            && ! str_contains((string) json_encode($g1?->toArray(), JSON_UNESCAPED_UNICODE), 'Propietaria Ficticia'), json_encode($r));
        $gExtra = ImportedProperty::query()->where('collaborator_id', $gen->id)->where('external_ref', 'GEN-1')->value('extra');
        $gExtra = is_string($gExtra) ? json_decode($gExtra, true) : (array) $gExtra;
        $this->check('feed genérico: los campos sin correspondencia también se leen (planta, año, comunidad, certificado, extras, «Vistas»), sin el contacto',
            (int) $g1?->year_built === 1975 && (float) $g1?->service_charge === 80.0 && $g1?->energy_rating === 'C'
            && array_diff(['Ascensor', 'Terraza', 'Portero'], (array) $g1?->features) === [] && ($gExtra['Planta'] ?? '') === '4ª' && ($gExtra['Vistas'] ?? '') === 'Despejadas'
            && ! str_contains((string) json_encode($gExtra, JSON_UNESCAPED_UNICODE), '622 333 444'), json_encode([$g1?->only(['year_built', 'service_charge', 'energy_rating', 'features']), $gExtra], JSON_UNESCAPED_UNICODE));

        // 9. Website mode: sitemap, robots.txt, pause, User-Agent, JSON-LD → OpenGraph → AI.
        $web = $this->collaborator($teamId, $staff, "Web Ficticia {$tag}");
        $webImport = CollaboratorImport::query()->create(['team_id' => $teamId, 'collaborator_id' => $web->id, 'source' => 'web', 'web_url' => self::WEB.'/sitemap.xml',
            'web_pattern' => '/*inmueble/*', 'authorized_at' => now()->subDays(2), 'schedule' => 'manual']);
        $this->slept = [];
        $this->aiCalls = 0;
        $before = Http::recorded()->count();
        $r = CollaboratorImports::run($webImport);
        $webRequests = Http::recorded()->slice($before)->values();
        $webRows = ImportedProperty::query()->where('collaborator_id', $web->id)->get();
        $w1 = Property::query()->find($webRows->first(fn ($row) => str_ends_with((string) $row->source_url, 'fic-web-1'))?->property_id);
        $w2 = Property::query()->find($webRows->first(fn ($row) => str_ends_with((string) $row->source_url, 'fic-web-2'))?->property_id);
        $this->check('web: 2 fichas importadas desde el sitemap, marcadas «web»', $r['status'] === 'ok' && $r['counts']['nuevos'] === 2 && $webRows->every(fn ($row) => $row->source === 'web'), json_encode($r));
        $this->check('robots.txt respetado: /privado/ nunca se pide; tampoco otra web ni páginas fuera del patrón',
            $webRequests->every(fn (array $pair): bool => ! str_contains($pair[0]->url(), '/privado/') && ! str_contains($pair[0]->url(), 'otra-web-ficticia') && ! str_ends_with($pair[0]->url(), '/contacto'))
            && $webRequests->contains(fn (array $pair): bool => str_ends_with($pair[0]->url(), '/robots.txt')));
        $this->check('User-Agent que identifica a CLARTO en todas las peticiones', $webRequests->isNotEmpty()
            && $webRequests->every(fn (array $pair): bool => str_contains($pair[0]->header('User-Agent')[0] ?? '', 'ClartoBot')));
        $pages = $webRequests->filter(fn (array $pair): bool => str_starts_with($pair[0]->url(), self::WEB) && ! str_contains($pair[0]->url(), '/fotos/'))->count();
        $this->check('una petición cada pocos segundos (Crawl-delay 2 s de robots.txt > pausa 1 s)', count(array_filter($this->slept, fn (float $s): bool => $s >= 2.0)) >= $pages - 1,
            'pausas '.json_encode($this->slept).' páginas '.$pages);
        $this->check('JSON-LD primero: precio, m², habitaciones, año, dirección publicada, CP; sin datos de la agencia ni del propietario; sin IA para esa ficha',
            (float) $w1?->price === 215000.0 && (float) $w1?->area_sqft === 88.0 && $w1?->bedrooms === 3 && $w1?->property_type === 'apartment' && $w1?->deal_type?->value === 'sale'
            && $w1?->address === 'Calle Ficticia del Anuncio 7, Ciudad Imaginaria' && $w1?->postal_code === '46999' && (int) $w1?->year_built === 2004
            && $w1?->title === 'Piso ficticio luminoso' && ! str_contains((string) $w1?->description, '611 000 111'),
            json_encode($w1?->only(['price', 'area_sqft', 'title', 'address', 'postal_code', 'year_built']), JSON_UNESCAPED_UNICODE));
        $web1 = '/fotos/originales/web-1-';
        $this->check('web: TODAS las fotos de la galería a su mayor tamaño (original, zoom o srcset 1920w), en orden, sin miniaturas, logo, iconos ni otros inmuebles',
            $this->origins($w1, 'photo') === [self::WEB.$web1.'a.jpg', self::WEB.$web1.'b.jpg', self::WEB.$web1.'c.jpg', self::WEB.'/fotos/grandes/web-1-d-1920x1280.jpg'],
            json_encode($this->origins($w1, 'photo')));
        $this->check('web: plano y vídeo; la visita virtual del colaborador no se publica', $this->origins($w1, 'floorplan') === [self::WEB.'/fotos/plano-web-1.jpg']
            && $this->origins($w1, 'video') === ['https://www.youtube.com/embed/ficticio02'] && $w1?->virtual_tour_url === null && ($webRows->firstWhere('property_id', $w1?->id)?->extra[__('importacion.extra.tour')] ?? []) === ['https://my.matterport.com/show/?m=ficticio02']);
        $wExtra = $webRows->firstWhere('property_id', $w1?->id)?->extra ?? [];
        $this->check('web: características y tabla de datos (planta, orientación, útil, comunidad, IBI, certificado, consumo, emisiones, carpintería)',
            array_diff(['Piscina', 'Ascensor', 'Trastero', 'Calefacción'], (array) $w1?->features) === [] && ! in_array('Jardín', (array) $w1?->features, true)
            && ! in_array('Amueblado', (array) $w1?->features, true) && $w1?->energy_rating === 'D' && (float) ($w1?->epc['consumo_kwh_m2_ano'] ?? 0) === 95.0
            && (float) ($w1?->epc['emisiones_kg_co2_m2_ano'] ?? 0) === 20.0 && (float) $w1?->service_charge === 45.0
            && ($wExtra['Planta'] ?? '') === '2ª' && ($wExtra['Orientación'] ?? '') === 'Este' && ($wExtra['Superficie útil'] ?? '') === '75 m²'
            && ($wExtra['IBI'] ?? '') === '300,00 €/año' && ($wExtra['Carpintería exterior'] ?? '') === 'Aluminio con climalit',
            json_encode([$w1?->only(['features', 'energy_rating', 'epc', 'service_charge']), $wExtra], JSON_UNESCAPED_UNICODE));
        $wDetails = (array) $w1?->characteristics;
        $this->check('web: la tabla de datos rellena los «Detalles» (planta, orientación, útil, carpintería de aluminio con doble acristalamiento)',
            ($wDetails['planta'] ?? null) === '2' && ($wDetails['orientacion'] ?? null) === ['este'] && (float) ($wDetails['superficie_util'] ?? 0) === 75.0
            && ($wDetails['carpinteria'] ?? null) === 'aluminio' && ($wDetails['acristalamiento'] ?? null) === 'doble', json_encode($wDetails, JSON_UNESCAPED_UNICODE));
        $wEn = PropertyText::query()->where('property_id', $w1?->id)->where('locale', 'en')->first();
        $wAll = json_encode([$w1?->toArray(), $wExtra, $wEn?->toArray()], JSON_UNESCAPED_UNICODE);
        $this->check('web: versión en inglés (hreflang) como borrador; nada del propietario ni de la agencia', $wEn?->status === PropertyText::DRAFT
            && str_contains((string) $wEn?->description, 'Fictitious renovated flat') && ! str_contains($wAll, 'Propietaria Ficticia Web') && ! str_contains($wAll, '600 999 111')
            && ! str_contains($wAll, '622 111 000') && ! str_contains($wAll, 'Calle de la Agencia') && ! str_contains($wAll, '600 777 888'), Str::limit($wAll, 600));
        $this->check('solo OpenGraph: el resto lo completa la IA (simulada) — 1 sola llamada', $this->aiCalls === 1 && (float) $w2?->price === 340000.0
            && $w2?->property_type === 'house' && $w2?->bedrooms === 4 && $w2?->address === 'Zona Norte Ficticia, Pueblo Ficticio' && $w2?->title === 'Casa ficticia con jardín',
            'IA '.$this->aiCalls.' '.json_encode($w2?->only(['price', 'property_type', 'address'])));
        // Generic, not per collaborator (owner, 02/12/2026: «vendrán más»): usual names through the common dictionary,
        // the rest listed as «Campos sin correspondencia» until staff assign them in the collaborator's «Importación».
        $dictionary = \App\Support\PropertyDetails::fromListing(['otros' => ['Aire acond.' => 'Sí', 'A/A' => 'Sí', 'Ascensor' => 'No', 'Piscina comunit.' => 'Sí',
            '1ª línea de mar' => 'No', 'Condición' => 'Segunda mano', 'Tipo de vía' => 'Avenida', 'Garaje' => 'Sí', 'Plazas de garaje' => '2'], 'caracteristicas' => ['Lift', 'Trastero']]);
        $this->check('diccionario común: «Aire acond.», «A/A», «Piscina comunit.», «1ª línea de mar», «Condición: Segunda mano»… sin nada por colaborador; «Lift» en la lista de extras = ascensor «Sí» salvo que el anuncio diga «No»',
            $dictionary == ['estado' => 'segunda_mano', 'garajes' => 2, 'ascensor' => 'no', 'aire_acondicionado' => 'si', 'parking' => 'si', 'tipo_via' => 'avenida',
                'primera_linea_mar' => 'no', 'piscina_comunitaria' => 'si', 'trastero' => 'si'], json_encode($dictionary, JSON_UNESCAPED_UNICODE));
        $unmapped = CollaboratorImports::unmapped($webImport);
        $this->check('campos sin correspondencia: «Equipamiento de frío» aparece con los inmuebles que lo traen; nunca lo que ya entra en un campo ni las filas propias del importador',
            ($unmapped['Equipamiento de frío'] ?? null) === 1 && ! array_intersect_key($unmapped, array_flip(['Carpintería exterior', 'Planta', 'Orientación', 'IBI', __('importacion.extra.reference'), __('importacion.extra.url')]))
            && ! isset($wDetails['aire_acondicionado']), json_encode($unmapped, JSON_UNESCAPED_UNICODE));
        $webImport->update(['detail_mapping' => [['etiqueta' => 'Equipamiento de frío', 'campo' => 'aire_acondicionado'], ['etiqueta' => 'Inventado', 'campo' => 'bedrooms']]]);
        CollaboratorImports::run($webImport->refresh());
        $this->check('tras asignarlo en el colaborador, la siguiente importación lo vuelca en «Detalles» (aire acondicionado: Sí) y deja de salir sin correspondencia; un campo no asignable se ignora',
            (((array) $w1?->refresh()->characteristics)['aire_acondicionado'] ?? null) === 'si' && ! isset(CollaboratorImports::unmapped($webImport)['Equipamiento de frío'])
            && \App\Support\PropertyDetails::correspondences($webImport->detail_mapping) === ['equipamiento de frio' => 'aire_acondicionado'],
            json_encode([$w1?->characteristics, CollaboratorImports::unmapped($webImport)], JSON_UNESCAPED_UNICODE));
        config(['importacion.web.max_paginas' => 3]);
        $r = CollaboratorImports::run($webImport);
        config(['importacion.web.max_paginas' => 50]);
        $this->check('límite de páginas por ejecución: se para, queda «parcial» y no retira nada', $r['status'] === 'parcial' && $r['counts']['paginas'] <= 3 && $r['counts']['retirados'] === 0
            && ImportedProperty::query()->where('collaborator_id', $web->id)->where('status', 'activo')->count() === 2, json_encode($r));

        // 10. White label (owner, 22/11/2026): staff see whose it is; clarto.es sees a CLARTO property and nothing else.
        $this->whiteLabel($team, $teamId, $staff, $inmo, $gen, $a, $w1, $w2, $g1);

        $r = CollaboratorImports::run($import->refresh());
        $aPhotosNow = WatermarkRemoval::importedPhotos($a);
        $this->check('reimportar no deshace la limpieza aprobada ni vuelve a descargar las fotos', $r['counts']['fotos'] === 0 && $aPhotosNow->count() === 12
            && $aPhotosNow->every(fn (MediaDocument $d): bool => str_ends_with((string) $d->path, '-limpia.png')), json_encode($r['counts']));

        // 11. National network that only authorizes one zone (Grocasa: Sagunto), CLARTO's mark on the public photos.
        $this->zone($teamId, $staff, $tag);

        // 11b. Repeated photos are never published (owner, 02/12/2026).
        $this->repeatedPhotos($teamId, $staff, $tag);

        // 12. Guards and wiring.
        $blocked = collect(['http://127.0.0.1/feed.xml', 'http://localhost/x', 'file:///etc/passwd', 'http://10.0.0.5/x', 'gopher://x.test/'])
            ->every(function (string $url): bool {
                try {
                    ImportHttp::assertSafe($url);

                    return false;
                } catch (RuntimeException) {
                    return true;
                }
            });
        $this->check('nunca a direcciones internas ni esquemas raros (127.0.0.1, localhost, 10.x, file:, gopher:)', $blocked);
        $events = collect(app(Schedule::class)->events())->map(fn ($e) => (string) $e->command)->implode("\n");
        $this->check('programado: diaria a las 05:30 y «Importar ahora» cada minuto (solo si hay solicitudes)', str_contains($events, 'clarto:importar-colaboradores --diario')
            && substr_count($events, 'clarto:importar-colaboradores') === 2);
        $inmo->forceFill(['status' => Collaborator::INACTIVE])->save();
        $before = $this->requests();
        $r = CollaboratorImports::run($import->refresh());
        $this->check('colaborador dado de baja: no se importa', $r['status'] === 'error' && $this->requests() === $before);
        $this->check('nada sale hacia GoHighLevel', Http::recorded(fn (ClientRequest $q): bool => str_starts_with($q->url(), 'https://ghl.prueba') || str_contains($q->url(), 'leadconnectorhq'))->isEmpty());
        $this->check('todas las peticiones fueron a sitios simulados (*.test)', Http::recorded()->every(fn (array $pair): bool => str_ends_with((string) parse_url($pair[0]->url(), PHP_URL_HOST), '.test')));
    }

    private function whiteLabel(Team $team, int $teamId, User $staff, Collaborator $inmo, Collaborator $gen, Property $a, ?Property $w1, ?Property $w2, ?Property $g1): void
    {
        $a->refresh();
        $aRow = ImportedProperty::query()->where('property_id', $a->id)->firstOrFail();
        $gRow = ImportedProperty::query()->where('property_id', $g1?->id)->first();
        $origDesc = __('importacion.extra.original_description');
        $this->check('marca blanca: textos públicos sin web, marca, «ref.», teléfono ni correo del colaborador; el original queda en «otros datos»',
            ! preg_match('/colaborador|FIC-A1|www\.|https?:|600 123 456|@|\[…\]/iu', (string) $a->description) && str_contains((string) $a->description, '250.000 €')
            && str_contains((string) ($aRow->extra[$origDesc] ?? ''), 'Colaborador Ficticio') && ! str_contains((string) ($aRow->extra[$origDesc] ?? ''), '600 123 456'),
            Str::limit((string) $a->description, 300));
        $en = PropertyText::query()->where('property_id', $a->id)->where('locale', 'en')->first();
        $this->check('marca blanca también en las traducciones importadas y en el nombre comercial del colaborador («Inmobiliaria Ejemplo Costa»)',
            ! preg_match('/colaborador|FIC-A1|https?:|600 123 456/iu', (string) $en?->description) && str_contains((string) $en?->description, 'Fictitious villa')
            && $g1?->title === 'Ático en el centro' && ! preg_match('/Ejemplo Costa|655 444 333/u', (string) $g1?->description.' '.$g1?->title)
            && str_contains((string) ($gRow?->extra[__('importacion.extra.original_title')] ?? ''), 'Inmobiliaria Ejemplo Costa'),
            json_encode([$en?->description, $g1?->title, $g1?->description], JSON_UNESCAPED_UNICODE));
        $review = $aRow->review ?? [];
        $w1Review = ImportedProperty::query()->where('property_id', $w1?->id)->value('review');
        $w2Review = ImportedProperty::query()->where('property_id', $w2?->id)->value('review');
        [$w1Review, $w2Review] = [is_string($w1Review) ? json_decode($w1Review, true) : $w1Review, is_string($w2Review) ? json_decode($w2Review, true) : $w2Review];
        $this->check('quedan avisos de revisión: textos limpiados, visita virtual del colaborador y fotos con la misma marca en la esquina',
            ! empty($review['textos']) && ($review['visita'] ?? null) === 'https://my.matterport.com/show/?m=ficticio01'
            && ($review['fotos'] ?? null) === __('importacion.review.photos_repeated'), json_encode($review, JSON_UNESCAPED_UNICODE));
        $this->check('fotos: el nombre del colaborador en los datos de la imagen avisa; fotos limpias y distintas no avisan',
            str_contains((string) ($w2Review['fotos'] ?? ''), 'colaborador') && ! isset($w1Review['fotos']) && ! isset($gRow?->review['fotos']),
            json_encode([$w1Review, $w2Review], JSON_UNESCAPED_UNICODE));

        // The internal record: prominent notice with collaborator, origin, reference, last sync, link and flags.
        $this->check('ficha interna: aviso «Inmueble de colaborador» arriba, con origen, ref., última sincronización, enlace y avisos',
            $this->propertyPage($a, $team, [__('importacion.origin.heading', ['name' => $inmo->name]), 'origen: feed', 'ref. del colaborador: FIC-A1', 'última sincronización',
                __('importacion.origin.open'), 'Revisar fotos (posible marca de agua del colaborador)', 'Revisar la visita virtual', __('importacion.origin.reviewed')]));
        $this->check('«Marcar como revisado» quita los avisos (el aviso de colaborador sigue)', PropertyOrigin::markReviewed($a)
            && ImportedProperty::query()->find($aRow->id)?->review === null && PropertyOrigin::of($a)['origin'] === 'feed');

        // A property a collaborator contributed by hand («aportado», no import) and one of CLARTO's own.
        $manual = Property::query()->create(['team_id' => $teamId, 'created_by' => $staff->id, 'title' => 'Piso ficticio aportado a mano', 'address' => 'Zona Ficticia',
            'property_type' => 'apartment', 'status' => 'available', 'deal_type' => 'sale', 'price' => 100000]);
        CollaboratorProperty::query()->create(['team_id' => $teamId, 'collaborator_id' => $gen->id, 'property_id' => $manual->id, 'relation' => 'aportado', 'assigned_at' => now()]);
        $own = Property::query()->create(['team_id' => $teamId, 'created_by' => $staff->id, 'title' => 'Piso ficticio propio de CLARTO', 'address' => 'Zona Ficticia',
            'property_type' => 'apartment', 'status' => 'draft', 'deal_type' => 'sale', 'price' => 120000]);
        $this->check('aportado a mano por un colaborador: también lleva el aviso (origen «manual»); uno propio no; la referencia «PR-…» bajo el título de la ficha', PropertyOrigin::of($manual)['origin'] === 'manual'
            && PropertyOrigin::of($manual)['collaborator']->is($gen) && PropertyOrigin::of($own) === null
            && $this->propertyPage($manual, $team, [__('importacion.origin.heading', ['name' => $gen->name]), 'origen: manual', $manual->reference()]));

        // Property list: column and the three filters.
        Filament::setCurrentPanel('admin');
        Filament::setTenant($team, isQuiet: true);
        $ids = function (array $filter): array {
            $list = \Livewire\Livewire::test(ListProperties::class);
            foreach ($filter as $name => $value) {
                $list->set("tableFilters.{$name}.value", $value);
            }

            return $list->instance()->getFilteredTableQuery()->pluck('real_estate_properties.id')->map(fn ($id) => (int) $id)->all();
        };
        $mine = $ids(['clarto_origen' => 'colaborador']);
        $ownList = $ids(['clarto_origen' => 'propio']);
        $byGen = $ids(['clarto_colaborador' => (string) $gen->id]);
        $manualList = $ids(['clarto_importacion' => 'manual']);
        $webList = $ids(['clarto_importacion' => 'web']);
        $this->check('listado: filtros «Origen», «Colaborador» y «Origen de importación»', in_array($a->id, $mine, true) && in_array($manual->id, $mine, true) && ! in_array($own->id, $mine, true)
            && in_array($own->id, $ownList, true) && ! in_array($a->id, $ownList, true)
            && in_array($manual->id, $byGen, true) && in_array($g1?->id, $byGen, true) && ! in_array($a->id, $byGen, true)
            && in_array($manual->id, $manualList, true) && ! in_array($a->id, $manualList, true) && in_array($w1?->id, $webList, true) && ! in_array($a->id, $webList, true),
            json_encode(compact('mine', 'byGen', 'manualList')));
        $listHtml = (string) \Livewire\Livewire::test(ListProperties::class)->set('tableFilters.clarto_colaborador.value', (string) $gen->id)->html();
        $this->check('listado: columna «Colaborador» con el nombre', str_contains($listHtml, e($gen->name)) && str_contains($listHtml, e(__('importacion.origin.column'))));

        // clarto.es: the public catalog shows CLARTO's reference and nothing about the collaborator.
        foreach ([$a, $w1, $g1] as $p) {
            $p?->forceFill(['status' => 'available'])->save();
        }
        PropertyText::query()->where('property_id', $a->id)->where('locale', 'en')->update(['status' => PropertyText::APPROVED]);
        $catalog = app(\App\Http\Controllers\CatalogoController::class);
        $responses = [];
        foreach (array_filter([$a, $w1, $g1, $manual]) as $p) {
            foreach (['es', 'en'] as $lang) {
                $responses[] = (string) $catalog->show(\Illuminate\Http\Request::create('/api/v1/catalogo/inmuebles/'.$p->reference(), 'GET', ['idioma' => $lang]), $p->reference())->getContent();
            }
        }
        $responses[] = (string) $catalog->index(\Illuminate\Http\Request::create('/api/v1/catalogo/inmuebles', 'GET', ['por_pagina' => 48, 'q' => 'ficticio']))->getContent();
        // URL signatures are random hex and can spell a forbidden word («feed»): they carry no data, so leave them out.
        $public = preg_replace('/signature=[0-9a-f]+/i', 'signature=', implode("\n", $responses));
        $forbidden = [$inmo->name, 'Inmo Ficticia', $gen->name, 'Ejemplo Costa', 'Web Ficticia', 'colaborador', 'FIC-A1', 'WEB-REF-1', 'GEN-1', 'matterport', 'importad',
            'img.colaborador', 'web.colaborador', 'inmuebles/importados', '/storage/', '"origen"', 'feed', '611 000 111', '600 123 456', 'youtube'];
        $leaks = array_values(array_filter($forbidden, fn (string $s): bool => stripos($public, $s) !== false || stripos($public, json_encode($s)) !== false));
        $show = json_decode($responses[0], true)['data'] ?? [];
        $images = array_merge(array_column($show['galeria'] ?? [], 'src'), array_column($show['planos'] ?? [], 'src'));
        $this->check('catálogo público (/api/v1/catalogo): ningún dato del colaborador (nombre, marca, ref., origen, URLs, vídeo, visita)', $leaks === [], 'fuga: '.implode(' | ', $leaks));
        $this->check('catálogo: referencia propia de CLARTO, todas las fotos por URL firmada del catálogo (nunca enlazadas a la web del colaborador)',
            ($show['referencia'] ?? null) === $a->reference() && count($show['galeria'] ?? []) >= 12 && $images !== []
            && collect($images)->every(fn (string $u): bool => str_contains($u, '/api/v1/catalogo/fotos/') && str_contains($u, 'signature=')),
            json_encode(['ref' => $show['referencia'] ?? null, 'fotos' => count($show['galeria'] ?? [])]));
        $doc = MediaDocument::query()->where('property_id', $a->id)->where('kind', 'photo')->orderBy('sort_order')->first();
        $file = $catalog->foto((int) $doc?->id, (int) config('catalogo.anchos_foto')[0]);
        $this->check('catálogo: la foto se sirve desde CLARTO como WebP (re-codificada, sin los metadatos originales)', $file->headers->get('Content-Type') === 'image/webp'
            && ! str_contains((string) file_get_contents($file->getFile()->getPathname()), 'Colaborador'));
        foreach (glob(storage_path('app/catalogo-cache').'/'.$doc?->id.'-*') ?: [] as $cached) {
            @unlink($cached);
        }

        // External portals: a collaborator's property only goes out if its record allows it (and is authorized).
        ClartoModules::enable(ClartoModules::PISOS);
        config(['pisos.driver' => 'simulado']);
        $refusal = __('portales.refusals.collaborator', ['name' => $inmo->name, 'portal' => 'pisos.com']);
        $r = Portals::run('pisos', 'publish', $a);
        $this->check('portales: inmueble de colaborador sin pisos.com marcado en su pestaña «Portales» (ninguno por defecto) → no se envía, con el motivo', ! $r['ok'] && $r['message'] === $refusal
            && PortalListing::query()->where('property_id', $a->id)->whereNotNull('last_synced_at')->doesntExist()
            && PisosConnector::make()->publish($a)->last_error === $refusal, json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->check('portales: la pestaña «Portales» de la ficha explica por qué está desactivado', $this->propertyPage($a, $team, [$refusal]));
        $this->check('portales: aportado a mano por otro colaborador, tampoco', ! Portals::run('pisos', 'publish', $manual)['ok']
            && str_contains((string) PropertyPortals::confirmation('pisos', collect([$a, $manual, $own])), '2'));
        $settings = CollaboratorImport::query()->where('collaborator_id', $inmo->id)->firstOrFail();
        $inmo->forceFill(['portals' => ['pisos']])->save();
        $settings->forceFill(['authorized_at' => null])->save();
        $this->check('portales: permitido pero sin fecha de autorización por escrito → tampoco', Portals::collaboratorRefusal($a, 'pisos') === __('portales.refusals.authorization', ['name' => $inmo->name]));
        $settings->forceFill(['authorized_at' => now()->subDay()])->save();
        $r = Portals::run('pisos', 'publish', $a);
        $this->check('portales: con pisos.com marcado y autorización, el colaborador ya no lo impide; otro portal sin marcar sí', Portals::collaboratorRefusal($a, 'pisos') === null
            && Portals::collaboratorRefusal($a, 'otro-portal') === __('portales.refusals.collaborator', ['name' => $inmo->name, 'portal' => 'otro-portal']) && ! str_contains((string) $r['message'], $inmo->name),
            json_encode($r, JSON_UNESCAPED_UNICODE));
        $payload = json_encode(\App\Portals\Pisos\PisosPayload::build($a->refresh()), JSON_UNESCAPED_UNICODE);
        $leaks = array_values(array_filter([$inmo->name, 'Inmo Ficticia', 'colaborador', 'FIC-A1', 'matterport', 'importad', 'Visita virtual'], fn (string $s): bool => stripos((string) $payload, $s) !== false));
        $this->check('portales: marca blanca en lo que se envía a pisos.com (referencia de CLARTO, sin datos del colaborador)', $leaks === [] && str_contains((string) $payload, $a->reference()),
            'fuga: '.implode(' | ', $leaks));

        $this->watermarks($team, $staff, $inmo, $a, $own, $manual);
    }

    /** Removing the collaborator's watermark: only with its consent, original kept, staff approve, pixels outside the mask untouched. */
    private function watermarks(Team $team, User $staff, Collaborator $inmo, Property $a, Property $own, Property $manual): void
    {
        config(['importacion.marcas_agua.url' => self::IOPAINT, 'queue.default' => 'sync']);
        $calls = fn (): int => Http::recorded(fn (ClientRequest $q): bool => str_starts_with($q->url(), self::IOPAINT))->count();
        $settings = CollaboratorImport::query()->where('collaborator_id', $inmo->id)->firstOrFail();
        $refused = function (Property $p): bool {
            try {
                WatermarkRemoval::request($p);

                return false;
            } catch (RuntimeException) {
                return true;
            }
        };
        $this->check('marcas de agua: sin «Autoriza a retirar sus marcas de agua» no se limpia nada (solo el aviso «revisar fotos»)',
            ! $settings->watermark_removal_allowed && WatermarkRemoval::refusal($a) === __('importacion.cleanup.refusals.not_allowed') && $refused($a)
            && PhotoCleanup::query()->where('property_id', $a->id)->doesntExist() && $calls() === 0);
        $this->check('marcas de agua: nunca en inmuebles propios de CLARTO ni aportados a mano (otro origen)',
            WatermarkRemoval::refusal($own) === __('importacion.cleanup.refusals.not_imported') && $refused($own)
            && WatermarkRemoval::refusal($manual) === __('importacion.cleanup.refusals.not_imported') && $refused($manual) && $calls() === 0);

        $settings->forceFill(['watermark_removal_allowed' => true])->save();
        config(['importacion.marcas_agua.min_fotos' => 10]);   // the fictitious listing has 12 photos of one size
        $publicBefore = WatermarkRemoval::importedPhotos($a)->pluck('path', 'id')->all();
        $queued = WatermarkRemoval::request($a);
        $cleanups = PhotoCleanup::query()->where('property_id', $a->id)->get();
        $this->check('autorizado: las fotos importadas (no la del equipo) van a la cola «marcas-agua» y quedan listas para revisar',
            $queued === count($publicBefore) && $queued === 12 && $cleanups->every(fn (PhotoCleanup $c): bool => $c->status === PhotoCleanup::READY) && $calls() === 12,
            json_encode($cleanups->pluck('error', 'status')));
        $template = WatermarkTemplate::for($inmo->id, 320, 240);
        $meta = $template['meta'] ?? [];
        $this->check('plantilla aprendida de sus propias fotos: la marca translúcida del centro (α≈0,4) y el logotipo opaco de la esquina',
            ($meta['ok'] ?? false) && abs((float) ($meta['core'] ?? 0) - 0.4) < 0.05 && ($meta['logo'][0] ?? 0) >= 265 && ($meta['logo'][1] ?? 0) >= 210
            && abs(($meta['g'][0] + $meta['g'][2]) / 2 - 160) < 12 && abs(($meta['g'][1] + $meta['g'][3]) / 2 - 120) < 12,
            json_encode(array_intersect_key($meta, array_flip(['ok', 'fotos', 'core', 'g', 'logo', 'area']))));
        $first = $cleanups->first();
        $private = Storage::disk('local');
        $firstDoc = MediaDocument::query()->find($first?->media_document_id);
        [$marked, $cleaned, $outsideSame, $outside] = $this->compare((string) $private->get((string) $first?->original_path), (string) $private->get((string) $first?->cleaned_path),
            $this->photo((string) data_get($firstDoc?->metadata, 'origen'), false), $meta['area'] ?? [0, 0, 0, 0]);
        $this->check('resta exacta: bajo la marca vuelve la habitación (diferencia media con la foto sin marca '.round($cleaned, 1).' frente a '.round($marked, 1).' con marca); fuera, idéntica al original',
            $marked > 30 && $cleaned < 8 && $outside > 0 && $outsideSame === $outside, "fuera iguales {$outsideSame}/{$outside}");
        $this->check('dónde van las marcas de CLARTO: el isotipo sobre la marca central, con su alto; el logotipo en el recuadro del logotipo del colaborador',
            abs(($first?->placement['centro'][0] ?? 0) - 0.5) < 0.04 && abs(($first?->placement['centro'][1] ?? 0) - 0.5) < 0.05 && ($first?->placement['centro'][2] ?? 0) > 0.4
            && ($first?->placement['logo'][0] ?? 0) > 0.8 && ($first?->placement['logo'][3] ?? 0) > 0.9, json_encode($first?->placement));
        $this->check('el original se guarda en el disco privado; la foto pública no cambia hasta aprobarla',
            $private->exists((string) $first?->original_path) && ! str_starts_with((string) $first?->original_path, 'inmuebles/')
            && WatermarkRemoval::importedPhotos($a)->pluck('path', 'id')->all() === $publicBefore);
        $this->check('revisión de fotos en la ficha: original y versión limpia lado a lado, con «Aprobar todas»',
            $this->propertyPage($a, $team, [__('importacion.cleanup.title'), __('importacion.cleanup.original'), __('importacion.cleanup.cleaned'), __('importacion.cleanup.approve_all', ['n' => 12])]));

        // The images of the review are served to staff only.
        $url = route('colaboradores.marca-agua', [$first?->id, 'original'], false);
        $asStaff = $this->http($url)->getStatusCode();
        app('session')->driver()->flush();
        auth()->forgetGuards();
        $asGuest = $this->http($url)->getStatusCode();
        $this->actAs($staff);
        $this->check('las imágenes de la revisión solo las ve el equipo', $asStaff === 200 && $asGuest !== 200, "equipo {$asStaff}, sin sesión {$asGuest}");

        // Approve one, then «Aprobar todas».
        WatermarkRemoval::approve($first);
        $doc = MediaDocument::query()->find($first?->media_document_id);
        $public = Storage::disk('public');
        $this->check('aprobar: la versión limpia pasa a ser la pública (mismo lugar en la galería); la copia con marca sale del disco público',
            str_ends_with((string) $doc?->path, '-limpia.png') && $public->exists((string) $doc?->path) && ! $public->exists((string) $publicBefore[$first?->media_document_id])
            && $doc?->sort_order === MediaDocument::query()->find($first?->media_document_id)?->sort_order && $private->exists((string) $first?->original_path));
        Filament::setCurrentPanel('admin');
        Filament::setTenant($team, isQuiet: true);
        \Livewire\Livewire::test(PropertyPhotoCleanups::class, ['propertyId' => $a->id])->call('approveAll');
        $this->check('«Aprobar todas»: las 12 aprobadas y registradas', PhotoCleanup::query()->where('property_id', $a->id)->where('status', PhotoCleanup::APPROVED)->count() === 12
            && DB::table('activity_log')->where('event', 'marca_agua_aprobada')->where('subject_id', $a->id)->count() === 12
            && DB::table('activity_log')->where('event', 'marca_agua_solicitada')->where('subject_id', $a->id)->exists());
        // The cleaned photo replaces its original in the same place: never one more photo. Compared again once cleaned,
        // without the collaborator's mark that all 12 shared (nearly plain rooms: never taken as repeated).
        $this->check('fotos repetidas: la versión limpia sustituye a su original, nunca se suman; ninguna de las 12 queda como repetida',
            WatermarkRemoval::importedPhotos($a)->count() === 12 && PhotoDuplicates::find($a) === []
            && WatermarkRemoval::importedPhotos($a)->every(fn (MediaDocument $d): bool => ! PhotoDuplicates::isRepeated($d)),
            json_encode([WatermarkRemoval::importedPhotos($a)->count(), PhotoDuplicates::find($a), WatermarkRemoval::importedPhotos($a)->filter(fn (MediaDocument $d): bool => PhotoDuplicates::isRepeated($d))->pluck('id')]));
        $file = app(\App\Http\Controllers\CatalogoController::class)->foto((int) $doc?->id, (int) config('catalogo.anchos_foto')[0]);
        $this->check('el catálogo sirve la foto limpia (WebP) con las marcas de CLARTO en el lugar de las del colaborador',
            $file->headers->get('Content-Type') === 'image/webp' && (MediaDocument::query()->find($doc?->id)?->metadata['marca_clarto']['centro'] ?? null) !== null);
        foreach (glob(storage_path('app/catalogo-cache').'/'.$doc?->id.'-*') ?: [] as $cached) {
            @unlink($cached);
        }
        $this->cleanedProperties[] = [$a->team_id, $a->id];

        // A photo that could not be cleaned never reaches the public catalog.
        $last = WatermarkRemoval::importedPhotos($a)->last();
        $last?->forceFill(['metadata' => array_merge((array) $last->metadata, ['marca_agua_sin_retirar' => true])])->save();
        try {
            app(\App\Http\Controllers\CatalogoController::class)->foto((int) $last?->id, (int) config('catalogo.anchos_foto')[0]);
            $hidden = false;
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $hidden = $e->getStatusCode() === 404;
        }
        $this->check('una foto que no se pudo limpiar no se sirve en el catálogo', $hidden);

        // «Publicar automáticamente»: CLARTO's own texts from the data, approved, and the property goes public by itself.
        $written = [];
        app()->bind(TextCompleter::class, function () use (&$written): TextCompleter {
            return new class($written) implements TextCompleter
        {
            /** @param list<string> $written */
            public function __construct(private array &$written) {}

            public function complete(string $task, string $system, string $user): array
            {
                $this->written[] = $user;

                return ['model' => 'prueba/simulado', 'content' => (string) json_encode($task === 'writing'
                    ? ['title' => 'Piso en venta en Pueblo Ficticio', 'summary' => 'Vivienda en venta en Pueblo Ficticio.', 'description' => 'Texto propio de CLARTO escrito a partir de los datos.',
                        'seo_title' => 'Piso en venta en Pueblo Ficticio', 'seo_description' => 'Descubre este piso en venta en Pueblo Ficticio.']
                    : ['title' => 'Flat for sale in Pueblo Ficticio', 'summary' => 'Home for sale.', 'description' => 'CLARTO text.', 'seo_title' => 'Flat for sale', 'seo_description' => 'See it.'])];
            }

            public function missingConfiguration(): ?string
            {
                return null;
            }
            };
        });
        $a->forceFill(['status' => PropertyStatus::Draft])->save();   // an earlier scenario published it by hand
        $collaboratorText = (string) $a->refresh()->description;
        $before = AutoPublish::attempt($a);
        // The collaborator's «Responsable interno» has a (fictitious) WhatsApp in the partners' list: the notice goes there.
        $inmo->forceFill(['owner_id' => $staff->id])->save();
        $partners = \App\WeeklyReport\WeeklySettings::forTeam($a->team_id);
        $partners->partners = array_merge(array_values(array_filter((array) $partners->partners, fn ($p): bool => (int) ($p['user_id'] ?? 0) !== $staff->id)),
            [['user_id' => $staff->id, 'area' => null, 'whatsapp' => '+34600000099', 'idioma' => 'es']]);
        $partners->save();
        $settings->forceFill(['auto_publish' => true])->save();
        // A photo the cheap check never flagged (no «fotos» in the review, as in 12 Grocasa listings on 01/12/2026) still
        // counts as marked while the collaborator authorizes removing its watermark: nothing goes public before it is clean.
        $row = ImportedProperty::query()->where('property_id', $a->id)->firstOrFail();
        $review = $row->review;
        $row->forceFill(['review' => array_diff_key((array) $review, ['fotos' => true])])->save();
        $unflagged = MediaDocument::query()->create(['team_id' => $a->team_id, 'property_id' => $a->id, 'kind' => 'photo', 'path' => 'inmuebles/importados/sin-aviso.jpg',
            'sort_order' => 98, 'metadata' => ['origen' => 'https://img.colaborador-ficticio.test/fic-a1-sin-aviso.jpg']]);
        $waits = AutoPublish::attempt($a->refresh());
        $this->check('publicar automáticamente: una foto del colaborador sin limpiar no se publica aunque la revisión no avisara de la marca',
            $waits === 'fotos' && $a->refresh()->status === PropertyStatus::Draft, $waits);
        $unflagged->delete();
        $row->forceFill(['review' => $review])->save();

        // AI quota used up: one refusal pauses the AI for every listing (the queue is not held minutes per listing).
        $normal = app()->getBindings()[TextCompleter::class]['concrete'];
        $refusals = 0;
        app()->bind(TextCompleter::class, function () use (&$refusals): TextCompleter {
            return new class($refusals) implements TextCompleter
            {
                public function __construct(private int &$refusals) {}

                public function complete(string $task, string $system, string $user): array
                {
                    $this->refusals++;

                    throw new \App\Ai\AiQuotaExceeded('cuota agotada (simulada)');
                }

                public function missingConfiguration(): ?string
                {
                    return null;
                }
            };
        });
        \Illuminate\Support\Facades\Cache::forget(AutoPublish::AI_PAUSED);
        $first = AutoPublish::attempt($a->refresh());
        $second = AutoPublish::attempt($a->refresh());
        $this->check('publicar automáticamente: sin cuota de IA queda en borrador y no vuelve a llamar a la IA en una hora (no bloquea la cola)',
            $first === 'textos' && $second === 'textos' && $refusals === 1 && \Illuminate\Support\Facades\Cache::has(AutoPublish::AI_PAUSED)
            && $a->refresh()->status === PropertyStatus::Draft, "{$first}/{$second}, llamadas {$refusals}");
        \Illuminate\Support\Facades\Cache::forget(AutoPublish::AI_PAUSED);
        app()->bind(TextCompleter::class, $normal);

        // A cleanup left «pending» without its job (the queue was cleared on 01/12/2026): the sweep after the next import
        // queues it again, and it ends cleaned and approved.
        $orphanPath = 'inmuebles/importados/'.$inmo->id.'/huerfana.jpg';
        Storage::disk('public')->put($orphanPath, $this->photo('https://img.colaborador-ficticio.test/fic-a1-huerfana.jpg'));
        $orphanDoc = MediaDocument::query()->create(['team_id' => $a->team_id, 'property_id' => $a->id, 'kind' => 'photo', 'path' => $orphanPath,
            'sort_order' => 97, 'metadata' => ['origen' => 'https://img.colaborador-ficticio.test/fic-a1-huerfana.jpg']]);
        $orphan = PhotoCleanup::query()->create(['team_id' => $a->team_id, 'property_id' => $a->id, 'media_document_id' => $orphanDoc->id,
            'collaborator_id' => $inmo->id, 'status' => PhotoCleanup::PENDING]);
        PhotoCleanup::query()->whereKey($orphan->id)->update(['updated_at' => now()->subHours(2)]);
        // One cut mid-photo by a restart («processing» two hours ago) and one cleaned while the box was off («ready»).
        $extra = function (string $name, string $status) use ($a, $inmo): PhotoCleanup {
            $path = 'inmuebles/importados/'.$inmo->id.'/'.$name.'.jpg';
            Storage::disk('public')->put($path, $this->photo('https://img.colaborador-ficticio.test/fic-a1-'.$name.'.jpg'));
            $doc = MediaDocument::query()->create(['team_id' => $a->team_id, 'property_id' => $a->id, 'kind' => 'photo', 'path' => $path,
                'sort_order' => 96, 'metadata' => ['origen' => 'https://img.colaborador-ficticio.test/fic-a1-'.$name.'.jpg']]);

            return PhotoCleanup::query()->create(['team_id' => $a->team_id, 'property_id' => $a->id, 'media_document_id' => $doc->id,
                'collaborator_id' => $inmo->id, 'status' => $status]);
        };
        $cut = $extra('cortada', PhotoCleanup::PROCESSING);
        PhotoCleanup::query()->whereKey($cut->id)->update(['updated_at' => now()->subHours(2)]);
        $settings->forceFill(['auto_publish' => false])->save();
        $waiting = $extra('en-espera', PhotoCleanup::PENDING);
        WatermarkRemoval::process($waiting);
        $readyWhileOff = $waiting->refresh()->status === PhotoCleanup::READY;
        $settings->forceFill(['auto_publish' => true])->save();
        AutoPublish::sweep($settings->refresh());
        $this->check('publicar automáticamente: tras la importación, lo que quedó «listo» con la casilla apagada se aprueba y lo cortado a medias por un reinicio se vuelve a limpiar',
            $readyWhileOff && $waiting->refresh()->status === PhotoCleanup::APPROVED && $cut->refresh()->status === PhotoCleanup::APPROVED,
            "en espera {$waiting->status}, cortada {$cut->status} {$cut->error}");
        $this->check('publicar automáticamente: una limpieza que se quedó «pendiente» sin su trabajo se vuelve a encolar tras la importación y termina',
            $orphan->refresh()->status === PhotoCleanup::APPROVED, (string) $orphan->status.' '.$orphan->error);
        AutoPublish::dispatchIfDraft($a->refresh());   // through the queue, as the photo cleanup does
        $published = $a->refresh()->status === PropertyStatus::Available ? 'publicado' : AutoPublish::attempt($a);
        $es = PropertyText::query()->where('property_id', $a->id)->where('locale', 'es')->where('status', PropertyText::APPROVED)->first();
        $this->check('publicar automáticamente: solo con la casilla; textos propios de CLARTO (castellano reescrito, inglés, turco y valenciano) publicados y el inmueble disponible',
            $before === 'no' && $published === 'publicado' && $a->refresh()->status === PropertyStatus::Available && $es?->seo_title === 'Piso en venta en Pueblo Ficticio'
            && PropertyText::query()->where('property_id', $a->id)->where('status', PropertyText::APPROVED)->whereIn('locale', PropertyText::TRANSLATIONS)->count() === count(PropertyText::TRANSLATIONS)
            && PropertyText::query()->where('property_id', $a->id)->where('source', 'importado')->doesntExist(),
            json_encode(['antes' => $before, 'ahora' => $published, 'estado' => $a->status?->value, 'es' => $es?->seo_title,
                'textos' => PropertyText::query()->where('property_id', $a->id)->get()->map(fn (PropertyText $t): string => "{$t->locale}:{$t->status}:{$t->source}")->all()], JSON_UNESCAPED_UNICODE));
        $this->check('la descripción publicada es la reescrita, nunca el texto del colaborador',
            $a->description !== $collaboratorText && ($written[0] ?? '') !== '' && ($collaboratorText === '' || ! str_contains((string) $a->description, Str::limit($collaboratorText, 60, ''))));

        // Town found after the texts were written (Grocasa, 02/12/2026: «Piso en venta en Valencia» for Sagunto): after the
        // next import the published texts are written again from the collaborator's text with the right town, once.
        $valencia = \Liberu\RealEstate\Properties\Models\Region::query()->firstOrCreate(['slug' => 'valencia'], ['name' => 'Valencia']);
        $town = \Liberu\RealEstate\Properties\Models\City::query()->firstOrCreate(['region_id' => $valencia->id, 'slug' => 'sagunto'], ['name' => 'Sagunto']);
        Property::query()->whereKey($a->id)->update(['city_id' => $town->id]);   // as the import does once it finds the town
        \Illuminate\Support\Facades\Cache::forget(AutoPublish::RELOCATED.$a->id);
        $stale = AutoPublish::staleTexts($a->refresh());
        $calls = count($written);
        AutoPublish::sweep($settings->refresh());
        $asked = array_slice($written, $calls);
        AutoPublish::sweep($settings->refresh());
        $this->check('ubicación: textos publicados que no nombran su municipio se reescriben una sola vez, desde el texto del colaborador y con el municipio bueno; sigue disponible',
            $stale && $asked !== [] && str_contains($asked[0], 'Municipio: Sagunto') && str_contains($asked[0], 'Texto original del anunciante')
            && count($written) === $calls + count($asked) && $a->refresh()->status === PropertyStatus::Available && $a->description !== $collaboratorText
            && \Illuminate\Support\Facades\Cache::has(AutoPublish::RELOCATED.$a->id), json_encode([$stale, count($asked), Str::limit($asked[0] ?? '', 200)], JSON_UNESCAPED_UNICODE));
        // Type found later (02/12/2026: a parking space published as «Piso»): rewritten once more, now for its type.
        Property::query()->whereKey($a->id)->update(['property_type' => 'parking']);
        $stale = AutoPublish::staleTexts($a->refresh());
        $calls = count($written);
        AutoPublish::sweep($settings->refresh());
        $asked = array_slice($written, $calls);
        AutoPublish::sweep($settings->refresh());
        $this->check('tipo: si cambia el tipo, los textos publicados se reescriben una vez más con el tipo bueno («Plaza de garaje»)',
            $stale && $asked !== [] && str_contains($asked[0], 'Tipo de inmueble: Plaza de garaje') && count($written) === $calls + count($asked)
            && $a->refresh()->status === PropertyStatus::Available, json_encode([$stale, count($asked), Str::limit($asked[0] ?? '', 200)], JSON_UNESCAPED_UNICODE));

        // Staff notice (owner, 02/12/2026): the collaborator's «Responsable interno» hears of the automatic publication once.
        $notices = fn () => \App\Models\Communication::query()->where('idempotency_key', 'like', 'publicacion-automatica:'.$a->id.':%')->get();
        $sentBefore = count($this->whatsappSent);
        $a->forceFill(['status' => PropertyStatus::Draft])->save();   // withdrawn and back: published a second time
        $again = AutoPublish::attempt($a->refresh());
        $viaWhatsApp = \App\Modules\ClartoModules::refusal(\App\Modules\ClartoModules::WHATSAPP) === null;
        $notice = $notices()->firstWhere('status', 'enviado');
        $this->check('aviso al responsable: al publicarse solo se avisa una vez por WhatsApp (WAHA, simulado) al responsable interno del colaborador, con referencia y enlace al panel; republicar no repite',
            $again === 'publicado' && $notices()->where('status', 'enviado')->count() === 1 && $notice?->channel === ($viaWhatsApp ? 'whatsapp' : 'email')
            && str_contains((string) $notice?->body, $a->reference()) && str_contains((string) $notice?->body, '/admin')
            && (! $viaWhatsApp || ($notice?->phone === '+34600000099' && count($this->whatsappSent) === $sentBefore)),
            json_encode([$again, $notices()->map->only(['channel', 'status', 'phone', 'email', 'error'])->all(), count($this->whatsappSent)], JSON_UNESCAPED_UNICODE));
        app()->forgetInstance(TextCompleter::class);
    }

    /**
     * Under the fictitious ring (its inner band, away from the inpainted edges): mean luminance difference of the marked
     * and of the cleaned photo against the same room without marks; outside the template's area: pixels identical to the
     * original (sampled every 2 px).
     *
     * @param  array{0: int, 1: int, 2: int, 3: int}  $area
     * @return array{0: float, 1: float, 2: int, 3: int}
     */
    private function compare(string $original, string $cleaned, string $unmarked, array $area): array
    {
        [$o, $c, $u] = [imagecreatefromstring($original), imagecreatefromstring($cleaned), imagecreatefromstring($unmarked)];
        if (! $o || ! $c || ! $u) {
            return [0.0, 99.0, 0, 1];
        }
        $lum = fn ($im, int $x, int $y): float => ((imagecolorat($im, $x, $y) >> 16 & 255) * 299 + (imagecolorat($im, $x, $y) >> 8 & 255) * 587 + (imagecolorat($im, $x, $y) & 255) * 114) / 1000;
        [$dm, $dc, $n, $outSame, $out] = [0.0, 0.0, 0, 0, 0];
        for ($y = 0; $y < imagesy($o); $y++) {
            for ($x = 0; $x < imagesx($o); $x++) {
                $r = hypot($x - 160, $y - 120);
                if ($r >= 46 && $r <= 48) {
                    $dm += abs($lum($o, $x, $y) - $lum($u, $x, $y));
                    $dc += abs($lum($c, $x, $y) - $lum($u, $x, $y));
                    $n++;
                }
                if ($x % 2 === 0 && $y % 2 === 0 && ($x < $area[0] - 4 || $x > $area[2] + 4 || $y < $area[1] - 4 || $y > $area[3] + 4)) {
                    $out++;
                    $outSame += (imagecolorat($o, $x, $y) & 0xFFFFFF) === (imagecolorat($c, $x, $y) & 0xFFFFFF) ? 1 : 0;
                }
            }
        }

        return [$n > 0 ? $dm / $n : 0.0, $n > 0 ? $dc / $n : 99.0, $outSame, $out];
    }

    /**
     * A national network that only lets us work one zone (first real case: Grocasa, Sagunto), against a FICTITIOUS site
     * with the recorded shape of the real one: sitemap index with <loc> tags broken over lines and listings missing,
     * its robots.txt, listing pages carrying the whole listing as JSON state. Double zone filter, sold listings,
     * discovery through links, recheck before retiring, scope narrowed, structure alarm, possible duplicate, CLARTO's mark.
     */
    private function zone(int $teamId, User $staff, string $tag): void
    {
        $s = ['municipios' => ['Sagunto'], 'provincias' => ['Valencia']];
        $this->check('ámbito: «Sagunto/Sagunt» y «Sagunto (Valencia)» dentro; Mataró, Sagunto de otra provincia y sin ubicación, fuera; sin ámbito, todo',
            ImportScope::reason($s, ['municipio' => 'Sagunto/Sagunt', 'provincia' => 'Valencia']) === null && ImportScope::reason($s, ['municipio' => 'Sagunto (Valencia)']) === null
            && ImportScope::reason($s, ['municipio' => 'Mataró', 'provincia' => 'Barcelona']) === 'zona' && ImportScope::reason($s, ['municipio' => 'Sagunto', 'provincia' => 'Barcelona']) === 'zona'
            && ImportScope::reason($s, ['titulo' => 'x']) === 'sin_ubicacion' && ImportScope::reason(null, ['titulo' => 'x']) === null);
        $this->check('ámbito: CP completo o por prefijo, provincia sola (con o sin tilde), operación, tipo y rango de precio',
            ImportScope::reason(['codigos_postales' => ['465']], ['cp' => '46520']) === null && ImportScope::reason(['codigos_postales' => ['46500']], ['cp' => '46520']) === 'zona'
            && ImportScope::reason(['provincias' => ['València']], ['provincia' => 'Valencia/València']) === null
            && ImportScope::reason(['operaciones' => ['sale']], ['operacion' => 'alquiler']) === 'operacion' && ImportScope::reason(['tipos' => ['apartment']], ['tipo' => 'Chalet']) === 'tipo'
            && ImportScope::reason(['precio_max' => 200000], ['precio' => '250.000 €']) === 'precio' && ImportScope::reason(['precio_min' => 100000, 'precio_max' => 200000], ['precio' => '139.900 €']) === null);

        $sagunto = fn (array $o = []): array => $o + ['municipio' => 'Sagunto/Sagunt', 'provincia' => 'Valencia', 'op' => 'buy', 'precio' => '139.900 €', 'tipo' => 'Planta baja', 'lat' => '39.66244500', 'lng' => '-0.23146850'];
        $this->red = [
            'RN1_1001' => $sagunto(['enlaces' => ['RN1_1004/inmueble-en-sagunto-sagunt-valencia', 'RN1_1001/inmueble-en-sagunto-sagunt-valencia', 'RN2_2002/piso-en-mataro-barcelona']]),
            'RN1_1002' => $sagunto(['municipio' => 'Mataró', 'provincia' => 'Barcelona', 'precio' => '99.000 €']),   // the website's own filter failed
            'RN1_1003' => $sagunto(['op' => 'rent', 'precio' => '750 €', 'tipo' => 'Casa']),
            'RN1_1004' => $sagunto(['precio' => '182.000 €', 'tipo' => 'Piso', 'lat' => '39.68000000', 'lng' => '-0.27000000']),   // only linked from another listing
            'RN1_1005' => $sagunto(['vendido' => true, 'precio' => '120.000 €', 'tipo' => 'Piso']),
            'RN2_2001' => $sagunto(['municipio' => 'Mataró', 'provincia' => 'Barcelona']),
            'RN3_3001' => $sagunto(['municipio' => 'Lleida', 'provincia' => 'Lleida']),
        ];
        $this->redSitemap = $this->fixture('red-nacional-properties.xml');
        $own = Property::query()->create(['team_id' => $teamId, 'created_by' => $staff->id, 'title' => "Planta baja ficticia propia {$tag}", 'address' => 'Zona Ficticia',
            'property_type' => 'apartment', 'status' => 'available', 'deal_type' => 'sale', 'price' => 135000, 'area_sqft' => 60, 'bedrooms' => 3, 'latitude' => 39.6626, 'longitude' => -0.2316]);
        $red = $this->collaborator($teamId, $staff, "Red Nacional Ficticia {$tag}");
        $import = CollaboratorImport::query()->create(['team_id' => $teamId, 'collaborator_id' => $red->id, 'source' => 'web', 'web_url' => self::RED.'/sitemap.xml',
            'web_pattern' => '/inmueble/*-sagunto-sagunt-valencia', 'authorized_at' => now()->subDay(), 'schedule' => 'manual',
            'scope' => ['municipios' => ['Sagunto'], 'provincias' => ['Valencia'], 'operaciones' => ['sale']]]);

        // Run 1.
        \Liberu\RealEstate\Properties\Models\Region::query()->firstOrCreate(['slug' => 'valencia'], ['name' => 'Valencia']);
        $this->aiCalls = 0;
        $before = Http::recorded()->count();
        $r = CollaboratorImports::run($import);
        $urls = Http::recorded()->slice($before)->map(fn (array $pair): string => $pair[0]->url())->values();
        $rows = ImportedProperty::query()->where('collaborator_id', $red->id)->get()->keyBy('external_ref');
        $p1 = Property::query()->find($rows['ref-RN1_1001']->property_id ?? 0);
        $this->check('red nacional: sitemap con etiquetas partidas leído; 2 de Sagunto importadas (una solo enlazada desde otra ficha), la de Mataró que colaba el filtro de la web y el alquiler fuera del ámbito, la vendida no',
            $r['status'] === 'ok' && $r['counts']['nuevos'] === 2 && $r['counts']['fuera_ambito'] === 2 && $r['counts']['vendidos'] === 1
            && $rows->keys()->sort()->values()->all() === ['ref-RN1_1001', 'ref-RN1_1004'] && str_contains($r['message'], __('importacion.scope.reasons.zona').' 1'), json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->check('red nacional: solo se piden fichas de la zona; nunca otra ciudad, la misma ficha con otra URL ni /legal (robots.txt)',
            $urls->contains(self::RED.'/sitemaps/properties.xml') && ! $urls->contains(fn (string $u): bool => str_contains($u, 'mataro') || str_contains($u, 'lleida')
                || str_contains($u, '/legal/') || str_contains($u, 'RN1_1001/inmueble-en')), $urls->implode(' '));
        $this->check('red nacional: datos de la propia ficha, sin IA (precio, tipo, m², habitaciones, baños, año, certificado sin la cifra «999», características)',
            $this->aiCalls === 0 && (float) $p1?->price === 139900.0 && $p1?->property_type === 'apartment' && (float) $p1?->area_sqft === 61.0 && $p1?->bedrooms === 3
            && $p1?->bathrooms === 1 && (int) $p1?->year_built === 1966 && $p1?->energy_rating === 'G' && ! isset($p1?->epc['consumo_kwh_m2_ano'])
            && array_diff(['Terraza', 'Armarios empotrados', 'Cocina equipada'], (array) $p1?->features) === [] && $p1?->status === PropertyStatus::Draft,
            json_encode($p1?->only(['price', 'property_type', 'area_sqft', 'bedrooms', 'year_built', 'energy_rating', 'epc', 'features']), JSON_UNESCAPED_UNICODE));
        $extra = $rows['ref-RN1_1001']->extra ?? [];
        $base = 'https://cdn.red-nacional-ficticia.test/prod/properties/RN1_1001/';
        $this->check('red nacional: portada primero y el resto en el orden de la web; plano aparte; «otros datos» (cocina, patio, estado comercial, vídeo)',
            $this->origins($p1, 'photo') === [$base.'images/portals/RN1_1001_portada.jpg', $base.'images/portals/RN1_1001_cocina.jpg', $base.'images/portals/RN1_1001_salon.jpg']
            && $this->origins($p1, 'floorplan') === [$base.'images/portals/RN1_1001_plano.jpg'] && ($extra['Cocina'] ?? '') === 'Office' && ($extra['Patio'] ?? '') === 'Sí'
            && ($extra['Estado comercial'] ?? '') === 'Disponible venta' && ($extra[__('importacion.extra.videos')] ?? []) === [$base.'videos/optimized/RN1_1001_video.mp4'],
            json_encode([$this->origins($p1, 'photo'), $extra], JSON_UNESCAPED_UNICODE));
        $all = json_encode([$p1?->toArray(), $extra, $rows['ref-RN1_1001']->data], JSON_UNESCAPED_UNICODE);
        $this->check('red nacional: ni teléfono ni oficina de la web; la marca, fuera de los textos públicos',
            ! str_contains($all, '960000000') && ! str_contains($all, '960 000 000') && ! str_contains($all, 'Oficina')
            && ! str_contains((string) $p1?->description, 'Red Nacional') && str_contains((string) $p1?->description, 'patio'), Str::limit($all, 500));
        $this->check('posible duplicado con un inmueble propio de CLARTO (misma zona, habitaciones, m² y precio parecidos): aviso con su referencia',
            in_array($own->reference(), (array) ($rows['ref-RN1_1001']->review['duplicado'] ?? []), true)
            && ! in_array($own->reference(), (array) ($rows['ref-RN1_1004']->review['duplicado'] ?? []), true),   // staging's real Grocasa listings in Sagunto may match too
            json_encode($rows->map->review, JSON_UNESCAPED_UNICODE));

        // References (owner, 01/12/2026): «PR-2600001» for CLARTO's own, «CL1-2600001» per collaborator (year + 5 digits); the original apart.
        $code = (string) $red->refresh()->reference_code;
        $p4 = Property::query()->find($rows['ref-RN1_1004']->property_id ?? 0);
        $yy = now('Europe/Madrid')->format('y');
        $this->check('referencias: el colaborador tiene su código («CLn», distinto de los demás) y sus inmuebles «CLn-AA00001», «CLn-AA00002» (año delante) en orden; su referencia original aparte',
            preg_match('/^CL\d+$/', $code) === 1 && $code !== (string) Collaborator::query()->whereKeyNot($red->id)->where('team_id', $teamId)->latest('id')->value('reference_code')
            && $p1?->reference() === $code.'-'.$yy.'00001' && $p4?->reference() === $code.'-'.$yy.'00002' && $p1?->clarto_reference === $code.'-'.$yy.'00001'
            && ($extra[__('importacion.extra.reference')] ?? null) === 'RN1_1001', json_encode([$code, $p1?->reference(), $p4?->reference()]));
        $own2 = Property::query()->create(['team_id' => $teamId, 'created_by' => $staff->id, 'title' => "Otro inmueble ficticio propio {$tag}", 'address' => 'Zona Ficticia',
            'property_type' => 'apartment', 'status' => 'draft', 'deal_type' => 'sale', 'price' => 99000]);
        $number = fn (?Property $p): int => (int) Str::afterLast((string) $p?->reference(), '-');
        $batch = collect(range(1, 25))->map(fn (int $i): string => Property::query()->create(['team_id' => $teamId, 'created_by' => $staff->id, 'title' => "Lote ficticio {$i}",
            'address' => 'Zona Ficticia', 'property_type' => 'apartment', 'status' => 'draft', 'deal_type' => 'sale', 'price' => 1000 + $i])->reference());
        $this->check('referencias: los propios «PR-AA00001» (año y 5 cifras: no parece el primero), correlativos sin repetir ni saltar, también 25 seguidos',
            preg_match('/^PR-'.$yy.'\d{5}$/', $own->reference()) === 1 && $number($own2) === $number($own) + 1 && $batch->unique()->count() === 25
            && $batch->map(fn (string $r): int => (int) Str::afterLast($r, '-'))->values()->all() === range($number($own2) + 1, $number($own2) + 25), $own->reference().' '.$own2->reference().' '.$batch->first().'…'.$batch->last());
        $p1?->forceFill(['status' => 'available'])->save();
        $catalog = app(\App\Http\Controllers\CatalogoController::class);
        $shown = fn (string $ref): ?string => rescue(fn () => json_decode((string) $catalog->show(\Illuminate\Http\Request::create('/api/v1/catalogo/inmuebles/'.$ref, 'GET'), $ref)->getContent(), true)['data']['referencia'] ?? null, null, false);
        $route = fn (string $ref): ?string => rescue(fn () => app('router')->getRoutes()->match(\Illuminate\Http\Request::create('/api/v1/catalogo/inmuebles/'.$ref, 'GET'))->getName(), null, false);
        $this->check('referencias en el catálogo público: se publica «CLn-AA00001» y se encuentra por ella; un enlace antiguo «RE-AAAA-NNNNN» sigue abriendo el mismo inmueble',
            $shown((string) $p1?->reference()) === $p1?->reference() && $shown(\App\Support\PropertyReferences::legacy($p1)) === $p1?->reference()
            && $shown('PR-9999999') === null && $route('CL12-2600001') === 'catalogo.show' && $route('PR-2600001') === 'catalogo.show' && $route('RE-2026-00042') === 'catalogo.show',
            json_encode([$shown((string) $p1?->reference()), $route('CL12-2600001')]));
        // Municipality and zone (Grocasa, 02/12/2026: «Sagunto/Sagunt» found no town and the website showed only «Valencia»).
        $where = rescue(fn () => json_decode((string) $catalog->show(\Illuminate\Http\Request::create('/api/v1/catalogo/inmuebles/'.$p1?->reference(), 'GET'), (string) $p1?->reference())->getContent(), true)['data']['ubicacion'] ?? null, null, false);
        $place = fn (array $l): array => [($v = CollaboratorImports::attributes($l + ['provincia' => 'Valencia']))['city_id'] ?? null, $v['district_id'] ?? null];
        $sagunt = \Liberu\RealEstate\Properties\Models\City::query()->whereHas('region', fn ($q) => $q->where('slug', 'valencia'))->where('slug', 'sagunto')->first();
        [$c1, $d1] = $place(['municipio' => 'Sagunto/Sagunt', 'zona' => 'Puerto de Sagunto']);
        [$c2, $d2] = $place(['municipio' => 'Puerto de Sagunto']);
        [$c3] = $place(['municipio' => 'Gilet']);
        [$c4] = $place(['municipio' => 'GILET', 'cp' => '46149']);
        [$c5] = $place(['municipio' => "Pueblo Inventado {$tag}/Poble Inventat {$tag}"]);
        $this->check('ubicación: «Sagunto/Sagunt» es Sagunto (la web muestra el municipio, no solo la provincia); «Puerto de Sagunto» es su zona, venga como zona o como municipio; un municipio nuevo del INE se crea una vez (nombre oficial y código); lo que no es un municipio no crea nada',
            $sagunt !== null && $p1?->city_id === $sagunt->id && ($where['municipio'] ?? null) === 'Sagunto' && ($where['provincia'] ?? null) === 'Valencia'
            && $c1 === $sagunt->id && $d1 !== null && \Liberu\RealEstate\Properties\Models\District::query()->find($d1)?->name === 'Puerto de Sagunto'
            && $c2 === $sagunt->id && $d2 === $d1 && $c3 !== null && $c4 === $c3 && \Liberu\RealEstate\Properties\Models\City::query()->find($c3)?->ine_code === '46134' && $c5 === null,
            json_encode([$p1?->city_id, $sagunt?->id, $where, $c1, $d1, $c2, $d2, $c3, $c4, $c5], JSON_UNESCAPED_UNICODE));
        // Everything the network's page shows (owner, 02/12/2026: «muchísima data que nosotros no tenemos»), «No» included.
        $c = (array) $p1?->characteristics;
        $expected = ['ascensor' => 'no', 'balcon' => 'no', 'terraza' => 'si', 'jardin' => 'no', 'patio' => 'si', 'aire_acondicionado' => 'no', 'puerta_blindada' => 'si',
            'domotica' => 'no', 'parking' => 'no', 'tipo_via' => 'calle', 'trastero' => 'no', 'primera_linea_mar' => 'no', 'piscina_comunitaria' => 'no', 'piscina_privada' => 'no',
            'conserje' => 'no', 'estado' => 'segunda_mano', 'certificado' => 'en_tramite', 'orientacion' => ['noreste'], 'calefaccion' => ['individual'], 'energia_fuente' => ['propano'],
            // and what only its data holds (owner, 02/12/2026: «cuanto más, mejor»)
            'armarios_empotrados' => 'si', 'cocina_equipada' => 'si', 'cocina' => 'office', 'suelos' => ['terrazo'], 'amueblado' => 'sin_amueblar', 'suite_con_bano' => 'no', 'lavadero' => 'no',
            'barbacoa' => 'no', 'salida_humos' => 'no', 'alarma' => 'no', 'videoportero' => 'no', 'vigilancia' => 'no', 'puerta_automatica' => 'no', 'zonas_comunes' => 'no',
            'zona_deportiva' => 'no', 'zona_infantil' => 'no', 'placas_solares' => 'no'];
        $this->check('red nacional: todos los datos de la ficha (características del inmueble y de la finca, «No» incluido; vía, orientación, estado, calefacción, combustible, certificado en trámite por «999»; armarios, cocina equipada, suite, zonas comunes, videoportero…)',
            array_intersect_key($c, $expected) == $expected, json_encode(array_diff_assoc(array_map('json_encode', $expected), array_map('json_encode', array_intersect_key($c, $expected))) + ['tiene' => $c], JSON_UNESCAPED_UNICODE));
        $public = rescue(fn () => json_decode((string) $catalog->show(\Illuminate\Http\Request::create('/api/v1/catalogo/inmuebles/'.$p1?->reference(), 'GET', [], [], [], ['HTTP_ACCEPT_LANGUAGE' => '']), (string) $p1?->reference())->getContent(), true)['data'] ?? [], [], false);
        $finca = collect($public['detalles'] ?? [])->firstWhere('grupo', 'finca');
        $this->check('red nacional en el catálogo: grupo «Características de la finca» con «No» como dato; mapa aproximado (2 decimales y radio) y las coordenadas exactas solo en el panel; nunca la referencia del colaborador',
            ($finca['titulo'] ?? null) === 'Características de la finca' && collect($finca['filas'] ?? [])->firstWhere('clave', 'piscina_privada')['valor'] === 'No'
            && collect($finca['filas'] ?? [])->firstWhere('clave', 'tipo_via')['valor'] === 'Calle'
            && ($public['coordenadas'] ?? null) == ['lat' => 39.66, 'lng' => -0.23, 'precision' => 'aproximada', 'radio_m' => 750] && abs((float) $p1?->latitude - 39.662445) < 0.000001
            && ! str_contains(json_encode($public), 'RN1_') && ($extra[__('importacion.extra.reference')] ?? null) === 'RN1_1001',
            json_encode([$finca, $public['coordenadas'] ?? null], JSON_UNESCAPED_UNICODE));
        // Type (owner, 02/12/2026: «CL2-2600012 es una plaza de garaje» and showed as «Piso»; Grocasa never sends the type).
        $guess = fn (string $title, string $text, bool $rooms = false): ?string => CollaboratorImports::typeFromText([$title, $text], $rooms);
        $types = [
            $guess('¡Olvídate de dar vueltas buscando aparcamiento!', 'Se vende plaza de garaje cerrada en la zona de la playa.'),
            $guess('Espectacular', 'Adosado a pocos metros de la playa. Cuenta con un amplio garaje para unos 4 coches.', true),
            $guess('Oportunidad', 'Cuenta con 4 habitaciones y plaza de garaje incluida.', true),
            $guess('Planta baja independiente con uso comercial', 'Ofrece la posibilidad de estudiar su conversión en vivienda.'),
            $guess('Se vende trastero', 'Trastero de 6 m² en el centro.'),
            $guess('Vivienda en una localidad tranquila', 'Acogedor piso de 2 habitaciones.', true),
            CollaboratorImports::type('Plaza de garaje'), CollaboratorImports::type('Trastero'), CollaboratorImports::type('Local comercial'),
            CollaboratorImports::attributes(['titulo' => 'Se vende plaza de garaje', 'descripcion' => 'Plaza de garaje cerrada, 15 m².', 'm2' => '15'])['property_type'] ?? null,
        ];
        // «CL2-2600015 es un bajo comercial»: the change of use names it, and CLARTO's texts mention it (as a feature, cautiously).
        $premises = CollaboratorImports::attributes(['titulo' => 'Oportunidad puerto de sagunto', 'm2' => '90',
            'descripcion' => 'Gracias a su doble fachada, ofrece una excelente visibilidad. Además, cuenta con la posibilidad de realizar un cambio de uso a vivienda.']);
        $this->check('tipo: un bajo que el colaborador ofrece para cambio de uso es un local, y la posibilidad (sujeta a licencia) queda entre sus características para los textos',
            ($premises['property_type'] ?? null) === 'commercial' && in_array(__('importacion.change_of_use', [], 'es'), (array) ($premises['features'] ?? []), true)
            && ! in_array(__('importacion.change_of_use', [], 'es'), (array) (CollaboratorImports::attributes(['titulo' => 'Piso', 'descripcion' => 'Piso con cambio de uso hecho.', 'habitaciones' => '2'])['features'] ?? []), true),
            json_encode($premises, JSON_UNESCAPED_UNICODE));
        $labels = [__('clarto.property_types.parking', [], 'es'), __('clarto.property_types.parking', [], 'en'), __('clarto.property_types.parking', [], 'tr'),
            trans('catalogo.tipo.garaje', [], 'es'), trans('catalogo.tipo.garaje', [], 'en'), trans('catalogo.tipo.garaje', [], 'tr'), trans('catalogo.tipo.garaje', [], 'va'),
            trans('catalogo.tipo.trastero', [], 'va'), __('clarto.property_types.storage', [], 'es')];
        $this->check('tipo: sin tipo en el anuncio se lee del título y la descripción (lo que nombra primero; nunca garaje, trastero ni terreno con habitaciones); garaje y trastero con nombre propio en el panel y el catálogo',
            $types === ['parking', 'townhouse', null, 'commercial', 'storage', 'apartment', 'parking', 'storage', 'commercial', 'parking']
            && isset(Property::TYPES['parking'], Property::TYPES['storage']) && \App\Http\Controllers\CatalogoController::TIPOS['parking'] === 'garaje'
            && \App\Http\Controllers\CatalogoController::TIPOS['storage'] === 'trastero'
            && $labels === ['Plaza de garaje', 'Parking space', 'Otopark yeri', 'Plaza de garaje', 'Parking space', 'Otopark yeri', 'Plaça de garatge', 'Traster', 'Trastero'],
            json_encode([$types, $labels], JSON_UNESCAPED_UNICODE));

        // CLARTO's mark on the public photo (only the served copy).
        $doc = MediaDocument::query()->where('property_id', $p1?->id ?? 0)->where('kind', 'photo')->orderBy('sort_order')->first();
        $stored = sha1((string) Storage::disk('public')->get((string) $doc?->path));
        $serve = function (string $mode) use ($doc): string {
            config(['catalogo.marca_clarto' => $mode]);
            $file = app(\App\Http\Controllers\CatalogoController::class)->foto((int) $doc?->id, (int) config('catalogo.anchos_foto')[0]);
            $bytes = (string) file_get_contents($file->getFile()->getPathname());
            foreach (glob(storage_path('app/catalogo-cache').'/'.$doc?->id.'-*') ?: [] as $cached) {
                @unlink($cached);
            }

            return $bytes;
        };
        $default = config('catalogo.marca_clarto');
        $plain = $serve('ninguna');
        $stamped = $serve('todas');
        $ownPhoto = new MediaDocument(['kind' => 'photo', 'metadata' => []]);
        config(['catalogo.marca_clarto' => 'todas']);
        $always = \App\Http\Controllers\CatalogoController::stamped($doc) && \App\Http\Controllers\CatalogoController::stamped($ownPhoto)
            && ! \App\Http\Controllers\CatalogoController::stamped(new MediaDocument(['kind' => 'floorplan', 'metadata' => []]));
        config(['catalogo.marca_clarto' => 'importadas']);
        $onlyImported = \App\Http\Controllers\CatalogoController::stamped($doc) && ! \App\Http\Controllers\CatalogoController::stamped($ownPhoto);
        config(['catalogo.marca_clarto' => $default]);
        $this->check('marca de CLARTO siempre (por defecto «todas»: propias e importadas, no en planos) en la foto pública (WebP distinta), nunca en el archivo guardado; «importadas» la limita',
            $default === 'todas' && $doc !== null && str_starts_with($stamped, 'RIFF') && $plain !== $stamped
            && sha1((string) Storage::disk('public')->get((string) $doc->path)) === $stored && $always && $onlyImported);
        $p1?->forceFill(['status' => 'draft'])->save();

        // Run 2: the sitemap leaves out RN1_1001 (and with it the only link to RN1_1004, now gone) and lists a new one.
        $this->red['RN1_1004']['gone'] = true;
        $this->red['RN1_1006'] = $sagunto(['precio' => '210.000 €', 'tipo' => 'Piso', 'lat' => '39.70000000', 'lng' => '-0.30000000']);
        $this->redSitemap = str_replace('</urlset>', "  <url>\n    <loc\n      >".self::RED."/inmueble/RN1_1006/piso-en-sagunto-sagunt-valencia</loc\n    >\n  </url>\n</urlset>",
            (string) preg_replace('~\s*<url>\s*<loc\s*>[^<]*RN1_1001[^<]*</loc\s*>.*?</url>~s', '', $this->fixture('red-nacional-properties.xml')));
        $r = CollaboratorImports::run($import->refresh());
        $rows = ImportedProperty::query()->where('collaborator_id', $red->id)->get()->keyBy('external_ref');
        $p4 = Property::query()->find($rows['ref-RN1_1004']->property_id ?? 0);
        $this->check('baja confirmada: antes de retirar se vuelve a abrir la ficha; la que sigue publicada (fuera del sitemap) se mantiene, la que ya no existe se retira sin borrarla',
            $r['status'] === 'ok' && $r['counts']['nuevos'] === 1 && $r['counts']['retirados'] === 1 && $rows['ref-RN1_1001']->status === ImportedProperty::ACTIVE
            && $p1?->refresh()->status === PropertyStatus::Draft && $rows['ref-RN1_1004']->status === ImportedProperty::WITHDRAWN && $p4?->status === PropertyStatus::Withdrawn,
            json_encode($r, JSON_UNESCAPED_UNICODE));

        // Run 3: the website changes shape → alarm, nothing retired, the staff member in charge is told.
        $this->redesign = true;
        $active = ImportedProperty::query()->where('collaborator_id', $red->id)->where('status', ImportedProperty::ACTIVE)->count();
        $r = CollaboratorImports::run($import->refresh());
        $this->redesign = false;
        $this->check('la web cambia de estructura: alarma, no se importa basura, no se retira nada y se avisa al responsable en el panel',
            $r['status'] === 'alarma' && $r['counts']['nuevos'] === 0 && $r['counts']['retirados'] === 0 && $import->refresh()->last_status === 'alarma'
            && ImportedProperty::query()->where('collaborator_id', $red->id)->where('status', ImportedProperty::ACTIVE)->count() === $active
            && DB::table('notifications')->where('notifiable_id', $staff->id)->where('data', 'like', '%'.$red->name.'%')->exists(), json_encode($r, JSON_UNESCAPED_UNICODE));

        // Run 4: the authorized scope is narrowed to another town → what is now outside is retired (never deleted).
        $import->forceFill(['scope' => ['municipios' => ["Canet d'En Berenguer"], 'provincias' => ['Valencia']]])->save();
        $before = Http::recorded()->count();
        $r = CollaboratorImports::run($import->refresh());
        $rechecks = Http::recorded()->slice($before)->filter(fn (array $pair): bool => str_contains($pair[0]->url(), 'RN1_1006'))->count();
        $this->check('ámbito reducido: lo que queda fuera se retira (sin borrar) y lo ya leído en la pasada no se vuelve a pedir',
            $r['counts']['retirados'] === 2 && $r['counts']['nuevos'] === 0 && $rechecks === 1 && Property::query()->find($p1?->id)?->status === PropertyStatus::Withdrawn
            && ImportedProperty::query()->where('collaborator_id', $red->id)->where('status', ImportedProperty::ACTIVE)->doesntExist(), json_encode($r, JSON_UNESCAPED_UNICODE).' '.$rechecks);
    }

    /**
     * «NO INCLUIR fotos repetidas» (owner, 02/12/2026, Grocasa GV1_1006144: each room once as shot and once «enhanced»):
     * the same fictitious photo under another URL, larger, recompressed and «enhanced» (brighter, another framing) is
     * recognized by its content; the first in the listing's order stays and the rest never reach the catalog or
     * pisos.com; different photos (also the nearly plain ones of listing A once cleaned) are never taken as repeated.
     */
    private function repeatedPhotos(int $teamId, User $staff, string $tag): void
    {
        $img = 'https://img.colaborador-ficticio.test/';
        $print = fn (string $url): ?array => PhotoDuplicates::fingerprint($this->photo($url));
        $salon = $print($img.'rep-salon.jpg');
        $variants = ['otra URL' => $img.'otra/rep-salon.jpg', 'más grande' => $img.'rep-salon-grande.jpg', 'recomprimida' => $img.'rep-salon-recomprimida.jpg',
            'mejorada (más luz y otro encuadre)' => $img.'rep-salon-mejorada.jpg'];
        $missed = array_keys(array_filter($variants, fn (string $url): bool => ! PhotoDuplicates::same($salon, $print($url))));
        $this->check('fotos repetidas: la misma foto con otra URL, más grande, recomprimida o «mejorada» con otro encuadre se reconoce por su contenido',
            $missed === [], 'no reconocidas: '.implode(', ', $missed));
        $plain = array_map(fn (int $i): ?array => PhotoDuplicates::fingerprint($this->photo($img."fic-a1-{$i}.jpg", false)), range(1, 13));
        $confused = [];
        for ($i = 0; $i < 13; $i++) {
            for ($j = $i + 1; $j < 13; $j++) {
                if (PhotoDuplicates::same($plain[$i], $plain[$j])) {
                    $confused[] = ($i + 1).'~'.($j + 1);
                }
            }
        }
        $this->check('fotos distintas nunca son «repetidas»: otras estancias, ni las casi lisas del anuncio A ya limpias',
            ! PhotoDuplicates::same($salon, $print($img.'rep-cocina.jpg')) && ! PhotoDuplicates::same($salon, $print($img.'rep-dormitorio.jpg')) && $confused === [],
            implode(', ', $confused));

        // End to end: a listing whose photos come twice.
        $urls = [$img.'rep-salon.jpg', $img.'rep-cocina.jpg', $img.'otra/rep-salon.jpg', $img.'rep-salon-grande.jpg', $img.'rep-cocina-recomprimida.jpg',
            $img.'rep-salon-mejorada.jpg', $img.'rep-dormitorio.jpg'];
        $this->feed = '<?xml version="1.0" encoding="UTF-8"?><root><kyero><feed_version>3</feed_version></kyero><property><id>301</id><ref>FIC-R1</ref>'
            .'<price>150000</price><price_freq>sale</price_freq><type>apartment</type><town>Pueblo Ficticio</town><province>Provincia Ficticia</province><beds>2</beds>'
            .'<desc><es>Piso ficticio con fotos repetidas.</es></desc><images>'
            .implode('', array_map(fn (string $u, int $i): string => '<image id="'.($i + 1).'"><url>'.$u.'</url></image>', $urls, array_keys($urls))).'</images></property></root>';
        $collaborator = $this->collaborator($teamId, $staff, "Fotos Repetidas Ficticia {$tag}");
        $import = CollaboratorImport::query()->create(['team_id' => $teamId, 'collaborator_id' => $collaborator->id, 'source' => 'feed', 'feed_url' => self::FEED,
            'feed_format' => 'kyero', 'authorized_at' => now()->subDay(), 'schedule' => 'manual']);
        $r = CollaboratorImports::run($import);
        $p = Property::query()->find(ImportedProperty::query()->where('collaborator_id', $collaborator->id)->value('property_id'));
        $docs = MediaDocument::query()->where('property_id', $p?->id ?? 0)->where('kind', 'photo')->orderBy('sort_order')->get()->values();
        $twinOf = fn (int $i): ?int => ($twin = data_get($docs[$i]->metadata ?? [], PhotoDuplicates::FLAG)) === null ? null : $docs->search(fn (MediaDocument $d): bool => $d->id === $twin);
        $this->check('importación: las 7 fotos se guardan en su orden; las 4 repetidas quedan ocultas señalando la que se queda (la primera del anuncio)',
            $r['counts']['nuevos'] === 1 && $docs->count() === 7 && array_map($twinOf, range(0, 6)) === [null, null, 0, 0, 1, 0, null]
            && DB::table('activity_log')->where('event', 'fotos_repetidas')->where('subject_id', $p?->id)->exists(),
            json_encode([$r['counts'], array_map($twinOf, range(0, $docs->count() - 1))]));
        $p?->forceFill(['status' => PropertyStatus::Available])->save();
        $catalog = app(\App\Http\Controllers\CatalogoController::class);
        $images = rescue(fn () => json_decode((string) $catalog->show(\Illuminate\Http\Request::create('/api/v1/catalogo/inmuebles/'.$p?->reference(), 'GET'), (string) $p?->reference())->getContent(), true)['data']['galeria'] ?? null, null, false);
        $images = is_array($images) ? array_column($images, 'src') : null;
        try {
            $catalog->foto((int) $docs[2]->id, (int) config('catalogo.anchos_foto')[0]);
            $served = true;
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException) {
            $served = false;
        }
        $this->check('catálogo y pisos.com: solo las 3 distintas, en su orden; una repetida no se sirve ni con su enlace',
            is_array($images) && count($images) === 3 && count(\App\Portals\Pisos\PisosPayload::photos($p)) === 3 && ! $served
            && collect($images)->every(fn (string $u): bool => ! str_contains($u, '/fotos/'.$docs[2]->id.'/') && ! str_contains($u, '/fotos/'.$docs[5]->id.'/')),
            json_encode([$images, $served]));
        $p?->forceFill(['status' => PropertyStatus::Draft])->save();

        $before = Http::recorded()->count();
        $r = CollaboratorImports::run($import->refresh());
        $this->check('segunda lectura: no se descarga nada otra vez y siguen ocultas las mismas',
            $r['counts']['fotos'] === 0 && $r['counts']['sin_cambios'] === 1 && array_map($twinOf, range(0, 6)) === [null, null, 0, 0, 1, 0, null]
            && Http::recorded()->slice($before)->every(fn (array $pair): bool => ! str_contains($pair[0]->url(), 'rep-')), json_encode($r['counts']));

        // The command for what was imported before the rule: dry run first (says what, changes nothing), then --aplicar.
        MediaDocument::query()->where('property_id', $p?->id ?? 0)->get()->each(fn (MediaDocument $d) => $d->forceFill(['metadata' => array_diff_key((array) $d->metadata, [PhotoDuplicates::FLAG => true])])->save());
        $flags = fn (): int => MediaDocument::query()->where('property_id', $p?->id ?? 0)->get()->filter(fn (MediaDocument $d): bool => PhotoDuplicates::isRepeated($d))->count();
        \Illuminate\Support\Facades\Artisan::call('clarto:fotos-repetidas', ['--colaborador' => $collaborator->id]);
        $dry = \Illuminate\Support\Facades\Artisan::output();
        $flagsAfterDry = $flags();
        \Illuminate\Support\Facades\Artisan::call('clarto:fotos-repetidas', ['--colaborador' => $collaborator->id, '--aplicar' => true]);
        $applied = \Illuminate\Support\Facades\Artisan::output();
        $this->check('«clarto:fotos-repetidas»: la simulación dice qué ocultaría (#3, #4 y #6 repiten #1; #5 repite #2) sin tocar nada; con --aplicar las oculta',
            str_contains($dry, (string) $p?->reference()) && str_contains($dry, '#3 repite #1') && str_contains($dry, '#5 repite #2') && str_contains($dry, 'SIMULACIÓN')
            && $flagsAfterDry === 0 && str_contains($applied, 'HECHO') && $flags() === 4, $dry.' / '.$applied);
    }

    /** A listing page of the fictitious national network (404 when gone; a page without data after a «redesign»). */
    private function redPage(string $ref): \GuzzleHttp\Promise\PromiseInterface
    {
        $p = $this->red[$ref] ?? null;
        if ($p === null || ($p['gone'] ?? false)) {
            return Http::response('no encontrado', 404);
        }
        if ($this->redesign) {
            return Http::response('<html lang="es"><body><h1>Nuestra nueva web</h1><p>Cargando inmueble…</p></body></html>', 200, ['Content-Type' => 'text/html']);
        }
        $links = implode(' ', array_map(fn (string $l): string => '<a href="/inmueble/'.$l.'">Ver inmueble</a>', $p['enlaces'] ?? []));

        return Http::response(strtr($this->fixture('red-nacional-ficha.html'), ['{{REF}}' => $ref, '{{UUID}}' => md5($ref), '{{TITLE}}' => 'PLANTA BAJA FICTICIA CON TERRAZA',
            '{{LOCATION}}' => $p['municipio'], '{{PROVINCE}}' => $p['provincia'], '{{OP}}' => $p['op'], '{{PRICE}}' => $p['precio'], '{{TYPE}}' => $p['tipo'],
            '{{SOLD}}' => ($p['vendido'] ?? false) ? 'true' : 'false', '{{LAT}}' => $p['lat'], '{{LNG}}' => $p['lng'], '{{RELATED}}' => $links]), 200, ['Content-Type' => 'text/html; charset=utf-8']);
    }

    private function http(string $uri): \Symfony\Component\HttpFoundation\Response
    {
        $kernel = app(\Illuminate\Contracts\Http\Kernel::class);
        $request = \Illuminate\Http\Request::create($uri, 'GET');
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        return $response;
    }

    /**
     * A fictitious JPEG per URL (same bytes every time): random shapes; the Kyero listing A photos are a smooth room
     * with a few objects carrying the collaborator's marks — a translucent white ring in the centre (α 0.4, like
     * Grocasa's «G») and an opaque logo in the bottom-right corner — ($marked false: the same room without them);
     * the web OG photo names the brand in a JPEG comment.
     */
    private function photo(string $url, bool $marked = true): string
    {
        static $cache = [];
        if (isset($cache[$url.$marked])) {
            return $cache[$url.$marked];
        }
        // The same photo again (repeatedPhotos): under another URL, larger, recompressed or «enhanced» (brighter, cropped
        // and stretched to 16:9, as Grocasa's second copy of a room).
        $canonical = preg_match('~/rep-([a-z]+)(?:-(grande|recomprimida|mejorada))?\.jpg$~', $url, $m) ? 'https://img.colaborador-ficticio.test/rep-'.$m[1].'.jpg' : $url;
        if ($canonical !== $url) {
            $img = imagecreatefromstring($this->photo($canonical));
            $img = match ($m[2] ?? '') {
                'grande' => imagescale($img, 800, 600),
                'mejorada' => imagescale(imagecrop($img, ['x' => 16, 'y' => 20, 'width' => 288, 'height' => 190]) ?: $img, 480, 270),
                default => $img,
            };
            if (($m[2] ?? '') === 'mejorada') {
                imagefilter($img, IMG_FILTER_BRIGHTNESS, 30);
                imagefilter($img, IMG_FILTER_CONTRAST, -15);
            }
            ob_start();
            imagejpeg($img, null, ($m[2] ?? '') === 'recomprimida' ? 25 : 90);

            return $cache[$url.$marked] = (string) ob_get_clean();
        }
        mt_srand(crc32($url));
        $img = imagecreatetruecolor(320, 240);
        if (str_contains($url, '/fic-a1-')) {
            $base = mt_rand(40, 140);
            for ($y = 0; $y < 240; $y++) {
                $v = $base + intdiv($y, 3);
                imageline($img, 0, $y, 319, $y, imagecolorallocate($img, $v, (int) ($v * 0.9), (int) ($v * 0.8)));
            }
            for ($i = 0; $i < 3; $i++) {
                $x = mt_rand(0, 290);
                $y = mt_rand(0, 210);
                imagefilledrectangle($img, $x, $y, $x + mt_rand(8, 28), $y + mt_rand(8, 28), imagecolorallocate($img, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255)));
            }
            if ($marked) {
                for ($y = 60; $y <= 180; $y++) {
                    for ($x = 100; $x <= 220; $x++) {
                        $r = hypot($x - 160, $y - 120);
                        if ($r >= 40 && $r <= 54) {
                            $c = imagecolorat($img, $x, $y);
                            [$cr, $cg, $cb] = array_map(fn (int $v): int => (int) round(0.4 * 255 + 0.6 * $v), [($c >> 16) & 255, ($c >> 8) & 255, $c & 255]);
                            imagesetpixel($img, $x, $y, imagecolorallocate($img, $cr, $cg, $cb));
                        }
                    }
                }
                imagefilledrectangle($img, 270, 214, 309, 229, imagecolorallocate($img, 255, 255, 255));
                imagestring($img, 2, 280, 215, 'IF', imagecolorallocate($img, 0, 0, 0));
            }
        } else {
            imagefill($img, 0, 0, imagecolorallocate($img, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255)));
            for ($i = 0; $i < 14; $i++) {
                $x = mt_rand(0, 300);
                $y = mt_rand(0, 220);
                imagefilledrectangle($img, $x, $y, $x + mt_rand(20, 140), $y + mt_rand(20, 100), imagecolorallocate($img, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255)));
            }
        }
        ob_start();
        imagejpeg($img, null, 90);
        $bytes = (string) ob_get_clean();
        imagedestroy($img);
        mt_srand();
        if (str_contains($url, 'web-2-a')) {
            $comment = 'Foto (c) Colaborador Ficticio';
            $bytes = substr($bytes, 0, 2)."\xFF\xFE".pack('n', strlen($comment) + 2).$comment.substr($bytes, 2);
        }

        return $cache[$url.$marked] = $bytes;
    }

    private function collaborator(int $teamId, User $staff, string $name): Collaborator
    {
        $c = Collaborator::query()->create(['team_id' => $teamId, 'kind' => 'empresa', 'name' => $name, 'email' => Str::slug($name).'@example.test',
            'locale' => 'es', 'owner_id' => $staff->id, 'status' => Collaborator::PENDING, 'created_by' => $staff->id]);
        $this->collaborators[] = $c->id;

        return $c;
    }

    private function fakeSites(): void
    {
        $jpeg = fn (string $url): string => $this->photo($url);
        Http::fake(function (ClientRequest $request) use ($jpeg) {
            $url = $request->url();
            $path = (string) parse_url($url, PHP_URL_PATH);

            return match (true) {
                // Simulated IOPaint: answers the WHOLE photo inverted, so only the paste-back decides what changes.
                str_starts_with($url, self::IOPAINT) => (function () use ($request) {
                    $img = imagecreatefromstring(base64_decode((string) ($request->data()['image'] ?? ''))) ?: imagecreatetruecolor(1, 1);
                    imagefilter($img, IMG_FILTER_NEGATE);
                    ob_start();
                    imagepng($img);

                    return Http::response((string) ob_get_clean(), 200, ['Content-Type' => 'image/png']);
                })(),
                $url === self::FEED => Http::response($this->feed, $this->feedStatus, ['Content-Type' => 'application/xml']),
                $url === self::JSON => Http::response($this->fixture('generico.json'), 200, ['Content-Type' => 'application/json']),
                str_ends_with($path, '.pdf') => Http::response("%PDF-1.4\n% plano ficticio\n", 200, ['Content-Type' => 'application/pdf']),
                str_starts_with($url, 'https://img.colaborador-ficticio.test/'), str_starts_with($url, self::WEB.'/fotos/') => Http::response($jpeg($url), 200, ['Content-Type' => 'image/jpeg']),
                $path === '/en/property/fic-web-1' => Http::response($this->fixture('ficha-jsonld-en.html'), 200, ['Content-Type' => 'text/html']),
                $url === self::WEB.'/robots.txt' => Http::response($this->fixture('robots.txt'), 200, ['Content-Type' => 'text/plain']),
                $url === self::WEB.'/sitemap.xml' => Http::response($this->fixture('sitemap.xml'), 200, ['Content-Type' => 'application/xml']),
                $path === '/inmueble/fic-web-1' => Http::response($this->fixture('ficha-jsonld.html'), 200, ['Content-Type' => 'text/html']),
                $path === '/inmueble/fic-web-2' => Http::response($this->fixture('ficha-og.html'), 200, ['Content-Type' => 'text/html']),
                $url === self::RED.'/robots.txt' => Http::response($this->fixture('red-nacional-robots.txt'), 200, ['Content-Type' => 'text/plain']),
                $url === self::RED.'/sitemap.xml' => Http::response($this->fixture('red-nacional-sitemap.xml'), 200, ['Content-Type' => 'text/xml']),
                $url === self::RED.'/sitemaps/properties.xml' => Http::response($this->redSitemap, 200, ['Content-Type' => 'text/xml']),
                $url === self::RED.'/sitemaps/blog.xml' => Http::response('<urlset><url><loc>'.self::RED.'/blog/consejos-ficticios</loc></url></urlset>', 200, ['Content-Type' => 'text/xml']),
                str_starts_with($url, 'https://cdn.red-nacional-ficticia.test/') => Http::response($jpeg($url), 200, ['Content-Type' => 'image/jpeg']),
                str_starts_with($url, self::RED.'/inmueble/') => $this->redPage((string) Str::of($path)->after('/inmueble/')->before('/')),
                // Simulated WAHA (the panel's WhatsApp line): nothing ever reaches a real number.
                str_starts_with($url, self::WAHA) => $path === '/api/sendText'
                    ? (function () use ($request) {
                        $this->whatsappSent[] = $request->data();

                        return Http::response(['id' => 'true_'.($request->data()['chatId'] ?? '').'_PRUEBA'], 201);
                    })()
                    : Http::response(['name' => 'default', 'status' => 'WORKING', 'me' => ['id' => '34960000000@c.us']]),
                default => Http::response('no encontrado', 404),
            };
        });
    }

    private function fakeAi(): void
    {
        app()->instance(ListingAi::class, new class($this->aiCalls) implements ListingAi
        {
            public function __construct(private int &$calls) {}

            public function extract(string $url, string $text): array
            {
                $this->calls++;

                return str_contains($text, '340.000') ? ['es_inmueble' => true, 'precio' => 340000, 'operacion' => 'venta', 'tipo' => 'casa', 'm2' => 150,
                    'habitaciones' => 4, 'banos' => 2, 'municipio' => 'Pueblo Ficticio', 'zona' => 'Zona Norte Ficticia', 'referencia' => 'WEB-REF-2'] : ['es_inmueble' => false];
            }
        });
    }

    /** @return list<string> source URLs of the property's imported media of a kind, in display order */
    private function origins(?Property $property, string $kind): array
    {
        return MediaDocument::query()->where('property_id', $property?->id ?? 0)->where('kind', $kind)->orderBy('sort_order')->orderBy('id')->get()
            ->map(fn (MediaDocument $d) => data_get($d->metadata, 'origen'))->filter()->values()->all();
    }

    /** @param list<string> $expected */
    private function propertyPage(?Property $property, Team $team, array $expected): bool
    {
        Filament::setCurrentPanel('admin');
        Filament::setTenant($team, isQuiet: true);
        $html = (string) \Livewire\Livewire::test(EditProperty::class, ['record' => $property?->id])->html();
        $missing = array_filter($expected, fn (string $s): bool => ! str_contains($html, e($s)) && ! str_contains($html, $s));
        if ($missing !== []) {
            $this->line('   falta en la ficha: '.implode(' | ', $missing));
        }

        return $missing === [];
    }

    private function requests(?string $host = null): int
    {
        return Http::recorded(fn (ClientRequest $q): bool => $host === null || parse_url($q->url(), PHP_URL_HOST) === $host)->count();
    }

    private function fixture(string $name): string
    {
        return (string) file_get_contents(database_path('fixtures/importacion/'.$name));
    }

    private function actAs(User $user): void
    {
        app('session')->driver()->flush();
        auth()->forgetGuards();
        auth()->guard('web')->setUser($user);
        auth()->shouldUse('web');
    }

    private function check(string $label, bool $ok, string $detail = ''): void
    {
        $ok ? $this->pass++ : $this->fail++;
        $this->line(($ok ? 'PASS  ' : 'FAIL  ').$label.(! $ok && $detail !== '' ? '  ['.$detail.']' : ''));
    }
}
