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
    Route::post('/catastro', [OwnerIntakeController::class, 'catastro'])->middleware('throttle:propietario-catastro')->name('clarto.propietarios.formulario.catastro');
});
