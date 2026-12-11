<?php

use App\Http\Controllers\OwnerIntakeController;
use Illuminate\Support\Facades\Route;

/*
 * «Formulario del propietario»: personal links https://panel…/p/{codigo} (OwnerIntakeController), loaded by
 * ClartoServiceProvider. No session, no cookies, own limiter; the code is the only credential (OwnerIntake).
 */
Route::prefix('p/{codigo}')->where(['codigo' => '[A-Za-z0-9_-]{1,64}'])->middleware('throttle:propietario-formulario')->group(function (): void {
    Route::get('/', [OwnerIntakeController::class, 'show'])->name('clarto.propietarios.formulario');
    Route::post('/', [OwnerIntakeController::class, 'store'])->name('clarto.propietarios.formulario.enviar');
});
