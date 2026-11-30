<?php

/*
 * Fase 5 de SIGO 1.1: mejoras complementarias. Se incluye desde routes/web.php dentro del grupo autenticado
 * (auth, cuenta.activa, auth.session y cuenta.privada). Cada acción vuelve a autorizar con su Policy.
 */

use App\Http\Controllers\Planificacion\GanttController;
use App\Models\Operacion;
use App\Models\Proyecto;
use Illuminate\Support\Facades\Route;

// Mejora 4: planificación visual Gantt (solo lectura) sobre las fechas existentes de M5 y M8.
Route::controller(GanttController::class)->group(function () {
    Route::get('/planificacion/gantt', 'cartera')->middleware('can:viewAny,'.Operacion::class)->name('gantt.cartera');
    Route::get('/operaciones/{operacion}/gantt', 'orden')->whereNumber('operacion')
        ->middleware('can:viewAny,'.Operacion::class)->name('gantt.orden');
    Route::get('/proyectos/{proyecto}/gantt', 'proyecto')->whereNumber('proyecto')
        ->middleware('can:viewAny,'.Proyecto::class)->name('gantt.proyecto');
});
