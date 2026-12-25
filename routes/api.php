<?php

use App\Http\Controllers\CatalogoController;
use App\Http\Controllers\ConnectorExclusionController;
use App\Http\Controllers\DocusealWebhookController;
use App\Http\Controllers\EventosController;
use App\Http\Controllers\GhlWebhookController;
use App\Http\Controllers\WhatsAppWebhookController;
use App\Http\Middleware\RequireCatalogoKey;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Route;

/*
 * Public property catalog for the CLARTO website (read-only).
 * - Listing, detail and sitemap: server-to-server, X-Catalogo-Clave required.
 * - Photo variants: loaded by browsers through signed URLs; served only while
 *   the listing is public.
 * The API-wide 60/min limiter is replaced here by limits sized for a website server.
 */
Route::prefix('v1/catalogo')->withoutMiddleware(ThrottleRequests::class)->group(function (): void {
    Route::middleware([RequireCatalogoKey::class, 'throttle:1200,1'])->group(function (): void {
        Route::get('inmuebles', [CatalogoController::class, 'index'])->name('catalogo.index');
        Route::get('inmuebles/{referencia}', [CatalogoController::class, 'show'])
            ->where('referencia', '[A-Za-z]{2,3}\d{0,4}-\d{6,}|[A-Za-z]+-\d{4}-\d+')->name('catalogo.show');   // PR-2600001, CL1-2600001 (and RE-2026-00042)
        Route::get('sitemap', [CatalogoController::class, 'sitemap'])->name('catalogo.sitemap');
    });

    Route::get('fotos/{documento}/{ancho}', [CatalogoController::class, 'foto'])
        ->whereNumber(['documento', 'ancho'])
        ->middleware(['signed', 'throttle:600,1'])
        ->name('catalogo.foto');
});

/*
 * GoHighLevel → Liberu: an acquisition opportunity was won. Shared-secret header, then verified with the GHL API
 * (App\Acquisition\GhlHandoff). Idempotent per opportunity.
 */
Route::post('v1/ghl/oportunidad-ganada', [GhlWebhookController::class, 'won'])
    ->withoutMiddleware(ThrottleRequests::class)
    ->middleware('throttle:120,1')
    ->name('ghl.won');

/*
 * Inbound cross-system events (docs/clarto/captacion-ghl.md «Eventos entrantes»): HMAC `Teleco-Signature`, tenant from
 * the kid, idempotent inbox. NOT DEPLOYED: off while EVENTOS_KIDS is empty.
 */
Route::post('v1/eventos', EventosController::class)
    ->withoutMiddleware(ThrottleRequests::class)
    ->middleware('throttle:120,1')
    ->name('eventos.entrada');

/*
 * GoHighLevel → Liberu: a workflow asks for a WhatsApp through the company line (W2, A3–A5). Same secret; the contact
 * is re-read from GHL; idempotent per «clave» (App\Acquisition\GhlWhatsApp).
 */
Route::post('v1/ghl/whatsapp', [GhlWebhookController::class, 'whatsApp'])
    ->withoutMiddleware(ThrottleRequests::class)
    ->middleware('throttle:120,1')
    ->name('ghl.whatsapp');

/* GoHighLevel → Liberu: the common clock of the nurture (WhatsApp sent by Liberu, App\Acquisition\NurturePlan). */
Route::post('v1/ghl/nutricion', [GhlWebhookController::class, 'nurture'])
    ->withoutMiddleware(ThrottleRequests::class)
    ->middleware('throttle:300,1')
    ->name('ghl.nutricion');

/*
 * WAHA → Liberu: WhatsApp events of the company line, from the internal network only, HMAC-signed
 * (App\Http\Controllers\WhatsAppWebhookController). Idempotent per event and per message.
 */
Route::post('v1/whatsapp/webhook', WhatsAppWebhookController::class)
    ->withoutMiddleware(ThrottleRequests::class)
    ->middleware('throttle:600,1')
    ->name('whatsapp.webhook');

/*
 * DocuSeal → CLARTO: signing events. HMAC-signed body, then reconciled with the DocuSeal API
 * (App\Signing\Signing). Idempotent per event; a duplicated delivery does nothing.
 */
Route::post('v1/firma/docuseal', DocusealWebhookController::class)
    ->withoutMiddleware(ThrottleRequests::class)
    ->middleware('throttle:600,1')
    ->name('firma.docuseal.webhook');

/*
 * CASAFARI → CLARTO: an alert about a private seller's advert (App\Casafari\Alerts). Signed body, idempotent per delivery.
 */
Route::post('v1/casafari/alertas', \App\Http\Controllers\CasafariAlertController::class)
    ->withoutMiddleware(ThrottleRequests::class)
    ->middleware('throttle:600,1')
    ->name('casafari.alertas');

/*
 * WAHA ↔ HighLevel connector → Liberu: whether a phone belongs to a collaborator (they never go to GHL).
 * Internal network only, X-Conector-Clave (App\Http\Controllers\ConnectorExclusionController).
 */
Route::post('v1/conector/excluido', ConnectorExclusionController::class)
    ->withoutMiddleware(ThrottleRequests::class)
    ->middleware('throttle:600,1')
    ->name('conector.excluido');
