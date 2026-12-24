<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Acquisition\GhlHandoff;
use App\Ai\Contracts\TextCompleter;
use App\Ai\PropertyTextWriter;
use App\Filament\ClartoNavigation;
use App\Filament\Pages\ServiceProviders;
use App\Models\AiSetting;
use App\Models\PortalListing;
use App\Models\PropertyText;
use App\Models\User;
use App\Modules\ClartoModules;
use App\Modules\ModuleDisabled;
use App\Modules\ModuleStatus;
use App\Portals\Pisos\PisosConnector;
use Illuminate\Console\Command;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Liberu\Foundation\ModuleManager\Exceptions\ModuleActivationRefused;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\RealEstate\Properties\Models\City;
use Liberu\RealEstate\Properties\Models\Property;
use Liberu\RealEstate\Properties\Models\Region;
use Throwable;

/**
 * CLARTO modules end to end: listed with version and status, pending configuration detected, switching a module off
 * refuses new operations (actions, API, webhook, model writes) while existing rows stay, switching it on restores
 * them, and only administrators manage modules. Runs in a rolled-back transaction (module choices included): nothing
 * is kept, no external service is called (Http::preventStrayRequests).
 *
 *   php artisan clarto:modulos-prueba
 */
final class TestClartoModules extends Command
{
    protected $signature = 'clarto:modulos-prueba';

    protected $description = 'Test the CLARTO modules (list, pending configuration, disable/enable gating; nothing is kept)';

    private const MEDIA = 'Liberu\\RealEstate\\MediaAndDocuments\\Models\\MediaDocument';

    private const ENVELOPE = 'Liberu\\RealEstate\\MediaAndDocuments\\Models\\DocumentEnvelope';

    private int $pass = 0;

    private int $fail = 0;

    public function handle(): int
    {
        Http::preventStrayRequests();
        $config = config()->all();

        DB::beginTransaction();
        try {
            $this->listing();
            $this->pendingConfiguration();
            $this->captacion();
            $this->idiomas();
            $this->traduccionIa();
            $this->detalles();
            $this->pisos();
            $this->documentos();
            $this->firma();
            $this->whatsapp();
            $this->permissions();
        } finally {
            DB::rollBack();
            config($config);
            app()->forgetInstance(ClartoModules::CHOICES);
        }

        $this->line(sprintf('RESULT: %d passed, %d failed (database rolled back; no external service called)', $this->pass, $this->fail));

        return $this->fail === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function listing(): void
    {
        $this->info('1. Módulos listados');
        $rows = ClartoModules::rows();
        $this->table(['Módulo', 'Nombre', 'Versión', 'Estado', 'Nota'], array_map(fn (array $r): array => [
            $r['module'], $r['name'], $r['version'], ModuleStatus::from($r['status'])->label(), mb_strimwidth((string) $r['note'], 0, 70, '…'),
        ], $rows));

        foreach ([ClartoModules::FIRMA, ClartoModules::DOCUMENTOS, ClartoModules::WHATSAPP, ClartoModules::IDIOMAS] as $key) {
            $row = $rows[ClartoModules::moduleName($key)] ?? null;
            $this->check("«{$key}» aparece con nombre, versión y estado", $row !== null && filled($row['name']) && preg_match('/^\d+\.\d+\.\d+$/', $row['version']) === 1 && ModuleStatus::tryFrom($row['status']) !== null);
        }
        // WhatsApp (WAHA) and signing (DocuSeal) are in this build: never «Pendiente de implementar» once switched on.
        foreach ([ClartoModules::FIRMA, ClartoModules::WHATSAPP] as $key) {
            $was = ClartoModules::switchedOn($key);
            ClartoModules::enable($key);
            $this->check("«{$key}» implementado: activado sale «Activado» o «Pendiente de configurar», nunca «Pendiente de implementar»",
                ClartoModules::isImplemented($key) && in_array(ClartoModules::status($key), [ModuleStatus::Enabled, ModuleStatus::PendingConfiguration], true), ClartoModules::status($key)->value);
            $was || ClartoModules::disable($key);
        }
        $driver = config('firma.driver');
        config(['firma.driver' => 'simulado']);
        $was = ClartoModules::switchedOn(ClartoModules::FIRMA);
        ClartoModules::enable(ClartoModules::FIRMA);
        $this->check('firma sin DocuSeal en el servidor: «Pendiente de configurar» con el motivo', ClartoModules::status(ClartoModules::FIRMA) === ModuleStatus::PendingConfiguration
            && str_contains((string) ClartoModules::missingConfiguration(ClartoModules::FIRMA), 'DocuSeal'));
        $was || ClartoModules::disable(ClartoModules::FIRMA);
        config(['firma.driver' => $driver]);
        $this->check('los manifiestos son features de Liberu (module_type feature)', collect(ClartoModules::manifests())->every(fn ($m): bool => $m->isFeature()));
    }

    private function pendingConfiguration(): void
    {
        $this->info('2. Pendiente de configurar');
        ClartoModules::enable(ClartoModules::CAPTACION);
        config(['ghl.token' => null, 'ghl.location_id' => 'LOC', 'ghl.pipeline_id' => 'PIPE', 'ghl.webhook_secret' => 'secreto-modulos']);
        $row = ClartoModules::rows()[ClartoModules::moduleName(ClartoModules::CAPTACION)];
        $this->check('captación sin token de GHL: «Pendiente de configurar» y nombra lo que falta (sin valores)',
            ClartoModules::status(ClartoModules::CAPTACION) === ModuleStatus::PendingConfiguration && str_contains((string) $row['note'], 'GHL_API_TOKEN'));
        $this->check('pendiente de configurar no bloquea: el módulo sigue activo', ClartoModules::enabled(ClartoModules::CAPTACION));
        config(['ghl.token' => 'pit-prueba']);
        $this->check('con la configuración completa: «Activado»', ClartoModules::status(ClartoModules::CAPTACION) === ModuleStatus::Enabled);

        config(['pisos.driver' => 'simulado']);
        $this->check('pisos.com en simulación: «Pendiente de configurar»', ClartoModules::status(ClartoModules::PISOS) === ModuleStatus::PendingConfiguration);

        $idiomas = ClartoModules::status(ClartoModules::IDIOMAS);
        $this->check('idiomas: «Activado» con clave de IA o «Pendiente de configurar» sin ella ('.$idiomas->label().')',
            in_array($idiomas, [ModuleStatus::Enabled, ModuleStatus::PendingConfiguration], true));

        config(['modules.disabled' => [ClartoModules::moduleName(ClartoModules::WHATSAPP)]]);
        try {
            ClartoModules::enable(ClartoModules::WHATSAPP);
            $refused = false;
        } catch (ModuleActivationRefused) {
            $refused = true;
        }
        $this->check('MODULES_DISABLED manda: bloqueado y no se puede activar desde el panel', $refused && ClartoModules::locked(ClartoModules::WHATSAPP) !== null && ! ClartoModules::enabled(ClartoModules::WHATSAPP));
        config(['modules.disabled' => []]);
    }

    private function captacion(): void
    {
        $this->info('3. Captación GoHighLevel (webhook)');
        $kernel = app(Kernel::class);
        $post = fn (array $body) => $kernel->handle(Request::create('/api/v1/ghl/oportunidad-ganada', 'POST', [], [], [], [
            'HTTP_X_CLARTO_WEBHOOK_SECRET' => 'secreto-modulos', 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        ], (string) json_encode($body)));
        $history = GhlHandoff::query()->count();

        ClartoModules::disable(ClartoModules::CAPTACION);
        $response = $post(['opportunity_id' => 'OPP-MODULOS-1']);
        $body = json_decode((string) $response->getContent(), true);
        $this->check('desactivado: el webhook responde 403 con mensaje claro y no abre expediente',
            $response->getStatusCode() === 403 && ($body['estado'] ?? null) === 'desactivado' && str_contains((string) ($body['message'] ?? ''), ClartoModules::displayName(ClartoModules::CAPTACION)));
        $this->check('el historial de captaciones se conserva', GhlHandoff::query()->count() === $history);

        ClartoModules::enable(ClartoModules::CAPTACION);
        $this->check('reactivado: el webhook vuelve a aceptar (llega a la validación: 422 sin id)', $post([])->getStatusCode() === 422);
    }

    private function idiomas(): void
    {
        $this->info('4. Idiomas y traducción');
        $property = $this->property();

        ClartoModules::enable(ClartoModules::IDIOMAS);
        $existing = PropertyText::query()->updateOrCreate(['property_id' => $property->getKey(), 'locale' => 'en', 'status' => PropertyText::APPROVED], ['title' => 'Modules test '.uniqid()]);
        $texts = PropertyText::query()->count();

        ClartoModules::disable(ClartoModules::IDIOMAS);
        $result = PropertyTextWriter::make()->generateAll($property);
        $this->check('desactivado: la IA no se llama y explica por qué', $result['saved'] === [] && $result['error'] === ClartoModules::refusal(ClartoModules::IDIOMAS));
        $this->check('desactivado: no se crea un borrador nuevo', $this->refused(fn () => PropertyText::query()->create(['property_id' => $property->getKey(), 'locale' => 'tr', 'status' => PropertyText::DRAFT, 'title' => 'x'])));
        $this->check('desactivado: no se edita una traducción', $this->refused(fn () => $existing->fresh()->update(['title' => 'cambio'])));
        $this->check('desactivado: guardar sin cambios no se bloquea (el formulario del inmueble sigue guardando)', ! $this->refused(fn () => $existing->fresh()->save()));
        $this->check('desactivado: las traducciones existentes se conservan', PropertyText::query()->count() === $texts && PropertyText::query()->whereKey($existing->getKey())->exists());
        $this->check('desactivado: el texto aprobado en castellano no es parte del módulo', ! $this->refused(fn () => PropertyText::query()->updateOrCreate(['property_id' => $property->getKey(), 'locale' => 'es', 'status' => PropertyText::APPROVED], ['summary' => 'Resumen '.uniqid()])));

        ClartoModules::enable(ClartoModules::IDIOMAS);
        $this->check('reactivado: se vuelven a crear borradores', ! $this->refused(fn () => PropertyText::query()->updateOrCreate(['property_id' => $property->getKey(), 'locale' => 'tr', 'status' => PropertyText::DRAFT], ['title' => 'Borrador '.uniqid()])));
    }

    /**
     * AI translation of the approved Castilian (provider simulated with Http::fake; fictitious key and property): drafts
     * en/tr with source ia, never published until approved, no key → «Pendiente de configurar» without calling anyone,
     * a reviewed translation or a draft a person corrected is never written over, and another TextCompleter can be bound.
     */
    private function traduccionIa(): void
    {
        $this->info('4b. Traducción asistida por IA (proveedor simulado)');
        ClartoModules::enable(ClartoModules::IDIOMAS);

        $calls = [];
        $answers = [
            'en' => ['title' => 'Fictitious flat for sale in Valencia', 'summary' => 'Fictitious 70 m² flat.', 'description' => 'Fictitious flat of 70 m² for sale in Valencia for 120.000 EUR.', 'seo_title' => 'Fictitious flat in Valencia', 'seo_description' => 'Fictitious flat of 70 m² in Valencia.'],
            'tr' => ['title' => 'Valencia\'da satılık hayali daire', 'summary' => '70 m² hayali daire.', 'description' => 'Valencia\'da 120.000 EUR fiyatla satılık 70 m² hayali daire.', 'seo_title' => 'Valencia\'da hayali daire', 'seo_description' => 'Valencia\'da 70 m² hayali daire.'],
            'es' => ['title' => 'Piso en venta en Valencia de 70 m² (ficticio)', 'summary' => 'Piso ficticio de 70 m² en venta.', 'description' => 'Piso en venta en Valencia, ficticio, de 70 m² por 120.000 EUR. Reescrito para SEO.', 'seo_title' => 'Piso en venta en Valencia · 70 m² · ficticio', 'seo_description' => 'Piso ficticio en venta en Valencia de 70 m² por 120.000 EUR. Pide información.'],
            'va' => ['title' => 'Pis fictici en venda a València', 'summary' => 'Pis fictici de 70 m².', 'description' => 'Pis fictici de 70 m² en venda a València per 120.000 EUR.', 'seo_title' => 'Pis fictici a València', 'seo_description' => 'Pis fictici de 70 m² a València.'],
        ];
        $emptyOn = null;   // a language the free model answers with nothing (the paid fallback must step in)
        $quotaOn = null;   // a language whose request answers «credits used up» (HTTP 402), to test the complete-or-nothing rule
        $perDay = false;   // OpenRouter answers «free-models-per-day» (the daily cap of its free models)
        $proseOnce = null;   // a language answered once in prose instead of JSON (OpenCode's DeepSeek did, 02/12/2026)
        Http::fake(['openrouter.ai/api/v1/chat/completions' => function ($request) use (&$calls, $answers, &$quotaOn, &$emptyOn, &$perDay, &$proseOnce) {
            if ($perDay) {
                $calls[] = 'dia';

                return Http::response(['error' => ['message' => 'Rate limit exceeded: free-models-per-day (prueba)']], 429);
            }
            $system = (string) data_get($request->data(), 'messages.0.content');
            $locale = str_contains($system, 'Escribe en castellano de España') ? 'es' : (str_contains($system, 'turco') ? 'tr' : (str_contains($system, 'valenciano') ? 'va' : 'en'));
            $calls[] = $locale;
            if ($locale === $quotaOn) {
                return Http::response(['error' => ['message' => 'Insufficient credits (prueba)']], 402);
            }
            if ($locale === $proseOnce) {
                $proseOnce = null;

                return Http::response(['model' => 'proveedor/modelo-ficticio:free', 'choices' => [['message' => ['content' => 'Aquí tienes el anuncio adaptado: un piso ficticio en Valencia.']]]]);
            }
            if ($locale === $emptyOn && data_get($request->data(), 'model') !== 'proveedor/pago-ficticio') {
                return Http::response(['model' => 'proveedor/modelo-ficticio:free', 'choices' => [['message' => ['content' => '']]]]);
            }

            return Http::response(['model' => 'proveedor/modelo-ficticio:free', 'choices' => [['message' => ['content' => json_encode($answers[$locale], JSON_UNESCAPED_UNICODE)]]]]);
        }]);

        $property = $this->property();
        $property->forceFill(['description' => 'Piso ficticio de 70 m² en venta en Valencia por 120.000 EUR. Texto aprobado para la prueba.'])->save();
        $drafts = fn (): int => PropertyText::query()->where('property_id', $property->getKey())->where('status', PropertyText::DRAFT)->count();
        $text = fn (string $locale, string $status): ?PropertyText => PropertyText::query()->where('property_id', $property->getKey())->where('locale', $locale)->where('status', $status)->first();

        // No key: «Pendiente de configurar», the button explains it and nobody is called.
        // Drafts first (the review flow); «publish without review» is checked further down.
        AiSetting::current()->forceFill(['provider' => 'openrouter', 'openrouter_api_key' => null, 'opencode_api_key' => null, 'opencode_model' => null, 'translation_model' => 'proveedor/modelo-ficticio:free', 'auto_publish_texts' => false, 'paid_fallback_model' => null])->save();   // independent of the live settings (no paid fallback in the counts)
        $result = PropertyTextWriter::make()->translateApproved($property);
        $this->check('sin clave de IA: idiomas «Pendiente de configurar»', ClartoModules::status(ClartoModules::IDIOMAS) === ModuleStatus::PendingConfiguration);
        $this->check('sin clave de IA: el botón explica que falta la clave y dónde se pone, sin llamar a nadie ni crear borradores',
            $result['saved'] === [] && str_contains((string) $result['error'], __('Pending configuration')) && str_contains((string) $result['error'], ServiceProviders::getNavigationLabel().' → '.__('proveedores.pestanas.ia'))
            && $calls === [] && $drafts() === 0);

        // With a (fictitious) key: drafts en and tr from the approved Castilian.
        AiSetting::current()->forceFill(['openrouter_api_key' => 'clave-ficticia-de-prueba'])->save();
        $this->check('con clave de IA: idiomas «Activado»', ClartoModules::status(ClartoModules::IDIOMAS) === ModuleStatus::Enabled);
        $result = PropertyTextWriter::make()->translateApproved($property);
        $en = $text('en', PropertyText::DRAFT);
        $tr = $text('tr', PropertyText::DRAFT);
        $this->check('traduce el castellano aprobado: borradores EN, TR y VA (source ia, modelo anotado)',
            $result['saved'] === ['en', 'tr', 'va'] && $result['error'] === null && $calls === ['en', 'tr', 'va']
            && $text('va', PropertyText::DRAFT)?->title === $answers['va']['title']
            && $en?->source === PropertyText::SOURCE_AI && $tr?->source === PropertyText::SOURCE_AI
            && $en->title === $answers['en']['title'] && $tr->title === $answers['tr']['title'] && $tr->model === 'proveedor/modelo-ficticio:free');
        $sent = collect(Http::recorded())->map(fn (array $pair): string => json_encode($pair[0]->data(), JSON_UNESCAPED_UNICODE))->implode("\n");
        $this->check('al proveedor solo va el texto aprobado del anuncio (ni dirección ni propietario)',
            str_contains($sent, 'Texto aprobado para la prueba') && ! str_contains($sent, 'Calle Ficticia'));
        $this->check('los borradores no se publican: la web sigue mostrando el castellano en EN y TR',
            $text('en', PropertyText::APPROVED) === null && $text('tr', PropertyText::APPROVED) === null
            && PropertyText::resolve($property->refresh(), 'en')['values']['title'] === $property->title
            && PropertyText::resolve($property, 'tr')['languages']['description'] === 'es');

        // A model that answers once in prose instead of JSON is asked again (it used to end as «formato esperado»).
        $proseOnce = 'en';
        $before = count($calls);
        $result = PropertyTextWriter::make()->regenerate($property, 'en');
        $this->check('respuesta sin el formato JSON: se pide otra vez y el borrador se guarda (antes fallaba con «formato esperado»)',
            $result['saved'] === ['en'] && $result['error'] === null && array_slice($calls, $before) === ['en', 'en'] && $proseOnce === null, json_encode([$result, array_slice($calls, $before)]));
        $parsed = PropertyTextWriter::parse('{"title": "Piso en venta en Sagunto | CLARTO", "seo_title": "Piso en venta en Sagunto"}');
        $this->check('el título del anuncio no acaba en «| CLARTO» (se ve en las tarjetas de la web)',
            $parsed['title'] === 'Piso en venta en Sagunto', (string) $parsed['title']);
        $this->check('certificado energético: el 999 de los portales («en trámite») no es una cifra, la letra se conserva',
            \App\Collaborators\Import\ListingFields::energy('G 999') === ['G', null] && \App\Collaborators\Import\ListingFields::energy('E 180,5') === ['E', 180.5]);

        // A person corrects the Turkish draft: it becomes theirs and no AI proposal replaces it.
        $tr->update(['title' => 'Valencia\'da satılık daire (düzeltildi)']);
        $this->check('corregir un borrador de IA en la ficha lo marca como de una persona (source manual)', $tr->fresh()?->source === PropertyText::SOURCE_MANUAL);
        $before = count($calls);
        $result = PropertyTextWriter::make()->regenerate($property, 'tr');
        $this->check('«Traducir al Türkçe con IA» no sustituye el borrador corregido: lo explica y no llama a la IA',
            $result['saved'] === [] && isset($result['skipped']['tr']) && count($calls) === $before && $text('tr', PropertyText::DRAFT)?->title === 'Valencia\'da satılık daire (düzeltildi)');

        // Approving: the English draft becomes the published text, reviewed by a person.
        PropertyTextWriter::approve($property->refresh(), 'en');
        $approved = $text('en', PropertyText::APPROVED);
        $this->check('aprobar el borrador EN: pasa a ser el texto publicado (source manual, modelo de referencia) y el borrador desaparece',
            $approved?->title === $answers['en']['title'] && $approved->source === PropertyText::SOURCE_MANUAL && $approved->model === 'proveedor/modelo-ficticio:free'
            && $text('en', PropertyText::DRAFT) === null && PropertyText::resolve($property->refresh(), 'en')['values']['title'] === $answers['en']['title']);

        // Translating again: the reviewed English and the corrected Turkish draft are left alone.
        $before = count($calls);
        $result = PropertyTextWriter::make()->translateApproved($property);
        $this->check('volver a traducir no toca la traducción EN revisada ni el borrador TR corregido (solo rehace el borrador VA de la IA)',
            $result['saved'] === ['va'] && array_keys($result['skipped']) === ['en', 'tr'] && count($calls) === $before + 1
            && $text('en', PropertyText::APPROVED)?->title === $answers['en']['title'] && $text('en', PropertyText::DRAFT) === null);

        // The Castilian changes: the English is flagged, a new proposal is a draft and the approved English stays published.
        $property->forceFill(['description' => 'Piso ficticio de 70 m² en venta en Valencia por 120.000 EUR. Texto aprobado y cambiado.'])->save();
        $result = PropertyTextWriter::make()->translateApproved($property, ['en']);
        $this->check('si cambia el castellano: nueva propuesta EN como borrador; la traducción aprobada sigue publicada y marcada para revisar',
            $result['saved'] === ['en'] && $text('en', PropertyText::DRAFT)?->source === PropertyText::SOURCE_AI
            && $text('en', PropertyText::APPROVED)?->title === $answers['en']['title'] && $text('en', PropertyText::APPROVED)?->review_required_at !== null);

        // Automatic translation (TranslatePropertyTexts): only public properties; publishes en, tr, va at once.
        $job = new \App\Ai\TranslatePropertyTexts($property->getKey());
        $property->forceFill(['status' => 'draft'])->saveQuietly();
        $before = count($calls);
        $job->handle();
        $this->check('traducción automática: un inmueble no publicado no gasta IA', count($calls) === $before && $text('va', PropertyText::APPROVED) === null);
        $property->forceFill(['status' => array_key_first((array) config('catalogo.estados_publicos'))])->saveQuietly();
        $job->handle();
        $auto = fn (string $l): bool => $text($l, PropertyText::APPROVED)?->source === PropertyText::SOURCE_AUTO && $text($l, PropertyText::APPROVED)?->review_required_at === null;
        $this->check('traducción automática: publica EN (desfasada por el cambio de castellano), TR y VA sin revisión (source ia-auto)',
            $auto('en') && $auto('tr') && $auto('va') && $text('va', PropertyText::APPROVED)?->title === $answers['va']['title']
            && PropertyText::resolve($property->refresh(), 'va')['languages']['description'] === 'va');
        $text('tr', PropertyText::APPROVED)?->update(['title' => 'Valencia\'da satılık daire (elle)']);
        $before = count($calls);
        $job->handle();
        $this->check('traducción automática: una traducción corregida por una persona no se sustituye; las automáticas se rehacen',
            $text('tr', PropertyText::APPROVED)?->source === PropertyText::SOURCE_MANUAL && $text('tr', PropertyText::APPROVED)?->title === 'Valencia\'da satılık daire (elle)'
            && count($calls) === $before + 2);
        // An imported listing still showing the collaborator's text: rewritten for SEO and translated, all published.
        \App\Collaborators\Import\ImportedProperty::query()->forceCreate(['team_id' => $property->team_id, 'collaborator_id' => 999999, 'property_id' => $property->getKey(),
            'source' => 'web', 'external_ref' => 'prueba-idiomas', 'data' => ['description' => $property->description]]);
        $calls = [];
        $job->handle();
        $sent = collect(Http::recorded())->map(fn (array $pair): string => (string) data_get($pair[0]->data(), 'messages.0.content'))->implode("\n");
        $this->check('importado con el texto del colaborador: el redactor SEO lo reescribe (sin copiarlo) y se publica con sus traducciones',
            $calls[0] === 'es' && $property->refresh()->description === $answers['es']['description'] && $text('es', PropertyText::APPROVED)?->source === PropertyText::SOURCE_AUTO
            && $text('es', PropertyText::APPROVED)?->seo_title === $answers['es']['seo_title'] && in_array('va', $calls, true)
            && str_contains($sent, 'SEO') && str_contains($sent, 'reescríbelo') && PropertyTextWriter::importedOriginal($property) === null);
        $this->check('el redactor tiene un límite claro: otra redacción sin inventar contenido, también al traducir, y el tipo exacto del inmueble',
            substr_count($sent, 'LÍMITE ESTRICTO') >= 2 && str_contains($sent, 'nunca añadir contenido') && str_contains($sent, 'tipo exacto') && ! str_contains($sent, 'sinónimos'));
        $calls = [];
        \Illuminate\Support\Facades\Artisan::call('clarto:reescribir-anuncios', ['--colaborador' => 999999]);
        $first = \Illuminate\Support\Facades\Artisan::output();
        \Illuminate\Support\Facades\Artisan::call('clarto:reescribir-anuncios', ['--colaborador' => 999999]);
        $this->check('«clarto:reescribir-anuncios» rehace una sola vez los textos del redactor con las reglas nuevas', str_contains($first, $property->reference())
            && ($calls[0] ?? null) === 'es' && str_contains(\Illuminate\Support\Facades\Artisan::output(), 'Reescritos: 0'), $first);
        // Complete or nothing: the credits run out at the Valencian; nothing is published and the job comes back in 12 h
        // (15 min the first time); the next try only asks for what was missing and publishes the whole listing.
        $property->forceFill(['description' => $property->description.' Cambio para la prueba de anuncio completo.'])->saveQuietly();
        PropertyText::flagTranslationsForReview($property->getKey());
        $before = $text('en', PropertyText::APPROVED)?->title;
        $calls = [];
        $quotaOn = 'va';
        $retry = new class($property->getKey()) extends \App\Ai\TranslatePropertyTexts
        {
            public ?int $releasedFor = null;

            public function release($delay = 0)
            {
                $this->releasedFor = (int) $delay;
            }

            public function attempts()
            {
                return 2;
            }
        };
        $retry->handle();
        $this->check('anuncio completo o nada: si se acaban los créditos a medias no se publica nada y vuelve a intentarlo en 12 horas',
            $calls === ['en', 'tr', 'va'] && $retry->releasedFor === \App\Ai\TranslatePropertyTexts::RETRY_AFTER
            && $text('en', PropertyText::APPROVED)?->review_required_at !== null && $text('en', PropertyText::APPROVED)?->title === $before, json_encode([$calls, $retry->releasedFor]));
        $calls = [];
        $quotaOn = null;
        $job->handle();
        $this->check('al volver a intentarlo solo pide lo que faltaba y publica el anuncio entero (EN, TR y VA a la vez)',
            $calls === ['va'] && $auto('en') && $auto('tr') && $auto('va'), json_encode($calls));

        // The free model answers with nothing (seen with free reasoning models): the paid fallback steps in.
        AiSetting::current()->forceFill(['paid_fallback_model' => 'proveedor/pago-ficticio', 'paid_fallback_authorized' => true])->save();
        $property->forceFill(['description' => $property->description.' Otro cambio.'])->saveQuietly();
        $calls = [];
        $emptyOn = 'tr';
        $job->handle();
        $models = collect(Http::recorded())->map(fn (array $pair): ?string => data_get($pair[0]->data(), 'model'))->filter()->values()->all();
        $emptyOn = null;
        AiSetting::current()->forceFill(['paid_fallback_model' => null])->save();
        $this->check('respuesta vacía del modelo gratuito: entra el modelo de pago de respaldo y el anuncio se publica entero',
            $calls === ['en', 'tr', 'tr', 'va'] && in_array('proveedor/pago-ficticio', $models, true) && $auto('en') && $auto('tr') && $auto('va'), json_encode($calls));

        // OpenCode as alternative: OpenRouter out of credits → OpenCode answers, before the paid model.
        $openCode = [];
        $openCodeEmpty = false;
        Http::fake(['opencode.ai/inference/*' => function ($request) use (&$openCode, $answers, &$openCodeEmpty) {
            if ($openCodeEmpty) {
                return Http::response(['model' => 'opencode/modelo-ficticio', 'choices' => [['message' => ['content' => '']]]]);
            }
            $openCode[] = [$request->header('Authorization')[0] ?? null, data_get($request->data(), 'model'), str_starts_with($request->url(), 'https://opencode.ai/inference/go/') && str_starts_with($request->header('x-opencode-session')[0] ?? '', 'clarto-') && data_get($request->data(), 'thinking.type') === 'disabled'];

            return Http::response(['model' => 'opencode/modelo-ficticio', 'choices' => [['message' => ['content' => json_encode($answers['va'], JSON_UNESCAPED_UNICODE)]]]]);
        }]);
        AiSetting::current()->forceFill(['opencode_api_key' => 'oc-clave-ficticia', 'opencode_model' => 'modelo-ficticio', 'paid_fallback_model' => 'proveedor/pago-ficticio'])->save();
        // ponytail: the live flag (if today's free allowance is used up) is cleared here; the next real call sets it again.
        \Illuminate\Support\Facades\Cache::forget(\App\Ai\AiClient::FREE_DAY_USED);
        $quotaOn = 'va';
        $calls = [];
        $answer = \App\Ai\AiClient::make()->complete('translation', 'Traduce al valenciano', '{}');
        $quotaOn = null;
        AiSetting::current()->forceFill(['opencode_api_key' => null, 'opencode_model' => null, 'paid_fallback_model' => null])->save();
        $this->check('OpenCode como alternativa: si OpenRouter se queda sin cupo responde OpenCode, con su clave y sesión de OpenCode Go, antes que el modelo de pago',
            $answer['model'] === 'opencode/modelo-ficticio' && $openCode === [['Bearer oc-clave-ficticia', 'modelo-ficticio', true]] && $calls === ['va']
            && \App\Models\AiSetting::query()->first()?->getRawOriginal('opencode_api_key') !== 'oc-clave-ficticia', json_encode([$answer['model'], $openCode, $calls]));

        // Daily cap of OpenRouter's free models: no retries in seconds, OpenCode answers, and until 00:00 UTC the free
        // models are not asked again (each refused call used to wait ~35 s before OpenCode).
        AiSetting::current()->forceFill(['opencode_api_key' => 'oc-clave-ficticia', 'opencode_model' => 'modelo-ficticio'])->save();
        $perDay = true;
        $calls = [];
        $openCode = [];
        $started = microtime(true);
        $first = \App\Ai\AiClient::make()->complete('translation', 'Traduce al valenciano', '{}');
        $second = \App\Ai\AiClient::make()->complete('translation', 'Traduce al valenciano', '{}');
        $this->check('cupo diario gratuito de OpenRouter agotado: sin esperas, responde OpenCode y hasta medianoche no se vuelve a pedir a los gratuitos',
            $calls === ['dia'] && count($openCode) === 2 && $first['model'] === 'opencode/modelo-ficticio' && $second['model'] === 'opencode/modelo-ficticio'
            && microtime(true) - $started < 5 && \Illuminate\Support\Facades\Cache::has(\App\Ai\AiClient::FREE_DAY_USED), json_encode([$calls, count($openCode)]));
        $openCodeEmpty = true;
        try {
            \App\Ai\AiClient::make()->complete('translation', 'Traduce al valenciano', '{}', paidFallback: false);
            $thrown = null;
        } catch (\App\Ai\AiUnavailable $e) {
            $thrown = $e::class;
        }
        $this->check('respuesta vacía de OpenCode: se avisa como respuesta vacía, no como cupo agotado (la importación sigue usando la IA)',
            $thrown === \App\Ai\AiEmptyAnswer::class, (string) $thrown);
        AiSetting::current()->forceFill(['paid_fallback_model' => 'proveedor/pago-ficticio', 'paid_fallback_authorized' => true])->save();
        try {
            \App\Ai\AiClient::make()->complete('translation', 'Traduce al valenciano', '{}');
            $thrown = null;
        } catch (\App\Ai\AiUnavailable $e) {
            $thrown = $e::class;
        }
        $this->check('respuesta vacía de OpenCode y modelo de pago sin saldo: sigue siendo una respuesta vacía, no «sin cupo» (no para la reescritura entera, 02/12/2026)',
            $thrown === \App\Ai\AiEmptyAnswer::class, (string) $thrown);
        $perDay = $openCodeEmpty = false;
        \Illuminate\Support\Facades\Cache::forget(\App\Ai\AiClient::FREE_DAY_USED);
        AiSetting::current()->forceFill(['opencode_api_key' => null, 'opencode_model' => null, 'paid_fallback_model' => null])->save();

        AiSetting::current()->forceFill(['auto_publish_texts' => true])->save();
        $result = PropertyTextWriter::make()->regenerate($property->refresh(), 'va');
        $this->check('«publicar sin revisión» activado: los botones de IA publican directamente, sin borradores que aprobar uno a uno',
            $result['saved'] === ['va'] && $text('va', PropertyText::DRAFT) === null && $text('va', PropertyText::APPROVED)?->source === PropertyText::SOURCE_AUTO);
        $this->check('etiquetas del catálogo en los cuatro idiomas (tipo, operación, características y extras)',
            trans('catalogo.tipo.piso', [], 'va') === 'Pis' && trans('catalogo.operacion.venta', [], 'tr') === 'Satılık' && trans('catalogo.extra.piscina', [], 'en') === 'Swimming pool'
            && collect(['en', 'tr', 'va'])->every(fn (string $l): bool => array_keys(\Illuminate\Support\Arr::dot(trans('catalogo', [], $l))) === array_keys(\Illuminate\Support\Arr::dot(trans('catalogo', [], 'es')))));

        // Web labels: «Destacado» first in the default order, «Especial inversores» as label and filter (owner, 02/12/2026).
        $property->forceFill(['clarto_featured' => true, 'clarto_tags' => 'especial-inversores,etiqueta-desconocida'])->saveQuietly();
        $catalog = app(\App\Http\Controllers\CatalogoController::class);
        $list = fn (array $q): array => json_decode((string) $catalog->index(\Illuminate\Http\Request::create('/api/v1/catalogo/inmuebles', 'GET', $q + ['por_pagina' => 48], [], [], ['HTTP_ACCEPT_LANGUAGE' => '']))->getContent(), true);
        $all = $list([]);
        $tagged = $list(['etiqueta' => 'especial-inversores', 'idioma' => 'va']);
        $first = $all['data'][0] ?? [];
        $this->check('destacado: sale el primero en el listado de la web, con su etiqueta «Especial inversores» (y en valenciano)',
            ($first['referencia'] ?? null) === $property->reference() && $first['destacado'] === true
            && $first['etiquetas'] === [['clave' => 'especial-inversores', 'nombre' => 'Especial inversores']]
            && collect($tagged['data'])->pluck('referencia')->contains($property->reference())
            && collect($tagged['data'])->every(fn (array $c): bool => in_array('especial-inversores', array_column($c['etiquetas'], 'clave'), true))
            && ($tagged['data'][0]['etiquetas'][0]['nombre'] ?? null) === 'Especial inversors'
            && collect($all['facetas']['etiquetas'])->firstWhere('valor', 'especial-inversores')['total'] >= 1, json_encode([$first['referencia'] ?? null, $first['etiquetas'] ?? null]));
        $property->forceFill(['clarto_featured' => false, 'clarto_tags' => null])->saveQuietly();
        $this->check('sin destacar ni etiquetas: el filtro «Especial inversores» ya no lo muestra',
            ! collect($list(['etiqueta' => 'especial-inversores'])['data'])->pluck('referencia')->contains($property->reference()));

        // Extension point: another TextCompleter (for example a self-hosted model) is used without the provider key.
        $binding = app()->getBindings()[TextCompleter::class]['concrete'] ?? null;
        AiSetting::current()->forceFill(['openrouter_api_key' => null, 'auto_publish_texts' => false])->save();
        app()->bind(TextCompleter::class, fn (): TextCompleter => new class implements TextCompleter
        {
            public function complete(string $task, string $system, string $user): array
            {
                return ['content' => (string) json_encode(['title' => 'Local model draft', 'description' => 'Local model description.']), 'model' => 'local/modelo-ficticio'];
            }

            public function missingConfiguration(): ?string
            {
                return null;
            }
        });
        $before = count($calls);
        $result = PropertyTextWriter::make()->regenerate($property, 'en');
        $this->check('punto de extensión: otro TextCompleter enlazado se usa sin clave del proveedor y sin llamar a OpenRouter',
            $result['saved'] === ['en'] && count($calls) === $before && $text('en', PropertyText::DRAFT)?->model === 'local/modelo-ficticio'
            && ClartoModules::status(ClartoModules::IDIOMAS) === ModuleStatus::Enabled);
        if ($binding !== null) {
            app()->bind(TextCompleter::class, $binding);
        }
    }

    /** «Detalles» of a listing (App\Support\PropertyDetails): panel form, catalog in four languages, AI facts. */
    private function detalles(): void
    {
        $this->info('4c. Detalles del inmueble (panel, catálogo, IA)');
        $team = Team::query()->oldest()->firstOrFail();
        $region = Region::query()->firstOrCreate(['slug' => 'valencia'], ['name' => 'Valencia']);
        $city = City::query()->create(['region_id' => $region->id, 'name' => 'Benirredrà Ficticio', 'slug' => 'benirredra-ficticio-'.bin2hex(random_bytes(3))]);
        $property = $this->property();
        $property->forceFill(['city_id' => $city->id, 'region_id' => $region->id, 'bedrooms' => 3, 'bathrooms' => 3])->saveQuietly();

        // Panel: the «Detalles» tab is saved by the property form itself (as a person would).
        $user = User::withoutEvents(fn () => User::query()->forceCreate(['name' => 'Prueba Detalles', 'email' => 'prueba-detalles-'.bin2hex(random_bytes(5)).'@example.com',
            'password' => bcrypt(bin2hex(random_bytes(16))), 'locale' => 'es', 'email_verified_at' => now(), 'current_team_id' => $team->id]));
        DB::table('team_user')->insert(['team_id' => $team->id, 'user_id' => $user->id, 'role' => 'editor', 'created_at' => now(), 'updated_at' => now()]);
        $role = (string) config('filament-shield.super_admin.name', 'super_admin');
        $roleId = DB::table('roles')->where(['team_id' => $team->id, 'name' => $role, 'guard_name' => 'web'])->value('id')
            ?? DB::table('roles')->insertGetId(['team_id' => $team->id, 'name' => $role, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('model_has_roles')->insert(['role_id' => $roleId, 'model_type' => $user->getMorphClass(), 'model_id' => $user->id, 'team_id' => $team->id]);
        \Illuminate\Support\Facades\Auth::guard('web')->setUser($user);
        setPermissionsTeamId($team->id);
        \Filament\Facades\Filament::setCurrentPanel('admin');
        \Filament\Facades\Filament::setTenant($team, isQuiet: true);

        $form = \Livewire\Livewire::test(\Liberu\RealEstate\PropertiesFilament\Resources\PropertyResource\Pages\EditProperty::class, ['record' => $property->getKey()]);
        $html = (string) $form->html();
        foreach (['tipologia' => 'chalet_pareado', 'planta' => '1', 'plantas' => 4, 'garajes' => 2, 'plazas_aparcamiento' => 2, 'superficie_util' => 269, 'superficie_parcela' => 295,
            'cocina' => 'office', 'amueblado' => 'parcialmente', 'acristalamiento' => 'doble', 'carpinteria' => 'metal', 'tv' => ['satelite'], 'internet' => ['cable'],
            'suelos' => ['baldosa'], 'certificado' => 'si', 'certificado_tipo' => 'consumo', 'calefaccion' => ['radiadores'], 'energia_fuente' => ['bomba_calor'], 'ascensor' => 'no', 'terraza' => 'si', 'tipo_via' => 'avenida', 'piscina_privada' => 'no'] as $key => $value) {
            $form->set('data.characteristics.'.$key, $value);
        }
        $form->set('data.area_sqft', 269)->set('data.year_built', 2005)->set('data.energy_rating', 'E')->set('data.latitude', 39.6812345)->set('data.longitude', -0.2687654)
            ->set('data.clarto_featured', true)->set('data.clarto_tags', ['especial-inversores'])->call('save');
        $property->refresh();
        $stored = (array) $property->characteristics;
        $this->check('ficha del inmueble: pestaña «Detalles» con sus grupos, como en la web, y la ubicación en el mapa',
            str_contains($html, 'Detalles de la propiedad') && str_contains($html, 'Características de la finca') && str_contains($html, 'Información sobre eficiencia energética')
            && str_contains($html, 'Distribución de la cocina') && str_contains($html, 'Ubicación en el mapa'));
        $this->check('guardar la pestaña «Detalles»: se guardan en el inmueble sin los campos vacíos (ni en «characteristics» ni en «epc»)',
            $form->errors()->isEmpty() && ($stored['tipologia'] ?? null) === 'chalet_pareado' && ($stored['calefaccion'] ?? null) === ['radiadores']
            && ! array_key_exists('orientacion', $stored) && $property->epc === null && (int) $property->year_built === 2005 && $property->energy_rating === 'E'
            && (int) $property->bedrooms === 3, json_encode([$form->errors()->toArray(), $stored, $property->epc]));
        $again = (string) \Livewire\Livewire::test(\Liberu\RealEstate\PropertiesFilament\Resources\PropertyResource\Pages\EditProperty::class, ['record' => $property->getKey()])->html();
        $this->check('sí/no: un «No» se guarda (es un dato); coordenadas exactas guardadas desde la ficha, con enlace a Google Maps',
            ($stored['ascensor'] ?? null) === 'no' && ($stored['terraza'] ?? null) === 'si' && ($stored['tipo_via'] ?? null) === 'avenida'
            && abs((float) $property->latitude - 39.6812345) < 0.000001 && str_contains($again, 'google.com/maps?q=39.681234'),
            json_encode([$stored, $property->latitude, $property->longitude]));
        $this->check('guardar la ficha: «Destacado» y «Etiquetas en la web» se guardan (Textos públicos)',
            (bool) $property->clarto_featured && $property->clarto_tags === 'especial-inversores', json_encode([$property->clarto_featured, $property->clarto_tags]));
        $form->set('data.clarto_featured', false)->set('data.clarto_tags', [])->call('save');
        $property->refresh();
        $this->check('y se quitan igual (sin destacado ni etiquetas)', ! $property->clarto_featured && $property->clarto_tags === null, json_encode([$property->clarto_featured, $property->clarto_tags]));

        // Public catalog: the «Detalles» section in four languages; empty details never go out.
        $property->forceFill(['characteristics' => $stored + ['orientacion' => ['inventada']]])->saveQuietly();   // an unknown option is never shown
        PropertyText::query()->create(['property_id' => $property->id, 'locale' => 'es', 'status' => PropertyText::APPROVED, 'zone_text' => 'Zona residencial ficticia, texto de prueba.']);
        $catalog = app(\App\Http\Controllers\CatalogoController::class);
        config(['catalogo.precision_ubicacion' => 'aproximada']);
        $show = fn (string $l): array => json_decode((string) $catalog->show(Request::create('/', 'GET', ['idioma' => $l]), $property->reference())->getContent(), true)['data'];
        [$es, $en, $tr, $va] = [$show('es'), $show('en'), $show('tr'), $show('va')];
        $row = fn (array $d, string $key): ?array => collect($d['detalles'])->pluck('filas')->flatten(1)->firstWhere('clave', $key);
        $this->check('catálogo (es): «Detalles de la propiedad» y «Información sobre eficiencia energética» con los valores del ejemplo',
            array_column($es['detalles'], 'titulo') === ['Detalles de la propiedad', 'Características de la finca', 'Información sobre eficiencia energética']
            && $row($es, 'tipologia')['valor'] === 'Chalet pareado' && $row($es, 'dormitorios')['valor'] === '3' && $row($es, 'planta')['valor'] === '1'
            && $row($es, 'plantas')['valor'] === '4' && $row($es, 'superficie_parcela')['valor'] === '295 m²' && $row($es, 'cocina')['valor'] === 'Cocina con comedor'
            && $row($es, 'amueblado')['valor'] === 'Parcialmente amueblado' && $row($es, 'suelos')['valor'] === 'Azulejos' && $row($es, 'anio')['valor'] === '2005'
            && $row($es, 'clase_energetica')['codigo'] === 'E' && $row($es, 'clase_energetica')['color'] === '#fdb913'
            && $row($es, 'certificado_tipo')['valor'] === 'Certificado de consumo' && $row($es, 'energia_fuente')['valor'] === 'Bomba de calor', json_encode($es['detalles'], JSON_UNESCAPED_UNICODE));
        $this->check('catálogo: los detalles vacíos (orientación, emisiones…) no salen y las opciones desconocidas se ignoran',
            $row($es, 'orientacion') === null && $row($es, 'emisiones') === null && $row($es, 'energia_fuente')['codigo'] === ['bomba_calor'] && $row($es, 'salones') === null);
        $this->check('catálogo en inglés, turco y valenciano: etiquetas y valores traducidos',
            $en['detalles'][0]['titulo'] === 'Property details' && $row($en, 'tipologia')['valor'] === 'Semi-detached house' && $row($en, 'acristalamiento')['valor'] === 'Double glazing'
            && $row($tr, 'tipologia')['valor'] === 'İkiz villa' && $row($tr, 'tipologia')['etiqueta'] === 'Mülk tipi'
            && $row($va, 'tipologia')['valor'] === 'Xalet aparellat' && $row($va, 'cocina')['etiqueta'] === 'Distribució de la cuina');
        $this->check('catálogo: sí/no traducidos («No» también sale) y tipo de vía; mapa aproximado (2 decimales y radio), nunca las coordenadas exactas',
            $row($es, 'ascensor')['valor'] === 'No' && $row($es, 'ascensor')['codigo'] === 'no' && $row($es, 'terraza')['valor'] === 'Sí' && $row($es, 'tipo_via')['valor'] === 'Avenida'
            && $row($en, 'ascensor')['valor'] === 'No' && $row($en, 'terraza')['valor'] === 'Yes' && $row($en, 'piscina_privada')['etiqueta'] === 'Private pool'
            && $row($tr, 'terraza')['valor'] === 'Evet' && $row($va, 'tipo_via')['valor'] === 'Avinguda' && $row($es, 'jardin') === null
            && $es['coordenadas'] == ['lat' => 39.68, 'lng' => -0.27, 'precision' => 'aproximada', 'radio_m' => 750] && ! str_contains(json_encode($es), '39.681'),
            json_encode([$es['detalles'], $es['coordenadas']], JSON_UNESCAPED_UNICODE));
        $this->check('«Ubicación: municipio, Comunidad Valenciana» con el texto de la zona (en inglés, el castellano mientras no se traduzca)',
            $es['ubicacion_detalle']['titulo'] === 'Ubicación: Benirredrà Ficticio, Comunidad Valenciana' && $es['ubicacion_detalle']['texto'] === 'Zona residencial ficticia, texto de prueba.'
            && $en['ubicacion_detalle']['titulo'] === 'Location: Benirredrà Ficticio, Valencian Community' && $va['ubicacion_detalle']['comunidad_autonoma'] === 'Comunitat Valenciana'
            && $en['ubicacion_detalle']['texto'] === 'Zona residencial ficticia, texto de prueba.', json_encode([$es['ubicacion_detalle'], $en['ubicacion_detalle']], JSON_UNESCAPED_UNICODE));
        $this->check('filtros del catálogo: garajes y calefacción cuentan como extras; «parcialmente amueblado» no es «amueblado»',
            in_array('garaje', $es['extras'], true) && in_array('calefaccion', $es['extras'], true) && ! in_array('amueblado', $es['extras'], true));
        $this->check('el texto de la zona es opcional: no cuenta como «pendiente» en ningún idioma', ! in_array('zone_text', PropertyText::missing($property, 'en'), true));

        // Language of the response (docs/clarto/catalogo-idiomas.md): ?idioma, then Accept-Language, else Castilian as before.
        $raw = fn (array $q = [], array $server = []): string => (string) $catalog->show(Request::create('/', 'GET', $q, [], [], $server + ['HTTP_ACCEPT_LANGUAGE' => '']), $property->reference())->getContent();
        $rawList = fn (array $q = [], array $server = []): string => (string) $catalog->index(Request::create('/api/v1/catalogo/inmuebles', 'GET', $q + ['por_pagina' => 48], [], [], $server + ['HTTP_ACCEPT_LANGUAGE' => '']))->getContent();
        $lang = fn (string $json): ?string => json_decode($json, true)['data']['idioma'] ?? null;
        $this->check('idioma: sin parámetro, con «es», con un valor no válido o con Accept-Language «*», la misma respuesta byte a byte (castellano)',
            $raw() === $raw(['idioma' => 'es']) && $raw() === $raw(['idioma' => 'xx']) && $raw() === $raw(['idioma' => ['en']]) && $raw() === $raw([], ['HTTP_ACCEPT_LANGUAGE' => '*'])
            && $raw() === $raw(['idioma' => 'fr'], ['HTTP_ACCEPT_LANGUAGE' => 'en']) && $rawList() === $rawList(['idioma' => 'zz']) && $rawList() === $rawList(['idioma' => 'es']) && $lang($raw()) === 'es');
        $this->check('idioma: Accept-Language como respaldo (en-GB → en, ca-ES-valencia y ca → va, fr → es); el parámetro manda sobre la cabecera',
            $lang($raw([], ['HTTP_ACCEPT_LANGUAGE' => 'en-GB,en;q=0.9'])) === 'en' && $lang($raw([], ['HTTP_ACCEPT_LANGUAGE' => 'ca-ES-valencia,ca;q=0.9'])) === 'va'
            && $lang($raw([], ['HTTP_ACCEPT_LANGUAGE' => 'ca'])) === 'va' && $lang($raw([], ['HTTP_ACCEPT_LANGUAGE' => 'fr-FR'])) === 'es'
            && $lang($raw(['idioma' => 'TR'], ['HTTP_ACCEPT_LANGUAGE' => 'en'])) === 'tr' && $raw([], ['HTTP_ACCEPT_LANGUAGE' => 'tr-TR,tr;q=0.8']) === $raw(['idioma' => 'tr'])
            && json_decode($rawList([], ['HTTP_ACCEPT_LANGUAGE' => 'en-US']), true)['meta']['idioma'] === 'en');

        $property->forceFill(['description' => 'Descripción ficticia en castellano.', 'clarto_tags' => 'especial-inversores'])->saveQuietly();
        PropertyText::query()->create(['property_id' => $property->id, 'locale' => 'en', 'status' => PropertyText::APPROVED, 'title' => 'Fictitious test flat']);
        PropertyText::query()->create(['property_id' => $property->id, 'locale' => 'va', 'status' => PropertyText::APPROVED, 'title' => 'Pis fictici', 'description' => 'Descripció fictícia.']);
        [$es, $en, $tr, $va] = [$show('es'), $show('en'), $show('tr'), $show('va')];
        $tech = fn (array $d): array => collect($d)->only(['referencia', 'slug', 'tipo', 'operacion', 'estado', 'precio', 'ubicacion', 'coordenadas', 'superficie_m2', 'extras'])->all();
        $this->check('respaldo campo a campo: en con solo título da la descripción en castellano; tr sin traducción, todo en castellano; va completo',
            $en['titulo'] === 'Fictitious test flat' && $en['idiomas_textos']['titulo'] === 'en' && $en['descripcion'] === 'Descripción ficticia en castellano.'
            && $en['traduccion_completa'] === false && $en['idioma'] === 'en'
            && $tr['titulo'] === 'Piso ficticio para módulos' && $tr['idiomas_textos']['titulo'] === 'es' && $tr['idioma'] === 'tr'
            && $va['titulo'] === 'Pis fictici' && $va['descripcion'] === 'Descripció fictícia.' && $va['traduccion_completa'] === true
            && $es['idiomas_completos'] === ['es', 'va'] && $va['idiomas_completos'] === ['es', 'va'], json_encode([$en['idiomas_textos'], $es['idiomas_completos']]));
        $this->check('nombres traducidos (tipo, operación, etiquetas, extras, características) y lo técnico igual en los cuatro idiomas',
            $en['tipo_nombre'] === 'Flat' && $tr['operacion_nombre'] === 'Satılık' && $va['etiquetas'][0]['nombre'] === 'Especial inversors'
            && collect(json_decode($rawList(['idioma' => 'en']), true)['facetas']['extras'])->firstWhere('valor', 'garaje')['nombre'] === 'Garage'
            && $en['caracteristicas'][0]['etiqueta'] === 'Built area' && $va['caracteristicas'][0]['etiqueta'] === trans('catalogo.caracteristica.superficie', [], 'va')
            && collect([$en, $tr, $va])->every(fn (array $d): bool => $tech($d) === $tech($es)),
            json_encode([$en['tipo_nombre'], $tr['operacion_nombre'], $va['etiquetas']], JSON_UNESCAPED_UNICODE));
        $photo = collect(json_decode($rawList(['idioma' => 'en']), true)['data'])->pluck('foto.alt')->filter()->values();
        $photoEs = collect(json_decode($rawList(), true)['data'])->pluck('foto.alt')->filter()->values();
        $this->check('alt de las fotos «Foto N» traducido («Photo N»); en castellano no cambia',
            $photo->every(fn (string $a): bool => preg_match('/^Foto \d+$/', $a) !== 1) && $photoEs->filter(fn (string $a): bool => preg_match('/^Foto \d+$/', $a) === 1)->count() === $photo->filter(fn (string $a): bool => preg_match('/^Photo \d+$/', $a) === 1)->count(),
            $photo->take(3)->implode(' | '));
        $property->forceFill(['clarto_tags' => null])->saveQuietly();

        // The AI writer: the details are confirmed facts; nothing else.
        $facts = PropertyTextWriter::facts($property);
        $this->check('redactor IA: recibe los detalles rellenos como datos confirmados (y no los vacíos)',
            ($facts['Tipo de propiedad'] ?? null) === 'Chalet pareado' && ($facts['Superficie de la parcela'] ?? null) === '295 m²' && ($facts['Fuente de energía'] ?? null) === 'Bomba de calor'
            && ($facts['Ascensor'] ?? null) === 'No' && ! array_key_exists('Orientación', $facts), json_encode($facts, JSON_UNESCAPED_UNICODE));
        \Illuminate\Support\Facades\Auth::forgetGuards();
    }

    private function pisos(): void
    {
        $this->info('5. Portal pisos.com');
        $property = $this->property();
        config(['pisos.driver' => 'simulado']);
        $listings = PortalListing::query()->whereNotNull('external_id')->count();

        ClartoModules::disable(ClartoModules::PISOS);
        $listing = PisosConnector::make()->publish($property);
        $this->check('desactivado: publicar se rechaza con el motivo y sin enviar', $listing->last_error === ClartoModules::refusal(ClartoModules::PISOS) && $listing->last_action === 'alta');
        $this->check('desactivado: los anuncios existentes se conservan', PortalListing::query()->whereNotNull('external_id')->count() === $listings);

        ClartoModules::enable(ClartoModules::PISOS);
        $listing = PisosConnector::make()->publish($property);
        $this->check('reactivado: publicar vuelve a llegar al conector (simulado)', $listing->last_error !== ClartoModules::refusal(ClartoModules::PISOS));
    }

    private function documentos(): void
    {
        $this->info('6. Documentos y formularios');
        if (! class_exists(self::MEDIA)) {
            $this->warn('SKIP  el paquete de documentos de inmueble no está instalado');

            return;
        }
        $property = $this->property();
        $document = fn (string $kind): Model => (new (self::MEDIA))->forceFill([
            'team_id' => $property->getAttribute('team_id'), 'property_id' => $property->getKey(), 'kind' => $kind, 'path' => 'pruebas/modulos-'.uniqid().'.pdf', 'title' => 'Prueba de módulos',
        ]);

        ClartoModules::enable(ClartoModules::DOCUMENTOS);
        $kept = $document('certificate');
        $kept->save();
        $documents = (self::MEDIA)::query()->count();

        ClartoModules::disable(ClartoModules::DOCUMENTOS);
        $this->check('desactivado: no se crea un documento nuevo', $this->refused(fn () => $document('certificate')->save()));
        $this->check('desactivado: las fotos y planos del inmueble no son documentos y siguen funcionando', ! $this->refused(fn () => $document('photo')->save()));
        $this->check('desactivado: los documentos existentes se conservan', (self::MEDIA)::query()->whereKey($kept->getKey())->exists() && (self::MEDIA)::query()->count() === $documents + 1);

        ClartoModules::enable(ClartoModules::DOCUMENTOS);
        $this->check('reactivado: se vuelven a crear documentos', ! $this->refused(fn () => $document('certificate')->save()));
    }

    private function firma(): void
    {
        $this->info('7. Firma electrónica');
        if (! class_exists(self::ENVELOPE)) {
            $this->warn('SKIP  el paquete oficial de sobres de firma no está instalado');

            return;
        }
        $envelopes = (self::ENVELOPE)::query()->count();

        ClartoModules::disable(ClartoModules::FIRMA);
        $this->check('desactivado: no se crea un sobre de firma', $this->refused(fn () => (self::ENVELOPE)::query()->create([])));
        $this->check('desactivado: los sobres existentes se conservan', (self::ENVELOPE)::query()->count() === $envelopes);

        ClartoModules::enable(ClartoModules::FIRMA);
        $this->check('reactivado: el módulo ya no bloquea la creación de sobres', ! $this->refused(fn () => (self::ENVELOPE)::query()->create([])));
    }

    private function whatsapp(): void
    {
        $this->info('8. WhatsApp');
        ClartoModules::disable(ClartoModules::WHATSAPP);
        $this->check('desactivado: enabled() = false y ensureEnabled() lo rechaza', ! ClartoModules::enabled(ClartoModules::WHATSAPP) && $this->refused(fn () => ClartoModules::ensureEnabled(ClartoModules::WHATSAPP)));
        ClartoModules::enable(ClartoModules::WHATSAPP);
        $this->check('reactivado: enabled() = true', ClartoModules::enabled(ClartoModules::WHATSAPP));
    }

    private function permissions(): void
    {
        $this->info('9. Permisos');
        $admin = User::query()->get()->first(fn (User $u): bool => method_exists($u, 'isAdmin') && $u->isAdmin());
        $this->check('un usuario sin rol de administrador no gestiona módulos', Gate::forUser(new User())->denies(ClartoModules::ABILITY));
        if ($admin !== null) {
            $this->check('un administrador gestiona módulos', Gate::forUser($admin)->allows(ClartoModules::ABILITY));
        }
        $plainAdmin = User::query()->get()->first(fn (User $u): bool => $u->isAdmin() && ! $u->isSuperAdmin());
        if ($plainAdmin !== null) {
            $this->check('la página «Modules» del paquete no se abre (administrador)', Gate::forUser($plainAdmin)->denies('manageModules'));
        }
        $this->check('la entrada de menú de la página «Modules» del paquete se oculta a todos (una sola «Módulos»)',
            str_contains(ClartoNavigation::technicalNavigationCss(), 'a[href$="/modules"]'));

        // Labels the packages hard-code in English, translated from lang/*.json without touching modules/.
        $locale = app()->getLocale();
        $label = function (string $name, string $text, string $in): string {
            app()->setLocale($in);

            return (string) \Filament\Actions\Action::make($name)->label($text)->getLabel();
        };
        $this->check('botón del Resumen traducido: «Ajustes de instalación» / «Configurar la plataforma» (es), «Kurulum ayarları» (tr), inglés en en',
            $label('setup', 'Installation settings', 'es') === 'Ajustes de instalación' && $label('setup', 'Set up platform', 'es') === 'Configurar la plataforma'
            && $label('setup', 'Installation settings', 'tr') === 'Kurulum ayarları' && $label('setup', 'Installation settings', 'en') === 'Installation settings');
        $this->check('control: otra acción con el mismo texto no se traduce (solo la del Resumen)', $label('otra', 'Installation settings', 'es') === 'Installation settings');
        app()->setLocale('es');
        $this->check('«Módulos»: correo entrante y solicitudes con nombre en castellano', ClartoModules::displayName('correo') === 'Correo entrante' && ClartoModules::displayName('solicitudes') === 'Solicitudes de inmuebles');
        app()->setLocale($locale);
    }

    /** Fictitious property of the first company, created inside the rolled-back transaction (the real database may have none). */
    private function property(): Property
    {
        $team = Team::query()->oldest()->firstOrFail();

        return Property::query()->create([
            'team_id' => $team->id, 'created_by' => $team->getAttribute('user_id'), 'title' => 'Piso ficticio para módulos', 'address' => 'Calle Ficticia 3, 46001 Valencia',
            'postal_code' => '46001', 'property_type' => 'apartment', 'status' => 'available', 'deal_type' => 'sale', 'price' => 120000, 'area_sqft' => 70,
        ]);
    }

    /** Did this new operation stop at the module gate? (Any other failure is the operation's own and rolled back.) */
    private function refused(callable $operation): bool
    {
        try {
            DB::transaction(fn () => $operation());

            return false;
        } catch (ModuleDisabled) {
            return true;
        } catch (Throwable) {
            return false;
        }
    }

    private function check(string $label, bool $ok, string $detail = ''): void
    {
        $ok ? $this->pass++ : $this->fail++;
        $this->line(($ok ? 'PASS  ' : 'FAIL  ').$label.($ok || $detail === '' ? '' : '  → '.$detail));
    }
}
