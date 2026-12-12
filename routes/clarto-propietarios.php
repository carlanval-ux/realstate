<?php

use App\Http\Controllers\OwnerIntakeController;
use Illuminate\Support\Facades\Route;

/*
 * «Formulario del propietario» and «Link de registro»: short links https://panel…/alta/{codigo} (OwnerIntakeController),
 * loaded by ClartoServiceProvider. No session, no cookies, own limiter; the code is the only credential (OwnerIntake)
 * and the form carries its own anti-CSRF token.
 */
Route::prefix('alta/{codigo}')->where(['codigo' => '[A-Za-z0-9]{1,32}'])->middleware('throttle:propietario-formulario')->group(function (): void {
    Route::get('/', [OwnerIntakeController::class, 'show'])->name('clarto.propietarios.formulario');
    Route::post('/', [OwnerIntakeController::class, 'store'])->name('clarto.propietarios.formulario.enviar');
    // «Buscar mi referencia»: the property's address in Catastro (same token as the form; own, tighter limiter).
    // Municipality autocomplete: the INE's official list (Municipalities), in the province of the postcode.
    Route::get('/municipios', [OwnerIntakeController::class, 'municipalities'])->middleware('throttle:propietario-municipios')->name('clarto.propietarios.formulario.municipios');
    Route::post('/catastro', [OwnerIntakeController::class, 'catastro'])->middleware('throttle:propietario-catastro')->name('clarto.propietarios.formulario.catastro');
});

// Panel: municipalities of the INE's list for a town and postcode (the place chosen with Google Places on an address
// field of the panel, resources/views/clarto/google-places.blade.php). Same answer as /alta/{codigo}/municipios.
Route::middleware(['web', 'auth', 'throttle:120,1'])->get('/clarto/municipios', function (Illuminate\Http\Request $request): Illuminate\Http\JsonResponse {
    return response()->json(['municipios' => App\Support\Places::lookup((string) $request->query('q'), (string) $request->query('cp'))]);
})->name('clarto.municipios');
