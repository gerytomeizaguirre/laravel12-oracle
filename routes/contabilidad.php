<?php

use App\Http\Controllers\Contabilidad\ContabilidadController;
use Illuminate\Support\Facades\Route;

// Plan v4: Contabilidad (costos de operación, sueldos y comparación interno/externo). Incluido dentro del grupo
// autenticado de routes/web.php; el controlador vuelve a autorizar finanzas.ver y aplica el alcance de cada rol.
Route::middleware('can:finanzas.ver')->controller(ContabilidadController::class)->prefix('contabilidad')->name('contabilidad.')->group(function () {
    Route::get('/', 'index')->name('index');
    Route::get('/sueldos', 'sueldos')->name('sueldos');
    Route::get('/comparacion', 'comparacion')->name('comparacion');
    Route::get('/descargar/{vista}', 'descargar')->whereIn('vista', ['resumen', 'sueldos', 'comparacion'])->name('descargar');
});
