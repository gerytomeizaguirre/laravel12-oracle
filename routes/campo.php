<?php

use App\Http\Controllers\Campo\AusenciaController;
use App\Http\Controllers\Campo\CargaTrabajoController;
use App\Http\Controllers\Campo\CuadrillaController;
use App\Http\Controllers\Campo\MiJornadaController;
use App\Http\Controllers\Campo\PersonalCampoController;
use App\Http\Controllers\Campo\PlanificadorController;
use Illuminate\Support\Facades\Route;

// Equipos de campo (etapa 1). Incluido dentro del grupo auth + cuenta.activa + auth.session de routes/web.php.
Route::controller(MiJornadaController::class)->whereNumber('registro')->group(function () {
    Route::get('/mi-jornada', 'index')->name('mi-jornada');
    Route::post('/mi-jornada/tiempo', 'iniciar')->middleware('throttle:seguimiento')->name('mi-jornada.iniciar');
    Route::post('/mi-jornada/tiempo/{registro}/pausar', 'pausar')->name('mi-jornada.pausar');
    Route::get('/registros-tiempo', 'registros')->name('registros-tiempo.index');
    Route::post('/registros-tiempo/{registro}/anular', 'anular')->name('registros-tiempo.anular');
});

// Equipos de campo (etapa 2): cuadrillas, ausencias y carga de trabajo.
Route::middleware('can:viewAny,App\Models\Cuadrilla')->whereNumber(['cuadrilla', 'integrante', 'ausencia'])->group(function () {
    Route::get('/cuadrillas', [CuadrillaController::class, 'index'])->name('cuadrillas.index');
    Route::get('/cuadrillas/crear', [CuadrillaController::class, 'create'])->name('cuadrillas.create');
    Route::post('/cuadrillas', [CuadrillaController::class, 'store'])->name('cuadrillas.store');
    Route::get('/cuadrillas/{cuadrilla}', [CuadrillaController::class, 'show'])->name('cuadrillas.show');
    Route::get('/cuadrillas/{cuadrilla}/editar', [CuadrillaController::class, 'edit'])->name('cuadrillas.edit');
    Route::put('/cuadrillas/{cuadrilla}', [CuadrillaController::class, 'update'])->name('cuadrillas.update');
    Route::patch('/cuadrillas/{cuadrilla}/estado', [CuadrillaController::class, 'estado'])->name('cuadrillas.estado');
    Route::post('/cuadrillas/{cuadrilla}/integrantes', [CuadrillaController::class, 'agregar'])->name('cuadrillas.integrantes.store');
    Route::post('/integrantes-cuadrilla/{integrante}/retirar', [CuadrillaController::class, 'retirar'])->name('cuadrillas.integrantes.retirar');
    Route::post('/integrantes-cuadrilla/{integrante}/lider', [CuadrillaController::class, 'lider'])->name('cuadrillas.integrantes.lider');

    Route::get('/ausencias', [AusenciaController::class, 'index'])->name('ausencias.index');
    Route::post('/ausencias', [AusenciaController::class, 'store'])->name('ausencias.store');
    Route::post('/ausencias/{ausencia}/anular', [AusenciaController::class, 'anular'])->name('ausencias.anular');

    Route::get('/carga-trabajo', CargaTrabajoController::class)->name('carga-trabajo');
});

// Planificador diario y especialidades técnicas del personal.
Route::middleware('can:viewAny,App\Models\Cuadrilla')->whereNumber(['especialidad', 'persona'])->group(function () {
    Route::get('/planificador', PlanificadorController::class)->name('planificador');
    Route::get('/personal-campo', [PersonalCampoController::class, 'index'])->name('personal-campo.index');
    Route::post('/especialidades', [PersonalCampoController::class, 'store'])->name('especialidades.store');
    Route::patch('/especialidades/{especialidad}/estado', [PersonalCampoController::class, 'estado'])->name('especialidades.estado');
    Route::put('/personal-campo/{persona}/especialidades', [PersonalCampoController::class, 'asignar'])->name('personal-campo.especialidades');
});
