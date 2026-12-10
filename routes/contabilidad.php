<?php

use App\Http\Controllers\Contabilidad\ContabilidadController;
use Illuminate\Support\Facades\Route;

// Plan v4: Contabilidad (costos de operación, sueldos y comparación interno/externo). Incluido dentro del grupo
// autenticado de routes/web.php; el controlador vuelve a autorizar finanzas.ver y aplica el alcance de cada rol.
Route::middleware('can:finanzas.ver')->controller(ContabilidadController::class)->prefix('contabilidad')->name('contabilidad.')->group(function () {
    Route::get('/', 'index')->name('index');
    Route::get('/sueldos', 'sueldos')->name('sueldos');
    Route::get('/comparacion', 'comparacion')->name('comparacion');
    // C-8: horas extra por autorizar (el controlador decide quién puede aprobar cada una).
    Route::get('/horas-extra', 'horasExtra')->name('horas-extra');
    Route::get('/horas-extra/descargar/{formato}', 'descargarHorasExtra')->whereIn('formato', ['xlsx', 'pdf'])->name('horas-extra.descargar');
    Route::patch('/horas-extra/{horas}', 'decidirHorasExtra')->whereNumber('horas')->name('horas-extra.decidir');
    Route::get('/descargar/{vista}', 'descargar')->whereIn('vista', ['resumen', 'sueldos', 'comparacion'])->name('descargar');
    // Sueldos también en PDF (mismas filas que el XLSX).
    Route::get('/descargar/sueldos/pdf', 'descargarSueldosPdf')->name('descargar-sueldos-pdf');
});
