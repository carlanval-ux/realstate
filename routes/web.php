<?php

use App\Http\Controllers\CaptureDocumentController;
use App\Http\Controllers\CaptureDraftController;
use App\Http\Controllers\CaptureProposalController;
use App\Http\Controllers\CasafariDailyController;
use App\Http\Middleware\RequireStaffLogin;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Route;
use Liberu\RealEstate\Application\Filament\App\Pages\AccountSetupWizard;
use Liberu\RealEstate\Application\Filament\App\Pages\PersonalSetupWizard;
use Liberu\RealEstate\LettingsLivewire\Components\RentalApplicationForm;
use Liberu\RealEstate\MarketingLivewire\Components\NewsArticleList;
use Liberu\RealEstate\MarketingLivewire\Components\NewsDetail;
use Liberu\RealEstate\PartiesLivewire\Http\Controllers\ContactEnquiryController;
use Liberu\RealEstate\PropertiesLivewire\Components\WishlistManager;
use Liberu\RealEstate\ValuationsLivewire\Components\PropertyValuationEstimator;
use Livewire\Livewire;

Route::get('/', function () {
    return view('welcome');
});

Route::view('/contact', 'real-estate-parties-livewire::contact-enquiry-page')->name('contact.show');
Route::post('/contact', [ContactEnquiryController::class, 'store'])->middleware('throttle:10,1')->name('contact.submit');
Route::get('/calculators', fn () => response(Livewire::mount('calculators')))->name('calculators');
Route::livewire('/news', NewsArticleList::class)->name('news.list');
Route::livewire('/news/{slug}', NewsDetail::class)->name('news.detail');
Route::livewire('/properties/{propertyId}/valuation', PropertyValuationEstimator::class)
    ->whereNumber('propertyId')
    ->name('property.valuation');
Route::livewire('/apply/{property}', RentalApplicationForm::class)
    ->middleware(['auth', 'verified'])
    ->name('rental.apply');
Route::livewire('/wishlist', WishlistManager::class)
    ->middleware(['auth', 'verified'])
    ->name('wishlist');
Route::view('/about', 'about')->name('about');
Route::view('/services', 'services')->name('services');
// CASAFARI's daily report, by the signed link of its e-mail and WhatsApp.
Route::get('/particulares/{daily}.pdf', [CasafariDailyController::class, 'link'])
    ->whereNumber('daily')
    ->middleware('throttle:60,1')
    ->withoutMiddleware(RequireStaffLogin::class)
    ->name('casafari.informe');
// The proposal an owner has been sent, by the signed link of its WhatsApp.
Route::get('/propuesta/{opportunity}/{clave}.pdf', CaptureProposalController::class)
    ->whereNumber('opportunity')
    ->middleware('throttle:60,1')
    ->withoutMiddleware(RequireStaffLogin::class)
    ->name('captacion.propuesta');
// The draft of the mandate they have been sent to read before signing it, by its short link.
Route::get('/borrador/{opportunity}-{clave}', CaptureDraftController::class)
    ->whereNumber('opportunity')
    ->whereAlphaNumeric('clave')
    ->middleware('throttle:60,1')
    ->withoutMiddleware(RequireStaffLogin::class)
    ->name('captacion.borrador');
// How the company sells, for whoever has accepted on the call, by its short link.
Route::get('/propuestas/{team}-{clave}', CaptureDocumentController::class)
    ->whereNumber('team')
    ->whereAlphaNumeric('clave')
    ->middleware('throttle:60,1')
    ->withoutMiddleware(RequireStaffLogin::class)
    ->name('captacion.documento');
Route::view('/terms-and-conditions', 'terms-and-conditions')->name('terms');
Route::view('/privacy', 'privacy-policy')->name('privacy');

// Authenticated home — operational roles land in the admin panel, while domain
// roles use the user-facing app panel.
Route::get('/dashboard', function () {
    $user = auth()->user();

    if ($user instanceof User && $user->hasAdminAccess()) {
        $panel = Filament::getPanel('admin');
        $tenant = $user->getDefaultTenant($panel);

        return redirect($tenant !== null ? $panel->getUrl($tenant) : '/'.$panel->getPath());
    }

    if ($user instanceof User && AccountSetupWizard::canAccess() && ! AccountSetupWizard::isComplete()) {
        return redirect()->route('filament.app.pages.setup');
    }

    if (! PersonalSetupWizard::isComplete()) {
        return redirect()->route('filament.app.pages.welcome');
    }

    return redirect()->route('filament.app.pages.dashboard');
})->middleware(['auth:sanctum', config('jetstream.auth_session')])->name('dashboard');

// Staff-only mode: session probe for the reverse proxy (forward_auth of static files).
// Answered by App\Http\Middleware\RequireStaffLogin (204 with a session, 401 without).
Route::get('/_auth/check', fn () => response()->noContent(auth()->check() ? 204 : 401))->name('staff.auth-check');

// Side menu: each person's favourite screens and whether it is folded (App\Filament\MenuPreferences).
Route::post('/clarto/menu', App\Filament\MenuPreferences::class)->middleware(['auth', 'throttle:120,1'])->name('clarto.menu');
