<?php

use App\Http\Controllers\Campo\MiJornadaController;
use Illuminate\Support\Facades\Route;

// Equipos de campo (etapa 1). Incluido dentro del grupo auth + cuenta.activa + auth.session de routes/web.php.
Route::controller(MiJornadaController::class)->whereNumber('registro')->group(function () {
    Route::get('/mi-jornada', 'index')->name('mi-jornada');
    Route::post('/mi-jornada/tiempo', 'iniciar')->middleware('throttle:seguimiento')->name('mi-jornada.iniciar');
    Route::post('/mi-jornada/tiempo/{registro}/pausar', 'pausar')->name('mi-jornada.pausar');
    Route::get('/registros-tiempo', 'registros')->name('registros-tiempo.index');
    Route::post('/registros-tiempo/{registro}/anular', 'anular')->name('registros-tiempo.anular');
});
