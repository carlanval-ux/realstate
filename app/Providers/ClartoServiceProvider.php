<?php

declare(strict_types=1);

namespace App\Providers;

use App\Console\Commands\CheckPropertyTextLanguages;
use App\Console\Commands\CompareAiModels;
use App\Console\Commands\TestPisosConnector;
use App\Console\Commands\TestGoogleSignIn;
use App\Console\Commands\UserAccess;
use App\Auth\GoogleSignIn;
use App\Auth\RejectInvalidOAuthState;
use App\Models\PropertyText;
use Illuminate\Support\ServiceProvider;
use App\Owners\OwnerProfile;
use JoelButcher\Socialstream\Socialstream;
use Liberu\RealEstate\Parties\Models\Party;
use Liberu\RealEstate\Properties\Models\Property;

/** CLARTO additions to the composed application: per-language public texts, AI drafts, portals, Google sign-in. */
final class ClartoServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // ── Solicitud de mejoras (begin) ──────────────────────────────────────────────────────────────
        // The module panel providers register their panels on the first resolution of PanelRegistry (callbacks
        // added before this one): the resource is added to every panel afterwards, without touching a module.
        $addImprovementRequests = function (\Filament\PanelRegistry $registry): void {
            foreach ($registry->all() as $panel) {
                if (! in_array($panel->getId(), ['admin', 'app'], true)) {
                    continue; // staff panels only (never /colaboradores)
                }
                if (! in_array(\App\Filament\Resources\ImprovementRequestResource::class, $panel->getResources(), true)) {
                    $panel->resources([\App\Filament\Resources\ImprovementRequestResource::class]); // ignored (and not needed) with a component cache
                }
                // «Incidencias y mejoras»: in-panel notices (bell) for replies and status changes. Read at render time.
                $panel->databaseNotifications();
            }
            // The panel registered its Livewire components already (or restored them from a cache built without these).
            foreach (\App\Filament\Resources\ImprovementRequestResource::getPages() as $page) {
                [, $name] = app(\Livewire\Finder\Finder::class)->parseNamespaceAndName($page->getPage());
                \Livewire\Livewire::component($name, $page->getPage());
            }
        };
        $this->app->resolved(\Filament\PanelRegistry::class)
            ? $addImprovementRequests($this->app->make(\Filament\PanelRegistry::class))
            : $this->app->resolving(\Filament\PanelRegistry::class, $addImprovementRequests);
        // ── Solicitud de mejoras (end) ────────────────────────────────────────────────────────────────

        // «Proveedores de servicios» (docs/clarto/proveedores.md): added to the staff panel without touching a module.
        $addServiceProviders = function (\Filament\PanelRegistry $registry): void {
            foreach ($registry->all() as $panel) {
                if ($panel->getId() === 'admin' && ! in_array(\App\Filament\Pages\ServiceProviders::class, $panel->getPages(), true)) {
                    $panel->pages([\App\Filament\Pages\ServiceProviders::class])
                        // Screens that only asked for panel access now ask for their permission or the company's administration.
                        ->middleware([\App\Http\Middleware\AdminScreenFence::class], isPersistent: true);
                }
            }
            [, $name] = app(\Livewire\Finder\Finder::class)->parseNamespaceAndName(\App\Filament\Pages\ServiceProviders::class);
            \Livewire\Livewire::component($name, \App\Filament\Pages\ServiceProviders::class);
        };
        $this->app->resolved(\Filament\PanelRegistry::class)
            ? $addServiceProviders($this->app->make(\Filament\PanelRegistry::class))
            : $this->app->resolving(\Filament\PanelRegistry::class, $addServiceProviders);

        // «Prefactura» (Notas, Albaranes, Artículos): a menu group right after «Venta y alquiler», and the notes' resource,
        // added without touching a module (the albaranes resource is registered by the panel itself).
        $addPrefactura = function (\Filament\PanelRegistry $registry): void {
            foreach ($registry->all() as $panel) {
                if ($panel->getId() !== 'admin' || in_array(\App\Filament\Resources\CollectionNoteResource::class, $panel->getResources(), true)) {
                    continue;
                }
                $panel->resources([\App\Filament\Resources\CollectionNoteResource::class]);
                \Closure::bind(function (): void {
                    $groups = $this->navigationGroups;
                    $after = collect($groups)->search(fn ($g): bool => $g instanceof \Filament\Navigation\NavigationGroup && $g->getLabel() === __('filament.nav_groups.sales_lettings'));
                    array_splice($groups, $after === false ? count($groups) : $after + 1, 0, [\Filament\Navigation\NavigationGroup::make(fn (): string => __('albaranes.prefactura'))]);
                    $this->navigationGroups = $groups;
                }, $panel, \Filament\Panel::class)();
            }
            foreach (\App\Filament\Resources\CollectionNoteResource::getPages() as $page) {
                [, $name] = app(\Livewire\Finder\Finder::class)->parseNamespaceAndName($page->getPage());
                \Livewire\Livewire::component($name, $page->getPage());
            }
        };
        $this->app->resolved(\Filament\PanelRegistry::class)
            ? $addPrefactura($this->app->make(\Filament\PanelRegistry::class))
            : $this->app->resolving(\Filament\PanelRegistry::class, $addPrefactura);

        // CLARTO's login (App\Filament\Pages\Auth\ClartoLogin: password managers, two-factor authentication) on the staff panels.
        $passwordManagerLogin = function (\Filament\PanelRegistry $registry): void {
            foreach ($registry->all() as $panel) {
                if (in_array($panel->getId(), ['admin', 'app'], true) && $panel->hasLogin()) {
                    $panel->login(\App\Filament\Pages\Auth\ClartoLogin::class)->multiFactorAuthentication(\App\Auth\AccountTwoFactor::make());
                }
            }
        };
        $this->app->resolved(\Filament\PanelRegistry::class)
            ? $passwordManagerLogin($this->app->make(\Filament\PanelRegistry::class))
            : $this->app->resolving(\Filament\PanelRegistry::class, $passwordManagerLogin);

        // «Buscar» also finds sections of the panel's own manual: staff (admin, app) or collaborators (only where global search is on).
        $manualSearch = function (\Filament\PanelRegistry $registry): void {
            foreach ($registry->all() as $panel) {
                if (in_array($panel->getId(), \App\Filament\ManualChat::PANELS, true) && $panel->getGlobalSearchProvider() !== null) {
                    $panel->globalSearch(\App\Filament\ManualGlobalSearchProvider::class);
                }
            }
        };
        $this->app->resolved(\Filament\PanelRegistry::class)
            ? $manualSearch($this->app->make(\Filament\PanelRegistry::class))
            : $this->app->resolving(\Filament\PanelRegistry::class, $manualSearch);

        // Comunicaciones: Alquileres' «log communication» point sends for real and logs in the client timeline
        // (bound before ClartoRentalsServiceProvider's bindIf fallback, TableCommunicationLog).
        $this->app->bind(\App\Rentals\Integration\CommunicationLog::class, \App\Communications\RentalCommunicationLog::class);
        // ── Valoraciones automáticas (feat/valoraciones-auto) ── see ClartoValuationsServiceProvider.
        // Registered here (not in boot()) so its panel resource is added before the panel routes are built.
        $this->app->register(\App\Providers\ClartoValuationsServiceProvider::class);
        // ── fin Valoraciones automáticas ──

        // ── Documentos en las fichas (feat/documentos-ficha) ── see ClartoDocumentsServiceProvider.
        $this->app->register(\App\Providers\ClartoDocumentsServiceProvider::class);
        // ── fin Documentos en las fichas ──

        // ── Documentación de la empresa (feat/gestor-documental) ── see ClartoCompanyDocumentsServiceProvider.
        $this->app->register(\App\Providers\ClartoCompanyDocumentsServiceProvider::class);
        // ── fin Documentación de la empresa ──

        // ── Procesos (begin) ── «Procesos y conocimiento», see ClartoProcessesServiceProvider (it also registers the assistant).
        $this->app->register(\App\Providers\ClartoProcessesServiceProvider::class);
        // ── Procesos (end) ──

        // ── Colaboradores (feat/colaboradores) ── panel /colaboradores, staff screen, fence; see ClartoCollaboratorsServiceProvider.
        $this->app->register(\App\Providers\ClartoCollaboratorsServiceProvider::class);
        // ── fin Colaboradores ──

        // ── Solicitudes de inmuebles (feat/solicitudes-inmuebles) ── after Colaboradores (its contract); see ClartoSearchRequestsServiceProvider.
        $this->app->register(\App\Providers\ClartoSearchRequestsServiceProvider::class);
        // ── fin Solicitudes de inmuebles ──

        // ── Correo entrante (feat/correo-entrante) ── after Solicitudes (routes replies there); see ClartoInboundMailServiceProvider.
        $this->app->register(\App\Providers\ClartoInboundMailServiceProvider::class);
        // ── fin Correo entrante ──

        // ── Informe semanal de socios (feat/informe-semanal) ── see ClartoWeeklyReportServiceProvider.
        $this->app->register(\App\Providers\ClartoWeeklyReportServiceProvider::class);
        // ── fin Informe semanal de socios ──

        // ── Estadísticas y KPIs (feat/estadisticas-kpis) ── see ClartoStatisticsServiceProvider.
        $this->app->register(\App\Providers\ClartoStatisticsServiceProvider::class);
        // ── fin Estadísticas y KPIs ──
    }

    public function boot(): void
    {
        // Property references «PR-2600001» / «CL1-2600001», stored when the property is created.
        \App\Support\PropertyReferences::register();

        // ── Solicitud de mejoras (begin) ──
        \Illuminate\Support\Facades\Gate::policy(\App\Models\ImprovementRequest::class, \App\Policies\ImprovementRequestPolicy::class);
        $this->loadRoutesFrom(__DIR__.'/../../routes/clarto-mejoras.php');
        // ── Solicitud de mejoras (end) ──

        // «Formulario del propietario»: short links /alta/{codigo}, own limiter (per IP per minute and hour, and global) so codes cannot be tried one by one.
        \Illuminate\Support\Facades\RateLimiter::for('propietario-formulario', fn (\Illuminate\Http\Request $request): array => [
            \Illuminate\Cache\RateLimiting\Limit::perMinute(20)->by('propietario-formulario:ip:'.$request->ip()),
            \Illuminate\Cache\RateLimiting\Limit::perHour(120)->by('propietario-formulario:ip-hora:'.$request->ip()),
            \Illuminate\Cache\RateLimiting\Limit::perMinute(300)->by('propietario-formulario:global'),
        ]);
        \Illuminate\Support\Facades\RateLimiter::for('propietario-municipios', fn (\Illuminate\Http\Request $request): array => [
            \Illuminate\Cache\RateLimiting\Limit::perMinute(60)->by('propietario-municipios:ip:'.$request->ip()),
            \Illuminate\Cache\RateLimiting\Limit::perHour(400)->by('propietario-municipios:ip-hora:'.$request->ip()),
        ]);
        // Each further round of a search done from the browser (it brings Catastro's answers; the server calls nothing) counts apart.
        \Illuminate\Support\Facades\RateLimiter::for('propietario-catastro', fn (\Illuminate\Http\Request $request): array => filled($request->input('respuestas')) && $request->input('respuestas') !== '{}' ? [
            \Illuminate\Cache\RateLimiting\Limit::perMinute(60)->by('propietario-catastro:ronda:'.$request->ip()),
            \Illuminate\Cache\RateLimiting\Limit::perHour(400)->by('propietario-catastro:ronda-hora:'.$request->ip()),
        ] : [
            \Illuminate\Cache\RateLimiting\Limit::perMinute(6)->by('propietario-catastro:ip:'.$request->ip()),
            \Illuminate\Cache\RateLimiting\Limit::perHour(30)->by('propietario-catastro:ip-hora:'.$request->ip()),
            \Illuminate\Cache\RateLimiting\Limit::perHour(30)->by('propietario-catastro:enlace:'.strtoupper((string) $request->route('codigo'))),
        ]);
        $this->loadRoutesFrom(__DIR__.'/../../routes/clarto-propietarios.php');

        // After every module provider: CLARTO's rules for "Continue with Google" replace Socialstream's defaults.
        $this->app->booted(function (): void {
            Socialstream::authenticatesOAuthCallbackUsing(GoogleSignIn::class);
            Socialstream::handlesInvalidStateUsing(RejectInvalidOAuthState::class);
            // «Proveedores de servicios»: keys and switches saved in the panel override the .env (and the outgoing mailbox MAIL_*).
            \App\Support\ProviderSettings::apply();
            GoogleSignIn::syncProvider();
        });
        // Choosing a password from the e-mailed link proves the address: mark it verified (invited users).
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Auth\Events\PasswordReset::class, function (\Illuminate\Auth\Events\PasswordReset $event): void {
            if (method_exists($event->user, 'hasVerifiedEmail') && ! $event->user->hasVerifiedEmail()) {
                $event->user->markEmailAsVerified();
            }
        });

        // The side menu: daily work first, administration below (App\Filament\SidebarNavigation), compact in every panel.
        $this->app->scoped(\Filament\Navigation\NavigationManager::class, fn (): \Filament\Navigation\NavigationManager => new \App\Filament\SidebarNavigation());
        \Filament\Support\Facades\FilamentView::registerRenderHook(\Filament\View\PanelsRenderHook::HEAD_END, fn (): string => view('filament.sidebar')->render());

        // Technical menu entries are listed only for super administrators.
        \Filament\Support\Facades\FilamentView::registerRenderHook(\Filament\View\PanelsRenderHook::HEAD_END, fn (): string => \App\Filament\ClartoNavigation::technicalNavigationCss());
        \Filament\Support\Facades\FilamentView::registerRenderHook(\Filament\View\PanelsRenderHook::HEAD_END, fn (): string => \App\Http\Middleware\AdminScreenFence::navigationCss());

        // The overview's «setup» button (real-estate-application Dashboard) has a literal English label: translate it
        // through lang/*.json («Installation settings», «Set up platform») without touching the module.
        \Filament\Actions\Action::configureUsing(fn (\Filament\Actions\Action $action) => $action->getName() === 'setup' ? $action->translateLabel() : null);

        // Floating «Preguntar a CLARTO» chat on every page of the staff and collaborator panels (each with its own manual).
        \Livewire\Livewire::component('clarto-manual-chat', \App\Filament\ManualChat::class);
        \Filament\Support\Facades\FilamentView::registerRenderHook(\Filament\View\PanelsRenderHook::BODY_END,
            fn (): string => \App\Filament\ManualChat::renders() ? \Illuminate\Support\Facades\Blade::render('@livewire(\'clarto-manual-chat\')') : '');
        // Google Places on the panel's address fields (App\Filament\MunicipalityField::places), only with GOOGLE_PLACES_KEY.
        \Filament\Support\Facades\FilamentView::registerRenderHook(\Filament\View\PanelsRenderHook::BODY_END,
            fn (): string => filled(config('services.google_places.key')) && auth()->check()
                ? view('clarto.google-places', ['key' => (string) config('services.google_places.key'), 'municipios' => route('clarto.municipios')])->render() : '');
        // «Buscar en el menú» on top of the staff panels' sidebar (the collaborators' menu is a handful of entries).
        \Filament\Support\Facades\FilamentView::registerRenderHook(\Filament\View\PanelsRenderHook::SIDEBAR_NAV_START,
            fn (): string => in_array(\Filament\Facades\Filament::getCurrentPanel()?->getId(), \App\Filament\PanelScreens::MENU_SEARCH_PANELS, true) && auth()->check() ? view('filament.menu-search')->render() : '');
        $this->app->bind(\JoelButcher\Socialstream\Actions\RedirectIfTwoFactorAuthenticatable::class, \App\Auth\TwoFactorAfterGoogle::class);

        // Propietarios: the owner 360 profile (1:1).
        Party::resolveRelationUsing('clartoOwnerProfile', fn (Party $party) => $party->hasOne(OwnerProfile::class));

        Property::resolveRelationUsing('clartoTexts', fn (Property $property) => $property->hasMany(PropertyText::class));
        Property::resolveRelationUsing('clartoTerms', fn (Property $property) => $property->hasOne(\App\Models\PropertyTerms::class));

        foreach (array_keys(PropertyText::LOCALES) as $locale) {
            Property::resolveRelationUsing(
                'clartoText'.ucfirst($locale),
                fn (Property $property) => $property->hasOne(PropertyText::class)->where('locale', $locale)->where('status', PropertyText::APPROVED),
            );
            Property::resolveRelationUsing(
                'clartoDraft'.ucfirst($locale),
                fn (Property $property) => $property->hasOne(PropertyText::class)->where('locale', $locale)->where('status', PropertyText::DRAFT),
            );
        }

        // When the approved Castilian text changes, approved translations are flagged for review, and a public
        // property is translated automatically into en, tr and va (also when it becomes public).
        Property::saved(function (Property $property): void {
            if ($property->wasChanged(['title', 'description'])) {
                PropertyText::flagTranslationsForReview($property->getKey());
            }
            if (! \App\Ai\PropertyTextWriter::$publishing && ($property->wasRecentlyCreated || $property->wasChanged(['title', 'description', 'status']))
                && \App\Ai\TranslatePropertyTexts::wanted($property)) {
                \App\Ai\TranslatePropertyTexts::dispatch($property->getKey())->delay(now()->addMinute());
            }
        });
        PropertyText::saved(function (PropertyText $text): void {
            if ($text->locale === 'es' && $text->status === PropertyText::APPROVED && $text->wasChanged(['summary', 'seo_title', 'seo_description', 'zone_text'])) {
                PropertyText::flagTranslationsForReview($text->property_id);
                if (($property = $text->property) !== null && \App\Ai\TranslatePropertyTexts::wanted($property)) {
                    \App\Ai\TranslatePropertyTexts::dispatch($property->getKey())->delay(now()->addMinute());
                }
            }
        });

        // ── Alquileres (feat/alquileres): tradicional, habitaciones, vacacional ── see ClartoRentalsServiceProvider.
        $this->app->register(\App\Providers\ClartoRentalsServiceProvider::class);
        // ── fin Alquileres ──

        // «Prefactura» tab (notes and albaranes) on the owner 360 page (Propietarios), when that page is present.
        if (class_exists(\App\Owners\OwnerProfileSections::class)) {
            \App\Owners\OwnerProfileSections::register('albaranes', fn () => \App\Filament\AlbaranTabs::owner(), sort: 70);
        }

        // ── TARMIO: pending actions become TARMIO tasks (docs/clarto/tarmio.md) ─────────────────────────────────
        $this->app->bind(\App\Tarmio\TarmioClient::class, fn () => config('tarmio.driver') === 'http' ? new \App\Tarmio\HttpTarmioClient : new \App\Tarmio\SimulatedTarmioClient);
        // New owner from a GHL won opportunity: task to complete the owner and the draft property.
        \App\Acquisition\GhlHandoff::saved(function (\App\Acquisition\GhlHandoff $handoff): void {
            $property = $handoff->status === 'procesado' && $handoff->property_id ? Property::query()->find($handoff->property_id) : null;
            if ($property === null) {
                return;
            }
            try {   // a TARMIO problem must never undo the GHL handoff
                $team = \Liberu\Foundation\Organizations\Models\Team::query()->find($property->team_id);
                \App\Tarmio\TarmioTask::sync(
                    $property,
                    'alta_propietario',
                    'Alta de propietario (captación GHL) · completar ficha '.$property->reference(),
                    config('tarmio.responsable_captacion') ?: \App\Models\User::query()->find($team?->user_id)?->email,
                    now()->addWeekdays(2),
                    \Liberu\RealEstate\PropertiesFilament\Resources\PropertyResource::getUrl('edit', ['record' => $property], panel: 'admin', tenant: $team),
                );
            } catch (\Throwable $e) {
                report($e);
            }
        });
        // ── end TARMIO ──────────────────────────────────────────────────────────────────────────────────────

        // ── Comunicaciones (docs/clarto/comunicaciones.md): one log and one timeline per client ──
        \Livewire\Livewire::component('clarto-client-timeline', \App\Filament\Communications\ClientTimeline::class);
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Mail\Events\MessageSent::class, [\App\Communications\Communications::class, 'logSystemMail']);
        if (class_exists(\App\Owners\OwnerProfileSections::class)) {
            \App\Owners\OwnerProfileSections::register('comunicaciones', fn () => \App\Filament\Communications\CommunicationsUi::tab(), sort: 15);
            \App\Owners\OwnerProfileSections::register('whatsapp', fn () => \App\Filament\Communications\WhatsAppChatUi::clientTab(), sort: 16);
        }
        // WhatsApp window (chat) on client and collaborator records: same log, WhatsApp only.
        \Livewire\Livewire::component('clarto-whatsapp-chat', \App\Filament\Communications\WhatsAppChat::class);
        // ── fin Comunicaciones ──

        // Signing and SMS drivers (config/firma.php): simulated unless the server's .env turns the real ones on.
        $this->app->bind(\App\Signing\SignatureProvider::class, fn () => config('firma.driver') === 'docuseal' ? new \App\Signing\DocusealProvider : new \App\Signing\SimulatedSignatureProvider);
        $this->app->bind(\App\Signing\SmsGateway::class, fn () => config('firma.sms.driver') === 'redtelecom' ? new \App\Signing\RedTelecomSms : new \App\Signing\SimulatedSms);
        // Firmas: safety net of the webhook every 15 minutes, and «Firmas pendientes» on «Resumen» (fixed widget list).
        $this->callAfterResolving(\Illuminate\Console\Scheduling\Schedule::class, fn (\Illuminate\Console\Scheduling\Schedule $schedule) => $schedule
            ->command('clarto:firma-conciliar')->name('clarto-firma-conciliar')->everyFifteenMinutes()->onOneServer()->withoutOverlapping(10));
        \Livewire\Livewire::component('clarto-firmas-pendientes', \App\Filament\Widgets\SignaturesPending::class);
        \Livewire\Livewire::component('clarto-owner-contracts', \App\Filament\Owners\OwnerContracts::class);
        \Filament\Support\Facades\FilamentView::registerRenderHook(\Filament\View\PanelsRenderHook::PAGE_FOOTER_WIDGETS_BEFORE,
            fn (): string => \App\Filament\Widgets\SignaturesPending::canView()
                ? \Illuminate\Support\Facades\Blade::render("@livewire('clarto-firmas-pendientes', [], key('clarto-firmas-pendientes'))") : '',
            scopes: 'Liberu\\RealEstate\\Application\\Filament\\Pages\\Dashboard');

        // Owner 360 page (Propietarios): "Signatures" tab, once that feature is merged.
        if (class_exists(\App\Owners\OwnerProfileSections::class)) {
            \App\Owners\OwnerProfileSections::register('firmas', fn () => \App\Filament\SignatureRequestsTab::forOwner(), sort: 55);
        }

        if ($this->app->runningInConsole()) {
            $this->commands([CheckPropertyTextLanguages::class, CompareAiModels::class, TestPisosConnector::class, TestGoogleSignIn::class, UserAccess::class, \App\Console\Commands\TestGhlHandoff::class, \App\Console\Commands\TestOwnerProfiles::class, \App\Console\Commands\TestOwnerRent::class, \App\Console\Commands\TestOwnerForm::class, \App\Console\Commands\TestAlbaranes::class, \App\Console\Commands\TestCollectionNotes::class, \App\Console\Commands\TestTarmioTasks::class, \App\Console\Commands\TestWhatsApp::class, \App\Console\Commands\TestSigning::class, \App\Console\Commands\CheckDocuseal::class, \App\Console\Commands\TestCommunications::class, \App\Console\Commands\TestProviderSettings::class]);
            $this->commands([\App\Console\Commands\TestImprovementRequests::class]); // Solicitud de mejoras
            $this->commands([\App\Console\Commands\ReconcileSignatures::class, \App\Console\Commands\ReviewMunicipalities::class]); // Firmas: seguimiento; municipios INE (solo lectura)
            $this->commands([\App\Console\Commands\TranslateListings::class, \App\Console\Commands\RewriteListings::class]); // Anuncios en es · en · tr · va
        }
    }
}
